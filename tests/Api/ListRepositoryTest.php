<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Api;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Api\ListDefinition;
use Notifuse\WP\Api\ListRepository;
use WP_UnitTestCase;

class ListRepositoryTest extends WP_UnitTestCase {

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

	private function repository(): ListRepository {
		return new ListRepository( new Client( 'https://mail.example.com', 'key' ), 'ws_1' );
	}

	public function test_fetch_all_maps_the_response_to_list_definitions(): void {
		$this->fakeResponse(
			200,
			'{"lists":[{"id":"news","name":"Newsletter","is_public":true,"is_double_optin":true},
			           {"id":"vip","name":"VIP","is_public":false,"is_double_optin":false}]}'
		);

		$lists = $this->repository()->fetchAll();

		$this->assertCount( 2, $lists );
		$this->assertInstanceOf( ListDefinition::class, $lists[0] );
		$this->assertSame( 'news', $lists[0]->id );
		$this->assertSame( 'Newsletter', $lists[0]->name );
		$this->assertTrue( $lists[0]->is_public );
		$this->assertTrue( $lists[0]->is_double_optin );
		$this->assertFalse( $lists[1]->is_public );
	}

	public function test_missing_flags_default_to_false_rather_than_null(): void {
		$this->fakeResponse( 200, '{"lists":[{"id":"bare","name":"Bare"}]}' );

		$lists = $this->repository()->fetchAll();

		$this->assertFalse( $lists[0]->is_public );
		$this->assertFalse( $lists[0]->is_double_optin );
	}

	public function test_a_bare_array_response_is_also_accepted(): void {
		$this->fakeResponse( 200, '[{"id":"news","name":"Newsletter","is_public":true}]' );

		$lists = $this->repository()->fetchAll();

		$this->assertCount( 1, $lists );
		$this->assertSame( 'news', $lists[0]->id );
	}

	public function test_entries_without_an_id_are_skipped(): void {
		$this->fakeResponse( 200, '{"lists":[{"name":"No id"},{"id":"ok","name":"Fine"}]}' );

		$lists = $this->repository()->fetchAll();

		$this->assertCount( 1, $lists );
		$this->assertSame( 'ok', $lists[0]->id );
	}

	public function test_a_404_surfaces_as_an_error_so_the_caller_can_fall_back(): void {
		$this->fakeResponse( 404, 'not found' );

		$result = $this->repository()->fetchAll();

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_not_found', $result->get_error_code() );
	}

	public function test_supports_discovery_is_false_when_the_endpoint_is_missing(): void {
		$this->fakeResponse( 404, 'not found' );

		$this->assertFalse( $this->repository()->supportsDiscovery() );
	}

	public function test_supports_discovery_is_true_when_the_endpoint_answers(): void {
		$this->fakeResponse( 200, '{"lists":[]}' );

		$this->assertTrue( $this->repository()->supportsDiscovery() );
	}

	public function test_workspace_id_is_sent_as_a_query_parameter(): void {
		$captured = null;
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( &$captured ) {
				$captured = $url;
				return array(
					'headers'  => array(),
					'body'     => '{"lists":[]}',
					'response' => array( 'code' => 200, 'message' => '' ),
				);
			},
			10,
			3
		);

		$this->repository()->fetchAll();

		$this->assertStringContainsString( 'workspace_id=ws_1', (string) $captured );
	}

	public function test_discovery_check_followed_by_fetch_costs_one_http_request(): void {
		$calls = 0;

		add_filter(
			'pre_http_request',
			static function () use ( &$calls ) {
				++$calls;
				return array(
					'headers'  => array(),
					'body'     => '{"lists":[{"id":"news","name":"Newsletter","is_public":true}]}',
					'response' => array( 'code' => 200, 'message' => '' ),
				);
			}
		);

		$repository = $this->repository();

		$this->assertTrue( $repository->supportsDiscovery() );
		$this->assertCount( 1, $repository->fetchAll() );

		$this->assertSame( 1, $calls, 'supportsDiscovery() + fetchAll() must issue a single HTTP request.' );
	}
}
