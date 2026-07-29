<?php
declare( strict_types=1 );

namespace Notifuse\WP\Admin;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Api\ListDefinition;
use Notifuse\WP\Api\ListRepository;
use Notifuse\WP\Api\WorkspaceRepository;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use WP_Error;

/**
 * Settings screen for Notifuse connections.
 */
class SettingsPage {

	public const MENU_SLUG   = 'notifuse-settings';
	public const ACTION      = 'notifuse_save_connection';
	public const ACTION_LIST = 'notifuse_add_list';

	/**
	 * Notifuse's own constraint on list IDs (internal/domain/list.go):
	 * alphanumeric, 32 characters maximum.
	 */
	private const LIST_ID_PATTERN = '/^[A-Za-z0-9]{1,32}$/';

	public function __construct(
		private ConnectionRepository $connections,
		private ?Encryption $encryption = null
	) {
		$this->encryption = $this->encryption ?? new Encryption();
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handleSave' ) );
		add_action( 'admin_post_' . self::ACTION_LIST, array( $this, 'handleAddList' ) );
	}

	public function addMenu(): void {
		add_options_page(
			__( 'Notifuse', 'notifuse-wp' ),
			__( 'Notifuse', 'notifuse-wp' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'renderPage' )
		);
	}

	/**
	 * Reject unsafe base URLs, while allowing the self-hosted cases that
	 * legitimately need plain HTTP or a private address.
	 *
	 * @return true|WP_Error
	 */
	public function validateBaseUrl( string $url, bool $allow_insecure ) {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return new WP_Error(
				'notifuse_bad_url',
				__( 'Enter a full URL, including https://', 'notifuse-wp' )
			);
		}

		if ( ! in_array( $parts['scheme'], array( 'http', 'https' ), true ) ) {
			return new WP_Error(
				'notifuse_bad_url',
				__( 'The URL must use http or https.', 'notifuse-wp' )
			);
		}

		if ( 'https' !== $parts['scheme'] && ! $allow_insecure ) {
			return new WP_Error(
				'notifuse_insecure',
				__( 'This URL is not HTTPS. Tick "Allow insecure or internal host" if this is a local or internal instance.', 'notifuse-wp' )
			);
		}

		if ( $this->isPrivateHost( (string) $parts['host'] ) && ! $allow_insecure ) {
			return new WP_Error(
				'notifuse_private_host',
				__( 'This looks like an internal address. Tick "Allow insecure or internal host" to use a self-hosted instance on a private network.', 'notifuse-wp' )
			);
		}

		return true;
	}

	/**
	 * @return array{ok: bool, message: string, lists: int, supports_discovery: bool}
	 */
	public function testConnection( Connection $connection ): array {
		$repository = new ListRepository(
			new Client( $connection->base_url, $connection->api_key ),
			$connection->workspace_id
		);

		$lists = $repository->fetchAll();

		if ( is_wp_error( $lists ) ) {
			$code = $lists->get_error_code();

			if ( 'notifuse_unauthorized' === $code ) {
				return array(
					'ok'                 => false,
					'message'            => __( 'Connected, but the API key was rejected. Check the key and that it belongs to this workspace.', 'notifuse-wp' ),
					'lists'              => 0,
					'supports_discovery' => false,
				);
			}

			if ( 'notifuse_not_found' === $code ) {
				return array(
					'ok'                 => true,
					'message'            => __( 'Reached the server, but list discovery is unavailable on this Notifuse version. You can still use the plugin by entering list IDs manually.', 'notifuse-wp' ),
					'lists'              => 0,
					'supports_discovery' => false,
				);
			}

			return array(
				'ok'                 => false,
				'message'            => $lists->get_error_message(),
				'lists'              => 0,
				'supports_discovery' => false,
			);
		}

		// withDiscoveredLists(), not withLists(): this runs on every save,
		// including a plain label edit, so an unconditional replace here would
		// delete any hand-entered list discovery cannot see.
		$refreshed = $connection->withDiscoveredLists(
			array_map( static fn( $list ): array => $list->toArray(), $lists ),
			time()
		);

		// Labels are a display hint, so a failure here is silent: the editor
		// falls back to bare slot names and nothing else changes. Never let
		// this turn a working connection test into a failed one.
		$labels = ( new WorkspaceRepository(
			new Client( $connection->base_url, $connection->api_key ),
			$connection->workspace_id
		) )->customFieldLabels();

		if ( ! is_wp_error( $labels ) ) {
			$refreshed = $refreshed->withCustomFieldLabels( $labels );
		}

		$this->connections->save( $refreshed );

		return array(
			'ok'      => true,
			'message' => sprintf(
				/* translators: %d: number of lists found. */
				_n( 'Connected. Found %d list.', 'Connected. Found %d lists.', count( $lists ), 'notifuse-wp' ),
				count( $lists )
			),
			'lists'              => count( $lists ),
			'supports_discovery' => true,
		);
	}

	public function handleSave(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'notifuse-wp' ) );
		}

		check_admin_referer( self::ACTION );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified immediately above.
		$posted = wp_unslash( $_POST );

		$result = $this->saveConnection( is_array( $posted ) ? $posted : array() );

		$this->redirectWithNotice( $result['type'], $result['message'] );
	}

	/**
	 * Create or update a connection from already-unslashed request data.
	 *
	 * Split out of handleSave() so the preservation rules below can be
	 * exercised directly: handleSave() ends in a redirect and an exit(), which
	 * makes the interesting half of this screen untestable in-process.
	 *
	 * @param array<string, mixed> $input Unslashed request data.
	 * @return array{type: string, message: string}
	 */
	public function saveConnection( array $input ): array {
		if ( ! $this->encryption->isAvailable() ) {
			return $this->notice( 'error', __( 'Cannot store credentials: this site has no unique security salts. Add AUTH_KEY and SECURE_AUTH_SALT to wp-config.php first.', 'notifuse-wp' ) );
		}

		$posted_id = sanitize_text_field( (string) ( $input['id'] ?? '' ) );
		$existing  = '' !== $posted_id ? $this->connections->find( $posted_id ) : null;

		if ( '' !== $posted_id && null === $existing ) {
			return $this->notice(
				'error',
				__( 'No connection with that ID exists. Leave the ID blank to create a new connection.', 'notifuse-wp' )
			);
		}

		$allow_insecure = ! empty( $input['allow_insecure'] );
		$base_url       = esc_url_raw( (string) ( $input['base_url'] ?? '' ) );

		$valid = $this->validateBaseUrl( $base_url, $allow_insecure );

		if ( is_wp_error( $valid ) ) {
			return $this->notice( 'error', $valid->get_error_message() );
		}

		// A blank key field means "keep the stored one". The field is not
		// re-populated on edit (it is a secret), so treating blank as "erase"
		// would let a label correction silently destroy a working credential.
		$posted_key = sanitize_text_field( (string) ( $input['api_key'] ?? '' ) );
		$api_key    = ( '' === $posted_key && null !== $existing ) ? $existing->api_key : $posted_key;

		if ( '' === $api_key ) {
			return $this->notice(
				'error',
				__( 'An API key is required to create a connection.', 'notifuse-wp' )
			);
		}

		$connection = $this->connections->save(
			new Connection(
				id: $posted_id,
				label: sanitize_text_field( (string) ( $input['label'] ?? '' ) ),
				base_url: $base_url,
				workspace_id: sanitize_text_field( (string) ( $input['workspace_id'] ?? '' ) ),
				api_key: $api_key,
				// Preserve discovery state. save() replaces the whole row, so
				// building a bare Connection here would empty lists_cache and
				// only refill it if the test below happened to succeed --
				// meaning one mistyped key, one brief outage, or one instance
				// without lists.list takes every live form on the site offline.
				lists_cache: null !== $existing ? $existing->lists_cache : array(),
				cached_at: null !== $existing ? $existing->cached_at : 0,
				custom_field_labels: null !== $existing ? $existing->custom_field_labels : array()
			)
		);

		$result = $this->testConnection( $connection );

		return $this->notice( $result['ok'] ? 'success' : 'error', $result['message'] );
	}

	public function handleAddList(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'notifuse-wp' ) );
		}

		check_admin_referer( self::ACTION_LIST );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified immediately above.
		$posted = wp_unslash( $_POST );

		$result = $this->addManualList( is_array( $posted ) ? $posted : array() );

		$this->redirectWithNotice( $result['type'], $result['message'] );
	}

	/**
	 * Add a list to a connection's cache by hand.
	 *
	 * `lists.list` is undocumented and carries no compatibility guarantee
	 * across self-hosted versions (spec section 3), so discovery failing has
	 * to be survivable: without this the cache stays empty forever, the
	 * editor's list dropdown has nothing in it, and the block renders nothing
	 * at all. Everything downstream already reads lists_cache, so a
	 * hand-entered list behaves exactly like a discovered one.
	 *
	 * @param array<string, mixed> $input Unslashed request data.
	 * @return array{type: string, message: string}
	 */
	public function addManualList( array $input ): array {
		$connection = $this->connections->find(
			sanitize_text_field( (string) ( $input['connection_id'] ?? '' ) )
		);

		if ( null === $connection ) {
			return $this->notice(
				'error',
				__( 'Choose an existing connection to add the list to.', 'notifuse-wp' )
			);
		}

		$list_id = sanitize_text_field( (string) ( $input['list_id'] ?? '' ) );

		if ( 1 !== preg_match( self::LIST_ID_PATTERN, $list_id ) ) {
			return $this->notice(
				'error',
				__( 'A list ID must be 1 to 32 alphanumeric characters, copied exactly from Notifuse.', 'notifuse-wp' )
			);
		}

		$name = mb_substr( sanitize_text_field( (string) ( $input['name'] ?? '' ) ), 0, 255 );

		$definition = new ListDefinition(
			id: $list_id,
			name: '' !== $name ? $name : $list_id,
			is_public: ! empty( $input['is_public'] ),
			is_double_optin: ! empty( $input['is_double_optin'] )
		);

		// Replace rather than append when the ID is already cached, so
		// re-entering a list corrects its flags instead of shadowing it with a
		// second entry that findList() would never reach.
		$lists = array();
		foreach ( $connection->lists_cache as $row ) {
			if ( is_array( $row ) && (string) ( $row['id'] ?? '' ) !== $list_id ) {
				$lists[] = $row;
			}
		}

		// Tagged so a later successful discovery preserves it instead of
		// replacing the cache wholesale. ListDefinition::fromArray() ignores
		// unknown keys, so nothing downstream is affected.
		$lists[] = $definition->toArray() + array( Connection::MANUAL_KEY => true );

		$this->connections->save( $connection->withLists( $lists, time() ) );

		return $this->notice(
			'success',
			sprintf(
				/* translators: 1: list ID, 2: connection label. */
				__( 'Added list %1$s to %2$s. It is now selectable in the signup block.', 'notifuse-wp' ),
				$list_id,
				$connection->label
			)
		);
	}

	/**
	 * @return array{type: string, message: string}
	 */
	private function notice( string $type, string $message ): array {
		return array(
			'type'    => $type,
			'message' => $message,
		);
	}

	private function redirectWithNotice( string $type, string $message ): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                    => self::MENU_SLUG,
					'notifuse_notice'         => $type,
					'notifuse_notice_message' => rawurlencode( $message ),
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	private function isPrivateHost( string $host ): bool {
		$host = strtolower( trim( $host ) );

		// IPv6 literals arrive bracketed from wp_parse_url().
		$candidate = ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) )
			? substr( $host, 1, -1 )
			: $host;

		if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
			return ! filter_var(
				$candidate,
				FILTER_VALIDATE_IP,
				FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
			);
		}

		// A host consisting only of digits and dots, or an 0x-prefixed hex
		// string, is an alternate-notation IP literal: decimal (2130706433),
		// hex (0x7f000001) or short form (127.1). filter_var() rejects all of
		// these, so without this branch they bypass the check entirely. None
		// of them is ever a real hostname, and denying by default is the
		// entire purpose of this guard.
		if ( preg_match( '/^(0x[0-9a-f]+|[0-9]+(\.[0-9]+)*)$/', $candidate ) ) {
			return true;
		}

		$local = array( 'localhost', 'host.docker.internal' );

		return in_array( $candidate, $local, true )
			|| str_ends_with( $candidate, '.local' )
			|| str_ends_with( $candidate, '.internal' );
	}

	public function renderPage(): void {
		$connections = $this->connections->all();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Notifuse', 'notifuse-wp' ); ?></h1>

			<?php
			if ( isset( $_GET['notifuse_notice'], $_GET['notifuse_notice_message'] ) ) {
				$notice_type = sanitize_text_field( wp_unslash( $_GET['notifuse_notice'] ) );
				printf(
					'<div class="notice notice-%s"><p>%s</p></div>',
					'success' === $notice_type ? 'success' : 'error',
					esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['notifuse_notice_message'] ) ) ) )
				);
			}
			?>

			<?php if ( ! $this->encryption->isAvailable() ) : ?>
				<div class="notice notice-error"><p>
					<?php esc_html_e( 'This site is missing unique security salts (AUTH_KEY and SECURE_AUTH_SALT in wp-config.php), so Notifuse credentials cannot be stored securely. Add unique salts before adding a connection.', 'notifuse-wp' ); ?>
				</p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Connections', 'notifuse-wp' ); ?></h2>

			<?php if ( array() === $connections ) : ?>
				<p><?php esc_html_e( 'No connections yet. Add one below.', 'notifuse-wp' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'ID', 'notifuse-wp' ); ?></th>
							<th><?php esc_html_e( 'Label', 'notifuse-wp' ); ?></th>
							<th><?php esc_html_e( 'Instance', 'notifuse-wp' ); ?></th>
							<th><?php esc_html_e( 'Workspace', 'notifuse-wp' ); ?></th>
							<th><?php esc_html_e( 'Lists cached', 'notifuse-wp' ); ?></th>
							<th><?php esc_html_e( 'Console', 'notifuse-wp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $connections as $connection ) : ?>
						<?php $links = new Links( $connection ); ?>
						<tr>
							<td><code><?php echo esc_html( $connection->id ); ?></code></td>
							<td><?php echo esc_html( $connection->label ); ?></td>
							<td><?php echo esc_html( $connection->base_url ); ?></td>
							<td>
								<a href="<?php echo esc_url( $links->workspace() ); ?>" target="_blank" rel="noopener">
									<?php echo esc_html( $connection->workspace_id ); ?>
								</a>
							</td>
							<td>
								<?php echo esc_html( (string) count( $connection->lists_cache ) ); ?>
								<?php if ( array() !== $connection->lists_cache ) : ?>
									<br />
									<small><?php
									// Shown so a manually added list is visibly there, rather
									// than the admin having to trust a one-off notice.
									echo esc_html(
										implode(
											', ',
											array_map(
												static fn( $list ): string => (string) ( is_array( $list ) ? ( $list['id'] ?? '' ) : '' ),
												$connection->lists_cache
											)
										)
									);
									?></small>
								<?php endif; ?>
							</td>
							<td>
								<a href="<?php echo esc_url( $links->apiKeys() ); ?>" target="_blank" rel="noopener">
									<?php esc_html_e( 'Manage API keys', 'notifuse-wp' ); ?>
								</a>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php if ( array() !== $connections ) : ?>
				<h2><?php esc_html_e( 'Add a list manually', 'notifuse-wp' ); ?></h2>

				<p class="description">
					<?php esc_html_e( 'List discovery uses an endpoint that is not part of the documented Notifuse API, so it can be missing on some self-hosted versions. When it is, add your lists here: copy the list ID from Notifuse and set the two flags to match. A hand-entered list works exactly like a discovered one.', 'notifuse-wp' ); ?>
				</p>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_LIST ); ?>" />
					<?php wp_nonce_field( self::ACTION_LIST ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="notifuse-list-connection"><?php esc_html_e( 'Connection', 'notifuse-wp' ); ?></label></th>
							<td>
								<select id="notifuse-list-connection" name="connection_id" required>
									<?php foreach ( $connections as $connection ) : ?>
										<option value="<?php echo esc_attr( $connection->id ); ?>">
											<?php echo esc_html( $connection->label ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="notifuse-list-id"><?php esc_html_e( 'List ID', 'notifuse-wp' ); ?></label></th>
							<td>
								<input
									type="text"
									id="notifuse-list-id"
									name="list_id"
									class="regular-text"
									maxlength="32"
									pattern="[A-Za-z0-9]{1,32}"
									required
								/>
								<p class="description">
									<?php esc_html_e( 'Up to 32 alphanumeric characters, exactly as it appears in Notifuse. Re-entering an existing ID updates it.', 'notifuse-wp' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="notifuse-list-name"><?php esc_html_e( 'Name', 'notifuse-wp' ); ?></label></th>
							<td>
								<input type="text" id="notifuse-list-name" name="name" class="regular-text" maxlength="255" />
								<p class="description">
									<?php esc_html_e( 'Shown when picking a list in the block editor. Defaults to the list ID.', 'notifuse-wp' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'List settings', 'notifuse-wp' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="is_public" value="1" />
									<?php esc_html_e( 'Public list', 'notifuse-wp' ); ?>
								</label>
								<p class="description">
									<?php esc_html_e( 'Must match Notifuse. A public list submits through the unauthenticated endpoint, which respects double opt-in; a private list submits with the API key, which does not.', 'notifuse-wp' ); ?>
								</p>
								<br />
								<label>
									<input type="checkbox" name="is_double_optin" value="1" />
									<?php esc_html_e( 'Double opt-in', 'notifuse-wp' ); ?>
								</label>
								<p class="description">
									<?php esc_html_e( 'Must match Notifuse. Decides whether a new contact is told to confirm by email or is subscribed straight away.', 'notifuse-wp' ); ?>
								</p>
							</td>
						</tr>
					</table>

					<?php submit_button( __( 'Add list', 'notifuse-wp' ), 'secondary' ); ?>
				</form>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Add or update a connection', 'notifuse-wp' ); ?></h2>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="notifuse-id"><?php esc_html_e( 'Connection ID', 'notifuse-wp' ); ?></label></th>
						<td>
							<input type="text" id="notifuse-id" name="id" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Leave blank to create a new connection, or paste an existing ID to update it.', 'notifuse-wp' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="notifuse-label"><?php esc_html_e( 'Label', 'notifuse-wp' ); ?></label></th>
						<td><input type="text" id="notifuse-label" name="label" class="regular-text" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="notifuse-url"><?php esc_html_e( 'Instance URL', 'notifuse-wp' ); ?></label></th>
						<td>
							<input type="url" id="notifuse-url" name="base_url" class="regular-text" required />
							<p class="description"><?php esc_html_e( 'The root URL of your Notifuse instance, without a trailing slash.', 'notifuse-wp' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="notifuse-workspace"><?php esc_html_e( 'Workspace ID', 'notifuse-wp' ); ?></label></th>
						<td><input type="text" id="notifuse-workspace" name="workspace_id" class="regular-text" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="notifuse-key"><?php esc_html_e( 'API key', 'notifuse-wp' ); ?></label></th>
						<td>
							<input type="password" id="notifuse-key" name="api_key" class="regular-text" autocomplete="off" />
							<p class="description">
								<?php esc_html_e( 'API keys grant full access to their workspace and are stored encrypted. Create one in your Notifuse console under Settings → Team.', 'notifuse-wp' ); ?>
								<br />
								<?php esc_html_e( 'When updating an existing connection, leave this blank to keep the stored key.', 'notifuse-wp' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Network', 'notifuse-wp' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="allow_insecure" value="1" />
								<?php esc_html_e( 'Allow insecure or internal host', 'notifuse-wp' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Required for a self-hosted instance on http, localhost, or a private network address.', 'notifuse-wp' ); ?>
							</p>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Save and test connection', 'notifuse-wp' ) ); ?>
			</form>
		</div>
		<?php
	}
}
