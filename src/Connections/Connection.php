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
	 * @param array<int, array<string, mixed>> $lists_cache
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $label,
		public readonly string $base_url,
		public readonly string $workspace_id,
		public readonly string $api_key,
		public readonly array $lists_cache = array(),
		public readonly int $cached_at = 0
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return array(
			'id'           => $this->id,
			'label'        => $this->label,
			'base_url'     => $this->base_url,
			'workspace_id' => $this->workspace_id,
			'api_key'      => $this->api_key,
			'lists_cache'  => $this->lists_cache,
			'cached_at'    => $this->cached_at,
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
			cached_at: (int) ( $data['cached_at'] ?? 0 )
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
			cached_at: $cached_at
		);
	}
}
