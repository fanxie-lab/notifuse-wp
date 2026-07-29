<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Admin;

use Notifuse\WP\Admin\SignupsPage;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use Notifuse\WP\Storage\Reconciler;
use Notifuse\WP\Storage\SignupTable;
use WP_UnitTestCase;

class SignupsPageTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		( new SignupTable() )->install();
		SignupsPage::grantCapability();
	}

	public function test_administrators_receive_the_capability(): void {
		$this->assertTrue( get_role( 'administrator' )->has_cap( SignupsPage::CAPABILITY ) );
	}

	public function test_subscribers_do_not_receive_the_capability(): void {
		$this->assertFalse( get_role( 'subscriber' )->has_cap( SignupsPage::CAPABILITY ) );
	}

	public function test_granting_twice_is_harmless(): void {
		SignupsPage::grantCapability();

		$this->assertTrue( get_role( 'administrator' )->has_cap( SignupsPage::CAPABILITY ) );
	}

	public function test_an_administrator_can_view_signups(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( current_user_can( SignupsPage::CAPABILITY ) );
	}

	public function test_an_editor_cannot_view_signups(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( current_user_can( SignupsPage::CAPABILITY ) );
	}

	private function page(): SignupsPage {
		$table       = new SignupTable();
		$connections = new ConnectionRepository( new Encryption() );

		return new SignupsPage( $table, $connections, new Reconciler( $connections, $table ) );
	}

	public function test_a_complete_sync_reports_the_counts(): void {
		$message = $this->page()->syncMessage(
			array( 'scanned' => 42, 'updated' => 7, 'error' => '', 'truncated' => false )
		);

		$this->assertSame( 'Scanned 42 contacts, updated 7.', $message );
	}

	public function test_a_truncated_sync_says_so_and_asks_to_be_run_again(): void {
		$message = $this->page()->syncMessage(
			array( 'scanned' => 1000, 'updated' => 12, 'error' => '', 'truncated' => true )
		);

		// "Scanned 1000, updated 12" on a 4,000-member list is not a lie the
		// admin can detect on their own.
		$this->assertStringContainsString( 'Scanned 1000 contacts, updated 12.', $message );
		$this->assertStringContainsString( 'Stopped after 1000 contacts', $message );
		$this->assertStringContainsString( 'Sync now again', $message );
	}

	public function test_a_sync_error_is_reported_verbatim_without_a_count(): void {
		$message = $this->page()->syncMessage(
			array( 'scanned' => 3, 'updated' => 0, 'error' => 'Could not reach the server.', 'truncated' => false )
		);

		$this->assertSame( 'Could not reach the server.', $message );
	}
}
