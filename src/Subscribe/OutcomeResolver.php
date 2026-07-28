<?php
declare( strict_types=1 );

namespace Notifuse\WP\Subscribe;

/**
 * Decides which endpoint to call and what the visitor will be told.
 *
 * Both answers are derivable from the list's flags before the request is
 * made, so the form never needs a read-back round trip to know whether a
 * confirmation email is on its way.
 */
class OutcomeResolver {

	public const OUTCOME_ALREADY = 'already';
	public const OUTCOME_PENDING = 'pending';
	public const OUTCOME_ACTIVE  = 'active';
	public const OUTCOME_ERROR   = 'error';

	public const ENDPOINT_PUBLIC        = 'public';
	public const ENDPOINT_AUTHENTICATED = 'authenticated';

	/**
	 * Public lists go through the unauthenticated endpoint so that
	 * Notifuse's own double opt-in handling stays in force.
	 */
	public function endpointFor( bool $is_public ): string {
		return $is_public ? self::ENDPOINT_PUBLIC : self::ENDPOINT_AUTHENTICATED;
	}

	public function resolve( bool $already_known, bool $is_public, bool $is_double_optin ): string {
		if ( $already_known ) {
			return self::OUTCOME_ALREADY;
		}

		if ( $is_public && $is_double_optin ) {
			return self::OUTCOME_PENDING;
		}

		return self::OUTCOME_ACTIVE;
	}

	/**
	 * True when a list asks for double opt-in but will not get it, because
	 * private lists can only be reached through the authenticated endpoint.
	 * The editor surfaces this so the choice is visible, not silent.
	 */
	public function bypassesConfirmation( bool $is_public, bool $is_double_optin ): bool {
		return ! $is_public && $is_double_optin;
	}
}
