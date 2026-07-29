<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Storage;

use Notifuse\WP\Storage\SignupTable;
use WP_UnitTestCase;

class SignupTableTest extends WP_UnitTestCase {

	private SignupTable $table;

	public function set_up(): void {
		parent::set_up();
		$this->table = new SignupTable();
		$this->table->install();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( 'TRUNCATE TABLE ' . $this->table->tableName() );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function row( array $overrides = array() ): array {
		return array_merge(
			array(
				'connection_id'  => 'conn_a',
				'workspace_id'   => 'ws_1',
				'list_id'        => 'news',
				'email'          => 'person@example.com',
				'first_name'     => 'Ada',
				'last_name'      => 'Lovelace',
				'status'         => 'pending',
				'submit_state'   => 'ok',
				'source_post_id' => 12,
			),
			$overrides
		);
	}

	public function test_install_creates_the_table(): void {
		global $wpdb;
		$name = $this->table->tableName();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) );

		$this->assertSame( $name, $found );
	}

	public function test_install_is_idempotent(): void {
		$this->table->record( $this->row() );

		$this->table->install();
		$this->table->install();

		$this->assertSame( 1, $this->table->count(), 'install() must not drop existing data.' );
	}

	public function test_record_returns_an_id_and_stores_the_row(): void {
		$id = $this->table->record( $this->row() );

		$this->assertGreaterThan( 0, $id );

		$stored = $this->table->find( $id );
		$this->assertSame( 'person@example.com', $stored['email'] );
		$this->assertSame( 'Ada', $stored['first_name'] );
		$this->assertSame( 'pending', $stored['status'] );
		$this->assertSame( 'ok', $stored['submit_state'] );
		$this->assertSame( 12, (int) $stored['source_post_id'] );
	}

	public function test_email_hash_is_stored_and_case_insensitive(): void {
		$id = $this->table->record( $this->row( array( 'email' => 'Person@Example.COM ' ) ) );

		$this->assertSame(
			SignupTable::hashEmail( 'person@example.com' ),
			$this->table->find( $id )['email_hash']
		);
	}

	public function test_recording_the_same_email_twice_updates_instead_of_duplicating(): void {
		$first  = $this->table->record( $this->row() );
		$second = $this->table->record( $this->row( array( 'status' => 'active' ) ) );

		$this->assertSame( $first, $second );
		$this->assertSame( 1, $this->table->count() );
		$this->assertSame( 'active', $this->table->find( $first )['status'] );
	}

	public function test_a_later_failed_submission_does_not_erase_a_known_status(): void {
		$id = $this->table->record( $this->row( array( 'status' => 'active' ) ) );

		$this->table->record(
			$this->row(
				array(
					'status'       => null,
					'submit_state' => 'failed',
					'last_error'   => 'Could not reach the Notifuse server',
				)
			)
		);

		$stored = $this->table->find( $id );

		$this->assertSame( 1, $this->table->count() );
		$this->assertSame( 'active', $stored['status'], 'A failed re-submission must not erase a known status.' );
		$this->assertSame( 'failed', $stored['submit_state'] );
		$this->assertStringContainsString( 'Could not reach', $stored['last_error'] );
	}

	public function test_the_same_email_on_a_different_list_is_a_separate_row(): void {
		$this->table->record( $this->row() );
		$this->table->record( $this->row( array( 'list_id' => 'other' ) ) );

		$this->assertSame( 2, $this->table->count() );
	}

	public function test_exists_is_true_only_for_a_recorded_pairing(): void {
		$this->table->record( $this->row() );

		$this->assertTrue( $this->table->exists( 'conn_a', 'news', 'PERSON@example.com' ) );
		$this->assertFalse( $this->table->exists( 'conn_a', 'other', 'person@example.com' ) );
		$this->assertFalse( $this->table->exists( 'conn_b', 'news', 'person@example.com' ) );
		$this->assertFalse( $this->table->exists( 'conn_a', 'news', 'nobody@example.com' ) );
	}

	public function test_status_for_returns_the_stored_status(): void {
		$this->table->record( $this->row( array( 'status' => 'active' ) ) );

		$this->assertSame( 'active', $this->table->statusFor( 'conn_a', 'news', 'PERSON@example.com' ) );
	}

	public function test_status_for_returns_null_when_there_is_no_row(): void {
		$this->assertNull( $this->table->statusFor( 'conn_a', 'news', 'nobody@example.com' ) );
	}

	public function test_status_for_returns_null_when_the_status_is_unknown(): void {
		$this->table->record( $this->row( array( 'status' => null, 'submit_state' => 'failed' ) ) );

		$this->assertNull( $this->table->statusFor( 'conn_a', 'news', 'person@example.com' ) );
	}

	public function test_failed_submissions_are_still_recorded(): void {
		$id = $this->table->record(
			$this->row(
				array(
					'status'       => null,
					'submit_state' => 'failed',
					'last_error'   => 'Could not reach the Notifuse server',
				)
			)
		);

		$stored = $this->table->find( $id );
		$this->assertSame( 'failed', $stored['submit_state'] );
		$this->assertNull( $stored['status'] );
		$this->assertStringContainsString( 'Could not reach', $stored['last_error'] );
	}

	public function test_query_filters_by_status(): void {
		$this->table->record( $this->row( array( 'email' => 'a@example.com', 'status' => 'active' ) ) );
		$this->table->record( $this->row( array( 'email' => 'b@example.com', 'status' => 'pending' ) ) );

		$results = $this->table->query( array( 'status' => 'active' ) );

		$this->assertCount( 1, $results );
		$this->assertSame( 'a@example.com', $results[0]['email'] );
	}

	public function test_query_filters_by_list_and_connection(): void {
		$this->table->record( $this->row( array( 'email' => 'a@example.com' ) ) );
		$this->table->record( $this->row( array( 'email' => 'b@example.com', 'list_id' => 'other' ) ) );

		$this->assertCount( 1, $this->table->query( array( 'list_id' => 'other' ) ) );
		$this->assertCount( 2, $this->table->query( array( 'connection_id' => 'conn_a' ) ) );
		$this->assertCount( 0, $this->table->query( array( 'connection_id' => 'conn_zzz' ) ) );
	}

	public function test_search_matches_a_partial_email(): void {
		$this->table->record( $this->row( array( 'email' => 'ada@example.com' ) ) );
		$this->table->record( $this->row( array( 'email' => 'grace@other.test' ) ) );

		$results = $this->table->query( array( 'search' => 'other.test' ) );

		$this->assertCount( 1, $results );
		$this->assertSame( 'grace@other.test', $results[0]['email'] );
	}

	public function test_search_escapes_wildcards_rather_than_matching_everything(): void {
		$this->table->record( $this->row( array( 'email' => 'ada@example.com' ) ) );

		$this->assertCount( 0, $this->table->query( array( 'search' => '%' ) ) );
	}

	public function test_pagination_returns_distinct_pages(): void {
		foreach ( range( 1, 5 ) as $n ) {
			$this->table->record( $this->row( array( 'email' => "user{$n}@example.com" ) ) );
		}

		$page_one = $this->table->query( array( 'per_page' => 2, 'page' => 1, 'orderby' => 'id', 'order' => 'ASC' ) );
		$page_two = $this->table->query( array( 'per_page' => 2, 'page' => 2, 'orderby' => 'id', 'order' => 'ASC' ) );

		$this->assertCount( 2, $page_one );
		$this->assertCount( 2, $page_two );
		$this->assertNotSame( $page_one[0]['id'], $page_two[0]['id'] );
		$this->assertSame( 5, $this->table->count() );
	}

	public function test_an_invalid_orderby_falls_back_to_a_safe_column(): void {
		$this->table->record( $this->row() );

		$results = $this->table->query( array( 'orderby' => 'id; DROP TABLE wp_posts' ) );

		$this->assertCount( 1, $results );
	}

	public function test_update_status_changes_the_row(): void {
		$id = $this->table->record( $this->row() );

		$this->assertTrue( $this->table->updateStatus( $id, 'unsubscribed' ) );
		$this->assertSame( 'unsubscribed', $this->table->find( $id )['status'] );
	}

	public function test_delete_removes_the_row(): void {
		$id = $this->table->record( $this->row() );

		$this->assertTrue( $this->table->delete( $id ) );
		$this->assertNull( $this->table->find( $id ) );
	}

	public function test_find_returns_null_for_a_missing_id(): void {
		$this->assertNull( $this->table->find( 999999 ) );
	}

	/**
	 * Force record() down its failure branch by pointing it at a table that
	 * does not exist, and return what it reported.
	 *
	 * Changing the prefix rather than dropping the table keeps this fully
	 * reversible: DROP is DDL, which would implicitly commit the harness
	 * transaction and leak into every test after this one.
	 *
	 * @return array{result: int, reports: array<int, array<int, string>>, log: string}
	 */
	private function captureFailedInsert(): array {
		global $wpdb;

		$reports = array();

		add_action(
			'notifuse_signup_write_failed',
			static function ( $error, $connection_id, $list_id ) use ( &$reports ): void {
				$reports[] = array( (string) $error, (string) $connection_id, (string) $list_id );
			},
			10,
			3
		);

		$log  = (string) tempnam( sys_get_temp_dir(), 'notifuse-log-' );
		$sink = ini_set( 'error_log', $log );

		$prefix     = $wpdb->prefix;
		$suppressed = $wpdb->suppress_errors( true );

		$wpdb->prefix = 'notifuse_no_such_prefix_';

		try {
			$result = $this->table->record( $this->row() );
		} finally {
			$wpdb->prefix = $prefix;
			$wpdb->suppress_errors( $suppressed );

			if ( false !== $sink ) {
				ini_set( 'error_log', $sink );
			}
		}

		$contents = (string) file_get_contents( $log );
		unlink( $log );

		return array(
			'result'  => $result,
			'reports' => $reports,
			'log'     => $contents,
		);
	}

	public function test_a_failed_insert_is_reported_rather_than_swallowed(): void {
		$captured = $this->captureFailedInsert();

		// Callers only ever see 0, so without this the one event that proves a
		// lead was lost leaves no trace anywhere at all.
		$this->assertSame( 0, $captured['result'] );
		$this->assertCount( 1, $captured['reports'] );
	}

	public function test_the_failure_report_carries_the_database_error(): void {
		$report = $this->captureFailedInsert()['reports'][0];

		// $wpdb->last_error is the only diagnostic there is; discarding it was
		// the whole complaint.
		$this->assertStringContainsString( 'notifuse_no_such_prefix_', $report[0] );
		$this->assertSame( 'conn_a', $report[1] );
		$this->assertSame( 'news', $report[2] );
	}

	public function test_the_failure_report_does_not_contain_the_email_address(): void {
		$captured = $this->captureFailedInsert();

		// Failure reports reach error logs, which are routinely world-readable
		// on shared hosting; the address is the personal data this whole table
		// is careful about.
		$this->assertStringNotContainsString( 'person@example.com', wp_json_encode( $captured['reports'] ) );
		$this->assertStringNotContainsString( 'person@example.com', $captured['log'] );
	}

	public function test_the_error_log_stays_quiet_while_wp_debug_is_off(): void {
		// The tests environment runs with WP_DEBUG false, which is exactly the
		// production default this gate exists for.
		$this->assertFalse( WP_DEBUG, 'This test describes the WP_DEBUG-off case.' );

		$this->assertStringNotContainsString( '[notifuse-wp]', $this->captureFailedInsert()['log'] );
	}

	public function test_a_failed_insert_leaves_the_real_table_untouched(): void {
		$this->captureFailedInsert();

		$this->assertSame( 0, $this->table->count() );
		$this->assertSame( 1, $this->table->record( $this->row() ), 'The prefix must be restored afterwards.' );
	}
}
