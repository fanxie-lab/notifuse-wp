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

	public function sign( string $document ): string {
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
	 * Unlike Encryption::key(), this deliberately does not throw when the
	 * salts are unusable. It runs inside render.php, where an exception
	 * would white-screen the page. The degraded case is unreachable in
	 * practice: Encryption throws first, so a site without salts cannot
	 * store an API key, cannot hold a connection, and renders no form.
	 */
	private function key(): string {
		return hash( 'sha256', 'notifuse-custom-fields|' . $this->material(), true );
	}
}
