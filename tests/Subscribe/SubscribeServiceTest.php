<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Subscribe;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use Notifuse\WP\Storage\SignupTable;
use Notifuse\WP\Subscribe\OutcomeResolver;
use Notifuse\WP\Subscribe\SubscribeService;
use WP_UnitTestCase;

class SubscribeServiceTest extends WP_UnitTestCase {

	private ConnectionRepository $connections;
	private SignupTable $table;
	private Connection $connection;

	/** @var array<int, array{url: string, args: array<string, mixed>}> */
	private array $requests = array();

	public function set_up(): void {
		parent::set_up();

		delete_option( 'notifuse_connections' );

		$this->connections = new ConnectionRepository( new Encryption() );
		$this->table       = new SignupTable();
		$this->table->install();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( 'TRUNCATE TABLE ' . $this->table->tableName() );

		$this->connection = $this->connections->save(
			new Connection(
				id: 'conn_test',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				lists_cache: array(
					array( 'id' => 'news', 'name' => 'Newsletter', 'is_public' => true, 'is_double_optin' => true ),
					array( 'id' => 'flash', 'name' => 'Flash', 'is_public' => true, 'is_double_optin' => false ),
					array( 'id' => 'vip', 'name' => 'VIP', 'is_public' => false, 'is_double_optin' => true ),
				),
				cached_at: time()
			)
		);

		$this->requests = array();
	}

	private function fakeResponse( int $status, string $body ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $status, $body ) {
				$this->requests[] = array( 'url' => $url, 'args' => $args );
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array( 'code' => $status, 'message' => '' ),
				);
			},
			10,
			3
		);
	}

	private function service(): SubscribeService {
		return new SubscribeService(
			$this->connections,
			$this->table,
			new OutcomeResolver(),
			static fn( Connection $c ): Client => new Client( $c->base_url, $c->api_key )
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function input( array $overrides = array() ): array {
		return array_merge(
			array(
				'connection_id'  => 'conn_test',
				'list_id'        => 'news',
				'email'          => 'ada@example.com',
				'first_name'     => 'Ada',
				'last_name'      => '',
				'source_post_id' => 7,
			),
			$overrides
		);
	}

	public function test_a_public_double_optin_list_yields_pending(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$result = $this->service()->subscribe( $this->input() );

		$this->assertSame( OutcomeResolver::OUTCOME_PENDING, $result->outcome );
		$this->assertGreaterThan( 0, $result->signup_id );
	}

	public function test_a_public_list_uses_the_unauthenticated_endpoint(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->service()->subscribe( $this->input() );

		$this->assertSame( 'https://mail.example.com/subscribe', $this->requests[0]['url'] );
		$this->assertArrayNotHasKey( 'Authorization', $this->requests[0]['args']['headers'] );
	}

	public function test_a_private_list_uses_the_authenticated_endpoint_and_yields_active(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$result = $this->service()->subscribe( $this->input( array( 'list_id' => 'vip' ) ) );

		$this->assertSame( 'https://mail.example.com/api/lists.subscribe', $this->requests[0]['url'] );
		$this->assertSame( 'Bearer secret-key', $this->requests[0]['args']['headers']['Authorization'] );
		$this->assertSame( OutcomeResolver::OUTCOME_ACTIVE, $result->outcome );
	}

	public function test_a_public_list_without_double_optin_yields_active(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->assertSame(
			OutcomeResolver::OUTCOME_ACTIVE,
			$this->service()->subscribe( $this->input( array( 'list_id' => 'flash' ) ) )->outcome
		);
	}

	public function test_the_request_body_carries_the_workspace_contact_and_list(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->service()->subscribe( $this->input() );

		$body = json_decode( $this->requests[0]['args']['body'], true );

		$this->assertSame( 'ws_1', $body['workspace_id'] );
		$this->assertSame( 'ada@example.com', $body['contact']['email'] );
		$this->assertSame( 'Ada', $body['contact']['first_name'] );
		$this->assertSame( array( 'news' ), $body['list_ids'] );
	}

	public function test_empty_name_fields_are_omitted_from_the_contact(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->service()->subscribe( $this->input( array( 'first_name' => '', 'last_name' => '' ) ) );

		$body = json_decode( $this->requests[0]['args']['body'], true );

		$this->assertArrayNotHasKey( 'first_name', $body['contact'] );
		$this->assertArrayNotHasKey( 'last_name', $body['contact'] );
	}

	public function test_a_repeat_submission_by_a_pending_contact_re_offers_confirmation(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->service()->subscribe( $this->input() );
		$result = $this->service()->subscribe( $this->input() );

		$this->assertSame( OutcomeResolver::OUTCOME_PENDING, $result->outcome );
		$this->assertSame( 1, $this->table->count() );
	}

	public function test_a_repeat_submission_by_an_active_contact_yields_already(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$first = $this->service()->subscribe( $this->input() );
		$this->table->updateStatus( $first->signup_id, 'active' );

		$this->assertSame(
			OutcomeResolver::OUTCOME_ALREADY,
			$this->service()->subscribe( $this->input() )->outcome
		);
	}

	public function test_a_repeat_submission_does_not_overwrite_the_stored_status(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$first = $this->service()->subscribe( $this->input() );
		$this->table->updateStatus( $first->signup_id, 'active' );

		$this->service()->subscribe( $this->input() );

		$this->assertSame( 'active', $this->table->find( $first->signup_id )['status'] );
	}

	public function test_the_signup_is_persisted_with_attribution(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$result = $this->service()->subscribe( $this->input() );
		$row    = $this->table->find( $result->signup_id );

		$this->assertSame( 'conn_test', $row['connection_id'] );
		$this->assertSame( 'ws_1', $row['workspace_id'] );
		$this->assertSame( 'news', $row['list_id'] );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( 'ok', $row['submit_state'] );
		$this->assertSame( 7, (int) $row['source_post_id'] );
	}

	public function test_an_api_failure_still_records_the_lead(): void {
		$this->fakeResponse( 500, 'boom' );

		$result = $this->service()->subscribe( $this->input() );

		$this->assertSame( OutcomeResolver::OUTCOME_ERROR, $result->outcome );
		$this->assertTrue( $result->isError() );
		$this->assertSame( 1, $this->table->count() );

		$row = $this->table->find( $result->signup_id );
		$this->assertSame( 'failed', $row['submit_state'] );
		$this->assertNotEmpty( $row['last_error'] );
	}

	public function test_an_unknown_connection_is_an_error_and_records_nothing(): void {
		$result = $this->service()->subscribe( $this->input( array( 'connection_id' => 'conn_nope' ) ) );

		$this->assertSame( OutcomeResolver::OUTCOME_ERROR, $result->outcome );
		$this->assertSame( 0, $this->table->count() );
	}

	public function test_an_unknown_list_is_an_error_but_still_records_the_lead(): void {
		$result = $this->service()->subscribe( $this->input( array( 'list_id' => 'gone' ) ) );

		$this->assertSame( OutcomeResolver::OUTCOME_ERROR, $result->outcome );

		// The visitor is a real lead whatever went wrong with the list, so the
		// row has to exist -- otherwise a wiped cache loses signups silently.
		$this->assertSame( 1, $this->table->count() );

		$row = $this->table->find( $result->signup_id );
		$this->assertSame( 'failed', $row['submit_state'] );
		$this->assertSame( 'gone', $row['list_id'] );
		$this->assertSame( 'ada@example.com', $row['email'] );
		$this->assertStringContainsString( 'gone', (string) $row['last_error'] );
	}

	public function test_an_unknown_list_does_not_leak_the_reason_to_the_visitor(): void {
		$result = $this->service()->subscribe( $this->input( array( 'list_id' => 'gone' ) ) );

		$this->assertSame( 'This form points at a list that no longer exists.', $result->error_message );
	}

	public function test_an_unknown_list_makes_no_upstream_request(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->service()->subscribe( $this->input( array( 'list_id' => 'gone' ) ) );

		$this->assertSame( array(), $this->requests );
	}

	public function test_an_invalid_email_is_an_error_and_records_nothing(): void {
		$result = $this->service()->subscribe( $this->input( array( 'email' => 'not-an-email' ) ) );

		$this->assertSame( OutcomeResolver::OUTCOME_ERROR, $result->outcome );
		$this->assertSame( 0, $this->table->count() );
	}

	public function test_an_upstream_failure_does_not_leak_the_instance_host_to_the_visitor(): void {
		add_filter(
			'pre_http_request',
			static fn() => new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: mail.example.com' )
		);

		$result = $this->service()->subscribe( $this->input() );

		$this->assertSame( OutcomeResolver::OUTCOME_ERROR, $result->outcome );
		$this->assertStringNotContainsString( 'mail.example.com', $result->error_message );
		$this->assertStringNotContainsString( 'cURL', $result->error_message );

		// ...but the real cause is still recorded for the admin.
		$row = $this->table->find( $result->signup_id );
		$this->assertStringContainsString( 'mail.example.com', $row['last_error'] );
	}
}
