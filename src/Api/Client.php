<?php
declare( strict_types=1 );

namespace Notifuse\WP\Api;

use WP_Error;

/**
 * Thin HTTP client for a single Notifuse instance.
 *
 * Every failure mode is collapsed into a WP_Error with a stable code so
 * callers can branch on cause without parsing message strings.
 */
class Client {

	private const TIMEOUT = 15;

	private string $base_url;

	public function __construct( string $base_url, private string $api_key = '' ) {
		$this->base_url = untrailingslashit( $base_url );
	}

	/**
	 * @param array<string, scalar> $query
	 * @return array<mixed>|WP_Error
	 */
	public function get( string $path, array $query = array() ) {
		$url = $this->base_url . $path;

		if ( array() !== $query ) {
			$url = add_query_arg( $query, $url );
		}

		return $this->request( 'GET', $url, array( 'headers' => $this->headers( true ) ) );
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<mixed>|WP_Error
	 */
	public function post( string $path, array $body, bool $authenticated = true ) {
		return $this->request(
			'POST',
			$this->base_url . $path,
			array(
				'headers' => $this->headers( $authenticated ),
				'body'    => (string) wp_json_encode( $body ),
			)
		);
	}

	/**
	 * @return array<string, string>
	 */
	private function headers( bool $authenticated ): array {
		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);

		if ( $authenticated && '' !== $this->api_key ) {
			$headers['Authorization'] = 'Bearer ' . $this->api_key;
		}

		return $headers;
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<mixed>|WP_Error
	 */
	private function request( string $method, string $url, array $args ) {
		$args['method']  = $method;
		$args['timeout'] = self::TIMEOUT;

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'notifuse_transport',
				sprintf(
					/* translators: %s: underlying transport error message. */
					__( 'Could not reach the Notifuse server: %s', 'notifuse-wp' ),
					$response->get_error_message()
				)
			);
		}

		$status = wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );

		if ( 401 === $status || 403 === $status ) {
			return new WP_Error( 'notifuse_unauthorized', __( 'Notifuse rejected the API key.', 'notifuse-wp' ) );
		}

		if ( 404 === $status ) {
			return new WP_Error( 'notifuse_not_found', __( 'Notifuse endpoint not found. Check the base URL and workspace ID.', 'notifuse-wp' ) );
		}

		if ( $status >= 500 ) {
			return new WP_Error( 'notifuse_server', __( 'The Notifuse server returned an error.', 'notifuse-wp' ) );
		}

		if ( '' === trim( $raw ) ) {
			return $status >= 400
				? new WP_Error( 'notifuse_request', __( 'Notifuse rejected the request.', 'notifuse-wp' ) )
				: array();
		}

		$decoded = json_decode( $raw, true );

		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'notifuse_bad_json', __( 'Notifuse returned an unreadable response.', 'notifuse-wp' ) );
		}

		if ( $status >= 400 ) {
			$detail = '';
			foreach ( array( 'error', 'message' ) as $key ) {
				if ( isset( $decoded[ $key ] ) && is_string( $decoded[ $key ] ) ) {
					$detail = $decoded[ $key ];
					break;
				}
			}

			return new WP_Error(
				'notifuse_request',
				'' !== $detail ? $detail : __( 'Notifuse rejected the request.', 'notifuse-wp' )
			);
		}

		return $decoded;
	}
}
