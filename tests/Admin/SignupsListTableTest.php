<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Admin;

use Notifuse\WP\Admin\SignupsListTable;
use Notifuse\WP\Admin\SignupsPage;
use Notifuse\WP\Connections\Connection;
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
	 * @param array<string, string> $custom_field_labels
	 */
	private function saveConnection( string $id, array $custom_field_labels = array() ): void {
		( new ConnectionRepository( new Encryption() ) )->save(
			new Connection(
				id: $id,
				label: 'Test connection',
				base_url: 'https://example.com',
				workspace_id: 'ws_1',
				api_key: 'key',
				custom_field_labels: $custom_field_labels
			)
		);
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

	public function test_captured_values_render_with_their_workspace_labels(): void {
		// A loose assertion here (just "the value is present") would pass
		// even if the implementation never consulted custom_field_labels at
		// all, since the raw slot key would render just as well. Save a real
		// connection with a label and assert the raw key is *absent* so this
		// genuinely proves the label was looked up, not defaulted.
		$this->saveConnection( 'conn_test', array( 'custom_string_1' => 'Company' ) );

		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => (string) wp_json_encode( array( 'custom_string_1' => 'Acme' ) ),
			)
		);

		$this->assertStringContainsString( '<details', $html );
		$this->assertStringContainsString( 'Company', $html );
		$this->assertStringContainsString( 'Acme', $html );
		$this->assertStringNotContainsString( 'custom_string_1', $html );
	}

	public function test_a_row_without_captured_values_renders_no_detail(): void {
		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => null,
			)
		);

		$this->assertStringNotContainsString( '<details', $html );
	}

	public function test_malformed_payload_json_renders_no_detail(): void {
		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => 'not json',
			)
		);

		$this->assertStringNotContainsString( '<details', $html );
	}

	public function test_a_payload_decoding_to_an_empty_array_renders_no_detail(): void {
		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => (string) wp_json_encode( array() ),
			)
		);

		$this->assertStringNotContainsString( '<details', $html );
	}

	public function test_non_scalar_captured_values_are_skipped(): void {
		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => (string) wp_json_encode(
					array(
						'custom_string_1' => 'Kept value',
						'custom_string_2' => array( 'nested' => 'skip me' ),
					)
				),
			)
		);

		$this->assertStringContainsString( '<details', $html );
		$this->assertStringContainsString( 'Kept value', $html );
		$this->assertStringNotContainsString( 'skip me', $html );
	}

	public function test_captured_values_are_escaped(): void {
		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => (string) wp_json_encode(
					array( 'custom_string_1' => '<script>alert(1)</script>' )
				),
			)
		);

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_an_unlabelled_slots_raw_key_is_also_escaped(): void {
		// The fallback label is the payload's own array key -- visitor
		// submitted text just like the value. Prove it is escaped too, not
		// only the value, since the brief calls out "every value and every
		// label" explicitly.
		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => (string) wp_json_encode(
					array( '<script>alert(2)</script>' => 'value' )
				),
			)
		);

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_an_unlabelled_slot_falls_back_to_its_raw_key(): void {
		// A real connection is on record with a label for a *different*
		// slot, so this proves "no label for this slot" rather than merely
		// "no connection at all" -- the latter is already exercised by every
		// other test in this file, which pass a connection_id that was
		// never saved.
		$this->saveConnection( 'conn_test', array( 'custom_string_1' => 'Company' ) );

		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => (string) wp_json_encode( array( 'custom_string_5' => 'Acme' ) ),
			)
		);

		$this->assertStringContainsString( 'custom_string_5', $html );
	}
}
