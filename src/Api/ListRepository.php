<?php
declare( strict_types=1 );

namespace Notifuse\WP\Api;

use WP_Error;

/**
 * Reads lists from a Notifuse workspace.
 *
 * `/api/lists.list` is a real route but is absent from the published
 * OpenAPI spec, so it carries no cross-version guarantee. Callers must
 * treat a WP_Error here as "fall back to manual list entry", never as a
 * fatal condition.
 */
class ListRepository {

	public const PATH = '/api/lists.list';

	/** @var array<int, ListDefinition>|\WP_Error|null */
	private array|\WP_Error|null $cache = null;

	public function __construct(
		private Client $client,
		private string $workspace_id
	) {}

	/**
	 * @return array<int, ListDefinition>|WP_Error
	 */
	public function fetchAll(): array|WP_Error {
		if ( null !== $this->cache ) {
			return $this->cache;
		}

		return $this->cache = $this->fetchFromApi();
	}

	/**
	 * @return array<int, ListDefinition>|WP_Error
	 */
	private function fetchFromApi(): array|WP_Error {
		$response = $this->client->get( self::PATH, array( 'workspace_id' => $this->workspace_id ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$rows = $response['lists'] ?? $response;

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$lists = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || '' === (string) ( $row['id'] ?? '' ) ) {
				continue;
			}
			$lists[] = ListDefinition::fromArray( $row );
		}

		return $lists;
	}

	/**
	 * Whether this instance exposes list discovery at all.
	 */
	public function supportsDiscovery(): bool {
		return ! is_wp_error( $this->fetchAll() );
	}
}
