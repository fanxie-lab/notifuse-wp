<?php
declare( strict_types=1 );

namespace Notifuse\WP\Block;

/**
 * Registers the signup block from its block.json metadata.
 */
class Registrar {

	public function register(): void {
		add_action( 'init', array( $this, 'registerBlock' ) );
	}

	public function registerBlock(): void {
		// Guards against re-registration: 'init' can fire more than once per
		// request (notably in tests), and WP_Block_Type_Registry::register()
		// triggers a _doing_it_wrong notice for a duplicate block name.
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( 'notifuse/signup' ) ) {
			return;
		}

		register_block_type( NOTIFUSE_WP_DIR . 'src/Block' );
	}
}
