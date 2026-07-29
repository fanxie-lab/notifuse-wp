<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests;

use Notifuse\WP\Admin\SignupsPage;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use Notifuse\WP\Security\RateLimiter;
use Notifuse\WP\Storage\SignupTable;
use WP_UnitTestCase;

/**
 * The deletion path is the one place where "it probably works" is not good
 * enough: what survives it is personal data and a workspace API key.
 *
 * Running uninstall.php in-process is deliberate. It cannot be isolated by
 * the usual transaction rollback anyway -- DROP TABLE forces an implicit
 * commit in MySQL, which ends the enclosing transaction and makes everything
 * this file does permanent -- so the state it destroys is restored explicitly
 * in tear_down() instead of being left to the harness.
 */
class UninstallTest extends WP_UnitTestCase {

	private SignupTable $table;

	public function set_up(): void {
		parent::set_up();

		$this->table = new SignupTable();
		$this->table->install();

		( new ConnectionRepository( new Encryption() ) )->save(
			new Connection(
				id: 'conn_test',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key'
			)
		);

		$this->table->record(
			array(
				'connection_id' => 'conn_test',
				'workspace_id'  => 'ws_1',
				'list_id'       => 'news',
				'email'         => 'ada@example.com',
				'first_name'    => 'Ada',
				'submit_state'  => 'ok',
			)
		);

		( new RateLimiter() )->hit( 'subscribe:203.0.113.9' );

		SignupsPage::grantCapability();
	}

	public function tear_down(): void {
		// uninstall.php really did drop the table and revoke the capability,
		// and neither is covered by the rollback. Put them back by hand.
		( new SignupTable() )->install();
		SignupsPage::grantCapability();

		parent::tear_down();
	}

	/**
	 * Runs uninstall.php exactly as WordPress does on Plugins -> Delete.
	 */
	private function uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'notifuse-wp/notifuse-wp.php' );
		}

		require dirname( __DIR__ ) . '/uninstall.php';
	}

	private function tableExists(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		return null !== $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table->tableName() )
		);
	}

	private function rateLimitRows(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( '_transient_' ) . '%' . $wpdb->esc_like( 'notifuse_rl_' ) . '%'
			)
		);
	}

	public function test_the_fixture_is_actually_present_before_uninstalling(): void {
		// Without this the assertions below could all pass against a site that
		// never had any of this in the first place.
		$this->assertTrue( $this->tableExists() );
		$this->assertSame( 1, $this->table->count() );
		$this->assertIsArray( get_option( ConnectionRepository::OPTION ) );
		$this->assertSame( SignupTable::SCHEMA_VERSION, (int) get_option( SignupTable::SCHEMA_OPTION ) );
		$this->assertGreaterThan( 0, $this->rateLimitRows() );
		$this->assertTrue( get_role( 'administrator' )->has_cap( SignupsPage::CAPABILITY ) );
	}

	public function test_the_signups_table_and_its_personal_data_are_dropped(): void {
		$this->uninstall();

		$this->assertFalse( $this->tableExists() );
	}

	public function test_the_connections_option_holding_the_api_key_is_deleted(): void {
		$this->uninstall();

		$this->assertFalse( get_option( ConnectionRepository::OPTION, false ) );
	}

	public function test_the_schema_version_option_is_deleted(): void {
		$this->uninstall();

		$this->assertFalse( get_option( SignupTable::SCHEMA_OPTION, false ) );
	}

	public function test_the_custom_capability_is_removed_from_administrator(): void {
		$this->uninstall();

		$this->assertFalse( get_role( 'administrator' )->has_cap( SignupsPage::CAPABILITY ) );
	}

	public function test_rate_limit_transients_are_swept(): void {
		$this->uninstall();

		$this->assertSame( 0, $this->rateLimitRows() );
	}

	public function test_uninstalling_a_second_time_is_harmless(): void {
		$this->uninstall();
		$this->uninstall();

		$this->assertFalse( $this->tableExists() );
	}
}
