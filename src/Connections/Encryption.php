<?php
declare( strict_types=1 );

namespace Notifuse\WP\Connections;

/**
 * Authenticated encryption for credentials at rest.
 *
 * The key derives from the site's wp-config salts. This defeats a casual
 * database dump; it does not defend against an attacker holding both the
 * database and the filesystem. Documented as such rather than overstated.
 */
class Encryption {

	public function __construct( private ?string $key_material = null ) {}

	public function encrypt( string $plaintext ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plaintext, $nonce, $this->key() );

		return base64_encode( $nonce . $cipher );
	}

	public function decrypt( string $stored ): ?string {
		$raw = base64_decode( $stored, true );

		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}

		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, $this->key() );

		return false === $plain ? null : $plain;
	}

	/**
	 * Salt material backing the key. Injectable so the unusable-salt path
	 * is testable; defaults to the site's wp-config salts.
	 */
	private function material(): string {
		if ( null !== $this->key_material ) {
			return $this->key_material;
		}

		return ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' )
			. ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' );
	}

	/**
	 * Whether the site has usable salts. Callers that can present a UI
	 * should check this before storing a credential.
	 */
	public function isAvailable(): bool {
		$material = trim( $this->material() );

		if ( '' === $material ) {
			return false;
		}

		// WordPress ships wp-config-sample.php with this placeholder.
		return ! str_contains( $material, 'put your unique phrase here' );
	}

	private function key(): string {
		if ( ! $this->isAvailable() ) {
			throw new \RuntimeException(
				'Notifuse: WordPress security salts (AUTH_KEY, SECURE_AUTH_SALT) are missing or still set to the default placeholder. Add unique salts to wp-config.php before storing Notifuse credentials.'
			);
		}

		return sodium_crypto_generichash( $this->material(), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
