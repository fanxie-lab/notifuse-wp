<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Block;

use Notifuse\WP\Security\Honeypot;
use Notifuse\WP\Subscribe\FieldSignature;
use WP_UnitTestCase;

class RenderTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		do_action( 'init' );
	}

	private function render( string $extra_attrs = '' ): string {
		return do_blocks( '<!-- wp:notifuse/signup {"connectionId":"conn_test","listId":"news"' . $extra_attrs . '} /-->' );
	}

	/**
	 * Find the markup of the single <input> tag carrying a given name
	 * attribute, order-independent of whatever other attributes surround it.
	 *
	 * Used instead of a bare regex like `/name="x"[^>]*required/` so that
	 * assertions about one attribute (e.g. `required`) do not silently
	 * depend on the order render.php happens to emit the others in.
	 */
	private function findInputTag( string $html, string $name ): ?string {
		preg_match_all( '/<input\b[^>]*>/s', $html, $matches );

		foreach ( $matches[0] as $input ) {
			if ( str_contains( $input, 'name="' . $name . '"' ) ) {
				return $input;
			}
		}

		return null;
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

	public function test_an_enabled_slot_renders_a_labelled_input(): void {
		$html = $this->render(
			',"customFields":[{"slot":"custom_string_1","label":"Company","required":false}]'
		);

		$this->assertStringContainsString( 'name="custom_string_1"', $html );

		// A bare assertStringContainsString( 'Company', $html ) would pass
		// even if the label were never associated with the field -- the word
		// need only appear somewhere in the page. Anchoring to a <label>
		// element proves it was actually rendered as the field's label.
		$this->assertMatchesRegularExpression( '/<label[^>]*>Company<\/label>/', $html );
	}

	public function test_a_required_slot_renders_the_required_attribute(): void {
		$html = $this->render(
			',"customFields":[{"slot":"custom_string_1","label":"Company","required":true}]'
		);

		// A regex like /name="custom_string_1"[^>]*required/ would silently
		// depend on `required` being emitted after `name` within the tag.
		// Isolating the specific <input> tag first, then asserting on its
		// contents, does not care about attribute order.
		$input = $this->findInputTag( $html, 'custom_string_1' );

		$this->assertNotNull( $input, 'Expected an <input> tag named custom_string_1.' );
		$this->assertStringContainsString( 'required', (string) $input );
	}

	public function test_a_non_required_slot_does_not_render_the_required_attribute(): void {
		$html = $this->render(
			',"customFields":[{"slot":"custom_string_1","label":"Company","required":false}]'
		);

		$input = $this->findInputTag( $html, 'custom_string_1' );

		$this->assertNotNull( $input, 'Expected an <input> tag named custom_string_1.' );
		$this->assertStringNotContainsString( 'required', (string) $input );
	}

	public function test_an_unknown_slot_is_not_rendered(): void {
		$html = $this->render(
			',"customFields":[{"slot":"custom_number_1","label":"Score"}]'
		);

		$this->assertStringNotContainsString( 'custom_number_1', $html );
	}

	public function test_the_rendered_signature_verifies_against_the_rendered_document(): void {
		$html = $this->render(
			',"customFields":[{"slot":"custom_string_1","label":"Company","required":true}]'
		);

		preg_match( '/name="notifuse_fields"\s+value=\'([^\']*)\'/', $html, $document );
		preg_match( '/name="notifuse_sig"\s+value="([^"]*)"/', $html, $signature );

		$this->assertNotEmpty( $document[1] ?? '' );
		$this->assertNotEmpty( $signature[1] ?? '' );

		$this->assertSame(
			array( 'custom_string_1' => array( 'required' => true, 'value' => null ) ),
			( new FieldSignature() )->verify(
				html_entity_decode( $document[1], ENT_QUOTES ),
				$signature[1]
			)
		);
	}

	public function test_a_preset_slot_renders_no_input_at_all(): void {
		$html = $this->render(
			',"customFields":[{"slot":"custom_string_2","preset":true,"value":"landing-a"}]'
		);

		// Neither a visible input nor a hidden one: the value travels inside
		// the signed document, so anything in the DOM would be a leak of
		// author-internal data and something for a visitor to tamper with.
		$this->assertNull( $this->findInputTag( $html, 'custom_string_2' ) );
	}

	public function test_a_preset_value_never_appears_in_the_visible_markup(): void {
		$html = $this->render(
			',"customFields":[{"slot":"custom_string_2","preset":true,"value":"secret-campaign-code"}]'
		);

		// It is legitimately present inside the signed document, so strip that
		// before asserting: the claim is that it does not leak anywhere else.
		preg_match( '/name="notifuse_fields"\s+value=\'([^\']*)\'/', $html, $document );
		$this->assertNotEmpty( $document[1] ?? '' );

		$outside_document = str_replace( $document[0], '', $html );

		$this->assertStringNotContainsString( 'secret-campaign-code', $outside_document );
	}

	public function test_a_preset_slot_reaches_the_signed_document_with_its_value(): void {
		$html = $this->render(
			',"customFields":[{"slot":"custom_string_2","preset":true,"value":"landing-a"}]'
		);

		preg_match( '/name="notifuse_fields"\s+value=\'([^\']*)\'/', $html, $document );
		preg_match( '/name="notifuse_sig"\s+value="([^"]*)"/', $html, $signature );

		$this->assertSame(
			array( 'custom_string_2' => array( 'required' => false, 'value' => 'landing-a' ) ),
			( new FieldSignature() )->verify(
				html_entity_decode( $document[1], ENT_QUOTES ),
				$signature[1]
			)
		);
	}

	public function test_a_visitor_field_still_renders_alongside_a_preset_one(): void {
		$html = $this->render(
			',"customFields":[{"slot":"custom_string_1","label":"Company"},{"slot":"custom_string_2","preset":true,"value":"landing-a"}]'
		);

		$this->assertNotNull( $this->findInputTag( $html, 'custom_string_1' ) );
		$this->assertNull( $this->findInputTag( $html, 'custom_string_2' ) );
	}

	public function test_an_unknown_slot_never_reaches_the_signed_document(): void {
		// isSlot() already rejects "custom_number_1" before rendering, but
		// that alone does not prove the *signed document* excludes it too --
		// a bug that filtered the visible inputs while still signing the raw
		// attribute would still pass the previous two tests. Decoding the
		// document itself closes that gap.
		$html = $this->render(
			',"customFields":[{"slot":"custom_number_1","label":"Score","required":true}]'
		);

		preg_match( '/name="notifuse_fields"\s+value=\'([^\']*)\'/', $html, $document );

		$this->assertNotEmpty( $document[1] ?? '' );

		$decoded = json_decode( html_entity_decode( $document[1], ENT_QUOTES ), true );

		$this->assertSame( array(), $decoded );
	}

	public function test_a_block_with_no_custom_fields_still_emits_a_signed_empty_document(): void {
		$html = $this->render();

		$this->assertStringContainsString( 'name="notifuse_fields"', $html );
		$this->assertStringContainsString( 'name="notifuse_sig"', $html );

		preg_match( '/name="notifuse_fields"\s+value=\'([^\']*)\'/', $html, $document );
		preg_match( '/name="notifuse_sig"\s+value="([^"]*)"/', $html, $signature );

		// The two assertStringContainsString() checks above would also pass
		// for two empty hidden inputs -- proving the names are present, not
		// that a real, verifiable signature was produced. Decoding and
		// verifying closes that gap.
		$this->assertNotEmpty( $document[1] ?? '' );
		$this->assertNotEmpty( $signature[1] ?? '' );

		$this->assertSame(
			array(),
			( new FieldSignature() )->verify(
				html_entity_decode( $document[1], ENT_QUOTES ),
				$signature[1]
			)
		);
	}
}
