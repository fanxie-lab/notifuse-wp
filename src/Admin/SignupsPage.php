<?php
declare( strict_types=1 );

namespace Notifuse\WP\Admin;

use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Storage\Reconciler;
use Notifuse\WP\Storage\SignupTable;

/**
 * Admin screen listing signups captured by this site.
 */
class SignupsPage {

	public const CAPABILITY = 'notifuse_view_signups';
	public const MENU_SLUG  = 'notifuse-signups';

	public function __construct(
		private SignupTable $table,
		private ConnectionRepository $connections,
		private Reconciler $reconciler
	) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
		add_action( 'admin_post_notifuse_sync', array( $this, 'handleSync' ) );
	}

	/**
	 * Pulls current subscription statuses from Notifuse for one
	 * connection/list pairing and redirects back with a summary notice.
	 */
	public function handleSync(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'notifuse-wp' ) );
		}

		check_admin_referer( 'notifuse_sync' );

		$connection_id = isset( $_POST['connection_id'] ) ? sanitize_text_field( wp_unslash( $_POST['connection_id'] ) ) : '';
		$list_id       = isset( $_POST['list_id'] ) ? sanitize_text_field( wp_unslash( $_POST['list_id'] ) ) : '';

		$message = $this->syncMessage( $this->reconciler->reconcile( $connection_id, $list_id ) );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'            => self::MENU_SLUG,
					'notifuse_notice' => rawurlencode( $message ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Summarise one reconcile() run for the admin notice.
	 *
	 * Split out of handleSync() because that ends in a redirect and an exit().
	 *
	 * @param array{scanned: int, updated: int, error: string, truncated: bool} $result Reconcile outcome.
	 */
	public function syncMessage( array $result ): string {
		if ( '' !== $result['error'] ) {
			return $result['error'];
		}

		$message = sprintf(
			/* translators: 1: contacts scanned, 2: rows updated. */
			__( 'Scanned %1$d contacts, updated %2$d.', 'notifuse-wp' ),
			$result['scanned'],
			$result['updated']
		);

		// A capped run and a complete run otherwise read identically, so the
		// rest of a long list would stay stale with nobody told.
		if ( ! empty( $result['truncated'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %d: contacts scanned before the run stopped. */
				__( 'Stopped after %d contacts; run Sync now again to continue.', 'notifuse-wp' ),
				$result['scanned']
			);
		}

		return $message;
	}

	/**
	 * Signups contain email addresses, so viewing them is its own
	 * capability rather than being folded into an existing role check.
	 */
	public static function grantCapability(): void {
		$role = get_role( 'administrator' );

		if ( null !== $role && ! $role->has_cap( self::CAPABILITY ) ) {
			$role->add_cap( self::CAPABILITY );
		}
	}

	public function addMenu(): void {
		add_menu_page(
			__( 'Notifuse Signups', 'notifuse-wp' ),
			__( 'Notifuse', 'notifuse-wp' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'renderPage' ),
			'dashicons-email-alt'
		);
	}

	public function renderPage(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to view signups.', 'notifuse-wp' ) );
		}

		$list_table = new SignupsListTable( $this->table, $this->connections );

		// Before prepare_items(), so deleted rows do not come back in the list.
		$deleted = $list_table->process_bulk_action();

		$list_table->prepare_items();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Notifuse Signups', 'notifuse-wp' ); ?></h1>

			<p class="description">
				<?php esc_html_e( 'Signups captured by this site. Deleting a row here removes only the WordPress record — it never deletes the contact in Notifuse.', 'notifuse-wp' ); ?>
			</p>

			<?php if ( $deleted > 0 ) : ?>
				<div class="notice notice-success"><p>
					<?php
					printf(
						esc_html(
							/* translators: %d: number of local records deleted. */
							_n(
								'Deleted %d local record. The contact in Notifuse is untouched.',
								'Deleted %d local records. The contacts in Notifuse are untouched.',
								$deleted,
								'notifuse-wp'
							)
						),
						(int) $deleted
					);
					?>
				</p></div>
			<?php endif; ?>

			<?php if ( isset( $_GET['notifuse_notice'] ) ) : ?>
				<div class="notice notice-info"><p>
					<?php echo esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['notifuse_notice'] ) ) ) ); ?>
				</p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:1em 0">
				<input type="hidden" name="action" value="notifuse_sync" />
				<?php wp_nonce_field( 'notifuse_sync' ); ?>
				<select name="connection_id">
					<?php foreach ( $this->connections->all() as $connection ) : ?>
						<option value="<?php echo esc_attr( $connection->id ); ?>">
							<?php echo esc_html( $connection->label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<input type="text" name="list_id" placeholder="<?php esc_attr_e( 'List ID', 'notifuse-wp' ); ?>" required />
				<?php submit_button( __( 'Sync now', 'notifuse-wp' ), 'secondary', 'submit', false ); ?>
			</form>

			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
				<?php $list_table->search_box( __( 'Search email', 'notifuse-wp' ), 'notifuse-search' ); ?>
				<?php $list_table->display(); ?>
			</form>
		</div>
		<?php
	}
}
