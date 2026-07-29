<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Subscribe;

use Notifuse\WP\Subscribe\OutcomeResolver;
use WP_UnitTestCase;

class OutcomeResolverTest extends WP_UnitTestCase {

	private OutcomeResolver $resolver;

	public function set_up(): void {
		parent::set_up();
		$this->resolver = new OutcomeResolver();
	}

	public function test_public_lists_use_the_unauthenticated_endpoint(): void {
		$this->assertSame( OutcomeResolver::ENDPOINT_PUBLIC, $this->resolver->endpointFor( true ) );
	}

	public function test_private_lists_use_the_authenticated_endpoint(): void {
		$this->assertSame( OutcomeResolver::ENDPOINT_AUTHENTICATED, $this->resolver->endpointFor( false ) );
	}

	public function test_a_known_local_signup_reports_already_regardless_of_flags(): void {
		foreach ( array( true, false ) as $is_public ) {
			foreach ( array( true, false ) as $double_optin ) {
				$this->assertSame(
					OutcomeResolver::OUTCOME_ALREADY,
					$this->resolver->resolve( 'active', $is_public, $double_optin )
				);
			}
		}
	}

	public function test_public_list_with_double_optin_is_pending(): void {
		$this->assertSame(
			OutcomeResolver::OUTCOME_PENDING,
			$this->resolver->resolve( null, true, true )
		);
	}

	public function test_public_list_without_double_optin_is_active(): void {
		$this->assertSame(
			OutcomeResolver::OUTCOME_ACTIVE,
			$this->resolver->resolve( null, true, false )
		);
	}

	public function test_private_list_is_active_even_when_double_optin_is_enabled(): void {
		// The authenticated endpoint always bypasses confirmation.
		$this->assertSame(
			OutcomeResolver::OUTCOME_ACTIVE,
			$this->resolver->resolve( null, false, true )
		);
	}

	public function test_private_list_without_double_optin_is_active(): void {
		$this->assertSame(
			OutcomeResolver::OUTCOME_ACTIVE,
			$this->resolver->resolve( null, false, false )
		);
	}

	public function test_confirmation_is_bypassed_only_for_private_double_optin_lists(): void {
		$this->assertTrue( $this->resolver->bypassesConfirmation( false, true ) );

		$this->assertFalse( $this->resolver->bypassesConfirmation( true, true ) );
		$this->assertFalse( $this->resolver->bypassesConfirmation( false, false ) );
		$this->assertFalse( $this->resolver->bypassesConfirmation( true, false ) );
	}

	public function test_a_pending_contact_resubmitting_is_told_to_check_their_inbox(): void {
		$this->assertSame(
			OutcomeResolver::OUTCOME_PENDING,
			$this->resolver->resolve( 'pending', true, true )
		);
	}

	public function test_an_active_contact_resubmitting_is_told_they_are_already_subscribed(): void {
		$this->assertSame(
			OutcomeResolver::OUTCOME_ALREADY,
			$this->resolver->resolve( 'active', true, true )
		);
	}

	public function test_an_unsubscribed_contact_resubscribing_gets_double_optin(): void {
		$this->assertSame(
			OutcomeResolver::OUTCOME_PENDING,
			$this->resolver->resolve( 'unsubscribed', true, true )
		);
	}

	public function test_bounced_and_complained_contacts_are_not_promised_an_email(): void {
		$this->assertSame( OutcomeResolver::OUTCOME_ALREADY, $this->resolver->resolve( 'bounced', true, true ) );
		$this->assertSame( OutcomeResolver::OUTCOME_ALREADY, $this->resolver->resolve( 'complained', true, true ) );
	}

	public function test_an_unknown_status_falls_through_to_the_list_flags(): void {
		$this->assertSame( OutcomeResolver::OUTCOME_PENDING, $this->resolver->resolve( null, true, true ) );
		$this->assertSame( OutcomeResolver::OUTCOME_ACTIVE, $this->resolver->resolve( null, true, false ) );
	}
}
