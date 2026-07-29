<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Block;

use Notifuse\WP\Security\Honeypot;
use WP_UnitTestCase;

class RenderTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		do_action( 'init' );
	}

	private function render( string $extra_attrs = '' ): string {
		return do_blocks( '<!-- wp:notifuse/signup {"connectionId":"conn_test","listId":"news"' . $extra_attrs . '} /-->' );
	}

	public function test_the_block_type_is_registered(): void {
		$this->assertTrue( \WP_Block_Type_Registry::get_instance()->is_registered( 'notifuse/signup' ) );
	}

	public function test_it_renders_a_form_with_an_email_input(): void {
		$html = $this->render();

		$this->assertStringContainsString( '<form', $html );
		$this->assertStringContainsString( 'type="email"', $html );
		$this->assertStringContainsString( 'required', $html );
	}

	public function test_it_renders_a_label_for_the_email_input(): void {
		$this->assertStringContainsString( '<label', $this->render() );
	}

	public function test_the_honeypot_and_timestamp_fields_are_present(): void {
		$html = $this->render();

		$this->assertStringContainsString( Honeypot::FIELD, $html );
		$this->assertStringContainsString( Honeypot::TIMESTAMP_FIELD, $html );
	}

	public function test_name_fields_are_absent_by_default(): void {
		$this->assertStringNotContainsString( 'name="first_name"', $this->render() );
	}

	public function test_name_fields_appear_when_enabled(): void {
		$html = $this->render( ',"showFirstName":true,"showLastName":true' );

		$this->assertStringContainsString( 'name="first_name"', $html );
		$this->assertStringContainsString( 'name="last_name"', $html );
	}

	public function test_the_connection_and_list_are_emitted_as_data_attributes(): void {
		$html = $this->render();

		$this->assertStringContainsString( 'data-connection="conn_test"', $html );
		$this->assertStringContainsString( 'data-list="news"', $html );
	}

	public function test_the_live_region_is_present_for_screen_readers(): void {
		$this->assertStringContainsString( 'aria-live="polite"', $this->render() );
	}

	public function test_attribute_values_are_escaped(): void {
		$html = do_blocks(
			'<!-- wp:notifuse/signup {"connectionId":"conn_test","listId":"news","submitLabel":"<script>alert(1)</script>"} /-->'
		);

		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
	}

	public function test_an_unconfigured_block_renders_nothing_on_the_front_end(): void {
		$html = do_blocks( '<!-- wp:notifuse/signup /-->' );

		$this->assertStringNotContainsString( '<form', $html );
	}

	public function test_the_block_style_asset_exists_on_disk(): void {
		$metadata = json_decode( (string) file_get_contents( NOTIFUSE_WP_DIR . 'src/Block/block.json' ), true );

		$style = (string) ( $metadata['style'] ?? '' );
		$this->assertStringStartsWith( 'file:', $style, 'block.json must declare a style asset.' );

		$relative = substr( $style, strlen( 'file:' ) );
		$path     = realpath( NOTIFUSE_WP_DIR . 'src/Block/' . $relative );

		$this->assertNotFalse( $path, "block.json style points at a file that does not exist: {$relative}" );

		// Production builds minify the CSS (no whitespace inside the
		// declaration), so match loosely rather than on the literal
		// unminified source string.
		$this->assertMatchesRegularExpression(
			'/clip:\s*rect\(\s*1px/',
			(string) file_get_contents( $path ),
			'The built stylesheet must contain the honeypot-hiding rule — without it the honeypot is visible to real visitors, who fill it in and are rejected as bots.'
		);
	}
}
