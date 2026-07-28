<?php
declare( strict_types=1 );

namespace Notifuse\WP\Api;

/**
 * A Notifuse list, reduced to the fields that drive plugin behaviour.
 *
 * `is_public` selects the subscribe endpoint; `is_double_optin` decides
 * whether a new contact lands as pending or active.
 */
class ListDefinition {

	public function __construct(
		public readonly string $id,
		public readonly string $name,
		public readonly bool $is_public,
		public readonly bool $is_double_optin
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return array(
			'id'              => $this->id,
			'name'            => $this->name,
			'is_public'       => $this->is_public,
			'is_double_optin' => $this->is_double_optin,
		);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray( array $data ): self {
		return new self(
			id: (string) ( $data['id'] ?? '' ),
			name: (string) ( $data['name'] ?? '' ),
			is_public: (bool) ( $data['is_public'] ?? false ),
			is_double_optin: (bool) ( $data['is_double_optin'] ?? false )
		);
	}
}
