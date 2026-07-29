<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Admin;

use Notifuse\WP\Admin\SignupsPage;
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
}
