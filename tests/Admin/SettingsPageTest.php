<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Admin;

use Notifuse\WP\Admin\SettingsPage;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use Notifuse\WP\Storage\SignupTable;
use Notifuse\WP\Subscribe\OutcomeResolver;
use Notifuse\WP\Subscribe\SubscribeService;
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

	/**
	 * Fakes distinct responses for lists.list and workspaces.get, so a test
	 * can exercise the label-discovery call independently of list discovery.
	 *
	 * @param array<string, mixed> $lists_response
	 * @param array<string, mixed> $workspace_response
	 */
	private function fakeResponsePerEndpoint( array $lists_response, array $workspace_response ): void {
		add_filter(
			'pre_http_request',
			static function ( $preempt, $parsed_args, string $url ) use ( $lists_response, $workspace_response ) {
				return str_contains( $url, 'workspaces.get' ) ? $workspace_response : $lists_response;
			},
			10,
			3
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

	public function test_alternate_ip_notations_do_not_bypass_the_private_host_check(): void {
		foreach ( array( 'https://2130706433', 'https://0x7f000001', 'https://127.1', 'https://[::1]' ) as $url ) {
			$this->assertWPError( $this->page->validateBaseUrl( $url, false ), "{$url} must not bypass the default-deny." );
		}
	}

	public function test_alternate_ip_notations_are_still_allowed_when_opted_in(): void {
		foreach ( array( 'https://2130706433', 'https://[::1]', 'http://host.docker.internal:3000' ) as $url ) {
			$this->assertTrue( $this->page->validateBaseUrl( $url, true ), "{$url} must be reachable when explicitly opted in." );
		}
	}

	public function test_a_genuinely_public_host_is_still_accepted(): void {
		$this->assertTrue( $this->page->validateBaseUrl( 'https://mail.example.com', false ) );
	}

	public function test_a_successful_connection_test_reports_the_list_count(): void {
		$this->fakeResponse( 200, '{"lists":[{"id":"a","name":"A"},{"id":"b","name":"B"}]}' );

		$result = $this->page->testConnection( $this->connection() );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 2, $result['lists'] );
		$this->assertTrue( $result['supports_discovery'] );
	}

	public function test_a_successful_connection_test_also_caches_custom_field_labels(): void {
		$this->fakeResponsePerEndpoint(
			array(
				'headers'  => array(),
				'body'     => '{"lists":[]}',
				'response' => array( 'code' => 200, 'message' => '' ),
			),
			array(
				'headers'  => array(),
				'body'     => wp_json_encode(
					array(
						'workspace' => array(
							'settings' => array(
								'custom_field_labels' => array( 'custom_string_1' => 'Company' ),
							),
						),
					)
				),
				'response' => array( 'code' => 200, 'message' => '' ),
			)
		);

		$this->page->testConnection( $this->connection() );

		$saved = ( new ConnectionRepository( new Encryption() ) )->find( 'conn_test' );

		$this->assertSame( array( 'custom_string_1' => 'Company' ), $saved->custom_field_labels );
	}

	public function test_a_failed_label_discovery_does_not_fail_the_test_or_touch_the_cached_labels(): void {
		( new ConnectionRepository( new Encryption() ) )->save(
			new Connection(
				id: 'conn_test',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				custom_field_labels: array( 'custom_string_1' => 'Company' )
			)
		);

		$this->fakeResponsePerEndpoint(
			array(
				'headers'  => array(),
				'body'     => '{"lists":[{"id":"a","name":"A"}]}',
				'response' => array( 'code' => 200, 'message' => '' ),
			),
			array(
				'headers'  => array(),
				'body'     => 'not found',
				'response' => array( 'code' => 404, 'message' => '' ),
			)
		);

		$result = $this->page->testConnection(
			( new ConnectionRepository( new Encryption() ) )->find( 'conn_test' )
		);

		$this->assertTrue( $result['ok'], 'A label-discovery failure must not fail an otherwise working connection test.' );

		$saved = ( new ConnectionRepository( new Encryption() ) )->find( 'conn_test' );
		$this->assertSame(
			array( 'custom_string_1' => 'Company' ),
			$saved->custom_field_labels,
			'A label-discovery failure must leave the previously cached labels untouched.'
		);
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

	public function test_the_settings_screen_warns_when_site_salts_are_unusable(): void {
		$page = new SettingsPage( new ConnectionRepository( new Encryption() ), new Encryption( '' ) );

		ob_start();
		$page->renderPage();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'unique security salts', $html );
	}

	public function test_the_settings_screen_shows_no_salt_warning_on_a_healthy_site(): void {
		ob_start();
		$this->page->renderPage();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'unique security salts', $html );
	}

	/**
	 * Seeds a connection that already has a working list cache.
	 */
	private function seedCachedConnection(): Connection {
		return ( new ConnectionRepository( new Encryption() ) )->save(
			new Connection(
				id: 'conn_cached',
				label: 'Original label',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'stored-key',
				lists_cache: array(
					array( 'id' => 'news', 'name' => 'News', 'is_public' => true, 'is_double_optin' => true ),
				),
				cached_at: 1234567890
			)
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function editPost( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'           => 'conn_cached',
				'label'        => 'Renamed',
				'base_url'     => 'https://mail.example.com',
				'workspace_id' => 'ws_1',
				'api_key'      => '',
			),
			$overrides
		);
	}

	public function test_editing_a_connection_keeps_the_list_cache_when_the_test_fails(): void {
		$this->seedCachedConnection();
		$this->fakeResponse( 401, '{"error":"bad token"}' );

		$this->page->saveConnection( $this->editPost() );

		$saved = ( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' );

		$this->assertCount( 1, $saved->lists_cache, 'A failed connection test must not empty the cache.' );
		$this->assertSame( 'news', $saved->lists_cache[0]['id'] );
		$this->assertSame( 1234567890, $saved->cached_at );
	}

	public function test_editing_a_connection_keeps_the_list_cache_when_discovery_is_unsupported(): void {
		$this->seedCachedConnection();
		// 404 reports ok => true, which is exactly why the old code's
		// "restore the cache if the test succeeds" was not a safety net.
		$this->fakeResponse( 404, 'not found' );

		$this->page->saveConnection( $this->editPost() );

		$this->assertCount(
			1,
			( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )->lists_cache
		);
	}

	public function test_a_blank_api_key_field_keeps_the_stored_key(): void {
		$this->seedCachedConnection();
		$this->fakeResponse( 401, '{"error":"bad token"}' );

		$this->page->saveConnection( $this->editPost() );

		$saved = ( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' );

		$this->assertSame( 'stored-key', $saved->api_key );
		$this->assertSame( 'Renamed', $saved->label );
	}

	public function test_a_supplied_api_key_still_replaces_the_stored_one(): void {
		$this->seedCachedConnection();
		$this->fakeResponse( 200, '{"lists":[]}' );

		$this->page->saveConnection( $this->editPost( array( 'api_key' => 'new-key' ) ) );

		$this->assertSame(
			'new-key',
			( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )->api_key
		);
	}

	public function test_a_successful_test_still_refreshes_the_cache(): void {
		$this->seedCachedConnection();
		$this->fakeResponse( 200, '{"lists":[{"id":"a","name":"A"},{"id":"b","name":"B"}]}' );

		$this->page->saveConnection( $this->editPost() );

		$this->assertCount(
			2,
			( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )->lists_cache
		);
	}

	public function test_a_new_connection_without_an_api_key_is_rejected(): void {
		$result = $this->page->saveConnection(
			array(
				'label'        => 'New',
				'base_url'     => 'https://mail.example.com',
				'workspace_id' => 'ws_1',
				'api_key'      => '',
			)
		);

		$this->assertSame( 'error', $result['type'] );
		$this->assertStringContainsString( 'API key', $result['message'] );
		$this->assertSame( array(), ( new ConnectionRepository( new Encryption() ) )->all() );
	}

	public function test_an_unknown_connection_id_is_rejected(): void {
		$result = $this->page->saveConnection( $this->editPost( array( 'id' => 'conn_nope' ) ) );

		$this->assertSame( 'error', $result['type'] );
		$this->assertSame( array(), ( new ConnectionRepository( new Encryption() ) )->all() );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function listPost( array $overrides = array() ): array {
		return array_merge(
			array(
				'connection_id'   => 'conn_cached',
				'list_id'         => 'manual1',
				'name'            => 'Hand entered',
				'is_public'       => '1',
				'is_double_optin' => '1',
			),
			$overrides
		);
	}

	public function test_a_manually_added_list_is_persisted_with_its_flags(): void {
		$this->seedCachedConnection();

		$result = $this->page->addManualList( $this->listPost( array( 'is_double_optin' => null ) ) );

		$this->assertSame( 'success', $result['type'] );

		$lists = ( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )->lists_cache;

		$this->assertCount( 2, $lists, 'The manual list is appended, not swapped in for the cache.' );

		$added = end( $lists );
		$this->assertSame( 'manual1', $added['id'] );
		$this->assertSame( 'Hand entered', $added['name'] );
		$this->assertTrue( $added['is_public'] );
		$this->assertFalse( $added['is_double_optin'] );
	}

	public function test_a_manually_added_list_is_found_by_the_subscribe_service(): void {
		$this->seedCachedConnection();

		$this->page->addManualList( $this->listPost() );

		$connections = new ConnectionRepository( new Encryption() );
		$table       = new SignupTable();
		$table->install();

		$service = new SubscribeService( $connections, $table, new OutcomeResolver() );

		// This is the whole point of the fallback: nothing downstream needs to
		// know the list was typed in rather than discovered.
		$list = $service->findList( $connections->find( 'conn_cached' ), 'manual1' );

		$this->assertNotNull( $list );
		$this->assertSame( 'manual1', $list->id );
		$this->assertTrue( $list->is_public );
		$this->assertTrue( $list->is_double_optin );
	}

	public function test_a_manual_list_can_be_added_when_discovery_has_never_worked(): void {
		( new ConnectionRepository( new Encryption() ) )->save(
			new Connection(
				id: 'conn_empty',
				label: 'No discovery',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'k'
			)
		);

		$this->page->addManualList( $this->listPost( array( 'connection_id' => 'conn_empty' ) ) );

		$this->assertCount(
			1,
			( new ConnectionRepository( new Encryption() ) )->find( 'conn_empty' )->lists_cache
		);
	}

	public function test_re_adding_the_same_list_id_updates_rather_than_duplicates(): void {
		$this->seedCachedConnection();

		$this->page->addManualList( $this->listPost( array( 'list_id' => 'news', 'name' => 'Corrected', 'is_public' => null ) ) );

		$lists = ( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )->lists_cache;

		$this->assertCount( 1, $lists );
		$this->assertSame( 'Corrected', $lists[0]['name'] );
		$this->assertFalse( $lists[0]['is_public'] );
	}

	public function test_a_successful_discovery_does_not_wipe_a_manually_added_list(): void {
		$this->seedCachedConnection();
		$this->page->addManualList( $this->listPost( array( 'list_id' => 'legacy' ) ) );

		// Discovery returns only "news" — "legacy" is exactly the kind of list
		// the manual control exists for, and it must survive.
		$this->fakeResponse( 200, '{"lists":[{"id":"news","name":"News"}]}' );

		$this->page->testConnection(
			( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )
		);

		$ids = array_column(
			( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )->lists_cache,
			'id'
		);

		$this->assertContains( 'news', $ids );
		$this->assertContains( 'legacy', $ids, 'A manual list must survive a successful discovery.' );
	}

	public function test_discovery_wins_when_it_returns_the_same_id_as_a_manual_entry(): void {
		$this->seedCachedConnection();
		$this->page->addManualList( $this->listPost( array( 'list_id' => 'news', 'is_public' => null ) ) );

		$this->fakeResponse( 200, '{"lists":[{"id":"news","name":"News","is_public":true}]}' );

		$this->page->testConnection(
			( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )
		);

		$lists = ( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )->lists_cache;
		$news  = array_values( array_filter( $lists, static fn( $l ): bool => 'news' === $l['id'] ) );

		$this->assertCount( 1, $news, 'A collision must not leave two entries for one list.' );
		$this->assertTrue( $news[0]['is_public'], 'Discovery is the live truth and wins on a collision.' );
	}

	public function test_a_manual_list_survives_a_label_only_edit(): void {
		$this->seedCachedConnection();
		$this->page->addManualList( $this->listPost( array( 'list_id' => 'legacy' ) ) );

		$this->fakeResponse( 200, '{"lists":[{"id":"news","name":"News"}]}' );

		// The reported scenario: nothing but the label changes, blank key.
		$this->page->saveConnection( $this->editPost() );

		$saved = ( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' );

		$this->assertContains( 'legacy', array_column( $saved->lists_cache, 'id' ) );
		$this->assertSame( 'Renamed', $saved->label );

		// And it is still usable, which is the whole point.
		$service = new SubscribeService(
			new ConnectionRepository( new Encryption() ),
			new SignupTable(),
			new OutcomeResolver()
		);

		$this->assertNotNull( $service->findList( $saved, 'legacy' ) );
	}

	public function test_a_discovered_list_is_still_replaced_by_discovery(): void {
		$this->seedCachedConnection();

		// The seeded "news" entry is not manual, so a discovery that no longer
		// returns it must drop it -- merging is for manual entries only.
		$this->fakeResponse( 200, '{"lists":[{"id":"other","name":"Other"}]}' );

		$this->page->testConnection(
			( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )
		);

		$ids = array_column(
			( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )->lists_cache,
			'id'
		);

		$this->assertSame( array( 'other' ), $ids );
	}

	public function test_an_invalid_list_id_is_rejected(): void {
		$this->seedCachedConnection();

		foreach ( array( '', 'has spaces', 'has-a-hyphen', 'under_score', str_repeat( 'a', 33 ), '<script>' ) as $bad ) {
			$result = $this->page->addManualList( $this->listPost( array( 'list_id' => $bad ) ) );

			$this->assertSame( 'error', $result['type'], "'{$bad}' must be rejected as a list ID." );
		}

		$this->assertCount(
			1,
			( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )->lists_cache,
			'A rejected list ID must leave the cache untouched.'
		);
	}

	public function test_adding_a_list_to_an_unknown_connection_is_rejected(): void {
		$result = $this->page->addManualList( $this->listPost( array( 'connection_id' => 'conn_nope' ) ) );

		$this->assertSame( 'error', $result['type'] );
	}

	public function test_a_manual_list_without_a_name_falls_back_to_its_id(): void {
		$this->seedCachedConnection();

		$this->page->addManualList( $this->listPost( array( 'name' => '' ) ) );

		$lists = ( new ConnectionRepository( new Encryption() ) )->find( 'conn_cached' )->lists_cache;

		$this->assertSame( 'manual1', end( $lists )['name'] );
	}

	public function test_the_settings_screen_offers_the_manual_list_control_it_advertises(): void {
		$this->seedCachedConnection();

		ob_start();
		$this->page->renderPage();
		$html = (string) ob_get_clean();

		// Three screens tell the user to enter list IDs manually, so the
		// control they point at has to actually exist.
		$this->assertStringContainsString( 'name="action" value="notifuse_add_list"', $html );
		$this->assertStringContainsString( 'name="list_id"', $html );
		$this->assertStringContainsString( 'name="is_public"', $html );
		$this->assertStringContainsString( 'name="is_double_optin"', $html );
	}

	public function test_the_manual_list_control_is_hidden_until_a_connection_exists(): void {
		ob_start();
		$this->page->renderPage();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'notifuse_add_list', $html );
	}

	public function test_the_api_key_field_is_not_required_and_explains_the_blank_case(): void {
		ob_start();
		$this->page->renderPage();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'name="api_key" class="regular-text" required', $html );
		$this->assertStringContainsString( 'leave this blank to keep the stored key', $html );
	}

	public function test_editing_a_connection_label_does_not_drop_custom_field_labels(): void {
		$connections = new ConnectionRepository( new Encryption() );

		$existing = $connections->save(
			new Connection(
				id: 'conn_edit',
				label: 'Before',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				custom_field_labels: array( 'custom_string_1' => 'Company' )
			)
		);

		add_filter(
			'pre_http_request',
			static fn() => new \WP_Error( 'http_request_failed', 'down' ),
			10,
			3
		);

		$this->page->saveConnection(
			array(
				'id'           => $existing->id,
				'label'        => 'After',
				'base_url'     => 'https://mail.example.com',
				'workspace_id' => 'ws_1',
				'api_key'      => '',
			)
		);

		$this->assertSame(
			array( 'custom_string_1' => 'Company' ),
			$connections->find( $existing->id )->custom_field_labels
		);
	}
}
