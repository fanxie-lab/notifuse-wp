<?php
declare( strict_types=1 );

namespace Notifuse\WP\Rest;

use Notifuse\WP\Security\Honeypot;
use Notifuse\WP\Security\RateLimiter;
use Notifuse\WP\Subscribe\CustomFields;
use Notifuse\WP\Subscribe\FieldSignature;
use Notifuse\WP\Subscribe\OutcomeResolver;
use Notifuse\WP\Subscribe\SubscribeService;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Public submit endpoint for the signup block.
 *
 * The permission callback is intentionally open: the form is public, so a
 * nonce is neither available on a full-page-cached response nor a real
 * barrier. Bot pressure is handled by the honeypot, time-trap, and rate
 * limiter instead.
 */
class SubscribeController {

	public const REST_NAMESPACE = 'notifuse/v1';
	public const ROUTE          = '/subscribe';

	public function __construct(
		private SubscribeService $service,
		private Honeypot $honeypot,
		private RateLimiter $limiter
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoute' ) );
	}

	public function registerRoute(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					// Deliberately not marked 'required': WP_REST_Server::dispatch()
					// checks required-ness (has_valid_params()) BEFORE our callback
					// ever runs, and a missing required arg short-circuits to core's
					// own {code, message, data} error shape at HTTP 400 -- breaking
					// the {outcome, message}/always-200 contract this endpoint
					// promises the block. Missing/invalid values are instead caught
					// by SubscribeService's own validation, which reports through
					// the same OUTCOME_ERROR path as every other failure.
					'connection_id' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'list_id'       => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'email'         => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_email',
					),
					'first_name'    => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'last_name'     => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'post_id'       => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'custom'                        => array(
						'type'              => 'object',
						'default'           => array(),
						'sanitize_callback' => static function ( $value ): array {
							if ( ! is_array( $value ) ) {
								return array();
							}

							$clean = array();
							foreach ( $value as $key => $item ) {
								if ( ! CustomFields::isSlot( (string) $key ) || ! is_scalar( $item ) ) {
									continue;
								}

								$clean[ (string) $key ] = sanitize_text_field( (string) $item );
							}

							return $clean;
						},
					),
					FieldSignature::FIELDS_INPUT    => array(
						'type'    => 'string',
						'default' => '',
						// No sanitize_callback on purpose: this is canonical
						// JSON whose bytes must reach the HMAC verbatim, and
						// sanitize_text_field() would rewrite them into a
						// guaranteed mismatch. No validate_callback either --
						// a failing one short-circuits to core's 400 shape
						// before handle() runs, breaking the always-200
						// contract this endpoint promises the block. The value
						// is only ever hashed and json_decode()d, never
						// rendered, and FieldSignature caps its length.
					),
					FieldSignature::SIGNATURE_INPUT => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	public function handle( WP_REST_Request $request ): WP_REST_Response {
		$payload = array(
			Honeypot::FIELD           => (string) $request->get_param( Honeypot::FIELD ),
			Honeypot::TIMESTAMP_FIELD => (int) $request->get_param( Honeypot::TIMESTAMP_FIELD ),
		);

		if ( $this->honeypot->isBot( $payload ) ) {
			return $this->error( __( 'Something went wrong. Please try again.', 'notifuse-wp' ) );
		}

		$key = 'subscribe:' . $this->clientIp();

		if ( $this->limiter->tooManyAttempts( $key ) ) {
			return $this->error( __( 'Too many attempts. Please try again in a few minutes.', 'notifuse-wp' ) );
		}

		// Counted even if the submission below turns out to be invalid: budget
		// is spent per attempt, not per success, so probing with bad input
		// cannot be used to dodge the limiter.
		$this->limiter->hit( $key );

		$result = $this->service->subscribe(
			array(
				'connection_id'    => (string) $request->get_param( 'connection_id' ),
				'list_id'          => (string) $request->get_param( 'list_id' ),
				'email'            => (string) $request->get_param( 'email' ),
				'first_name'       => (string) $request->get_param( 'first_name' ),
				'last_name'        => (string) $request->get_param( 'last_name' ),
				'source_post_id'   => (int) $request->get_param( 'post_id' ),
				'custom'           => (array) $request->get_param( 'custom' ),
				'fields_document'  => (string) $request->get_param( FieldSignature::FIELDS_INPUT ),
				'fields_signature' => (string) $request->get_param( FieldSignature::SIGNATURE_INPUT ),
			)
		);

		if ( $result->isError() ) {
			return $this->error( $result->error_message );
		}

		return new WP_REST_Response(
			array(
				'outcome' => $result->outcome,
				'message' => __( 'Subscription recorded.', 'notifuse-wp' ),
			),
			200
		);
	}

	private function error( string $message ): WP_REST_Response {
		// Always HTTP 200: the block renders its own per-outcome copy, and a
		// non-2xx status would be swallowed as a generic network failure.
		return new WP_REST_Response(
			array(
				'outcome' => OutcomeResolver::OUTCOME_ERROR,
				'message' => '' !== $message
					? $message
					: __( 'Something went wrong. Please try again.', 'notifuse-wp' ),
			),
			200
		);
	}

	private function clientIp(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';

		/**
		 * Filters the client IP used to key subscribe rate limiting.
		 *
		 * Defaults to REMOTE_ADDR. Behind a reverse proxy or CDN that is the
		 * proxy's address, so every visitor shares one bucket. Sites in that
		 * position should return the real client IP from a header they
		 * actually trust -- never read X-Forwarded-For unconditionally, as it
		 * is trivially spoofable and would defeat rate limiting entirely.
		 *
		 * @param string $ip Client IP derived from REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'notifuse_subscribe_client_ip', $ip );

		return '' !== $ip ? $ip : 'unknown';
	}
}
