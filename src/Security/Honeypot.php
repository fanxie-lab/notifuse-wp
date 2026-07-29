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

		$now     = $now ?? time();
		$elapsed = $now - $rendered_at;

		// The timestamp is stamped by the visitor's browser so that it survives
		// full-page caching, which means an ordinary fast clock puts it in the
		// future. We cannot measure dwell time in that case, so fail OPEN rather
		// than turn a real person away — the honeypot field and the per-IP rate
		// limiter still apply. The time-trap was never a barrier against a
		// determined bot, since this value is forgeable in either direction.
		if ( $elapsed < 0 ) {
			return false;
		}

		return $elapsed < self::MIN_SECONDS;
	}
}
