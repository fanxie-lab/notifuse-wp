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
					$this->resolver->resolve( true, $is_public, $double_optin )
				);
			}
		}
	}

	public function test_public_list_with_double_optin_is_pending(): void {
		$this->assertSame(
			OutcomeResolver::OUTCOME_PENDING,
			$this->resolver->resolve( false, true, true )
		);
	}

	public function test_public_list_without_double_optin_is_active(): void {
		$this->assertSame(
			OutcomeResolver::OUTCOME_ACTIVE,
			$this->resolver->resolve( false, true, false )
		);
	}

	public function test_private_list_is_active_even_when_double_optin_is_enabled(): void {
		// The authenticated endpoint always bypasses confirmation.
		$this->assertSame(
			OutcomeResolver::OUTCOME_ACTIVE,
			$this->resolver->resolve( false, false, true )
		);
	}

	public function test_private_list_without_double_optin_is_active(): void {
		$this->assertSame(
			OutcomeResolver::OUTCOME_ACTIVE,
			$this->resolver->resolve( false, false, false )
		);
	}

	public function test_confirmation_is_bypassed_only_for_private_double_optin_lists(): void {
		$this->assertTrue( $this->resolver->bypassesConfirmation( false, true ) );

		$this->assertFalse( $this->resolver->bypassesConfirmation( true, true ) );
		$this->assertFalse( $this->resolver->bypassesConfirmation( false, false ) );
		$this->assertFalse( $this->resolver->bypassesConfirmation( true, false ) );
	}
}
