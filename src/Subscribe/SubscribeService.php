<?php
declare( strict_types=1 );

namespace Notifuse\WP\Subscribe;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Api\ListDefinition;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Storage\SignupTable;

/**
 * Turns a validated form payload into a Notifuse subscription and a local row.
 *
 * A transport or API failure still writes the row, marked `failed`, so an
 * outage degrades to "retry later" rather than losing the lead outright.
 */
class SubscribeService {

	public const PATH_PUBLIC        = '/subscribe';
	public const PATH_AUTHENTICATED = '/api/lists.subscribe';

	/** @var callable(Connection): Client */
	private $client_factory;

	private FieldSignature $signature;

	public function __construct(
		private ConnectionRepository $connections,
		private SignupTable $table,
		private OutcomeResolver $resolver,
		?callable $client_factory = null,
		?FieldSignature $signature = null
	) {
		$this->client_factory = $client_factory
			?? static fn( Connection $c ): Client => new Client( $c->base_url, $c->api_key );

		$this->signature = $signature ?? new FieldSignature();
	}

	public function findList( Connection $connection, string $list_id ): ?ListDefinition {
		foreach ( $connection->lists_cache as $row ) {
			if ( is_array( $row ) && (string) ( $row['id'] ?? '' ) === $list_id ) {
				return ListDefinition::fromArray( $row );
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $input
	 */
	public function subscribe( array $input ): SubscribeResult {
		$email = strtolower( trim( (string) ( $input['email'] ?? '' ) ) );

		if ( ! is_email( $email ) ) {
			return new SubscribeResult(
				OutcomeResolver::OUTCOME_ERROR,
				0,
				__( 'Please enter a valid email address.', 'notifuse-wp' )
			);
		}

		$connection = $this->connections->find( (string) ( $input['connection_id'] ?? '' ) );

		if ( null === $connection ) {
			return new SubscribeResult(
				OutcomeResolver::OUTCOME_ERROR,
				0,
				__( 'This form is not connected to a Notifuse workspace.', 'notifuse-wp' )
			);
		}

		// Verified before anything else touches these values: the endpoint is
		// unauthenticated, so the posted keys are attacker-controlled until
		// the block's own signature says otherwise.
		$allowed = $this->signature->verify(
			(string) ( $input['fields_document'] ?? '' ),
			(string) ( $input['fields_signature'] ?? '' )
		);

		if ( null === $allowed ) {
			// A missing, malformed or forged document drops the custom values
			// and lets the signup through. Spec section 7 holds that an outage
			// never loses a lead; a bad signature must not either.
			if ( '' !== (string) ( $input['fields_signature'] ?? '' ) ) {
				$this->log( $connection, (string) ( $input['list_id'] ?? '' ), 'notifuse_bad_field_signature', 'custom fields dropped' );
			}

			$allowed = array();
		}

		// Preset slots are separated out before any request data is consulted.
		// Their values came from inside the signature, so they are already
		// trustworthy -- and because their slots are absent from the visitor
		// allowlist, a posted value for one of them cannot survive filtering
		// even if the request tries.
		list( 'preset' => $preset, 'visitor' => $visitor ) = FieldSignature::split( $allowed );

		$submitted = CustomFields::filter(
			is_array( $input['custom'] ?? null ) ? $input['custom'] : array(),
			$visitor
		);

		// Preset second so it wins outright. The keys are disjoint by
		// construction; the ordering is belt-and-braces against a future edit
		// that lets a slot be both.
		$custom = array_merge( $submitted, $preset );

		if ( array() !== CustomFields::missingRequired( $visitor, $submitted ) ) {
			// Deliberately generic: labels are unsigned author text, and
			// echoing one back would reflect it into the response for no
			// benefit -- the browser already highlights the empty field.
			return new SubscribeResult(
				OutcomeResolver::OUTCOME_ERROR,
				0,
				__( 'Please fill in all required fields.', 'notifuse-wp' )
			);
		}

		$list_id = (string) ( $input['list_id'] ?? '' );

		$contact = array( 'email' => $email );
		foreach ( array( 'first_name', 'last_name' ) as $field ) {
			$value = trim( (string) ( $input[ $field ] ?? '' ) );
			if ( '' !== $value ) {
				$contact[ $field ] = $value;
			}
		}

		$contact = array_merge( $contact, $custom );

		$base_row = array(
			'connection_id'  => $connection->id,
			'workspace_id'   => $connection->workspace_id,
			'list_id'        => $list_id,
			'email'          => $email,
			'first_name'     => $contact['first_name'] ?? null,
			'last_name'      => $contact['last_name'] ?? null,
			'source_post_id' => isset( $input['source_post_id'] ) ? (int) $input['source_post_id'] : null,
			'block_instance' => $this->nullable( $input['block_instance'] ?? null ),
			'payload_json'   => array() !== $custom ? (string) wp_json_encode( $custom ) : null,
		);

		$list = $this->findList( $connection, $list_id );

		if ( null === $list ) {
			// The list is gone from the cache -- a connection edit that wiped
			// it, a list deleted upstream, an instance without lists.list. The
			// visitor is a real lead either way, so the row is written before
			// giving up: spec section 7 says an outage never loses a lead, and
			// discarding this one would leave no trace anywhere at all.
			$signup_id = $this->table->record(
				$base_row + array(
					'status'       => null,
					'submit_state' => 'failed',
					'last_error'   => sprintf(
						/* translators: %s: the list ID the block was pointed at. */
						__( 'List "%s" is not in this connection\'s cached lists. Re-test the connection, or add the list ID manually under Settings → Notifuse.', 'notifuse-wp' ),
						$list_id
					),
				)
			);

			$this->log( $connection, $list_id, 'notifuse_unknown_list', 'list is not in the connection cache' );

			return new SubscribeResult(
				OutcomeResolver::OUTCOME_ERROR,
				$signup_id,
				__( 'This form points at a list that no longer exists.', 'notifuse-wp' )
			);
		}

		$known_status = $this->table->statusFor( $connection->id, $list->id, $email );

		$authenticated = OutcomeResolver::ENDPOINT_AUTHENTICATED === $this->resolver->endpointFor( $list->is_public );

		/** @var Client $client */
		$client = ( $this->client_factory )( $connection );

		$response = $client->post(
			$authenticated ? self::PATH_AUTHENTICATED : self::PATH_PUBLIC,
			array(
				'workspace_id' => $connection->workspace_id,
				'contact'      => $contact,
				'list_ids'     => array( $list->id ),
			),
			$authenticated
		);

		if ( is_wp_error( $response ) ) {
			$signup_id = $this->table->record(
				$base_row + array(
					'status'       => null,
					'submit_state' => 'failed',
					// The real cause is kept here for the admin dashboard. It can
					// contain the instance hostname or raw upstream text, so it
					// must never be returned to the visitor.
					'last_error'   => $response->get_error_message(),
				)
			);

			$this->log( $connection, $list->id, $response->get_error_code(), $response->get_error_message() );

			return new SubscribeResult(
				OutcomeResolver::OUTCOME_ERROR,
				$signup_id,
				__( 'We could not complete your signup just now. Please try again shortly.', 'notifuse-wp' )
			);
		}

		$outcome = $this->resolver->resolve( $known_status, $list->is_public, $list->is_double_optin );

		$signup_id = $this->table->record(
			$base_row + array(
				// An `already` outcome leaves the stored status untouched.
				'status'       => OutcomeResolver::OUTCOME_ALREADY === $outcome ? null : $outcome,
				'submit_state' => 'ok',
				'last_error'   => null,
			)
		);

		return new SubscribeResult( $outcome, $signup_id );
	}

	private function log( Connection $connection, string $list_id, string $code, string $message ): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log(
			sprintf(
				'[notifuse-wp] subscribe failed (%s) connection=%s list=%s: %s',
				$code,
				$connection->id,
				$list_id,
				$message
			)
		);
	}

	private function nullable( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return (string) $value;
	}
}
