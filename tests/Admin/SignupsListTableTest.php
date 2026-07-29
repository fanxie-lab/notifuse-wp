<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Admin;

use Notifuse\WP\Admin\SignupsListTable;
use Notifuse\WP\Admin\SignupsPage;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use Notifuse\WP\Storage\SignupTable;
use WP_UnitTestCase;

class SignupsListTableTest extends WP_UnitTestCase {

	private SignupTable $table;

	public function set_up(): void {
		parent::set_up();

		set_current_screen( 'toplevel_page_' . SignupsPage::MENU_SLUG );

		$this->table = new SignupTable();
		$this->table->install();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( 'TRUNCATE TABLE ' . $this->table->tableName() );

		SignupsPage::grantCapability();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		$_REQUEST = array();
		$_GET     = array();
		$_POST    = array();

		parent::tear_down();
	}

	private function seed( string $email ): int {
		return $this->table->record(
			array(
				'connection_id' => 'conn_test',
				'workspace_id'  => 'ws_1',
				'list_id'       => 'news',
				'email'         => $email,
				'status'        => 'active',
				'submit_state'  => 'ok',
			)
		);
	}

	private function listTable(): SignupsListTable {
		return new SignupsListTable( $this->table, new ConnectionRepository( new Encryption() ) );
	}

	/**
	 * @param array<int, int> $ids
	 */
	private function requestDelete( array $ids ): void {
		$_REQUEST['action']  = SignupsListTable::BULK_DELETE;
		$_REQUEST['signup']  = array_map( 'strval', $ids );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SignupsListTable::NONCE );
	}

	public function test_the_table_offers_a_delete_bulk_action(): void {
		// The screen has always told users deletion removes only the local
		// record; until now there was no way to delete anything at all.
		$table = $this->listTable();

		$this->assertArrayHasKey( 'cb', $table->get_columns() );
		$this->assertTrue( method_exists( $table, 'column_cb' ) );
	}

	public function test_the_checkbox_column_carries_the_row_id(): void {
		$id = $this->seed( 'ada@example.com' );

		$html = $this->listTable()->column_cb( $this->table->find( $id ) );

		$this->assertStringContainsString( 'name="signup[]"', $html );
		$this->assertStringContainsString( 'value="' . $id . '"', $html );
	}

	public function test_a_bulk_delete_removes_only_the_selected_rows(): void {
		$doomed   = $this->seed( 'doomed@example.com' );
		$survivor = $this->seed( 'survivor@example.com' );

		$this->requestDelete( array( $doomed ) );

		$this->assertSame( 1, $this->listTable()->process_bulk_action() );
		$this->assertNull( $this->table->find( $doomed ) );
		$this->assertNotNull( $this->table->find( $survivor ) );
		$this->assertSame( 1, $this->table->count() );
	}

	public function test_a_bulk_delete_can_remove_several_rows_at_once(): void {
		$first    = $this->seed( 'a@example.com' );
		$second   = $this->seed( 'b@example.com' );
		$survivor = $this->seed( 'c@example.com' );

		$this->requestDelete( array( $first, $second ) );

		$this->assertSame( 2, $this->listTable()->process_bulk_action() );
		$this->assertSame( 1, $this->table->count() );
		$this->assertNotNull( $this->table->find( $survivor ) );
	}

	public function test_no_bulk_action_deletes_nothing(): void {
		$this->seed( 'ada@example.com' );

		$this->assertSame( 0, $this->listTable()->process_bulk_action() );
		$this->assertSame( 1, $this->table->count() );
	}

	public function test_a_delete_with_no_rows_selected_is_harmless(): void {
		$this->seed( 'ada@example.com' );

		$_REQUEST['action']   = SignupsListTable::BULK_DELETE;
		$_REQUEST['_wpnonce'] = wp_create_nonce( SignupsListTable::NONCE );

		$this->assertSame( 0, $this->listTable()->process_bulk_action() );
		$this->assertSame( 1, $this->table->count() );
	}

	public function test_ids_that_do_not_exist_are_not_counted_as_deleted(): void {
		$this->requestDelete( array( 999999 ) );

		$this->assertSame( 0, $this->listTable()->process_bulk_action() );
	}

	public function test_a_bad_nonce_is_refused(): void {
		$id = $this->seed( 'ada@example.com' );

		$_REQUEST['action']   = SignupsListTable::BULK_DELETE;
		$_REQUEST['signup']   = array( (string) $id );
		$_REQUEST['_wpnonce'] = 'not-a-real-nonce';

		// check_admin_referer() ends in wp_die(), which the harness turns into
		// WPDieException.
		$this->expectException( \WPDieException::class );

		$this->listTable()->process_bulk_action();
	}

	public function test_a_user_without_the_capability_cannot_delete(): void {
		$id = $this->seed( 'ada@example.com' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->requestDelete( array( $id ) );

		$this->expectException( \WPDieException::class );

		$this->listTable()->process_bulk_action();
	}

	public function test_the_rendered_screen_actually_offers_the_delete_control(): void {
		$this->seed( 'ada@example.com' );

		$page = new SignupsPage(
			$this->table,
			new ConnectionRepository( new Encryption() ),
			new \Notifuse\WP\Storage\Reconciler( new ConnectionRepository( new Encryption() ), $this->table )
		);

		ob_start();
		$page->renderPage();
		$html = (string) ob_get_clean();

		// get_bulk_actions() is protected, so only a real render proves the
		// dropdown, the checkboxes and the nonce are wired to each other.
		$this->assertStringContainsString( 'value="' . SignupsListTable::BULK_DELETE . '"', $html );
		$this->assertStringContainsString( 'name="signup[]"', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( 'never deletes the contact in Notifuse', $html );
	}

	public function test_a_deletion_refused_for_lack_of_capability_leaves_the_row(): void {
		$id = $this->seed( 'ada@example.com' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->requestDelete( array( $id ) );

		try {
			$this->listTable()->process_bulk_action();
		} catch ( \WPDieException ) {
			// Expected; the assertion below is the point.
		}

		$this->assertNotNull( $this->table->find( $id ) );
	}
}
