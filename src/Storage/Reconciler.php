<?php
declare( strict_types=1 );

namespace Notifuse\WP\Storage;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;

/**
 * Pulls current subscription statuses from Notifuse into the local table.
 *
 * Polling rather than webhooks is the v1 choice on purpose: a self-hosted
 * Notifuse on a private network often cannot reach the WordPress site, so
 * this path has to work regardless. Webhooks become an optimisation later.
 */
class Reconciler {

	public const PATH     = '/api/contacts.list';
	private const PER_PAGE = 100;

	/** @var callable(Connection): Client */
	private $client_factory;

	public function __construct(
		private ConnectionRepository $connections,
		private SignupTable $table,
		?callable $client_factory = null
	) {
		$this->client_factory = $client_factory
			?? static fn( Connection $c ): Client => new Client( $c->base_url, $c->api_key );
	}

	/**
	 * Pull one batch of statuses, up to $max_pages pages.
	 *
	 * `truncated` reports that the cap was hit with a live cursor still in
	 * hand, i.e. the list is longer than this run covered. Without it a
	 * 4,000-member list looks identical to a complete run: the caller is told
	 * "scanned 1000, updated N" and roughly 3,000 contacts silently keep a
	 * stale status. Spec section 9 asks for resumable; this is the honest
	 * half of it -- the caller can at least say so and be run again.
	 *
	 * @return array{scanned: int, updated: int, error: string, truncated: bool}
	 */
	public function reconcile( string $connection_id, string $list_id, int $max_pages = 10 ): array {
		$connection = $this->connections->find( $connection_id );

		if ( null === $connection ) {
			return array(
				'scanned'   => 0,
				'updated'   => 0,
				'error'     => __( 'Unknown connection.', 'notifuse-wp' ),
				'truncated' => false,
			);
		}

		/** @var Client $client */
		$client = ( $this->client_factory )( $connection );

		$scanned = 0;
		$updated = 0;
		$cursor  = '';

		for ( $page = 0; $page < $max_pages; $page++ ) {
			$query = array(
				'workspace_id'       => $connection->workspace_id,
				'list_id'            => $list_id,
				'limit'              => self::PER_PAGE,
				'with_contact_lists' => 'true',
			);

			if ( '' !== $cursor ) {
				$query['cursor'] = $cursor;
			}

			$response = $client->get( self::PATH, $query );

			if ( is_wp_error( $response ) ) {
				return array(
					'scanned'   => $scanned,
					'updated'   => $updated,
					'error'     => $response->get_error_message(),
					'truncated' => false,
				);
			}

			$contacts = is_array( $response['contacts'] ?? null ) ? $response['contacts'] : array();

			foreach ( $contacts as $contact ) {
				if ( ! is_array( $contact ) ) {
					continue;
				}

				++$scanned;

				$email  = (string) ( $contact['email'] ?? '' );
				$status = $this->statusForList( $contact, $list_id );

				if ( '' === $email || '' === $status ) {
					continue;
				}

				if ( $this->applyStatus( $connection->id, $list_id, $email, $status ) ) {
					++$updated;
				}
			}

			$cursor = (string) ( $response['next_cursor'] ?? '' );

			if ( '' === $cursor ) {
				break;
			}
		}

		return array(
			'scanned'   => $scanned,
			'updated'   => $updated,
			'error'     => '',
			// A cursor still in hand after the last permitted page means the
			// loop stopped early, not that the list ran out.
			'truncated' => '' !== $cursor,
		);
	}

	/**
	 * @param array<string, mixed> $contact
	 */
	private function statusForList( array $contact, string $list_id ): string {
		$memberships = is_array( $contact['contact_lists'] ?? null ) ? $contact['contact_lists'] : array();

		foreach ( $memberships as $membership ) {
			if ( is_array( $membership ) && (string) ( $membership['list_id'] ?? '' ) === $list_id ) {
				return (string) ( $membership['status'] ?? '' );
			}
		}

		return '';
	}

	/**
	 * @return bool True when the stored status actually changed.
	 */
	private function applyStatus( string $connection_id, string $list_id, string $email, string $status ): bool {
		$row = $this->table->findByEmail( $connection_id, $list_id, $email );

		if ( null === $row || (string) $row['status'] === $status ) {
			return false;
		}

		return $this->table->updateStatus( (int) $row['id'], $status );
	}
}
