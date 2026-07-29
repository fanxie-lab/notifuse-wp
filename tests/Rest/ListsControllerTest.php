<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Rest;

use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use WP_REST_Request;
use WP_UnitTestCase;

class ListsControllerTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		delete_option( 'notifuse_connections' );

		( new ConnectionRepository( new Encryption() ) )->save(
			new Connection(
				id: 'conn_test',
				label: 'Production',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				lists_cache: array(
					array( 'id' => 'news', 'name' => 'Newsletter', 'is_public' => true, 'is_double_optin' => true ),
				),
				cached_at: time()
			)
		);

		do_action( 'rest_api_init' );
	}

	private function dispatch(): \WP_REST_Response {
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/notifuse/v1/connections' ) );
	}

	public function test_the_route_is_registered(): void {
		$this->assertArrayHasKey( '/notifuse/v1/connections', rest_get_server()->get_routes() );
	}

	public function test_an_anonymous_visitor_is_denied(): void {
		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->dispatch()->get_status() );
	}

	public function test_a_subscriber_is_denied(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $this->dispatch()->get_status() );
	}

	public function test_an_editor_receives_the_cached_connections(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$data = $this->dispatch()->get_data();

		$this->assertCount( 1, $data );
		$this->assertSame( 'conn_test', $data[0]['id'] );
		$this->assertSame( 'Production', $data[0]['label'] );
		$this->assertSame( 'news', $data[0]['lists'][0]['id'] );
		$this->assertTrue( $data[0]['lists'][0]['is_double_optin'] );
	}

	public function test_the_api_key_is_never_returned(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertStringNotContainsString(
			'secret-key',
			wp_json_encode( $this->dispatch()->get_data() )
		);
	}

	public function test_refresh_repopulates_the_list_cache(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => '{"lists":[{"id":"fresh","name":"Fresh","is_public":false,"is_double_optin":false}]}',
				'response' => array( 'code' => 200, 'message' => '' ),
			)
		);

		$request = new WP_REST_Request( 'GET', '/notifuse/v1/connections' );
		$request->set_param( 'refresh', true );

		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertSame( 'fresh', $data[0]['lists'][0]['id'] );
		$this->assertTrue( $data[0]['supports_discovery'] );
	}

	public function test_a_refresh_from_the_editor_does_not_wipe_a_manually_added_list(): void {
		$connections = new ConnectionRepository( new Encryption() );
		$connection  = $connections->find( 'conn_test' );

		$connections->save(
			$connection->withLists(
				array_merge(
					$connection->lists_cache,
					array(
						array(
							'id'                    => 'legacy',
							'name'                  => 'Legacy',
							'is_public'             => false,
							'is_double_optin'       => false,
							Connection::MANUAL_KEY  => true,
						),
					)
				),
				time()
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => '{"lists":[{"id":"fresh","name":"Fresh","is_public":false,"is_double_optin":false}]}',
				'response' => array( 'code' => 200, 'message' => '' ),
			)
		);

		$request = new WP_REST_Request( 'GET', '/notifuse/v1/connections' );
		$request->set_param( 'refresh', true );

		$data = rest_get_server()->dispatch( $request )->get_data();
		$ids  = array_column( $data[0]['lists'], 'id' );

		// The editor's own refresh button is the second place that replaced
		// the cache wholesale.
		$this->assertContains( 'fresh', $ids );
		$this->assertContains( 'legacy', $ids, 'A manual list must survive the editor refresh too.' );

		$this->assertContains(
			'legacy',
			array_column( $connections->find( 'conn_test' )->lists_cache, 'id' ),
			'...and must still be there on the next read.'
		);
	}

	public function test_a_failed_refresh_keeps_the_cache_and_flags_discovery_as_unsupported(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => 'not found',
				'response' => array( 'code' => 404, 'message' => '' ),
			)
		);

		$request = new WP_REST_Request( 'GET', '/notifuse/v1/connections' );
		$request->set_param( 'refresh', true );

		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertFalse( $data[0]['supports_discovery'] );
		$this->assertSame( 'news', $data[0]['lists'][0]['id'] );
	}

	public function test_refresh_false_in_the_query_string_does_not_trigger_an_outbound_call(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$calls = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$calls ) {
				++$calls;
				return array(
					'headers'  => array(),
					'body'     => '{"lists":[]}',
					'response' => array( 'code' => 200, 'message' => '' ),
				);
			}
		);

		$request = new WP_REST_Request( 'GET', '/notifuse/v1/connections' );
		$request->set_query_params( array( 'refresh' => 'false' ) );

		rest_get_server()->dispatch( $request );

		$this->assertSame( 0, $calls, '?refresh=false must not trigger a live Notifuse call.' );
	}

	public function test_an_editor_cannot_trigger_a_refresh(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$calls = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$calls ) {
				++$calls;
				return array(
					'headers'  => array(),
					'body'     => '{"lists":[]}',
					'response' => array( 'code' => 200, 'message' => '' ),
				);
			}
		);

		$request = new WP_REST_Request( 'GET', '/notifuse/v1/connections' );
		$request->set_param( 'refresh', true );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), 'An editor still gets the cached list.' );
		$this->assertSame( 0, $calls, 'edit_posts must not be able to make the site call Notifuse.' );
	}

	public function test_one_connection_failing_to_refresh_does_not_affect_another(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$repo = new ConnectionRepository( new Encryption() );
		$repo->save(
			new Connection(
				id: 'conn_second',
				label: 'Second',
				base_url: 'https://other.example.com',
				workspace_id: 'ws_2',
				api_key: 'k2',
				lists_cache: array(
					array( 'id' => 'kept', 'name' => 'Kept', 'is_public' => true, 'is_double_optin' => false ),
				),
				cached_at: time()
			)
		);

		// Every refresh fails; both connections must still return their cached lists.
		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => 'not found',
				'response' => array( 'code' => 404, 'message' => '' ),
			)
		);

		$request = new WP_REST_Request( 'GET', '/notifuse/v1/connections' );
		$request->set_param( 'refresh', true );

		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertCount( 2, $data );
		foreach ( $data as $connection ) {
			$this->assertFalse( $connection['supports_discovery'] );
			$this->assertNotEmpty( $connection['lists'], 'A failed refresh must not clear the cache.' );
		}
	}

	public function test_the_payload_exposes_the_custom_field_labels(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		( new ConnectionRepository( new Encryption() ) )->save(
			new Connection(
				id: 'conn_labels',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				custom_field_labels: array( 'custom_string_1' => 'Company' )
			)
		);

		$response = rest_do_request( new WP_REST_Request( 'GET', '/notifuse/v1/connections' ) );

		$row = current(
			array_filter( $response->get_data(), static fn( array $c ): bool => 'conn_labels' === $c['id'] )
		);

		$this->assertSame( array( 'custom_string_1' => 'Company' ), $row['custom_field_labels'] );
	}

	public function test_a_refresh_also_populates_custom_field_labels(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		add_filter(
			'pre_http_request',
			static function ( $preempt, $parsed_args, string $url ) {
				if ( str_contains( $url, 'workspaces.get' ) ) {
					return array(
						'headers'  => array(),
						'body'     => wp_json_encode(
							array(
								'workspace' => array(
									'settings' => array(
										'custom_field_labels' => array( 'custom_string_2' => 'Referral source' ),
									),
								),
							)
						),
						'response' => array( 'code' => 200, 'message' => '' ),
					);
				}

				return array(
					'headers'  => array(),
					'body'     => '{"lists":[{"id":"fresh","name":"Fresh","is_public":false,"is_double_optin":false}]}',
					'response' => array( 'code' => 200, 'message' => '' ),
				);
			},
			10,
			3
		);

		$request = new WP_REST_Request( 'GET', '/notifuse/v1/connections' );
		$request->set_param( 'refresh', true );

		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertSame( array( 'custom_string_2' => 'Referral source' ), $data[0]['custom_field_labels'] );
	}
}
