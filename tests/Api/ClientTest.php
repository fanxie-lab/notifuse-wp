<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Api;

use Notifuse\WP\Api\Client;
use WP_UnitTestCase;

class ClientTest extends WP_UnitTestCase {

	/** @var array<string, mixed> */
	private array $last_request = array();

	private function fakeResponse( int $status, string $body ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $status, $body ) {
				$this->last_request = array(
					'url'  => $url,
					'args' => $args,
				);
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array(
						'code'    => $status,
						'message' => '',
					),
				);
			},
			10,
			3
		);
	}

	private function fakeTransportFailure(): void {
		add_filter(
			'pre_http_request',
			static fn() => new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' )
		);
	}

	public function test_get_returns_the_decoded_body(): void {
		$this->fakeResponse( 200, '{"lists":[{"id":"abc"}]}' );

		$result = ( new Client( 'https://mail.example.com', 'key' ) )->get( '/api/lists.list' );

		$this->assertSame( array( 'lists' => array( array( 'id' => 'abc' ) ) ), $result );
	}

	public function test_get_sends_the_bearer_header(): void {
		$this->fakeResponse( 200, '{}' );

		( new Client( 'https://mail.example.com', 'secret-key' ) )->get( '/api/lists.list' );

		$this->assertSame( 'Bearer secret-key', $this->last_request['args']['headers']['Authorization'] );
	}

	public function test_base_url_trailing_slash_does_not_produce_a_double_slash(): void {
		$this->fakeResponse( 200, '{}' );

		( new Client( 'https://mail.example.com/', 'key' ) )->get( '/api/lists.list' );

		$this->assertSame( 'https://mail.example.com/api/lists.list', $this->last_request['url'] );
	}

	public function test_query_parameters_are_appended(): void {
		$this->fakeResponse( 200, '{}' );

		( new Client( 'https://mail.example.com', 'key' ) )
			->get( '/api/contacts.list', array( 'workspace_id' => 'ws_1', 'limit' => 50 ) );

		// Also guards the encoding added for opaque cursors: underscores and
		// digits are unreserved, so it must leave ordinary params readable.
		$this->assertStringContainsString( 'workspace_id=ws_1', $this->last_request['url'] );
		$this->assertStringContainsString( 'limit=50', $this->last_request['url'] );
	}

	public function test_query_values_are_url_encoded(): void {
		$this->fakeResponse( 200, '{}' );

		// Notifuse cursors are opaque, so any of these can legitimately turn
		// up in one. Unencoded, `+` decodes server-side as a space and `&`
		// splits the value into a second parameter.
		$cursor = 'a+b=c&d/e#f';

		( new Client( 'https://mail.example.com', 'key' ) )
			->get( '/api/contacts.list', array( 'cursor' => $cursor ) );

		$this->assertStringContainsString( 'cursor=' . rawurlencode( $cursor ), $this->last_request['url'] );

		// The real contract: it survives the round trip intact.
		$parsed = array();
		parse_str( (string) wp_parse_url( $this->last_request['url'], PHP_URL_QUERY ), $parsed );

		$this->assertSame( $cursor, $parsed['cursor'] );
	}

	public function test_encoding_a_query_value_does_not_double_encode_it(): void {
		$this->fakeResponse( 200, '{}' );

		( new Client( 'https://mail.example.com', 'key' ) )
			->get( '/api/contacts.list', array( 'email' => 'ada@example.com' ) );

		$this->assertStringContainsString( 'email=ada%40example.com', $this->last_request['url'] );
		$this->assertStringNotContainsString( '%2540', $this->last_request['url'] );
	}

	public function test_unauthenticated_post_omits_the_authorization_header(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		( new Client( 'https://mail.example.com', 'key' ) )
			->post( '/subscribe', array( 'workspace_id' => 'ws_1' ), false );

		$this->assertArrayNotHasKey( 'Authorization', $this->last_request['args']['headers'] );
	}

	public function test_post_sends_a_json_encoded_body(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		( new Client( 'https://mail.example.com', 'key' ) )
			->post( '/api/lists.subscribe', array( 'workspace_id' => 'ws_1' ) );

		$this->assertSame( 'application/json', $this->last_request['args']['headers']['Content-Type'] );
		$this->assertSame( '{"workspace_id":"ws_1"}', $this->last_request['args']['body'] );
	}

	public function test_transport_failure_is_normalized(): void {
		$this->fakeTransportFailure();

		$result = ( new Client( 'https://mail.example.com', 'key' ) )->get( '/api/lists.list' );

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_transport', $result->get_error_code() );
	}

	public function test_401_is_normalized_to_unauthorized(): void {
		$this->fakeResponse( 401, '{"error":"invalid token"}' );

		$result = ( new Client( 'https://mail.example.com', 'bad' ) )->get( '/api/lists.list' );

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_unauthorized', $result->get_error_code() );
	}

	public function test_404_is_normalized_to_not_found(): void {
		$this->fakeResponse( 404, 'not found' );

		$result = ( new Client( 'https://mail.example.com', 'key' ) )->get( '/api/lists.list' );

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_not_found', $result->get_error_code() );
	}

	public function test_400_is_normalized_to_request_error(): void {
		$this->fakeResponse( 400, '{"error":"email is required"}' );

		$result = ( new Client( 'https://mail.example.com', 'key' ) )->post( '/subscribe', array(), false );

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_request', $result->get_error_code() );
		$this->assertStringContainsString( 'email is required', $result->get_error_message() );
	}

	public function test_500_is_normalized_to_server_error(): void {
		$this->fakeResponse( 500, 'boom' );

		$result = ( new Client( 'https://mail.example.com', 'key' ) )->get( '/api/lists.list' );

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_server', $result->get_error_code() );
	}

	public function test_malformed_json_is_normalized(): void {
		$this->fakeResponse( 200, 'this is not json' );

		$result = ( new Client( 'https://mail.example.com', 'key' ) )->get( '/api/lists.list' );

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_bad_json', $result->get_error_code() );
	}

	public function test_empty_200_body_is_an_empty_array_not_an_error(): void {
		$this->fakeResponse( 200, '' );

		$this->assertSame( array(), ( new Client( 'https://mail.example.com', 'key' ) )->get( '/api/lists.list' ) );
	}
}
