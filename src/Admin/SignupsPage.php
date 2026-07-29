<?php
declare( strict_types=1 );

namespace Notifuse\WP\Admin;

use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Storage\SignupTable;

/**
 * Admin screen listing signups captured by this site.
 */
class SignupsPage {

	public const CAPABILITY = 'notifuse_view_signups';
	public const MENU_SLUG  = 'notifuse-signups';

	public function __construct(
		private SignupTable $table,
		private ConnectionRepository $connections
	) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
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
		$list_table->prepare_items();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Notifuse Signups', 'notifuse-wp' ); ?></h1>

			<p class="description">
				<?php esc_html_e( 'Signups captured by this site. Deleting a row here removes only the WordPress record — it never deletes the contact in Notifuse.', 'notifuse-wp' ); ?>
			</p>

			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
				<?php $list_table->search_box( __( 'Search email', 'notifuse-wp' ), 'notifuse-search' ); ?>
				<?php $list_table->display(); ?>
			</form>
		</div>
		<?php
	}
}
