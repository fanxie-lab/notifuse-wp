<?php
declare( strict_types=1 );

namespace Notifuse\WP\Api;

use Notifuse\WP\Subscribe\CustomFields;
use WP_Error;

/**
 * Reads the workspace's custom field labels.
 *
 * `/api/workspaces.get` is a real route behind the same auth middleware as
 * `contacts.list` and `lists.list`, so the stored API key reaches it
 * unchanged -- but like `lists.list` it is absent from the published
 * OpenAPI spec and carries no cross-version guarantee.
 *
 * Unlike lists, this dependency is not load-bearing. Labels are a display
 * hint in the block editor; a WP_Error here means the editor shows bare
 * slot names, which are perfectly usable. Callers must never treat it as
 * fatal, and must not build fallback UI for it.
 */
class WorkspaceRepository {

	public const PATH = '/api/workspaces.get';

	public function __construct(
		private Client $client,
		private string $workspace_id
	) {}

	/**
	 * @return array<string, string>|WP_Error Slot => label.
	 */
	public function customFieldLabels(): array|WP_Error {
		// The parameter is `id`, not `workspace_id`: this route predates the
		// workspace-scoped naming the rest of the API uses.
		$response = $this->client->get( self::PATH, array( 'id' => $this->workspace_id ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$raw = $response['workspace']['settings']['custom_field_labels'] ?? null;

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$labels = array();
		foreach ( $raw as $slot => $label ) {
			// Upstream also returns number, datetime and JSON slot labels.
			// This plugin supports only the string family, so the rest would
			// be noise in the editor.
			if ( ! CustomFields::isSlot( (string) $slot ) || ! is_string( $label ) || '' === $label ) {
				continue;
			}

			$labels[ (string) $slot ] = $label;
		}

		return $labels;
	}
}
