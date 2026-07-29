<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Admin;

use Notifuse\WP\Admin\Links;
use Notifuse\WP\Connections\Connection;
use WP_UnitTestCase;

class LinksTest extends WP_UnitTestCase {

	private function links( string $base = 'https://mail.example.com' ): Links {
		return new Links(
			new Connection(
				id: 'conn_test',
				label: 'Test',
				base_url: $base,
				workspace_id: 'ws_1',
				api_key: 'k'
			)
		);
	}

	public function test_workspace_root(): void {
		$this->assertSame(
			'https://mail.example.com/console/workspace/ws_1',
			$this->links()->workspace()
		);
	}

	public function test_a_trailing_slash_on_the_base_url_does_not_double_up(): void {
		$this->assertSame(
			'https://mail.example.com/console/workspace/ws_1',
			$this->links( 'https://mail.example.com/' )->workspace()
		);
	}

	public function test_contacts_index(): void {
		$this->assertSame(
			'https://mail.example.com/console/workspace/ws_1/contacts',
			$this->links()->contacts()
		);
	}

	public function test_a_single_contact_is_addressed_by_email_search_param(): void {
		$url = $this->links()->contact( 'ada@example.com' );

		$this->assertStringStartsWith(
			'https://mail.example.com/console/workspace/ws_1/contacts?',
			$url
		);
		$this->assertStringContainsString( 'email=ada%40example.com', $url );
	}

	public function test_an_email_with_a_plus_sign_is_encoded(): void {
		$this->assertStringContainsString(
			'ada%2Bnews%40example.com',
			$this->links()->contact( 'ada+news@example.com' )
		);
	}

	public function test_list_members_without_a_status(): void {
		$url = $this->links()->listMembers( 'news' );

		$this->assertStringContainsString( 'list_id=news', $url );
		$this->assertStringNotContainsString( 'contact_list_status', $url );
	}

	public function test_list_members_filtered_by_status(): void {
		$url = $this->links()->listMembers( 'news', 'pending' );

		$this->assertStringContainsString( 'list_id=news', $url );
		$this->assertStringContainsString( 'contact_list_status=pending', $url );
	}

	public function test_lists_index(): void {
		$this->assertSame(
			'https://mail.example.com/console/workspace/ws_1/lists',
			$this->links()->lists()
		);
	}

	public function test_api_keys_points_at_the_team_settings_section(): void {
		$this->assertSame(
			'https://mail.example.com/console/workspace/ws_1/settings/team',
			$this->links()->apiKeys()
		);
	}

	public function test_webhooks_settings_section(): void {
		$this->assertSame(
			'https://mail.example.com/console/workspace/ws_1/settings/webhooks',
			$this->links()->webhooks()
		);
	}
}
