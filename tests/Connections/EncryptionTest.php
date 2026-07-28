<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Connections;

use Notifuse\WP\Connections\Encryption;
use WP_UnitTestCase;

class EncryptionTest extends WP_UnitTestCase {

	private Encryption $encryption;

	public function set_up(): void {
		parent::set_up();
		$this->encryption = new Encryption();
	}

	public function test_round_trip_returns_the_original_value(): void {
		$secret = 'nf_live_abc123XYZ';
		$this->assertSame( $secret, $this->encryption->decrypt( $this->encryption->encrypt( $secret ) ) );
	}

	public function test_ciphertext_does_not_contain_the_plaintext(): void {
		$this->assertStringNotContainsString( 'nf_live_abc123XYZ', $this->encryption->encrypt( 'nf_live_abc123XYZ' ) );
	}

	public function test_same_input_encrypts_differently_each_time(): void {
		$this->assertNotSame(
			$this->encryption->encrypt( 'same-value' ),
			$this->encryption->encrypt( 'same-value' )
		);
	}

	public function test_tampered_ciphertext_returns_null(): void {
		$encrypted = $this->encryption->encrypt( 'nf_live_abc123XYZ' );
		$tampered  = substr( $encrypted, 0, -4 ) . 'AAAA';
		$this->assertNull( $this->encryption->decrypt( $tampered ) );
	}

	public function test_garbage_input_returns_null(): void {
		$this->assertNull( $this->encryption->decrypt( 'not-base64-at-all!!' ) );
		$this->assertNull( $this->encryption->decrypt( '' ) );
	}

	public function test_empty_string_round_trips(): void {
		$this->assertSame( '', $this->encryption->decrypt( $this->encryption->encrypt( '' ) ) );
	}

	public function test_is_available_is_true_with_the_sites_real_salts(): void {
		$this->assertTrue( $this->encryption->isAvailable() );
	}

	public function test_is_available_is_false_when_salt_material_is_empty(): void {
		$this->assertFalse( ( new Encryption( '' ) )->isAvailable() );
	}

	public function test_is_available_is_false_for_the_wordpress_placeholder(): void {
		$this->assertFalse( ( new Encryption( 'put your unique phrase here' ) )->isAvailable() );
	}

	public function test_encrypt_throws_when_salts_are_unusable(): void {
		$this->expectException( \RuntimeException::class );
		( new Encryption( '' ) )->encrypt( 'nf_live_abc123XYZ' );
	}

	public function test_decrypt_throws_when_salts_are_unusable(): void {
		// Test that decrypt throws RuntimeException with empty salts
		$encrypted_msg = $this->encryption->encrypt( 'test' );
		$this->expectException( \RuntimeException::class );
		( new Encryption( '' ) )->decrypt( $encrypted_msg );
	}
}
