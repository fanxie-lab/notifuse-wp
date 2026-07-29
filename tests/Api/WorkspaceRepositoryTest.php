<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Api;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Api\WorkspaceRepository;
use WP_UnitTestCase;

class WorkspaceRepositoryTest extends WP_UnitTestCase {

	/** @var array<int, string> */
	private array $urls = array();

	public function set_up(): void {
		parent::set_up();
		$this->urls = array();
	}

	private function fakeResponse( int $status, string $body ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $status, $body ) {
				$this->urls[] = $url;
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

	private function repository(): WorkspaceRepository {
		return new WorkspaceRepository( new Client( 'https://mail.example.com', 'secret-key' ), 'ws_1' );
	}

	public function test_it_reads_the_label_map_from_the_workspace_envelope(): void {
		$this->fakeResponse(
			200,
			'{"workspace":{"settings":{"custom_field_labels":{"custom_string_1":"Company","custom_string_3":"Plan"}}}}'
		);

		$this->assertSame(
			array( 'custom_string_1' => 'Company', 'custom_string_3' => 'Plan' ),
			$this->repository()->customFieldLabels()
		);
	}

	public function test_it_asks_for_the_workspace_by_the_id_parameter(): void {
		$this->fakeResponse( 200, '{"workspace":{"settings":{"custom_field_labels":{}}}}' );

		$this->repository()->customFieldLabels();

		$this->assertStringContainsString( '/api/workspaces.get', $this->urls[0] );
		$this->assertStringContainsString( 'id=ws_1', $this->urls[0] );
	}

	public function test_labels_for_unsupported_slot_families_are_discarded(): void {
		$this->fakeResponse(
			200,
			'{"workspace":{"settings":{"custom_field_labels":{"custom_string_1":"Company","custom_number_1":"Score","custom_json_2":"Blob"}}}}'
		);

		$this->assertSame(
			array( 'custom_string_1' => 'Company' ),
			$this->repository()->customFieldLabels()
		);
	}

	public function test_a_missing_settings_key_yields_an_empty_map(): void {
		$this->fakeResponse( 200, '{"workspace":{}}' );

		$this->assertSame( array(), $this->repository()->customFieldLabels() );
	}

	public function test_a_non_map_label_value_yields_an_empty_map(): void {
		$this->fakeResponse( 200, '{"workspace":{"settings":{"custom_field_labels":"nope"}}}' );

		$this->assertSame( array(), $this->repository()->customFieldLabels() );
	}

	public function test_blank_and_non_string_labels_are_discarded(): void {
		$this->fakeResponse(
			200,
			'{"workspace":{"settings":{"custom_field_labels":{"custom_string_1":"","custom_string_2":5,"custom_string_3":"Plan"}}}}'
		);

		$this->assertSame( array( 'custom_string_3' => 'Plan' ), $this->repository()->customFieldLabels() );
	}

	public function test_an_unauthorised_response_is_returned_as_an_error(): void {
		$this->fakeResponse( 401, '{"error":"nope"}' );

		$result = $this->repository()->customFieldLabels();

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_unauthorized', $result->get_error_code() );
	}

	public function test_a_missing_route_is_returned_as_an_error(): void {
		$this->fakeResponse( 404, '' );

		$this->assertWPError( $this->repository()->customFieldLabels() );
	}
}
