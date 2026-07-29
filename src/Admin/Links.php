<?php
declare( strict_types=1 );

namespace Notifuse\WP\Admin;

use Notifuse\WP\Connections\Connection;

/**
 * Builds links into the Notifuse console for a given connection.
 *
 * Paths verified against console/src/router.tsx (TanStack Router): the
 * console is served under /console, workspace-scoped routes hang off
 * /console/workspace/$workspaceId, and /contacts accepts email, list_id
 * and contact_list_status as search params.
 *
 * Keeping every path here means a console route change is one edit, not a
 * hunt through the admin screens.
 */
class Links {

	public function __construct( private Connection $connection ) {}

	public function workspace(): string {
		return sprintf(
			'%s/console/workspace/%s',
			untrailingslashit( $this->connection->base_url ),
			rawurlencode( $this->connection->workspace_id )
		);
	}

	public function contacts(): string {
		return $this->workspace() . '/contacts';
	}

	public function contact( string $email ): string {
		return add_query_arg( array( 'email' => rawurlencode( $email ) ), $this->contacts() );
	}

	public function listMembers( string $list_id, string $status = '' ): string {
		$args = array( 'list_id' => rawurlencode( $list_id ) );

		if ( '' !== $status ) {
			$args['contact_list_status'] = rawurlencode( $status );
		}

		return add_query_arg( $args, $this->contacts() );
	}

	public function lists(): string {
		return $this->workspace() . '/lists';
	}

	public function apiKeys(): string {
		// API key management lives in the team section; /settings redirects there.
		return $this->workspace() . '/settings/team';
	}

	public function webhooks(): string {
		return $this->workspace() . '/settings/webhooks';
	}
}
