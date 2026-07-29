<?php
declare( strict_types=1 );

namespace Notifuse\WP\Connections;

/**
 * A single Notifuse workspace binding.
 *
 * API keys are workspace-scoped with full workspace access, so one
 * connection is always exactly one workspace.
 */
class Connection {

	/**
	 * Marks a lists_cache entry as hand-entered rather than discovered.
	 *
	 * Carried in the raw cache array, which toArray()/fromArray() round-trip
	 * verbatim. ListDefinition::fromArray() reads only the four fields it
	 * knows about, so nothing downstream sees this key.
	 */
	public const MANUAL_KEY = 'manual';

	/**
	 * @param array<int, array<string, mixed>> $lists_cache
	 * @param array<string, string>            $custom_field_labels
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $label,
		public readonly string $base_url,
		public readonly string $workspace_id,
		public readonly string $api_key,
		public readonly array $lists_cache = array(),
		public readonly int $cached_at = 0,
		public readonly array $custom_field_labels = array()
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return array(
			'id'                  => $this->id,
			'label'               => $this->label,
			'base_url'            => $this->base_url,
			'workspace_id'        => $this->workspace_id,
			'api_key'             => $this->api_key,
			'lists_cache'         => $this->lists_cache,
			'cached_at'           => $this->cached_at,
			'custom_field_labels' => $this->custom_field_labels,
		);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray( array $data ): self {
		return new self(
			id: (string) ( $data['id'] ?? '' ),
			label: (string) ( $data['label'] ?? '' ),
			base_url: (string) ( $data['base_url'] ?? '' ),
			workspace_id: (string) ( $data['workspace_id'] ?? '' ),
			api_key: (string) ( $data['api_key'] ?? '' ),
			lists_cache: is_array( $data['lists_cache'] ?? null ) ? $data['lists_cache'] : array(),
			cached_at: (int) ( $data['cached_at'] ?? 0 ),
			custom_field_labels: is_array( $data['custom_field_labels'] ?? null ) ? $data['custom_field_labels'] : array()
		);
	}

	/**
	 * Copy with a refreshed list cache.
	 *
	 * @param array<int, array<string, mixed>> $lists
	 */
	public function withLists( array $lists, int $cached_at ): self {
		return new self(
			id: $this->id,
			label: $this->label,
			base_url: $this->base_url,
			workspace_id: $this->workspace_id,
			api_key: $this->api_key,
			lists_cache: $lists,
			cached_at: $cached_at,
			custom_field_labels: $this->custom_field_labels
		);
	}

	/**
	 * Copy with a refreshed custom field label map.
	 *
	 * Separate from withLists() because label discovery and list discovery
	 * fail independently: a Notifuse version without `workspaces.get` must
	 * still be able to refresh its lists, and vice versa.
	 *
	 * @param array<string, string> $labels
	 */
	public function withCustomFieldLabels( array $labels ): self {
		return new self(
			id: $this->id,
			label: $this->label,
			base_url: $this->base_url,
			workspace_id: $this->workspace_id,
			api_key: $this->api_key,
			lists_cache: $this->lists_cache,
			cached_at: $this->cached_at,
			custom_field_labels: $labels
		);
	}

	/**
	 * Copy with a refreshed list cache, keeping hand-entered lists alive.
	 *
	 * Manual entries exist precisely because discovery cannot see them — on a
	 * Notifuse version without /api/lists.list, or for a private or legacy
	 * list. Letting a successful discovery replace the whole cache would
	 * silently delete the entries the manual fallback was added to hold, and
	 * every later submission to one of those lists would land in
	 * SubscribeService's unknown-list branch.
	 *
	 * Discovery wins on an ID collision: it is the live truth from the server,
	 * so a list that later becomes visible upstream stops carrying whatever
	 * flags were guessed for it by hand.
	 *
	 * Every caller that refreshes from discovery must use this rather than
	 * withLists(), which is an unconditional replace.
	 *
	 * @param array<int, array<string, mixed>> $discovered Lists as returned by discovery.
	 */
	public function withDiscoveredLists( array $discovered, int $cached_at ): self {
		$discovered_ids = array_column( $discovered, 'id' );

		$preserved = array();
		foreach ( $this->lists_cache as $cached ) {
			if ( ! is_array( $cached ) || empty( $cached[ self::MANUAL_KEY ] ) ) {
				continue;
			}

			if ( ! in_array( (string) ( $cached['id'] ?? '' ), $discovered_ids, true ) ) {
				$preserved[] = $cached;
			}
		}

		return $this->withLists( array_merge( $discovered, $preserved ), $cached_at );
	}
}
