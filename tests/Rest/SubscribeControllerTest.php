<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Rest;

use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use Notifuse\WP\Rest\SubscribeController;
use Notifuse\WP\Security\Honeypot;
use Notifuse\WP\Storage\SignupTable;
use Notifuse\WP\Subscribe\FieldSignature;
use WP_REST_Request;
use WP_UnitTestCase;

class SubscribeControllerTest extends WP_UnitTestCase {

	private SignupTable $table;

	public function set_up(): void {
		parent::set_up();

		delete_option( 'notifuse_connections' );

		$this->table = new SignupTable();
		$this->table->install();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( 'TRUNCATE TABLE ' . $this->table->tableName() );

		( new ConnectionRepository( new Encryption() ) )->save(
			new Connection(
				id: 'conn_test',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				lists_cache: array(
					array( 'id' => 'news', 'name' => 'Newsletter', 'is_public' => true, 'is_double_optin' => true ),
				),
				cached_at: time()
			)
		);

		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => '{"success":true}',
				'response' => array( 'code' => 200, 'message' => '' ),
			)
		);

		do_action( 'rest_api_init' );
	}

	/**
	 * @param array<string, mixed> $overrides
	 */
	private function request( array $overrides = array() ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/notifuse/v1/subscribe' );

		$request->set_body_params(
			array_merge(
				array(
					'connection_id'            => 'conn_test',
					'list_id'                  => 'news',
					'email'                    => 'ada@example.com',
					'first_name'               => 'Ada',
					Honeypot::FIELD            => '',
					Honeypot::TIMESTAMP_FIELD  => time() - 30,
				),
				$overrides
			)
		);

		return $request;
	}

	public function test_the_route_is_registered(): void {
		$this->assertArrayHasKey(
			'/notifuse/v1/subscribe',
			rest_get_server()->get_routes()
		);
	}

	public function test_a_valid_submission_returns_pending(): void {
		$response = rest_get_server()->dispatch( $this->request() );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'pending', $response->get_data()['outcome'] );
	}

	public function test_a_valid_submission_is_persisted(): void {
		rest_get_server()->dispatch( $this->request() );

		$this->assertSame( 1, $this->table->count() );
	}

	public function test_a_filled_honeypot_is_rejected_without_persisting(): void {
		$response = rest_get_server()->dispatch(
			$this->request( array( Honeypot::FIELD => 'spam' ) )
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'error', $response->get_data()['outcome'] );
		$this->assertSame( 0, $this->table->count() );
	}

	public function test_an_instant_submission_is_rejected_without_persisting(): void {
		$response = rest_get_server()->dispatch(
			$this->request( array( Honeypot::TIMESTAMP_FIELD => time() ) )
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'error', $response->get_data()['outcome'] );
		$this->assertSame( 0, $this->table->count() );
	}

	public function test_an_invalid_email_returns_an_error(): void {
		$response = rest_get_server()->dispatch(
			$this->request( array( 'email' => 'nope' ) )
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'error', $response->get_data()['outcome'] );
	}

	public function test_a_missing_email_is_rejected_by_the_schema(): void {
		$request = $this->request();
		$request->set_param( 'email', null );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'error', $response->get_data()['outcome'] );
	}

	public function test_repeated_submissions_are_rate_limited(): void {
		$last = null;

		foreach ( range( 1, 8 ) as $n ) {
			$last = rest_get_server()->dispatch(
				$this->request( array( 'email' => "user{$n}@example.com" ) )
			);
		}

		$this->assertSame( 200, $last->get_status() );
		$this->assertSame( 'error', $last->get_data()['outcome'] );
	}

	public function test_the_rate_limit_key_can_be_overridden_by_filter(): void {
		add_filter( 'notifuse_subscribe_client_ip', static fn(): string => 'proxy-client-1.2.3.4' );

		$response = rest_get_server()->dispatch( $this->request() );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $response->get_data()['outcome'], array( 'pending', 'active', 'already' ) );
	}

	public function test_the_response_never_leaks_the_api_key(): void {
		$response = rest_get_server()->dispatch( $this->request() );

		$this->assertStringNotContainsString( 'secret-key', wp_json_encode( $response->get_data() ) );
	}

	public function test_every_response_carries_a_human_readable_message(): void {
		$response = rest_get_server()->dispatch( $this->request() );

		$this->assertArrayHasKey( 'message', $response->get_data() );
		$this->assertNotSame( '', $response->get_data()['message'] );
	}

	public function test_only_valid_slot_keys_survive_sanitisation(): void {
		$request = $this->request(
			array(
				'custom' => array(
					'custom_string_1' => '  Acme  ',
					'custom_number_1' => '42',
					'evil'            => 'x',
				),
			)
		);

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array( 'custom_string_1' => 'Acme' ),
			$request->get_param( 'custom' )
		);
	}

	public function test_a_missing_custom_object_still_returns_the_standard_shape(): void {
		$response = rest_get_server()->dispatch( $this->request() );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'outcome', $response->get_data() );
		$this->assertArrayHasKey( 'message', $response->get_data() );
	}

	public function test_the_signed_document_arg_carries_no_sanitize_or_validate_callback(): void {
		$routes = rest_get_server()->get_routes();
		$args   = $routes['/notifuse/v1/subscribe'][0]['args'];

		// Asserted against the registered schema, not a fixture string run
		// through sanitize_text_field(): that function is a no-op on a
		// compact, control-character-free JSON document, so a test built
		// around one specific document would stay green even if a
		// sanitize_callback were mistakenly reattached here. Only the
		// schema itself proves the callback is absent.
		$this->assertArrayNotHasKey( 'sanitize_callback', $args[ FieldSignature::FIELDS_INPUT ] );
		$this->assertArrayNotHasKey( 'validate_callback', $args[ FieldSignature::FIELDS_INPUT ] );

		// notifuse_sig deliberately keeps its sanitizer -- only the
		// canonical JSON document is exempt.
		$this->assertArrayHasKey( 'sanitize_callback', $args[ FieldSignature::SIGNATURE_INPUT ] );
	}
}
