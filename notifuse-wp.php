<?php
/**
 * Plugin Name:       Notifuse for WordPress
 * Description:       Connect WordPress to Notifuse workspaces with a themeable signup block.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.2
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       notifuse-wp
 *
 * @package Notifuse\WP
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'NOTIFUSE_WP_VERSION', '0.1.0' );
define( 'NOTIFUSE_WP_FILE', __FILE__ );
define( 'NOTIFUSE_WP_DIR', plugin_dir_path( __FILE__ ) );
define( 'NOTIFUSE_WP_URL', plugin_dir_url( __FILE__ ) );

$notifuse_wp_autoload = NOTIFUSE_WP_DIR . 'vendor/autoload.php';
if ( is_readable( $notifuse_wp_autoload ) ) {
	require_once $notifuse_wp_autoload;
}

/**
 * Shared plugin instance.
 */
function notifuse_plugin(): \Notifuse\WP\Plugin {
	static $instance = null;
	if ( null === $instance ) {
		$instance = new \Notifuse\WP\Plugin();
	}
	return $instance;
}

register_activation_hook(
	__FILE__,
	static function (): void {
		( new \Notifuse\WP\Storage\SignupTable() )->install();
		\Notifuse\WP\Admin\SignupsPage::grantCapability();
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		notifuse_plugin()->boot();
	}
);
