<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Connections;

use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use WP_UnitTestCase;

class ConnectionRepositoryTest extends WP_UnitTestCase {

	private ConnectionRepository $repo;

	public function set_up(): void {
		parent::set_up();
		delete_option( 'notifuse_connections' );
		$this->repo = new ConnectionRepository( new Encryption() );
	}

	private function make( string $label = 'Production' ): Connection {
		return new Connection(
			id: $this->repo->generateId(),
			label: $label,
			base_url: 'https://mail.example.com',
			workspace_id: 'ws_abc',
			api_key: 'nf_secret_key'
		);
	}

	public function test_all_is_empty_initially(): void {
		$this->assertSame( array(), $this->repo->all() );
	}

	public function test_save_then_find_returns_the_connection(): void {
		$saved = $this->repo->save( $this->make() );
		$found = $this->repo->find( $saved->id );

		$this->assertNotNull( $found );
		$this->assertSame( 'Production', $found->label );
		$this->assertSame( 'nf_secret_key', $found->api_key );
		$this->assertSame( 'ws_abc', $found->workspace_id );
	}

	public function test_api_key_is_not_stored_in_plaintext(): void {
		$this->repo->save( $this->make() );

		$raw = get_option( 'notifuse_connections' );
		$this->assertStringNotContainsString( 'nf_secret_key', wp_json_encode( $raw ) );
	}

	public function test_saving_an_existing_id_updates_rather_than_duplicates(): void {
		$saved = $this->repo->save( $this->make() );

		$this->repo->save(
			new Connection(
				id: $saved->id,
				label: 'Renamed',
				base_url: $saved->base_url,
				workspace_id: $saved->workspace_id,
				api_key: $saved->api_key
			)
		);

		$this->assertCount( 1, $this->repo->all() );
		$this->assertSame( 'Renamed', $this->repo->find( $saved->id )->label );
	}

	public function test_trailing_slash_is_stripped_from_base_url(): void {
		$saved = $this->repo->save(
			new Connection(
				id: $this->repo->generateId(),
				label: 'Trailing',
				base_url: 'https://mail.example.com/',
				workspace_id: 'ws_abc',
				api_key: 'k'
			)
		);

		$this->assertSame( 'https://mail.example.com', $this->repo->find( $saved->id )->base_url );
	}

	public function test_find_returns_null_for_unknown_id(): void {
		$this->assertNull( $this->repo->find( 'conn_nope' ) );
	}

	public function test_delete_removes_only_the_named_connection(): void {
		$a = $this->repo->save( $this->make( 'A' ) );
		$b = $this->repo->save( $this->make( 'B' ) );

		$this->assertTrue( $this->repo->delete( $a->id ) );
		$this->assertCount( 1, $this->repo->all() );
		$this->assertSame( 'B', $this->repo->find( $b->id )->label );
	}

	public function test_delete_returns_false_for_unknown_id(): void {
		$this->assertFalse( $this->repo->delete( 'conn_nope' ) );
	}

	public function test_generated_ids_are_unique_and_prefixed(): void {
		$a = $this->repo->generateId();
		$b = $this->repo->generateId();

		$this->assertNotSame( $a, $b );
		$this->assertStringStartsWith( 'conn_', $a );
	}

	public function test_undecryptable_key_yields_an_empty_key_not_a_fatal(): void {
		$saved = $this->repo->save( $this->make() );

		$raw = get_option( 'notifuse_connections' );
		$raw[ $saved->id ]['api_key'] = 'corrupted!!';
		update_option( 'notifuse_connections', $raw );

		$this->assertSame( '', $this->repo->find( $saved->id )->api_key );
	}

	public function test_unusable_salts_yield_an_empty_key_rather_than_a_fatal(): void {
		// Real ciphertext from a WORKING Encryption, so decrypt() gets past its
		// length guard and actually reaches key() — which then throws because
		// the reading instance has unusable salts.
		$ciphertext = ( new Encryption( 'a-valid-salt-string-for-this-test' ) )->encrypt( 'nf_live_secret' );

		update_option(
			'notifuse_connections',
			array(
				'conn_x' => array(
					'id'           => 'conn_x',
					'label'        => 'Broken',
					'base_url'     => 'https://mail.example.com',
					'workspace_id' => 'ws_1',
					'api_key'      => $ciphertext,
				),
			)
		);

		$repo = new ConnectionRepository( new Encryption( '' ) );

		$this->assertSame( '', $repo->find( 'conn_x' )->api_key );
	}

	public function test_saving_with_a_blank_id_generates_one(): void {
		$saved = $this->repo->save(
			new Connection(
				id: '',
				label: 'Generated',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_abc',
				api_key: 'k'
			)
		);

		$this->assertStringStartsWith( 'conn_', $saved->id );
		$this->assertNotNull( $this->repo->find( $saved->id ) );
	}

	public function test_custom_field_labels_round_trip_through_storage(): void {
		$saved = $this->repo->save(
			new Connection(
				id: 'conn_labels',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				custom_field_labels: array( 'custom_string_1' => 'Company' )
			)
		);

		$this->assertSame(
			array( 'custom_string_1' => 'Company' ),
			$this->repo->find( $saved->id )->custom_field_labels
		);
	}

	public function test_a_connection_stored_before_labels_existed_still_loads(): void {
		update_option(
			ConnectionRepository::OPTION,
			array(
				'conn_old' => array(
					'id'           => 'conn_old',
					'label'        => 'Legacy',
					'base_url'     => 'https://mail.example.com',
					'workspace_id' => 'ws_1',
					'api_key'      => ( new Encryption() )->encrypt( 'secret-key' ),
					'lists_cache'  => array(),
					'cached_at'    => 0,
				),
			),
			false
		);

		$this->assertSame( array(), $this->repo->find( 'conn_old' )->custom_field_labels );
	}

	public function test_saving_preserves_labels_the_caller_passed_through(): void {
		$connection = $this->repo->save(
			new Connection(
				id: 'conn_keep',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				custom_field_labels: array( 'custom_string_2' => 'Referral' )
			)
		);

		$refreshed = $this->repo->save( $connection->withLists( array(), time() ) );

		$this->assertSame( array( 'custom_string_2' => 'Referral' ), $refreshed->custom_field_labels );
	}
}
