<?php
declare( strict_types=1 );

namespace Notifuse\WP\Rest;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Api\ListRepository;
use Notifuse\WP\Api\WorkspaceRepository;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Supplies the block editor with connections and their lists.
 *
 * This exists so the API key stays server-side: the editor needs list
 * names and flags, never the credential that fetched them.
 */
class ListsController {

	public const REST_NAMESPACE = 'notifuse/v1';
	public const ROUTE          = '/connections';

	public function __construct( private ConnectionRepository $connections ) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoute' ) );
	}

	public function registerRoute(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				'args'                => array(
					'refresh' => array(
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_request_arg',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
	}

	public function handle( WP_REST_Request $request ): WP_REST_Response {
		$refresh = (bool) $request->get_param( 'refresh' );
		$payload = array();

		foreach ( $this->connections->all() as $connection ) {
			$supports_discovery = true;

			if ( $refresh && current_user_can( 'manage_options' ) ) {
				$refreshed = $this->refresh( $connection );

				if ( null === $refreshed ) {
					$supports_discovery = false;
				} else {
					$connection = $refreshed;
				}
			}

			$payload[] = array(
				'id'                  => $connection->id,
				'label'               => $connection->label,
				'workspace_id'        => $connection->workspace_id,
				'supports_discovery'  => $supports_discovery,
				'custom_field_labels' => $connection->custom_field_labels,
				'lists'               => array_values(
					array_map(
						static fn( array $list ): array => array(
							'id'              => (string) ( $list['id'] ?? '' ),
							'name'            => (string) ( $list['name'] ?? '' ),
							'is_public'       => (bool) ( $list['is_public'] ?? false ),
							'is_double_optin' => (bool) ( $list['is_double_optin'] ?? false ),
						),
						array_filter( $connection->lists_cache, 'is_array' )
					)
				),
			);
		}

		return new WP_REST_Response( $payload, 200 );
	}

	/**
	 * Refresh a connection's list cache, or null when discovery is unavailable.
	 */
	private function refresh( Connection $connection ): ?Connection {
		$repository = new ListRepository(
			new Client( $connection->base_url, $connection->api_key ),
			$connection->workspace_id
		);

		$lists = $repository->fetchAll();

		if ( is_wp_error( $lists ) ) {
			return null;
		}

		// The editor's refresh must not delete hand-entered lists either.
		$refreshed = $connection->withDiscoveredLists(
			array_map( static fn( $list ): array => $list->toArray(), $lists ),
			time()
		);

		// Labels are a display hint, so a failure here is silent: the editor
		// falls back to bare slot names and nothing else changes. Never let
		// this turn a working refresh into a failed one.
		$labels = ( new WorkspaceRepository(
			new Client( $connection->base_url, $connection->api_key ),
			$connection->workspace_id
		) )->customFieldLabels();

		if ( ! is_wp_error( $labels ) ) {
			$refreshed = $refreshed->withCustomFieldLabels( $labels );
		}

		return $this->connections->save( $refreshed );
	}
}
