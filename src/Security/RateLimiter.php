<?php
declare( strict_types=1 );

namespace Notifuse\WP\Security;

/**
 * Transient-backed fixed-window counter.
 *
 * Deliberately coarse: it exists to blunt automated floods, not to be a
 * precise quota system.
 */
class RateLimiter {

	private const PREFIX = 'notifuse_rl_';

	public function __construct(
		private int $limit = 5,
		private int $window = 300
	) {}

	public function tooManyAttempts( string $key ): bool {
		return $this->attempts( $key ) >= $this->limit;
	}

	public function hit( string $key ): void {
		set_transient( $this->transientKey( $key ), $this->attempts( $key ) + 1, $this->window );
	}

	public function clear( string $key ): void {
		delete_transient( $this->transientKey( $key ) );
	}

	private function attempts( string $key ): int {
		return (int) get_transient( $this->transientKey( $key ) );
	}

	private function transientKey( string $key ): string {
		return self::PREFIX . md5( $key );
	}
}
