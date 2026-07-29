<?php
declare( strict_types=1 );

namespace Notifuse\WP\Subscribe;

/**
 * The five Notifuse custom string slots, and the rules for accepting values
 * into them.
 *
 * Notifuse contacts carry fixed slots, not arbitrary named fields:
 * `custom_string_1` through `custom_string_5`, plus number, datetime and
 * JSON families this plugin deliberately does not support. See
 * `internal/domain/contact.go` upstream.
 */
class CustomFields {

	public const SLOTS = array(
		'custom_string_1',
		'custom_string_2',
		'custom_string_3',
		'custom_string_4',
		'custom_string_5',
	);

	/**
	 * Upstream stores these as Postgres VARCHAR(255), which raises an error
	 * on overflow rather than truncating the way MySQL does in non-strict
	 * mode. A long paste would otherwise become a failed signup, so values
	 * are capped here -- in characters, which is what VARCHAR counts.
	 */
	public const MAX_LENGTH = 255;

	public static function isSlot( string $name ): bool {
		return in_array( $name, self::SLOTS, true );
	}

	/**
	 * Reduce posted values to the slots the block actually declared.
	 *
	 * Iterates $allowed rather than $posted on purpose. The submit endpoint
	 * is unauthenticated, so $posted is attacker-controlled; driving the
	 * loop from the verified allowlist means a key that was never signed
	 * cannot reach the output no matter what arrives.
	 *
	 * @param array<string, mixed> $posted  Raw submitted values.
	 * @param array<string, bool>  $allowed Verified slot => required map.
	 * @return array<string, string>
	 */
	public static function filter( array $posted, array $allowed ): array {
		$accepted = array();

		foreach ( $allowed as $slot => $required ) {
			if ( ! isset( $posted[ $slot ] ) || ! is_scalar( $posted[ $slot ] ) ) {
				continue;
			}

			$value = trim( (string) $posted[ $slot ] );

			if ( '' === $value ) {
				continue;
			}

			$accepted[ $slot ] = mb_substr( $value, 0, self::MAX_LENGTH );
		}

		return $accepted;
	}

	/**
	 * Slots the block marked required that carry no accepted value.
	 *
	 * @param array<string, bool>   $allowed  Verified slot => required map.
	 * @param array<string, string> $accepted Output of filter().
	 * @return array<int, string>
	 */
	public static function missingRequired( array $allowed, array $accepted ): array {
		$missing = array();

		foreach ( $allowed as $slot => $required ) {
			if ( $required && ! isset( $accepted[ $slot ] ) ) {
				$missing[] = $slot;
			}
		}

		return $missing;
	}
}
