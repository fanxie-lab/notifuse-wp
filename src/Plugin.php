<?php
declare( strict_types=1 );

namespace Notifuse\WP;

/**
 * Wires plugin components onto WordPress hooks.
 */
class Plugin {

	private bool $booted = false;

	/**
	 * Register components. Safe to call more than once.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		add_action(
			'admin_init',
			static function (): void {
				( new \Notifuse\WP\Storage\SignupTable() )->maybeUpgrade();
			}
		);
	}

	public function version(): string {
		return NOTIFUSE_WP_VERSION;
	}
}
