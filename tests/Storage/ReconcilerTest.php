<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Storage;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use Notifuse\WP\Storage\Reconciler;
use Notifuse\WP\Storage\SignupTable;
use WP_UnitTestCase;

class ReconcilerTest extends WP_UnitTestCase {

	private SignupTable $table;
	private ConnectionRepository $connections;

	public function set_up(): void {
		parent::set_up();

		delete_option( 'notifuse_connections' );

		$this->table = new SignupTable();
		$this->table->install();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( 'TRUNCATE TABLE ' . $this->table->tableName() );

		$this->connections = new ConnectionRepository( new Encryption() );
		$this->connections->save(
			new Connection(
				id: 'conn_test',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				lists_cache: array(
					array( 'id' => 'news', 'name' => 'News', 'is_public' => true, 'is_double_optin' => true ),
				),
				cached_at: time()
			)
		);
	}

	private function seed( string $email, string $status ): int {
		return $this->table->record(
			array(
				'connection_id' => 'conn_test',
				'workspace_id'  => 'ws_1',
				'list_id'       => 'news',
				'email'         => $email,
				'status'        => $status,
				'submit_state'  => 'ok',
			)
		);
	}

	/**
	 * Replays $bodies in order, one per HTTP call, then keeps repeating the
	 * last entry.
	 *
	 * The brief's original fell back to a hardcoded terminating body
	 * ('next_cursor: null') once the sequence ran out, which made
	 * test_the_page_cap_stops_an_endless_cursor pass for the wrong reason:
	 * with a single "loop"-cursor body supplied, the second call silently
	 * substituted a terminator and the loop stopped on its own after 1
	 * page — never actually exercising the max_pages cap it names. Repeating
	 * the last body instead means a single non-terminating body genuinely
	 * never terminates, so only the cap can stop it.
	 *
	 * @param array<int, string> $bodies
	 */
	private function fakeSequence( array $bodies ): void {
		$index = 0;

		add_filter(
			'pre_http_request',
			static function () use ( $bodies, &$index ) {
				$body = $bodies[ min( $index, count( $bodies ) - 1 ) ];
				++$index;

				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array( 'code' => 200, 'message' => '' ),
				);
			}
		);
	}

	private function reconciler(): Reconciler {
		return new Reconciler(
			$this->connections,
			$this->table,
			static fn( Connection $c ): Client => new Client( $c->base_url, $c->api_key )
		);
	}

	public function test_a_changed_status_is_written_back(): void {
		$id = $this->seed( 'ada@example.com', 'pending' );

		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"ada@example.com","contact_lists":[{"list_id":"news","status":"active"}]}],"next_cursor":null}',
			)
		);

		$result = $this->reconciler()->reconcile( 'conn_test', 'news' );

		$this->assertSame( 'active', $this->table->find( $id )['status'] );
		$this->assertSame( 1, $result['updated'] );
	}

	public function test_an_unchanged_status_is_not_counted_as_updated(): void {
		$this->seed( 'ada@example.com', 'active' );

		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"ada@example.com","contact_lists":[{"list_id":"news","status":"active"}]}],"next_cursor":null}',
			)
		);

		$this->assertSame( 0, $this->reconciler()->reconcile( 'conn_test', 'news' )['updated'] );
	}

	public function test_contacts_unknown_to_this_site_are_ignored(): void {
		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"stranger@example.com","contact_lists":[{"list_id":"news","status":"active"}]}],"next_cursor":null}',
			)
		);

		$result = $this->reconciler()->reconcile( 'conn_test', 'news' );

		$this->assertSame( 0, $result['updated'] );
		$this->assertSame( 0, $this->table->count() );
	}

	public function test_it_follows_the_cursor_across_pages(): void {
		$first  = $this->seed( 'a@example.com', 'pending' );
		$second = $this->seed( 'b@example.com', 'pending' );

		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"a@example.com","contact_lists":[{"list_id":"news","status":"active"}]}],"next_cursor":"page2"}',
				'{"contacts":[{"email":"b@example.com","contact_lists":[{"list_id":"news","status":"unsubscribed"}]}],"next_cursor":null}',
			)
		);

		$result = $this->reconciler()->reconcile( 'conn_test', 'news' );

		$this->assertSame( 'active', $this->table->find( $first )['status'] );
		$this->assertSame( 'unsubscribed', $this->table->find( $second )['status'] );
		$this->assertSame( 2, $result['scanned'] );
	}

	public function test_the_page_cap_stops_an_endless_cursor(): void {
		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"a@example.com","contact_lists":[]}],"next_cursor":"loop"}',
			)
		);

		$result = $this->reconciler()->reconcile( 'conn_test', 'news', 3 );

		$this->assertSame( 3, $result['scanned'] );
	}

	public function test_hitting_the_page_cap_is_reported_as_truncated(): void {
		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"a@example.com","contact_lists":[]}],"next_cursor":"more"}',
			)
		);

		$result = $this->reconciler()->reconcile( 'conn_test', 'news', 3 );

		// Otherwise a partial run of a long list is indistinguishable from a
		// complete one, and the admin is told everything was scanned.
		$this->assertTrue( $result['truncated'] );
		$this->assertSame( '', $result['error'] );
	}

	public function test_a_complete_run_is_not_reported_as_truncated(): void {
		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"a@example.com","contact_lists":[{"list_id":"news","status":"active"}]}],"next_cursor":null}',
			)
		);

		$this->assertFalse( $this->reconciler()->reconcile( 'conn_test', 'news' )['truncated'] );
	}

	public function test_a_run_that_exactly_exhausts_the_cap_is_not_truncated(): void {
		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"a@example.com","contact_lists":[]}],"next_cursor":"page2"}',
				'{"contacts":[{"email":"b@example.com","contact_lists":[]}],"next_cursor":null}',
			)
		);

		$this->assertFalse( $this->reconciler()->reconcile( 'conn_test', 'news', 2 )['truncated'] );
	}

	public function test_an_error_result_still_carries_the_truncated_key(): void {
		add_filter(
			'pre_http_request',
			static fn() => new \WP_Error( 'http_request_failed', 'Could not resolve host' )
		);

		// The caller reads this key unconditionally, so every return path has
		// to supply it.
		$this->assertArrayHasKey( 'truncated', $this->reconciler()->reconcile( 'conn_test', 'news' ) );
		$this->assertArrayHasKey( 'truncated', $this->reconciler()->reconcile( 'conn_nope', 'news' ) );
	}

	public function test_an_opaque_cursor_is_sent_back_intact(): void {
		$cursor  = 'eyJpZCI6MX0=+a/b';
		$sent    = array();
		$replies = array(
			'{"contacts":[],"next_cursor":' . wp_json_encode( $cursor ) . '}',
			'{"contacts":[],"next_cursor":null}',
		);
		$index   = 0;

		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( $replies, &$index, &$sent ) {
				$sent[] = $url;
				$body   = $replies[ min( $index, count( $replies ) - 1 ) ];
				++$index;

				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array( 'code' => 200, 'message' => '' ),
				);
			},
			10,
			3
		);

		$this->reconciler()->reconcile( 'conn_test', 'news' );

		$this->assertCount( 2, $sent );

		$query = array();
		parse_str( (string) wp_parse_url( $sent[1], PHP_URL_QUERY ), $query );

		// Unencoded, the `+` would arrive as a space and the `/` and `=` would
		// be at the server's mercy -- an invalid cursor that either 400s or
		// re-serves page one.
		$this->assertSame( $cursor, $query['cursor'] );
	}

	public function test_an_api_failure_is_reported_rather_than_thrown(): void {
		add_filter(
			'pre_http_request',
			static fn() => new \WP_Error( 'http_request_failed', 'Could not resolve host' )
		);

		$result = $this->reconciler()->reconcile( 'conn_test', 'news' );

		$this->assertNotSame( '', $result['error'] );
		$this->assertSame( 0, $result['updated'] );
	}

	public function test_an_unknown_connection_reports_an_error(): void {
		$this->assertNotSame( '', $this->reconciler()->reconcile( 'conn_nope', 'news' )['error'] );
	}

	public function test_reconciling_one_address_does_not_touch_a_similar_one(): void {
		$victim = $this->seed( 'a@example.com', 'pending' );
		$other  = $this->seed( 'xa@example.com', 'pending' );

		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"a@example.com","contact_lists":[{"list_id":"news","status":"active"}]}],"next_cursor":null}',
			)
		);

		$this->reconciler()->reconcile( 'conn_test', 'news' );

		$this->assertSame( 'active',  $this->table->find( $victim )['status'] );
		$this->assertSame( 'pending', $this->table->find( $other )['status'], 'A LIKE-style match must not update a different contact.' );
	}
}
