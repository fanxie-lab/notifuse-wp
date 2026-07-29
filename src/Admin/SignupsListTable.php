<?php
declare( strict_types=1 );

namespace Notifuse\WP\Admin;

use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Storage\SignupTable;
use WP_List_Table;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Admin table of signups captured by this site.
 */
class SignupsListTable extends WP_List_Table {

	public function __construct(
		private SignupTable $table,
		private ConnectionRepository $connections
	) {
		parent::__construct(
			array(
				'singular' => 'signup',
				'plural'   => 'signups',
				'ajax'     => false,
			)
		);
	}

	/**
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'cb'           => '<input type="checkbox" />',
			'email'        => __( 'Email', 'notifuse-wp' ),
			'name'         => __( 'Name', 'notifuse-wp' ),
			'list_id'      => __( 'List', 'notifuse-wp' ),
			'status'       => __( 'Status', 'notifuse-wp' ),
			'submit_state' => __( 'Delivery', 'notifuse-wp' ),
			'source'       => __( 'Source', 'notifuse-wp' ),
			'created_at'   => __( 'Submitted', 'notifuse-wp' ),
		);
	}

	public const BULK_DELETE = 'delete';
	public const NONCE       = 'bulk-signups';

	/**
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			self::BULK_DELETE => __( 'Delete local record', 'notifuse-wp' ),
		);
	}

	/**
	 * Per-row checkbox.
	 *
	 * @param array<string, mixed> $item
	 */
	public function column_cb( $item ): string {
		return sprintf(
			'<input type="checkbox" name="signup[]" value="%1$d" /><span class="screen-reader-text">%2$s</span>',
			(int) $item['id'],
			/* translators: %s: email address. */
			esc_html( sprintf( __( 'Select %s', 'notifuse-wp' ), (string) $item['email'] ) )
		);
	}

	/**
	 * Delete the selected local rows.
	 *
	 * Deliberately local-only: the Notifuse contact is never touched, which
	 * is what the copy on this screen promises. Returns the number deleted so
	 * the caller can say so.
	 */
	public function process_bulk_action(): int {
		if ( self::BULK_DELETE !== $this->current_action() ) {
			return 0;
		}

		if ( ! current_user_can( SignupsPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'notifuse-wp' ) );
		}

		check_admin_referer( self::NONCE );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified immediately above.
		$ids = isset( $_REQUEST['signup'] ) ? (array) wp_unslash( $_REQUEST['signup'] ) : array();

		$deleted = 0;
		foreach ( $ids as $id ) {
			$id = (int) $id;

			if ( $id > 0 && $this->table->delete( $id ) ) {
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'email'      => array( 'email', false ),
			'status'     => array( 'status', false ),
			'created_at' => array( 'created_at', true ),
		);
	}

	public function prepare_items(): void {
		$per_page = 20;

		$args = array(
			'per_page'      => $per_page,
			'page'          => $this->get_pagenum(),
			'orderby'       => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at',
			'order'         => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'DESC',
			'status'        => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
			'connection_id' => isset( $_GET['connection_id'] ) ? sanitize_text_field( wp_unslash( $_GET['connection_id'] ) ) : '',
			'list_id'       => isset( $_GET['list_id'] ) ? sanitize_text_field( wp_unslash( $_GET['list_id'] ) ) : '',
			'search'        => isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '',
		);

		$this->items = $this->table->query( $args );

		$this->set_pagination_args(
			array(
				'total_items' => $this->table->count( $args ),
				'per_page'    => $per_page,
			)
		);

		// The fourth element names the primary column. Without it WP_List_Table
		// falls back to the first column in get_columns(), which is now the
		// checkbox -- a nonsense row handle on narrow screens.
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'email' );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_email( array $item ): string {
		$connection = $this->connections->find( (string) $item['connection_id'] );

		$email = null === $connection
			? esc_html( (string) $item['email'] )
			: sprintf(
				'<a href="%s" target="_blank" rel="noopener">%s</a>',
				esc_url( ( new Links( $connection ) )->contact( (string) $item['email'] ) ),
				esc_html( (string) $item['email'] )
			);

		return $email . $this->customFieldDetail( $item, $connection );
	}

	/**
	 * Captured custom field values, or an empty string when there are none.
	 *
	 * Rendered as a <details> inside the email cell rather than as its own
	 * column: five arbitrary slots cannot become five columns without
	 * wrecking the table on narrow screens, and most rows carry none. The
	 * native element is keyboard-accessible without any JavaScript.
	 *
	 * payload_json is visitor-submitted text arriving through a public,
	 * unauthenticated endpoint. Both the value and the label (which falls
	 * back to the payload's own key when the connection has no cached label
	 * for it) are escaped accordingly.
	 *
	 * @param array<string, mixed> $item
	 */
	private function customFieldDetail( array $item, ?Connection $connection ): string {
		$decoded = json_decode( (string) ( $item['payload_json'] ?? '' ), true );

		if ( ! is_array( $decoded ) || array() === $decoded ) {
			return '';
		}

		$labels = null !== $connection ? $connection->custom_field_labels : array();

		$rows = '';
		foreach ( $decoded as $slot => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$rows .= sprintf(
				'<dt>%s</dt><dd>%s</dd>',
				esc_html( (string) ( $labels[ (string) $slot ] ?? $slot ) ),
				esc_html( (string) $value )
			);
		}

		if ( '' === $rows ) {
			return '';
		}

		return sprintf(
			'<details class="notifuse-signup-custom"><summary>%s</summary><dl>%s</dl></details>',
			esc_html(
				sprintf(
					/* translators: %d: number of captured custom field values. */
					_n( '%d custom field', '%d custom fields', count( $decoded ), 'notifuse-wp' ),
					count( $decoded )
				)
			),
			$rows
		);
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_list_id( array $item ): string {
		$connection = $this->connections->find( (string) $item['connection_id'] );

		if ( null === $connection ) {
			return esc_html( (string) $item['list_id'] );
		}

		return sprintf(
			'<a href="%s" target="_blank" rel="noopener">%s</a>',
			esc_url( ( new Links( $connection ) )->listMembers( (string) $item['list_id'] ) ),
			esc_html( (string) $item['list_id'] )
		);
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_name( array $item ): string {
		$name = trim( (string) $item['first_name'] . ' ' . (string) $item['last_name'] );

		return '' !== $name ? esc_html( $name ) : '&mdash;';
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_status( array $item ): string {
		return '' !== (string) $item['status'] && null !== $item['status']
			? esc_html( (string) $item['status'] )
			: '&mdash;';
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_submit_state( array $item ): string {
		if ( 'ok' === $item['submit_state'] ) {
			return esc_html__( 'Delivered', 'notifuse-wp' );
		}

		return sprintf(
			'<span style="color:#b32d2e">%s</span><br /><small>%s</small>',
			esc_html__( 'Not delivered', 'notifuse-wp' ),
			esc_html( (string) $item['last_error'] )
		);
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_source( array $item ): string {
		$post_id = (int) $item['source_post_id'];

		if ( $post_id <= 0 ) {
			return '&mdash;';
		}

		return sprintf(
			'<a href="%s">%s</a>',
			esc_url( (string) get_permalink( $post_id ) ),
			esc_html( (string) get_the_title( $post_id ) )
		);
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_created_at( array $item ): string {
		return esc_html(
			(string) mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (string) $item['created_at'] )
		);
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_default( $item, $column_name ): string {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	public function no_items(): void {
		esc_html_e( 'No signups recorded yet.', 'notifuse-wp' );
	}
}
