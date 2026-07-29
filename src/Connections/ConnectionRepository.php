<?php
declare( strict_types=1 );

namespace Notifuse\WP\Connections;

/**
 * Persists connections in a single option, keyed by connection id.
 *
 * The API key is the only encrypted field; everything else stays readable
 * so the settings screen can render without decrypting secrets.
 */
class ConnectionRepository {

	public const OPTION = 'notifuse_connections';

	public function __construct( private Encryption $encryption ) {}

	/**
	 * @return array<string, Connection>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$connections = array();
		foreach ( $stored as $id => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			try {
				$row['api_key'] = $this->encryption->decrypt( (string) ( $row['api_key'] ?? '' ) ) ?? '';
			} catch ( \RuntimeException ) {
				// Unusable site salts. Surface this in the UI via
				// Encryption::isAvailable() rather than fataling every
				// admin screen that lists connections.
				$row['api_key'] = '';
			}

			$connections[ (string) $id ] = Connection::fromArray( $row );
		}

		return $connections;
	}

	public function find( string $id ): ?Connection {
		return $this->all()[ $id ] ?? null;
	}

	public function save( Connection $connection ): Connection {
		$normalized = new Connection(
			id: '' !== $connection->id ? $connection->id : $this->generateId(),
			label: $connection->label,
			base_url: untrailingslashit( $connection->base_url ),
			workspace_id: $connection->workspace_id,
			api_key: $connection->api_key,
			lists_cache: $connection->lists_cache,
			cached_at: $connection->cached_at,
			custom_field_labels: $connection->custom_field_labels
		);

		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$row            = $normalized->toArray();
		$row['api_key'] = $this->encryption->encrypt( $normalized->api_key );

		$stored[ $normalized->id ] = $row;
		update_option( self::OPTION, $stored, false );

		return $normalized;
	}

	public function delete( string $id ): bool {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) || ! isset( $stored[ $id ] ) ) {
			return false;
		}

		unset( $stored[ $id ] );
		update_option( self::OPTION, $stored, false );

		return true;
	}

	public function generateId(): string {
		return 'conn_' . substr( bin2hex( random_bytes( 8 ) ), 0, 12 );
	}
}
