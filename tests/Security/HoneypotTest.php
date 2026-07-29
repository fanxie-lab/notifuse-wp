<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Security;

use Notifuse\WP\Security\Honeypot;
use WP_UnitTestCase;

class HoneypotTest extends WP_UnitTestCase {

	private Honeypot $honeypot;

	public function set_up(): void {
		parent::set_up();
		$this->honeypot = new Honeypot();
	}

	public function test_a_normal_submission_passes(): void {
		$this->assertFalse(
			$this->honeypot->isBot(
				array(
					Honeypot::FIELD           => '',
					Honeypot::TIMESTAMP_FIELD => 1000,
				),
				1010
			)
		);
	}

	public function test_a_filled_honeypot_field_is_rejected(): void {
		$this->assertTrue(
			$this->honeypot->isBot(
				array(
					Honeypot::FIELD           => 'http://spam.example',
					Honeypot::TIMESTAMP_FIELD => 1000,
				),
				1010
			)
		);
	}

	public function test_a_submission_faster_than_the_minimum_is_rejected(): void {
		$this->assertTrue(
			$this->honeypot->isBot(
				array(
					Honeypot::FIELD           => '',
					Honeypot::TIMESTAMP_FIELD => 1000,
				),
				1001
			)
		);
	}

	public function test_a_submission_exactly_at_the_threshold_passes(): void {
		$this->assertFalse(
			$this->honeypot->isBot(
				array(
					Honeypot::FIELD           => '',
					Honeypot::TIMESTAMP_FIELD => 1000,
				),
				1000 + Honeypot::MIN_SECONDS
			)
		);
	}

	public function test_a_missing_timestamp_is_rejected(): void {
		$this->assertTrue( $this->honeypot->isBot( array( Honeypot::FIELD => '' ), 1010 ) );
	}

	public function test_a_future_timestamp_is_rejected(): void {
		$this->assertTrue(
			$this->honeypot->isBot(
				array(
					Honeypot::FIELD           => '',
					Honeypot::TIMESTAMP_FIELD => 5000,
				),
				1000
			)
		);
	}
}
