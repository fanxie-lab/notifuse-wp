<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Admin;

use Notifuse\WP\Admin\SettingsPage;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use WP_UnitTestCase;

class SettingsPageTest extends WP_UnitTestCase {

	private SettingsPage $page;

	public function set_up(): void {
		parent::set_up();

		delete_option( 'notifuse_connections' );

		$this->page = new SettingsPage(
			new ConnectionRepository( new Encryption() )
		);
	}

	private function connection(): Connection {
		return new Connection(
			id: 'conn_test',
			label: 'Test',
			base_url: 'https://mail.example.com',
			workspace_id: 'ws_1',
			api_key: 'secret-key'
		);
	}

	private function fakeResponse( int $status, string $body ): void {
		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => $body,
				'response' => array( 'code' => $status, 'message' => '' ),
			)
		);
	}

	public function test_https_urls_are_accepted(): void {
		$this->assertTrue( $this->page->validateBaseUrl( 'https://mail.example.com', false ) );
	}

	public function test_http_is_rejected_unless_opted_in(): void {
		$this->assertWPError( $this->page->validateBaseUrl( 'http://mail.example.com', false ) );
	}

	public function test_http_is_accepted_when_opted_in(): void {
		$this->assertTrue( $this->page->validateBaseUrl( 'http://mail.example.com', true ) );
	}

	public function test_a_private_host_is_rejected_unless_opted_in(): void {
		$this->assertWPError( $this->page->validateBaseUrl( 'https://192.168.1.10', false ) );
		$this->assertWPError( $this->page->validateBaseUrl( 'https://10.0.0.5', false ) );
		$this->assertWPError( $this->page->validateBaseUrl( 'https://127.0.0.1', false ) );
	}

	public function test_a_private_host_is_accepted_when_opted_in(): void {
		// A self-hosted Notifuse on an internal network is a first-class case.
		$this->assertTrue( $this->page->validateBaseUrl( 'https://192.168.1.10', true ) );
		$this->assertTrue( $this->page->validateBaseUrl( 'http://host.docker.internal:3000', true ) );
	}

	public function test_a_malformed_url_is_rejected(): void {
		$this->assertWPError( $this->page->validateBaseUrl( 'not a url', true ) );
		$this->assertWPError( $this->page->validateBaseUrl( '', true ) );
	}

	public function test_a_successful_connection_test_reports_the_list_count(): void {
		$this->fakeResponse( 200, '{"lists":[{"id":"a","name":"A"},{"id":"b","name":"B"}]}' );

		$result = $this->page->testConnection( $this->connection() );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 2, $result['lists'] );
		$this->assertTrue( $result['supports_discovery'] );
	}

	public function test_a_bad_key_is_reported_specifically(): void {
		$this->fakeResponse( 401, '{"error":"bad token"}' );

		$result = $this->page->testConnection( $this->connection() );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'API key', $result['message'] );
	}

	public function test_a_missing_discovery_endpoint_degrades_rather_than_failing(): void {
		$this->fakeResponse( 404, 'not found' );

		$result = $this->page->testConnection( $this->connection() );

		$this->assertFalse( $result['supports_discovery'] );
		$this->assertStringContainsString( 'manually', $result['message'] );
	}

	public function test_a_transport_failure_is_reported(): void {
		add_filter(
			'pre_http_request',
			static fn() => new \WP_Error( 'http_request_failed', 'Could not resolve host' )
		);

		$result = $this->page->testConnection( $this->connection() );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'reach', $result['message'] );
	}
}
