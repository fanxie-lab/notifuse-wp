<?php
declare( strict_types=1 );

namespace Notifuse\WP\Security;

/**
 * Two cheap bot signals: a field humans never see, and a timestamp
 * proving the form was on screen long enough to be filled in by hand.
 */
class Honeypot {

	public const FIELD           = 'notifuse_hp';
	public const TIMESTAMP_FIELD = 'notifuse_ts';
	public const MIN_SECONDS     = 2;

	/**
	 * @param array<string, mixed> $payload
	 */
	public function isBot( array $payload, ?int $now = null ): bool {
		if ( '' !== trim( (string) ( $payload[ self::FIELD ] ?? '' ) ) ) {
			return true;
		}

		$rendered_at = (int) ( $payload[ self::TIMESTAMP_FIELD ] ?? 0 );

		if ( $rendered_at <= 0 ) {
			return true;
		}

		$now = $now ?? time();

		// A timestamp from the future means it was tampered with.
		if ( $rendered_at > $now ) {
			return true;
		}

		return ( $now - $rendered_at ) < self::MIN_SECONDS;
	}
}
