<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Subscribe;

use Notifuse\WP\Subscribe\FieldSignature;
use WP_UnitTestCase;

class FieldSignatureTest extends WP_UnitTestCase {

	private FieldSignature $signature;

	public function set_up(): void {
		parent::set_up();
		$this->signature = new FieldSignature();
	}

	/**
	 * @param array<int, array<string, mixed>> $fields
	 */
	private function signed( array $fields ): array {
		$document = $this->signature->document( $fields );

		return array( $document, $this->signature->sign( $document ) );
	}

	public function test_a_signed_document_verifies_to_its_slot_map(): void {
		list( $document, $sig ) = $this->signed(
			array(
				array( 'slot' => 'custom_string_1', 'label' => 'Company', 'required' => true ),
				array( 'slot' => 'custom_string_3', 'label' => 'Plan', 'required' => false ),
			)
		);

		$this->assertSame(
			array( 'custom_string_1' => true, 'custom_string_3' => false ),
			$this->signature->verify( $document, $sig )
		);
	}

	public function test_the_document_is_stable_regardless_of_input_order(): void {
		$a = $this->signature->document(
			array(
				array( 'slot' => 'custom_string_3' ),
				array( 'slot' => 'custom_string_1' ),
			)
		);
		$b = $this->signature->document(
			array(
				array( 'slot' => 'custom_string_1' ),
				array( 'slot' => 'custom_string_3' ),
			)
		);

		$this->assertSame( $a, $b );
	}

	public function test_labels_do_not_affect_the_signature(): void {
		$with    = $this->signature->document( array( array( 'slot' => 'custom_string_1', 'label' => 'Company' ) ) );
		$without = $this->signature->document( array( array( 'slot' => 'custom_string_1', 'label' => 'Employer' ) ) );

		$this->assertSame( $with, $without );
	}

	public function test_unknown_slots_never_enter_the_document(): void {
		$document = $this->signature->document(
			array(
				array( 'slot' => 'custom_number_1' ),
				array( 'slot' => 'nonsense' ),
			)
		);

		$this->assertSame( '[]', $document );
	}

	public function test_a_tampered_document_does_not_verify(): void {
		list( $document, $sig ) = $this->signed( array( array( 'slot' => 'custom_string_1' ) ) );

		$forged = str_replace( 'custom_string_1', 'custom_string_2', $document );

		$this->assertNull( $this->signature->verify( $forged, $sig ) );
	}

	public function test_a_tampered_signature_does_not_verify(): void {
		list( $document, $sig ) = $this->signed( array( array( 'slot' => 'custom_string_1' ) ) );

		$this->assertNull( $this->signature->verify( $document, substr( $sig, 0, -4 ) . 'aaaa' ) );
	}

	public function test_an_empty_signature_does_not_verify(): void {
		$document = $this->signature->document( array( array( 'slot' => 'custom_string_1' ) ) );

		$this->assertNull( $this->signature->verify( $document, '' ) );
	}

	public function test_a_document_from_a_different_key_does_not_verify(): void {
		$document = $this->signature->document( array( array( 'slot' => 'custom_string_1' ) ) );
		$foreign  = ( new FieldSignature( 'someone-elses-salts' ) )->sign( $document );

		$this->assertNull( $this->signature->verify( $document, $foreign ) );
	}

	public function test_an_oversized_document_is_refused_before_hashing(): void {
		$document = str_repeat( 'a', FieldSignature::MAX_DOCUMENT_BYTES + 1 );

		$this->assertNull( $this->signature->verify( $document, $this->signature->sign( $document ) ) );
	}

	public function test_a_correctly_signed_but_malformed_document_does_not_verify(): void {
		$this->assertNull( $this->signature->verify( 'not json', $this->signature->sign( 'not json' ) ) );
	}

	public function test_an_empty_configuration_verifies_to_an_empty_map(): void {
		list( $document, $sig ) = $this->signed( array() );

		$this->assertSame( array(), $this->signature->verify( $document, $sig ) );
	}

	/**
	 * Unusable salts degrade to a known key rather than throwing, because
	 * this runs inside render.php where an exception would white-screen the
	 * page. The case is unreachable in practice -- Encryption throws first,
	 * so such a site cannot hold a connection and renders no form -- but the
	 * behaviour is pinned so nobody "fixes" it into a fatal later.
	 */
	public function test_unusable_salts_still_round_trip_rather_than_throwing(): void {
		$degraded = new FieldSignature( '' );

		$document = $degraded->document( array( array( 'slot' => 'custom_string_1' ) ) );

		$this->assertSame(
			array( 'custom_string_1' => false ),
			$degraded->verify( $document, $degraded->sign( $document ) )
		);
	}
}
