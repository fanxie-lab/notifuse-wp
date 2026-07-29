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
 * A slot is configured one of two ways, and the guarantee differs sharply
 * between them:
 *
 * - **Preset** (`v` present). The author fixed the value in the editor; no
 *   input is rendered and the visitor never sees it. The value travels
 *   inside the signed document, so the server reads it from there and never
 *   from the request body. It is therefore not tamperable at all: altering
 *   it invalidates the signature, and there is no unsigned copy to attack.
 * - **Visitor-supplied** (`r` present, no `v`). The document authorises the
 *   slot but says nothing about its contents. An attacker cannot write into
 *   a slot no block on this site exposes, but nothing stops garbage in a
 *   slot a real form does expose -- it is an open form. The honeypot,
 *   time-trap and rate limiter remain the only defence there.
 *
 * The signature covers the block's configuration, never the visitor, so it
 * is byte-identical for every visitor and survives full-page caching. This
 * is the same constraint that shaped view.js's timestamp handling.
 *
 * A document written before preset values existed carries only `s`/`r`
 * pairs. It still verifies, and every slot in it reads back as
 * visitor-supplied -- so pages cached across the upgrade keep working.
 */
class FieldSignature {

	public const FIELDS_INPUT    = 'notifuse_fields';
	public const SIGNATURE_INPUT = 'notifuse_sig';

	/**
	 * Five visitor-supplied entries serialise to roughly 170 bytes; five
	 * preset entries at the full CustomFields::MAX_LENGTH carry their values
	 * too, so about 1.5 KB. The cap exists so a multi-megabyte body cannot be
	 * pushed through hash_hmac() before it is rejected.
	 */
	public const MAX_DOCUMENT_BYTES = 2048;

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
	 * A preset entry carries its value as `v` and omits `r`: nothing about it
	 * is visitor-facing, so required-ness is meaningless. Values are capped at
	 * CustomFields::MAX_LENGTH here, because the upstream column is
	 * VARCHAR(255) and a longer value would be rejected at submit time on
	 * every single submission rather than caught once by the author.
	 *
	 * @param array<int, array{slot?: string, label?: string, required?: bool, preset?: bool, value?: string}> $fields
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

			if ( empty( $field['preset'] ) ) {
				$entries[ $slot ] = array( 's' => $slot, 'r' => ! empty( $field['required'] ) );
				continue;
			}

			$value = mb_substr( trim( (string) ( $field['value'] ?? '' ) ), 0, CustomFields::MAX_LENGTH );

			// A preset slot with nothing in it would send an empty string to
			// Notifuse on every submission, overwriting whatever the contact
			// already had. Dropping it is the safer reading of "not filled in".
			if ( '' === $value ) {
				continue;
			}

			$entries[ $slot ] = array( 's' => $slot, 'v' => $value );
		}

		ksort( $entries );

		return (string) wp_json_encode( array_values( $entries ) );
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
	 * @return array<string, array{required: bool, value: ?string}>|null
	 *         Slot => spec, or null when the document cannot be trusted. A
	 *         non-null `value` means the slot is preset: the caller must use
	 *         that value and must not read the slot from the request body.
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

			// A `v` that is not a string is a malformed document, not a preset
			// worth salvaging -- fall back to visitor-supplied rather than
			// casting an array to "Array" and sending that to Notifuse.
			$value = isset( $entry['v'] ) && is_string( $entry['v'] ) ? $entry['v'] : null;

			$allowed[ $slot ] = array(
				'required' => null === $value && ! empty( $entry['r'] ),
				'value'    => $value,
			);
		}

		return $allowed;
	}

	/**
	 * Split a verified document into preset values and visitor-writable slots.
	 *
	 * Preset values are returned separately precisely so a caller cannot
	 * accidentally route them through request-body filtering: they came from
	 * inside the signature and are already trustworthy, and the slots they
	 * occupy must not appear in the visitor allowlist at all.
	 *
	 * @param array<string, array{required: bool, value: ?string}> $allowed
	 * @return array{preset: array<string, string>, visitor: array<string, bool>}
	 */
	public static function split( array $allowed ): array {
		$preset  = array();
		$visitor = array();

		foreach ( $allowed as $slot => $spec ) {
			if ( is_string( $spec['value'] ?? null ) ) {
				$preset[ $slot ] = $spec['value'];
				continue;
			}

			$visitor[ $slot ] = ! empty( $spec['required'] );
		}

		return array( 'preset' => $preset, 'visitor' => $visitor );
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
