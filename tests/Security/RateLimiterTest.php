<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Security;

use Notifuse\WP\Security\RateLimiter;
use WP_UnitTestCase;

class RateLimiterTest extends WP_UnitTestCase {

	public function test_a_fresh_key_is_not_limited(): void {
		$this->assertFalse( ( new RateLimiter() )->tooManyAttempts( 'ip:1.2.3.4' ) );
	}

	public function test_the_limit_trips_only_after_it_is_exceeded(): void {
		$limiter = new RateLimiter( 3, 300 );

		foreach ( range( 1, 3 ) as $ignored ) {
			$this->assertFalse( $limiter->tooManyAttempts( 'ip:1.2.3.4' ) );
			$limiter->hit( 'ip:1.2.3.4' );
		}

		$this->assertTrue( $limiter->tooManyAttempts( 'ip:1.2.3.4' ) );
	}

	public function test_keys_are_tracked_independently(): void {
		$limiter = new RateLimiter( 1, 300 );

		$limiter->hit( 'ip:1.1.1.1' );

		$this->assertTrue( $limiter->tooManyAttempts( 'ip:1.1.1.1' ) );
		$this->assertFalse( $limiter->tooManyAttempts( 'ip:2.2.2.2' ) );
	}

	public function test_clear_resets_the_counter(): void {
		$limiter = new RateLimiter( 1, 300 );

		$limiter->hit( 'ip:1.1.1.1' );
		$limiter->clear( 'ip:1.1.1.1' );

		$this->assertFalse( $limiter->tooManyAttempts( 'ip:1.1.1.1' ) );
	}
}
