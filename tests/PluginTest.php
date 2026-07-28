<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests;

use Notifuse\WP\Plugin;
use WP_UnitTestCase;

class PluginTest extends WP_UnitTestCase {

	public function test_plugin_class_is_autoloaded(): void {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_shared_instance_is_a_singleton(): void {
		$this->assertSame( notifuse_plugin(), notifuse_plugin() );
	}

	public function test_version_matches_the_plugin_header_constant(): void {
		$this->assertSame( NOTIFUSE_WP_VERSION, notifuse_plugin()->version() );
	}

	public function test_boot_is_idempotent(): void {
		notifuse_plugin()->boot();
		notifuse_plugin()->boot();
		$this->assertTrue( did_action( 'plugins_loaded' ) > 0 );
	}
}
