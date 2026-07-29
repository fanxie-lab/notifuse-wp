<?php
declare( strict_types=1 );

namespace Notifuse\WP\Subscribe;

/**
 * Binds a block's custom field configuration to the form that carries it.
 *
 * The submit endpoint is deliberately unauthenticated (see the v1 spec,
 * section 7: a nonce is neither available on a full-page-cached response
 * nor a real barrier). That is fine while the only writable data is an
 * email on a list the site already configured; it is not fine once a
 * request can write contact attributes. So the block signs the slots it
 * declares, and the server accepts nothing else.
 *
 * What this guarantees, precisely: an attacker cannot write into a slot
 * that no block on this site exposes. It does NOT stop garbage arriving in
 * a slot a real form does expose -- nothing can, it is an open form. The
 * honeypot, time-trap and rate limiter remain the only defence there.
 *
 * The signature covers the block's configuration, never the visitor, so it
 * is byte-identical for every visitor and survives full-page caching. This
 * is the same constraint that shaped view.js's timestamp handling.
 */
class FieldSignature {

	public const FIELDS_INPUT    = 'notifuse_fields';
	public const SIGNATURE_INPUT = 'notifuse_sig';

	/**
	 * Five entries serialise to roughly 170 bytes. The cap exists so a
	 * multi-megabyte body cannot be pushed through hash_hmac() before it is
	 * rejected.
	 */
	public const MAX_DOCUMENT_BYTES = 512;

	/**
	 * Salt material backing the key. Injectable so tests can prove that a
	 * foreign key fails to verify; defaults to the site's wp-config salts,
	 * matching Connections\Encryption.
	 */
	public function __construct( private ?string $key_material = null ) {}

	/**
	 * Canonical JSON for a block's custom field configuration.
	 *
	 * Sorted by slot so that reordering the editor's attribute array cannot
	 * change the bytes, which would invalidate every cached page carrying
	 * the block. Labels are excluded: they are display-only, and keeping
	 * them out of the signed document means no author-controlled text has
	 * to be echoed back to justify a verification failure.
	 *
	 * @param array<int, array{slot?: string, label?: string, required?: bool}> $fields
	 */
	public function document( array $fields ): string {
		$entries = array();

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$slot = (string) ( $field['slot'] ?? '' );

			if ( ! CustomFields::isSlot( $slot ) || isset( $entries[ $slot ] ) ) {
				continue;
			}

			$entries[ $slot ] = ! empty( $field['required'] );
		}

		ksort( $entries );

		$document = array();
		foreach ( $entries as $slot => $required ) {
			$document[] = array( 's' => $slot, 'r' => $required );
		}

		return (string) wp_json_encode( $document );
	}

	/**
	 * Empty when the site's key material is unusable, so an unsigned-looking
	 * document cannot be produced from a fixed, publicly-derivable key. See
	 * key()'s docblock for why this fails closed instead of throwing.
	 */
	public function sign( string $document ): string {
		if ( ! $this->hasUsableMaterial() ) {
			return '';
		}

		return hash_hmac( 'sha256', $document, $this->key() );
	}

	/**
	 * @return array<string, bool>|null Slot => required, or null when the
	 *                                  document cannot be trusted.
	 */
	public function verify( string $document, string $signature ): ?array {
		if ( '' === $signature || strlen( $document ) > self::MAX_DOCUMENT_BYTES ) {
			return null;
		}

		if ( ! $this->hasUsableMaterial() ) {
			return null;
		}

		if ( ! hash_equals( $this->sign( $document ), $signature ) ) {
			return null;
		}

		$decoded = json_decode( $document, true );

		if ( ! is_array( $decoded ) ) {
			return null;
		}

		$allowed = array();
		foreach ( $decoded as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$slot = (string) ( $entry['s'] ?? '' );

			if ( ! CustomFields::isSlot( $slot ) ) {
				continue;
			}

			$allowed[ $slot ] = ! empty( $entry['r'] );
		}

		return $allowed;
	}

	private function material(): string {
		if ( null !== $this->key_material ) {
			return $this->key_material;
		}

		return ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' )
			. ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' );
	}

	/**
	 * Whether the site has usable salts, mirroring
	 * Connections\Encryption::isAvailable(). Unusable salts are not a
	 * theoretical case here: ConnectionRepository::all() catches
	 * Encryption's RuntimeException and substitutes an empty api_key
	 * without dropping the connection row, and render.php gates only on
	 * connectionId/listId, never on salt availability. So a site whose
	 * salts become unusable after a connection was saved -- wp-config
	 * regenerated, restored into a new environment, secrets rotated --
	 * keeps rendering forms.
	 */
	private function hasUsableMaterial(): bool {
		$material = trim( $this->material() );

		if ( '' === $material ) {
			return false;
		}

		// WordPress ships wp-config-sample.php with this placeholder.
		return ! str_contains( $material, 'put your unique phrase here' );
	}

	/**
	 * Unlike Encryption::key(), this deliberately does not throw when the
	 * salts are unusable -- it runs inside render.php, where an exception
	 * would white-screen the page. Instead it fails closed: sign() and
	 * verify() check hasUsableMaterial() before this is ever called, so an
	 * unusable key never produces or accepts a signature. That is the same
	 * degradation the design already specifies for a bad signature --
	 * custom fields silently drop, the signup itself still works -- rather
	 * than falling back to a fixed, publicly-derivable key that would let
	 * anyone forge the allowlist this class exists to enforce.
	 */
	private function key(): string {
		return hash( 'sha256', 'notifuse-custom-fields|' . $this->material(), true );
	}
}
