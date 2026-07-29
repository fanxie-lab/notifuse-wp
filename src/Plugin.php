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

		$encryption = new \Notifuse\WP\Connections\Encryption();

		$connections = new \Notifuse\WP\Connections\ConnectionRepository( $encryption );

		$service = new \Notifuse\WP\Subscribe\SubscribeService(
			$connections,
			new \Notifuse\WP\Storage\SignupTable(),
			new \Notifuse\WP\Subscribe\OutcomeResolver()
		);

		( new \Notifuse\WP\Rest\SubscribeController(
			$service,
			new \Notifuse\WP\Security\Honeypot(),
			new \Notifuse\WP\Security\RateLimiter()
		) )->register();

		( new \Notifuse\WP\Rest\ListsController( $connections ) )->register();

		( new \Notifuse\WP\Block\Registrar() )->register();

		( new \Notifuse\WP\Admin\SettingsPage( $connections, $encryption ) )->register();

		$signup_table = new \Notifuse\WP\Storage\SignupTable();

		( new \Notifuse\WP\Admin\SignupsPage(
			$signup_table,
			$connections,
			new \Notifuse\WP\Storage\Reconciler( $connections, $signup_table )
		) )->register();
	}

	public function version(): string {
		return NOTIFUSE_WP_VERSION;
	}
}
