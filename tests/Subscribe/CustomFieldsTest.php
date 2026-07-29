<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Subscribe;

use Notifuse\WP\Subscribe\CustomFields;
use WP_UnitTestCase;

class CustomFieldsTest extends WP_UnitTestCase {

	public function test_it_recognises_the_five_string_slots(): void {
		foreach ( CustomFields::SLOTS as $slot ) {
			$this->assertTrue( CustomFields::isSlot( $slot ) );
		}

		$this->assertCount( 5, CustomFields::SLOTS );
	}

	public function test_it_rejects_slots_outside_the_string_family(): void {
		$this->assertFalse( CustomFields::isSlot( 'custom_string_0' ) );
		$this->assertFalse( CustomFields::isSlot( 'custom_string_6' ) );
		$this->assertFalse( CustomFields::isSlot( 'custom_number_1' ) );
		$this->assertFalse( CustomFields::isSlot( 'custom_json_1' ) );
		$this->assertFalse( CustomFields::isSlot( 'email' ) );
		$this->assertFalse( CustomFields::isSlot( '' ) );
	}

	public function test_it_keeps_only_allowed_slots(): void {
		$accepted = CustomFields::filter(
			array( 'custom_string_1' => 'Acme', 'custom_string_2' => 'sneaked in' ),
			array( 'custom_string_1' => false )
		);

		$this->assertSame( array( 'custom_string_1' => 'Acme' ), $accepted );
	}

	public function test_an_empty_allowlist_accepts_nothing(): void {
		$this->assertSame(
			array(),
			CustomFields::filter( array( 'custom_string_1' => 'Acme' ), array() )
		);
	}

	public function test_it_trims_and_drops_blank_values(): void {
		$accepted = CustomFields::filter(
			array( 'custom_string_1' => '  Acme  ', 'custom_string_2' => '   ' ),
			array( 'custom_string_1' => false, 'custom_string_2' => false )
		);

		$this->assertSame( array( 'custom_string_1' => 'Acme' ), $accepted );
	}

	public function test_it_caps_values_at_255_characters_not_bytes(): void {
		$accepted = CustomFields::filter(
			array( 'custom_string_1' => str_repeat( 'é', 300 ) ),
			array( 'custom_string_1' => false )
		);

		$this->assertSame( 255, mb_strlen( $accepted['custom_string_1'] ) );
	}

	public function test_non_scalar_values_are_dropped(): void {
		$this->assertSame(
			array(),
			CustomFields::filter(
				array( 'custom_string_1' => array( 'nested' ) ),
				array( 'custom_string_1' => false )
			)
		);
	}

	public function test_it_reports_a_required_slot_that_was_left_blank(): void {
		$this->assertSame(
			array( 'custom_string_2' ),
			CustomFields::missingRequired(
				array( 'custom_string_1' => false, 'custom_string_2' => true ),
				array( 'custom_string_1' => 'Acme' )
			)
		);
	}

	public function test_a_satisfied_required_slot_is_not_reported(): void {
		$this->assertSame(
			array(),
			CustomFields::missingRequired(
				array( 'custom_string_2' => true ),
				array( 'custom_string_2' => 'Acme' )
			)
		);
	}
}
