<?php
declare( strict_types=1 );

namespace Notifuse\WP\Subscribe;

/**
 * What the visitor gets told, plus the local row it produced.
 */
class SubscribeResult {

	public function __construct(
		public readonly string $outcome,
		public readonly int $signup_id = 0,
		public readonly string $error_message = ''
	) {}

	public function isError(): bool {
		return OutcomeResolver::OUTCOME_ERROR === $this->outcome;
	}
}
