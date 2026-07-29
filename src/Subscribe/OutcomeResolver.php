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

	public const STATUS_UNSUBSCRIBED = 'unsubscribed';
	public const STATUS_BOUNCED      = 'bounced';
	public const STATUS_COMPLAINED   = 'complained';

	/**
	 * Public lists go through the unauthenticated endpoint so that
	 * Notifuse's own double opt-in handling stays in force.
	 */
	public function endpointFor( bool $is_public ): string {
		return $is_public ? self::ENDPOINT_PUBLIC : self::ENDPOINT_AUTHENTICATED;
	}

	/**
	 * @param string|null $known_status Status we last stored for this pairing, if any.
	 */
	public function resolve( ?string $known_status, bool $is_public, bool $is_double_optin ): string {
		// Verified against Notifuse's list_service.go: a re-submission behaves
		// differently depending on the contact's current status, so our message
		// has to follow suit rather than assuming "seen before" means "done".
		switch ( $known_status ) {
			case self::OUTCOME_ACTIVE:
				// Notifuse no-ops. They really are already subscribed.
				return self::OUTCOME_ALREADY;

			case self::OUTCOME_PENDING:
				// Notifuse re-sends the confirmation email, so say so.
				return self::OUTCOME_PENDING;

			case self::STATUS_UNSUBSCRIBED:
				// Notifuse forces double opt-in on re-subscribe.
				return self::OUTCOME_PENDING;

			case self::STATUS_BOUNCED:
			case self::STATUS_COMPLAINED:
				// Notifuse hard-blocks these; no email will arrive. Stay neutral
				// rather than promising a confirmation or leaking deliverability.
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
