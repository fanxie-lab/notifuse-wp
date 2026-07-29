# Notifuse Custom Fields Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a Notifuse signup block capture up to five extra text inputs and write them into the contact's `custom_string_1..5` slots.

**Architecture:** The block stores a `customFields` array attribute. `render.php` emits one input per enabled slot plus an HMAC over the block's field configuration; `SubscribeService` verifies that HMAC before accepting any custom value, so an unauthenticated caller cannot write into a slot no form on the site exposes. Accepted values go to Notifuse inside the existing `contact` payload and are mirrored locally into the already-reserved `payload_json` column.

**Tech Stack:** PHP 8.2, WordPress block API v3 (`@wordpress/scripts`), PHPUnit 9.6 via `wp-env`, libsodium (already a hard dependency).

**Spec:** `docs/superpowers/specs/2026-07-29-notifuse-custom-fields-design.md`

## Global Constraints

- PHP `>=8.2`, `declare( strict_types=1 );` at the top of every PHP file.
- WordPress coding style: tabs, `array()` not `[]`, Yoda-free but spaced parens — match surrounding files exactly.
- Every user-facing string wrapped in `__()` / `esc_html__()` with text domain `notifuse-wp`.
- PHP namespace prefix `Notifuse\WP\`; PSR-4 root is `src/`. Tests are `Notifuse\WP\Tests\` rooted at `tests/`.
- Custom slots are exactly `custom_string_1` … `custom_string_5`. Number, datetime, and JSON slots are **out of scope** — do not add them.
- Slot values cap at **255 characters** (`mb_substr`, not `substr`): the upstream column is Postgres `VARCHAR(255)`, which errors on overflow rather than truncating.
- The submit endpoint must keep returning **HTTP 200** with `{outcome, message}` in every case. Never add `'required' => true` or a `validate_callback` to a REST arg on that route — both short-circuit to core's 400 error shape before the handler runs.
- A failure to verify custom fields **must not lose the signup**. Drop the fields, record the row, subscribe anyway.

**Run the full suite:** `npm run test:php`
**Run one test:** `npm run test:php -- --filter test_name`
**Build the block JS:** `npm run build`

`build/` is gitignored and untracked — never `git add` it. Run `npm run build` to verify the JS compiles, but commit only sources.

---

## File Structure

| File | Responsibility |
|---|---|
| `src/Subscribe/CustomFields.php` | **New.** Slot vocabulary; filtering posted values against an allowlist; required-field check. No I/O, no WordPress. |
| `src/Subscribe/FieldSignature.php` | **New.** Canonical serialisation of a block's field config, plus HMAC sign/verify. |
| `src/Subscribe/SubscribeService.php` | Verify, filter, enforce required, merge into contact, write `payload_json`. |
| `src/Rest/SubscribeController.php` | Three new request args. |
| `src/Api/WorkspaceRepository.php` | **New.** Reads `custom_field_labels` from the workspace. |
| `src/Connections/Connection.php` | Carries the cached label map through every wither. |
| `src/Connections/ConnectionRepository.php` | Carries the label map through `save()`. |
| `src/Admin/SettingsPage.php` | Carries the label map through the edit form; refreshes it on connection test. |
| `src/Rest/ListsController.php` | Refreshes and exposes the label map to the editor. |
| `src/Block/block.json` | `customFields` attribute. |
| `src/Block/render.php` | Renders custom inputs; emits the signed document. |
| `src/Block/view.js` | Collects custom inputs into the request body. |
| `src/Block/edit.js` | Custom fields panel; data-driven preview. |
| `src/Admin/SignupsListTable.php` | Renders captured values in the email cell. |

`src/Storage/SignupTable.php` and `uninstall.php` are **not** touched: `payload_json longtext DEFAULT NULL` is already in the `CREATE TABLE`, `record()` already accepts it (`SignupTable.php:103`), `query()` is `SELECT *`, and the column dies with the table on uninstall. `SCHEMA_VERSION` stays at **1** — there is no migration in this plan.

**Naming note:** the REST params are `notifuse_fields` and `notifuse_sig`, matching how `Honeypot::FIELD` names its own inputs. They map onto the *service's* input keys `fields_document` and `fields_signature` — the two layers use different names on purpose, since the service takes a plain array and has no notion of a request.

---

### Task 1: CustomFields vocabulary and filtering

The security-critical property here is that `filter()` iterates the **allowlist**, never the posted array. A key that was not signed can therefore never appear in the output, regardless of what was posted.

**Files:**
- Create: `src/Subscribe/CustomFields.php`
- Test: `tests/Subscribe/CustomFieldsTest.php`

**Interfaces:**
- Consumes: nothing.
- Produces:
  - `Notifuse\WP\Subscribe\CustomFields::SLOTS` — `array<int, string>`, the five slot names in order.
  - `CustomFields::MAX_LENGTH` — `int`, `255`.
  - `CustomFields::isSlot( string $name ): bool`
  - `CustomFields::filter( array $posted, array $allowed ): array` — `$allowed` is `array<string, bool>` (slot => required). Returns `array<string, string>`.
  - `CustomFields::missingRequired( array $allowed, array $accepted ): array` — returns `array<int, string>` of slot names.

- [ ] **Step 1: Write the failing test**

Create `tests/Subscribe/CustomFieldsTest.php`:

```php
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
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `npm run test:php -- --filter CustomFieldsTest`
Expected: FAIL — `Class "Notifuse\WP\Subscribe\CustomFields" not found`.

- [ ] **Step 3: Write the implementation**

Create `src/Subscribe/CustomFields.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Subscribe;

/**
 * The five Notifuse custom string slots, and the rules for accepting values
 * into them.
 *
 * Notifuse contacts carry fixed slots, not arbitrary named fields:
 * `custom_string_1` through `custom_string_5`, plus number, datetime and
 * JSON families this plugin deliberately does not support. See
 * `internal/domain/contact.go` upstream.
 */
class CustomFields {

	public const SLOTS = array(
		'custom_string_1',
		'custom_string_2',
		'custom_string_3',
		'custom_string_4',
		'custom_string_5',
	);

	/**
	 * Upstream stores these as Postgres VARCHAR(255), which raises an error
	 * on overflow rather than truncating the way MySQL does in non-strict
	 * mode. A long paste would otherwise become a failed signup, so values
	 * are capped here -- in characters, which is what VARCHAR counts.
	 */
	public const MAX_LENGTH = 255;

	public static function isSlot( string $name ): bool {
		return in_array( $name, self::SLOTS, true );
	}

	/**
	 * Reduce posted values to the slots the block actually declared.
	 *
	 * Iterates $allowed rather than $posted on purpose. The submit endpoint
	 * is unauthenticated, so $posted is attacker-controlled; driving the
	 * loop from the verified allowlist means a key that was never signed
	 * cannot reach the output no matter what arrives.
	 *
	 * @param array<string, mixed> $posted  Raw submitted values.
	 * @param array<string, bool>  $allowed Verified slot => required map.
	 * @return array<string, string>
	 */
	public static function filter( array $posted, array $allowed ): array {
		$accepted = array();

		foreach ( $allowed as $slot => $required ) {
			if ( ! isset( $posted[ $slot ] ) || ! is_scalar( $posted[ $slot ] ) ) {
				continue;
			}

			$value = trim( (string) $posted[ $slot ] );

			if ( '' === $value ) {
				continue;
			}

			$accepted[ $slot ] = mb_substr( $value, 0, self::MAX_LENGTH );
		}

		return $accepted;
	}

	/**
	 * Slots the block marked required that carry no accepted value.
	 *
	 * @param array<string, bool>   $allowed  Verified slot => required map.
	 * @param array<string, string> $accepted Output of filter().
	 * @return array<int, string>
	 */
	public static function missingRequired( array $allowed, array $accepted ): array {
		$missing = array();

		foreach ( $allowed as $slot => $required ) {
			if ( $required && ! isset( $accepted[ $slot ] ) ) {
				$missing[] = $slot;
			}
		}

		return $missing;
	}
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `npm run test:php -- --filter CustomFieldsTest`
Expected: PASS, 9 tests.

- [ ] **Step 5: Commit**

```bash
git add src/Subscribe/CustomFields.php tests/Subscribe/CustomFieldsTest.php
git commit -m "feat: add the custom string slot vocabulary and allowlist filter"
```

---

### Task 2: FieldSignature

**Files:**
- Create: `src/Subscribe/FieldSignature.php`
- Test: `tests/Subscribe/FieldSignatureTest.php`

**Interfaces:**
- Consumes: `CustomFields::isSlot()` from Task 1.
- Produces:
  - `Notifuse\WP\Subscribe\FieldSignature::FIELDS_INPUT` — `'notifuse_fields'`
  - `FieldSignature::SIGNATURE_INPUT` — `'notifuse_sig'`
  - `FieldSignature::MAX_DOCUMENT_BYTES` — `int`, `512`
  - `new FieldSignature( ?string $key_material = null )`
  - `document( array $fields ): string` — `$fields` is `array<int, array{slot: string, label?: string, required?: bool}>`. Returns canonical JSON.
  - `sign( string $document ): string` — hex HMAC-SHA256.
  - `verify( string $document, string $signature ): ?array` — returns `array<string, bool>` (slot => required) or `null`.

- [ ] **Step 1: Write the failing test**

Create `tests/Subscribe/FieldSignatureTest.php`:

```php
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
	 * Unusable salts fail closed rather than throwing: an exception here
	 * would white-screen render.php, and deriving a key from empty material
	 * would produce a fixed value identical across every affected install.
	 * Dropping the fields while keeping the signup is the degradation the
	 * design already specifies for a bad signature.
	 *
	 * @dataProvider unusableMaterialProvider
	 */
	public function test_unusable_salts_fail_closed( string $material ): void {
		$usable   = new FieldSignature( 'real-salts' );
		$degraded = new FieldSignature( $material );

		$document = $usable->document( array( array( 'slot' => 'custom_string_1' ) ) );

		$this->assertSame( '', $degraded->sign( $document ) );
		$this->assertNull( $degraded->verify( $document, $usable->sign( $document ) ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function unusableMaterialProvider(): array {
		return array(
			'empty'       => array( '' ),
			'placeholder' => array( 'put your unique phrase here' ),
		);
	}
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `npm run test:php -- --filter FieldSignatureTest`
Expected: FAIL — `Class "Notifuse\WP\Subscribe\FieldSignature" not found`.

- [ ] **Step 3: Write the implementation**

Create `src/Subscribe/FieldSignature.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Subscribe;

/**
 * Binds a block's custom field configuration to the form that carries it.
 *
 * The submit endpoint is deliberately unauthenticated (see the v1 spec,
 * section 7: a nonce is neither available on a full-page-cached response
 * nor a real barrier). That is fine while the only writable data is an
 * email on a list the site already configured; it is not fine once a
 * request can write contact attributes. So the block signs the slots it
 * declares, and the server accepts nothing else.
 *
 * What this guarantees, precisely: an attacker cannot write into a slot
 * that no block on this site exposes. It does NOT stop garbage arriving in
 * a slot a real form does expose -- nothing can, it is an open form. The
 * honeypot, time-trap and rate limiter remain the only defence there.
 *
 * The signature covers the block's configuration, never the visitor, so it
 * is byte-identical for every visitor and survives full-page caching. This
 * is the same constraint that shaped view.js's timestamp handling.
 */
class FieldSignature {

	public const FIELDS_INPUT    = 'notifuse_fields';
	public const SIGNATURE_INPUT = 'notifuse_sig';

	/**
	 * Five entries serialise to roughly 170 bytes. The cap exists so a
	 * multi-megabyte body cannot be pushed through hash_hmac() before it is
	 * rejected.
	 */
	public const MAX_DOCUMENT_BYTES = 512;

	/**
	 * Salt material backing the key. Injectable so tests can prove that a
	 * foreign key fails to verify; defaults to the site's wp-config salts,
	 * matching Connections\Encryption.
	 */
	public function __construct( private ?string $key_material = null ) {}

	/**
	 * Canonical JSON for a block's custom field configuration.
	 *
	 * Sorted by slot so that reordering the editor's attribute array cannot
	 * change the bytes, which would invalidate every cached page carrying
	 * the block. Labels are excluded: they are display-only, and keeping
	 * them out of the signed document means no author-controlled text has
	 * to be echoed back to justify a verification failure.
	 *
	 * @param array<int, array{slot?: string, label?: string, required?: bool}> $fields
	 */
	public function document( array $fields ): string {
		$entries = array();

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$slot = (string) ( $field['slot'] ?? '' );

			if ( ! CustomFields::isSlot( $slot ) || isset( $entries[ $slot ] ) ) {
				continue;
			}

			$entries[ $slot ] = ! empty( $field['required'] );
		}

		ksort( $entries );

		$document = array();
		foreach ( $entries as $slot => $required ) {
			$document[] = array( 's' => $slot, 'r' => $required );
		}

		return (string) wp_json_encode( $document );
	}

	public function sign( string $document ): string {
		if ( ! $this->hasUsableMaterial() ) {
			return '';
		}

		return hash_hmac( 'sha256', $document, $this->key() );
	}

	/**
	 * @return array<string, bool>|null Slot => required, or null when the
	 *                                  document cannot be trusted.
	 */
	public function verify( string $document, string $signature ): ?array {
		if ( ! $this->hasUsableMaterial() ) {
			return null;
		}

		if ( '' === $signature || strlen( $document ) > self::MAX_DOCUMENT_BYTES ) {
			return null;
		}

		if ( ! hash_equals( $this->sign( $document ), $signature ) ) {
			return null;
		}

		$decoded = json_decode( $document, true );

		if ( ! is_array( $decoded ) ) {
			return null;
		}

		$allowed = array();
		foreach ( $decoded as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$slot = (string) ( $entry['s'] ?? '' );

			if ( ! CustomFields::isSlot( $slot ) ) {
				continue;
			}

			$allowed[ $slot ] = ! empty( $entry['r'] );
		}

		return $allowed;
	}

	private function material(): string {
		if ( null !== $this->key_material ) {
			return $this->key_material;
		}

		return ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' )
			. ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' );
	}

	/**
	 * Whether the site has usable salt material, mirroring
	 * Encryption::isAvailable() including its placeholder check.
	 */
	private function hasUsableMaterial(): bool {
		$material = trim( $this->material() );

		if ( '' === $material ) {
			return false;
		}

		return ! str_contains( $material, 'put your unique phrase here' );
	}

	/**
	 * Unlike Encryption::key(), this deliberately does not throw when the
	 * salts are unusable: it runs inside render.php, where an exception
	 * would white-screen the page. It fails closed instead.
	 *
	 * Salts can become unusable *after* a connection was saved -- wp-config
	 * regenerated, a restore into a new environment, a secrets rotation --
	 * and forms keep rendering when they do: ConnectionRepository::all()
	 * catches the decrypt failure and substitutes an empty api_key rather
	 * than dropping the connection, and render.php gates only on the block
	 * attributes. Deriving a key from empty material on that site would
	 * produce a fixed value, identical across every affected install and
	 * derivable from this file, forging the very allowlist this class
	 * exists to enforce.
	 *
	 * So sign() returns '' and verify() returns null when material is
	 * unusable. The result is the degradation the design already specifies
	 * for a bad signature: custom fields are dropped, the signup survives.
	 */
	private function key(): string {
		return hash( 'sha256', 'notifuse-custom-fields|' . $this->material(), true );
	}
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `npm run test:php -- --filter FieldSignatureTest`
Expected: PASS, 11 tests.

- [ ] **Step 5: Commit**

```bash
git add src/Subscribe/FieldSignature.php tests/Subscribe/FieldSignatureTest.php
git commit -m "feat: sign the block's custom field config into the rendered form"
```

---

### Task 3: SubscribeService accepts custom fields

**Files:**
- Modify: `src/Subscribe/SubscribeService.php` (constructor; `subscribe()` around lines 49-135)
- Test: `tests/Subscribe/SubscribeServiceTest.php` (append)

**Interfaces:**
- Consumes: `CustomFields::filter()`, `CustomFields::missingRequired()` (Task 1); `FieldSignature::document()`, `sign()`, `verify()` (Task 2).
- Produces: `SubscribeService::__construct()` gains a sixth parameter, `?FieldSignature $signature = null`, after `$client_factory`. Three new `subscribe()` `$input` keys: `custom` (`array<string, mixed>`), `fields_document` (`string`), `fields_signature` (`string`).

`Plugin.php` is **not** modified — the new parameter defaults, exactly as `$client_factory` already does.

- [ ] **Step 1: Write the failing tests**

Append to `tests/Subscribe/SubscribeServiceTest.php`, inside the class. Also add `use Notifuse\WP\Subscribe\FieldSignature;` to the imports at the top of the file.

```php
	private function signature(): FieldSignature {
		return new FieldSignature( 'test-key-material' );
	}

	/**
	 * @param array<int, array<string, mixed>> $fields
	 * @param array<string, string>            $values
	 * @return array<string, mixed>
	 */
	private function withCustom( array $fields, array $values ): array {
		$document = $this->signature()->document( $fields );

		return $this->input(
			array(
				'custom'           => $values,
				'fields_document'  => $document,
				'fields_signature' => $this->signature()->sign( $document ),
			)
		);
	}

	private function serviceWithSignature(): SubscribeService {
		return new SubscribeService(
			$this->connections,
			$this->table,
			new OutcomeResolver(),
			static fn( Connection $c ): Client => new Client( $c->base_url, $c->api_key ),
			$this->signature()
		);
	}

	public function test_a_signed_custom_field_reaches_the_contact_payload(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->serviceWithSignature()->subscribe(
			$this->withCustom(
				array( array( 'slot' => 'custom_string_1' ) ),
				array( 'custom_string_1' => 'Acme' )
			)
		);

		$body = json_decode( $this->requests[0]['args']['body'], true );

		$this->assertSame( 'Acme', $body['contact']['custom_string_1'] );
	}

	public function test_an_unsigned_slot_is_stripped_from_the_contact_payload(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->serviceWithSignature()->subscribe(
			$this->withCustom(
				array( array( 'slot' => 'custom_string_1' ) ),
				array( 'custom_string_1' => 'Acme', 'custom_string_4' => 'sneaked in' )
			)
		);

		$body = json_decode( $this->requests[0]['args']['body'], true );

		$this->assertSame( 'Acme', $body['contact']['custom_string_1'] );
		$this->assertArrayNotHasKey( 'custom_string_4', $body['contact'] );
	}

	public function test_a_forged_signature_drops_the_fields_but_still_subscribes(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$input                     = $this->withCustom(
			array( array( 'slot' => 'custom_string_1' ) ),
			array( 'custom_string_1' => 'Acme' )
		);
		$input['fields_signature'] = str_repeat( 'a', 64 );

		$result = $this->serviceWithSignature()->subscribe( $input );

		$body = json_decode( $this->requests[0]['args']['body'], true );

		$this->assertSame( OutcomeResolver::OUTCOME_PENDING, $result->outcome );
		$this->assertGreaterThan( 0, $result->signup_id );
		$this->assertArrayNotHasKey( 'custom_string_1', $body['contact'] );
	}

	public function test_a_submission_without_any_custom_fields_is_unchanged(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$result = $this->serviceWithSignature()->subscribe( $this->input() );

		$body = json_decode( $this->requests[0]['args']['body'], true );

		$this->assertSame( OutcomeResolver::OUTCOME_PENDING, $result->outcome );
		$this->assertSame( 'ada@example.com', $body['contact']['email'] );
	}

	public function test_a_blank_required_slot_is_rejected_without_writing_a_row(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$result = $this->serviceWithSignature()->subscribe(
			$this->withCustom(
				array( array( 'slot' => 'custom_string_1', 'required' => true ) ),
				array( 'custom_string_1' => '   ' )
			)
		);

		$this->assertSame( OutcomeResolver::OUTCOME_ERROR, $result->outcome );
		$this->assertSame( 0, $result->signup_id );
		$this->assertSame( 0, $this->table->count() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_an_optional_blank_slot_is_simply_omitted(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->serviceWithSignature()->subscribe(
			$this->withCustom(
				array( array( 'slot' => 'custom_string_1', 'required' => false ) ),
				array( 'custom_string_1' => '' )
			)
		);

		$body = json_decode( $this->requests[0]['args']['body'], true );

		$this->assertArrayNotHasKey( 'custom_string_1', $body['contact'] );
	}

	public function test_accepted_values_are_mirrored_into_payload_json(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$result = $this->serviceWithSignature()->subscribe(
			$this->withCustom(
				array( array( 'slot' => 'custom_string_1' ) ),
				array( 'custom_string_1' => 'Acme' )
			)
		);

		$row = $this->table->find( $result->signup_id );

		$this->assertSame(
			array( 'custom_string_1' => 'Acme' ),
			json_decode( (string) $row['payload_json'], true )
		);
	}

	public function test_payload_json_survives_a_transport_failure(): void {
		add_filter(
			'pre_http_request',
			static fn() => new \WP_Error( 'http_request_failed', 'down' ),
			10,
			3
		);

		$result = $this->serviceWithSignature()->subscribe(
			$this->withCustom(
				array( array( 'slot' => 'custom_string_1' ) ),
				array( 'custom_string_1' => 'Acme' )
			)
		);

		$row = $this->table->find( $result->signup_id );

		$this->assertSame( 'failed', $row['submit_state'] );
		$this->assertSame(
			array( 'custom_string_1' => 'Acme' ),
			json_decode( (string) $row['payload_json'], true )
		);
	}

	public function test_payload_json_survives_an_unknown_list(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$result = $this->serviceWithSignature()->subscribe(
			array_merge(
				$this->withCustom(
					array( array( 'slot' => 'custom_string_1' ) ),
					array( 'custom_string_1' => 'Acme' )
				),
				array( 'list_id' => 'gone' )
			)
		);

		$row = $this->table->find( $result->signup_id );

		$this->assertSame( OutcomeResolver::OUTCOME_ERROR, $result->outcome );
		$this->assertSame(
			array( 'custom_string_1' => 'Acme' ),
			json_decode( (string) $row['payload_json'], true )
		);
	}

	public function test_payload_json_is_null_when_nothing_was_captured(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$result = $this->serviceWithSignature()->subscribe( $this->input() );

		$this->assertNull( $this->table->find( $result->signup_id )['payload_json'] );
	}
```

`SignupTable::find( int $id ): ?array` already exists (`src/Storage/SignupTable.php:230`) and selects `*`, so `payload_json` is present on the returned row without any storage change.

- [ ] **Step 2: Run the tests to verify they fail**

Run: `npm run test:php -- --filter SubscribeServiceTest`
Expected: FAIL — the new tests error on the sixth constructor argument; the pre-existing tests still pass.

- [ ] **Step 3: Add the constructor parameter**

In `src/Subscribe/SubscribeService.php`, extend the constructor. No `use` statement is needed for `FieldSignature` or `CustomFields` — both live in `Notifuse\WP\Subscribe`, the same namespace as this class.

```php
	private FieldSignature $signature;

	public function __construct(
		private ConnectionRepository $connections,
		private SignupTable $table,
		private OutcomeResolver $resolver,
		?callable $client_factory = null,
		?FieldSignature $signature = null
	) {
		$this->client_factory = $client_factory
			?? static fn( Connection $c ): Client => new Client( $c->base_url, $c->api_key );

		$this->signature = $signature ?? new FieldSignature();
	}
```

- [ ] **Step 4: Accept and filter the custom fields**

In `subscribe()`, immediately **after** the `null === $connection` guard returns and **before** `$list_id` is read, insert:

```php
		// Verified before anything else touches these values: the endpoint is
		// unauthenticated, so the posted keys are attacker-controlled until
		// the block's own signature says otherwise.
		$allowed = $this->signature->verify(
			(string) ( $input['fields_document'] ?? '' ),
			(string) ( $input['fields_signature'] ?? '' )
		);

		if ( null === $allowed ) {
			// A missing, malformed or forged document drops the custom values
			// and lets the signup through. Spec section 7 holds that an outage
			// never loses a lead; a bad signature must not either.
			if ( '' !== (string) ( $input['fields_signature'] ?? '' ) ) {
				$this->log( $connection, (string) ( $input['list_id'] ?? '' ), 'notifuse_bad_field_signature', 'custom fields dropped' );
			}

			$allowed = array();
		}

		$custom = CustomFields::filter(
			is_array( $input['custom'] ?? null ) ? $input['custom'] : array(),
			$allowed
		);

		if ( array() !== CustomFields::missingRequired( $allowed, $custom ) ) {
			// Deliberately generic: labels are unsigned author text, and
			// echoing one back would reflect it into the response for no
			// benefit -- the browser already highlights the empty field.
			return new SubscribeResult(
				OutcomeResolver::OUTCOME_ERROR,
				0,
				__( 'Please fill in all required fields.', 'notifuse-wp' )
			);
		}
```

Then merge into the contact — change the existing `$contact` block so the custom values follow the name fields:

```php
		$contact = array( 'email' => $email );
		foreach ( array( 'first_name', 'last_name' ) as $field ) {
			$value = trim( (string) ( $input[ $field ] ?? '' ) );
			if ( '' !== $value ) {
				$contact[ $field ] = $value;
			}
		}

		$contact = array_merge( $contact, $custom );
```

And add one entry to `$base_row` so every path — success, unknown list, transport failure — carries it:

```php
			'payload_json'   => array() !== $custom ? (string) wp_json_encode( $custom ) : null,
```

- [ ] **Step 5: Run the tests to verify they pass**

Run: `npm run test:php -- --filter SubscribeServiceTest`
Expected: PASS — the pre-existing tests plus 10 new ones.

- [ ] **Step 6: Run the full suite**

Run: `npm run test:php`
Expected: PASS. Nothing else consumes `payload_json` yet, so no other test should move.

- [ ] **Step 7: Commit**

```bash
git add src/Subscribe/SubscribeService.php tests/Subscribe/SubscribeServiceTest.php
git commit -m "feat: accept signed custom string fields on the subscribe path"
```

---

### Task 4: SubscribeController request args

**Files:**
- Modify: `src/Rest/SubscribeController.php` (`registerRoute()` args array; `handle()` service call)
- Test: `tests/Rest/SubscribeControllerTest.php` (append)

**Interfaces:**
- Consumes: `CustomFields::isSlot()`; `FieldSignature::FIELDS_INPUT`, `FieldSignature::SIGNATURE_INPUT`.
- Produces: the route accepts `custom` (object), `notifuse_fields` (string), `notifuse_sig` (string), and maps them to the service's `custom`, `fields_document`, `fields_signature` input keys.

- [ ] **Step 1: Write the failing test**

Append to `tests/Rest/SubscribeControllerTest.php`. Match the existing file's request-dispatch helper — if it builds a `WP_REST_Request` directly, follow that shape rather than the sketch below.

```php
	public function test_only_valid_slot_keys_survive_sanitisation(): void {
		$request = new \WP_REST_Request( 'POST', '/notifuse/v1/subscribe' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'custom' => array(
						'custom_string_1' => '  Acme  ',
						'custom_number_1' => '42',
						'evil'            => 'x',
					),
				)
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array( 'custom_string_1' => 'Acme' ),
			$request->get_param( 'custom' )
		);
	}

	public function test_a_missing_custom_object_still_returns_the_standard_shape(): void {
		$request = new \WP_REST_Request( 'POST', '/notifuse/v1/subscribe' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'email' => 'ada@example.com' ) ) );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'outcome', $response->get_data() );
		$this->assertArrayHasKey( 'message', $response->get_data() );
	}

	public function test_the_signed_document_is_not_rewritten_by_sanitisation(): void {
		$document = '[{"s":"custom_string_1","r":true}]';

		$request = new \WP_REST_Request( 'POST', '/notifuse/v1/subscribe' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode( array( \Notifuse\WP\Subscribe\FieldSignature::FIELDS_INPUT => $document ) )
		);

		rest_do_request( $request );

		$this->assertSame(
			$document,
			$request->get_param( \Notifuse\WP\Subscribe\FieldSignature::FIELDS_INPUT )
		);
	}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `npm run test:php -- --filter SubscribeControllerTest`
Expected: FAIL — `custom` comes back as the raw posted array (unsanitised), and the `notifuse_fields` param is `null`.

- [ ] **Step 3: Add the args**

In `src/Rest/SubscribeController.php`, add the imports:

```php
use Notifuse\WP\Subscribe\CustomFields;
use Notifuse\WP\Subscribe\FieldSignature;
```

Add these three entries to the `'args'` array, after `'post_id'`:

```php
						'custom'                        => array(
							'type'              => 'object',
							'default'           => array(),
							'sanitize_callback' => static function ( $value ): array {
								if ( ! is_array( $value ) ) {
									return array();
								}

								$clean = array();
								foreach ( $value as $key => $item ) {
									if ( ! CustomFields::isSlot( (string) $key ) || ! is_scalar( $item ) ) {
										continue;
									}

									$clean[ (string) $key ] = sanitize_text_field( (string) $item );
								}

								return $clean;
							},
						),
						FieldSignature::FIELDS_INPUT    => array(
							'type'    => 'string',
							'default' => '',
							// No sanitize_callback on purpose: this is canonical
							// JSON whose bytes must reach the HMAC verbatim, and
							// sanitize_text_field() would rewrite them into a
							// guaranteed mismatch. No validate_callback either --
							// a failing one short-circuits to core's 400 shape
							// before handle() runs, breaking the always-200
							// contract this endpoint promises the block. The value
							// is only ever hashed and json_decode()d, never
							// rendered, and FieldSignature caps its length.
						),
						FieldSignature::SIGNATURE_INPUT => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
```

- [ ] **Step 4: Pass them to the service**

In `handle()`, extend the `subscribe()` argument array:

```php
					'custom'           => (array) $request->get_param( 'custom' ),
					'fields_document'  => (string) $request->get_param( FieldSignature::FIELDS_INPUT ),
					'fields_signature' => (string) $request->get_param( FieldSignature::SIGNATURE_INPUT ),
```

- [ ] **Step 5: Run the tests to verify they pass**

Run: `npm run test:php -- --filter SubscribeControllerTest`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add src/Rest/SubscribeController.php tests/Rest/SubscribeControllerTest.php
git commit -m "feat: accept custom field params on the subscribe route"
```

---

### Task 5: WorkspaceRepository label discovery

**Files:**
- Create: `src/Api/WorkspaceRepository.php`
- Test: `tests/Api/WorkspaceRepositoryTest.php`

**Interfaces:**
- Consumes: `Notifuse\WP\Api\Client::get()`; `CustomFields::isSlot()`.
- Produces:
  - `Notifuse\WP\Api\WorkspaceRepository::PATH` — `'/api/workspaces.get'`
  - `new WorkspaceRepository( Client $client, string $workspace_id )`
  - `customFieldLabels(): array|WP_Error` — returns `array<string, string>`.

Upstream facts this encodes, verified 2026-07-29: the query parameter is **`id`**, not `workspace_id` (`internal/http/workspace_handler.go:119`); the response envelope is `{"workspace": {"settings": {"custom_field_labels": {…}}}}` (same file, line 139).

- [ ] **Step 1: Write the failing test**

Create `tests/Api/WorkspaceRepositoryTest.php`. Mirror the transport-faking style in `tests/Api/ListRepositoryTest.php` — read that file first and match it.

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Api;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Api\WorkspaceRepository;
use WP_UnitTestCase;

class WorkspaceRepositoryTest extends WP_UnitTestCase {

	/** @var array<int, string> */
	private array $urls = array();

	public function set_up(): void {
		parent::set_up();
		$this->urls = array();
	}

	private function fakeResponse( int $status, string $body ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $status, $body ) {
				$this->urls[] = $url;
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array( 'code' => $status, 'message' => '' ),
				);
			},
			10,
			3
		);
	}

	private function repository(): WorkspaceRepository {
		return new WorkspaceRepository( new Client( 'https://mail.example.com', 'secret-key' ), 'ws_1' );
	}

	public function test_it_reads_the_label_map_from_the_workspace_envelope(): void {
		$this->fakeResponse(
			200,
			'{"workspace":{"settings":{"custom_field_labels":{"custom_string_1":"Company","custom_string_3":"Plan"}}}}'
		);

		$this->assertSame(
			array( 'custom_string_1' => 'Company', 'custom_string_3' => 'Plan' ),
			$this->repository()->customFieldLabels()
		);
	}

	public function test_it_asks_for_the_workspace_by_the_id_parameter(): void {
		$this->fakeResponse( 200, '{"workspace":{"settings":{"custom_field_labels":{}}}}' );

		$this->repository()->customFieldLabels();

		$this->assertStringContainsString( '/api/workspaces.get', $this->urls[0] );
		$this->assertStringContainsString( 'id=ws_1', $this->urls[0] );
	}

	public function test_labels_for_unsupported_slot_families_are_discarded(): void {
		$this->fakeResponse(
			200,
			'{"workspace":{"settings":{"custom_field_labels":{"custom_string_1":"Company","custom_number_1":"Score","custom_json_2":"Blob"}}}}'
		);

		$this->assertSame(
			array( 'custom_string_1' => 'Company' ),
			$this->repository()->customFieldLabels()
		);
	}

	public function test_a_missing_settings_key_yields_an_empty_map(): void {
		$this->fakeResponse( 200, '{"workspace":{}}' );

		$this->assertSame( array(), $this->repository()->customFieldLabels() );
	}

	public function test_a_non_map_label_value_yields_an_empty_map(): void {
		$this->fakeResponse( 200, '{"workspace":{"settings":{"custom_field_labels":"nope"}}}' );

		$this->assertSame( array(), $this->repository()->customFieldLabels() );
	}

	public function test_blank_and_non_string_labels_are_discarded(): void {
		$this->fakeResponse(
			200,
			'{"workspace":{"settings":{"custom_field_labels":{"custom_string_1":"","custom_string_2":5,"custom_string_3":"Plan"}}}}'
		);

		$this->assertSame( array( 'custom_string_3' => 'Plan' ), $this->repository()->customFieldLabels() );
	}

	public function test_an_unauthorised_response_is_returned_as_an_error(): void {
		$this->fakeResponse( 401, '{"error":"nope"}' );

		$result = $this->repository()->customFieldLabels();

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_unauthorized', $result->get_error_code() );
	}

	public function test_a_missing_route_is_returned_as_an_error(): void {
		$this->fakeResponse( 404, '' );

		$this->assertWPError( $this->repository()->customFieldLabels() );
	}
}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `npm run test:php -- --filter WorkspaceRepositoryTest`
Expected: FAIL — `Class "Notifuse\WP\Api\WorkspaceRepository" not found`.

- [ ] **Step 3: Write the implementation**

Create `src/Api/WorkspaceRepository.php`:

```php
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
```

- [ ] **Step 4: Run the tests to verify they pass**

Run: `npm run test:php -- --filter WorkspaceRepositoryTest`
Expected: PASS, 8 tests.

- [ ] **Step 5: Commit**

```bash
git add src/Api/WorkspaceRepository.php tests/Api/WorkspaceRepositoryTest.php
git commit -m "feat: read workspace custom field labels"
```

---

### Task 6: Cache labels on the connection

**The trap in this task:** `Connection` is reconstructed in three places outside its own withers — `ConnectionRepository::save()` (line 54) and `SettingsPage.php` (line 217), plus `Connection::withLists()` itself. Every one must carry the new property through. Missing one reproduces the exact bug commit `4a25b2e` fixed, where a label edit silently emptied the list cache. The tests below cover all three paths.

**Files:**
- Modify: `src/Connections/Connection.php` (constructor, `toArray()`, `fromArray()`, `withLists()`)
- Modify: `src/Connections/ConnectionRepository.php:54-62`
- Modify: `src/Admin/SettingsPage.php:216-231` (construction) and `:95-141` (`testConnection()`)
- Modify: `src/Rest/ListsController.php` (`handle()` payload, `refresh()`)
- Test: `tests/Connections/ConnectionRepositoryTest.php`, `tests/Admin/SettingsPageTest.php`, `tests/Rest/ListsControllerTest.php` (append to each)

**Interfaces:**
- Consumes: `WorkspaceRepository::customFieldLabels()` (Task 5).
- Produces:
  - `Connection::__construct()` gains a final parameter `array $custom_field_labels = array()`, exposed as the readonly property `$custom_field_labels` (`array<string, string>`).
  - `Connection::withCustomFieldLabels( array $labels ): self`
  - `ListsController`'s `/notifuse/v1/connections` payload gains `custom_field_labels` per connection.

- [ ] **Step 1: Write the failing tests**

Append to `tests/Connections/ConnectionRepositoryTest.php`:

```php
	public function test_custom_field_labels_round_trip_through_storage(): void {
		$saved = $this->repo->save(
			new Connection(
				id: 'conn_labels',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				custom_field_labels: array( 'custom_string_1' => 'Company' )
			)
		);

		$this->assertSame(
			array( 'custom_string_1' => 'Company' ),
			$this->repo->find( $saved->id )->custom_field_labels
		);
	}

	public function test_a_connection_stored_before_labels_existed_still_loads(): void {
		update_option(
			ConnectionRepository::OPTION,
			array(
				'conn_old' => array(
					'id'           => 'conn_old',
					'label'        => 'Legacy',
					'base_url'     => 'https://mail.example.com',
					'workspace_id' => 'ws_1',
					'api_key'      => ( new Encryption() )->encrypt( 'secret-key' ),
					'lists_cache'  => array(),
					'cached_at'    => 0,
				),
			),
			false
		);

		$this->assertSame( array(), $this->repo->find( 'conn_old' )->custom_field_labels );
	}

	public function test_saving_preserves_labels_the_caller_passed_through(): void {
		$connection = $this->repo->save(
			new Connection(
				id: 'conn_keep',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				custom_field_labels: array( 'custom_string_2' => 'Referral' )
			)
		);

		$refreshed = $this->repo->save( $connection->withLists( array(), time() ) );

		$this->assertSame( array( 'custom_string_2' => 'Referral' ), $refreshed->custom_field_labels );
	}
```

The fixture property is `$this->repo` (`tests/Connections/ConnectionRepositoryTest.php:13`), and `Connection`, `ConnectionRepository` and `Encryption` are all already imported there.

Append to `tests/Admin/SettingsPageTest.php`. The save entry point is `saveConnection( array $input ): array` (`src/Admin/SettingsPage.php:179`) — `handleSave()` takes no arguments and reads superglobals, so it is the wrong seam for a test. The fixture exposes `$this->page` but no repository property, so build one inline:

```php
	public function test_editing_a_connection_label_does_not_drop_custom_field_labels(): void {
		$connections = new ConnectionRepository( new Encryption() );

		$existing = $connections->save(
			new Connection(
				id: 'conn_edit',
				label: 'Before',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				custom_field_labels: array( 'custom_string_1' => 'Company' )
			)
		);

		add_filter(
			'pre_http_request',
			static fn() => new \WP_Error( 'http_request_failed', 'down' ),
			10,
			3
		);

		$this->page->saveConnection(
			array(
				'id'           => $existing->id,
				'label'        => 'After',
				'base_url'     => 'https://mail.example.com',
				'workspace_id' => 'ws_1',
				'api_key'      => '',
			)
		);

		$this->assertSame(
			array( 'custom_string_1' => 'Company' ),
			$connections->find( $existing->id )->custom_field_labels
		);
	}
```

The failing transport is deliberate: it forces `testConnection()` down its error path, proving the labels survive a *label edit that could not reach the server* — the exact shape of the bug commit `4a25b2e` fixed for `lists_cache`.

- [ ] **Step 2: Run the tests to verify they fail**

Run: `npm run test:php -- --filter "ConnectionRepositoryTest|SettingsPageTest"`
Expected: FAIL — `Unknown named parameter $custom_field_labels`.

- [ ] **Step 3: Extend Connection**

In `src/Connections/Connection.php`, add the constructor parameter:

```php
	/**
	 * @param array<int, array<string, mixed>> $lists_cache
	 * @param array<string, string>            $custom_field_labels
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $label,
		public readonly string $base_url,
		public readonly string $workspace_id,
		public readonly string $api_key,
		public readonly array $lists_cache = array(),
		public readonly int $cached_at = 0,
		public readonly array $custom_field_labels = array()
	) {}
```

Add the key to `toArray()`:

```php
			'custom_field_labels' => $this->custom_field_labels,
```

And to `fromArray()` — defaulting to `array()` so options written before this change still load:

```php
			custom_field_labels: is_array( $data['custom_field_labels'] ?? null ) ? $data['custom_field_labels'] : array(),
```

Carry it through `withLists()`, which every discovery refresh funnels into:

```php
	public function withLists( array $lists, int $cached_at ): self {
		return new self(
			id: $this->id,
			label: $this->label,
			base_url: $this->base_url,
			workspace_id: $this->workspace_id,
			api_key: $this->api_key,
			lists_cache: $lists,
			cached_at: $cached_at,
			custom_field_labels: $this->custom_field_labels
		);
	}
```

And add the new wither:

```php
	/**
	 * Copy with a refreshed custom field label map.
	 *
	 * Separate from withLists() because label discovery and list discovery
	 * fail independently: a Notifuse version without `workspaces.get` must
	 * still be able to refresh its lists, and vice versa.
	 *
	 * @param array<string, string> $labels
	 */
	public function withCustomFieldLabels( array $labels ): self {
		return new self(
			id: $this->id,
			label: $this->label,
			base_url: $this->base_url,
			workspace_id: $this->workspace_id,
			api_key: $this->api_key,
			lists_cache: $this->lists_cache,
			cached_at: $this->cached_at,
			custom_field_labels: $labels
		);
	}
```

- [ ] **Step 4: Carry it through the two external construction sites**

`src/Connections/ConnectionRepository.php`, in `save()`'s `$normalized`:

```php
			cached_at: $connection->cached_at,
			custom_field_labels: $connection->custom_field_labels
```

`src/Admin/SettingsPage.php`, in the `new Connection(` at line 217 — extend the existing preserve-discovery-state comment's intent to labels:

```php
				lists_cache: null !== $existing ? $existing->lists_cache : array(),
				cached_at: null !== $existing ? $existing->cached_at : 0,
				custom_field_labels: null !== $existing ? $existing->custom_field_labels : array()
```

- [ ] **Step 5: Run the tests to verify they pass**

Run: `npm run test:php -- --filter "ConnectionRepositoryTest|SettingsPageTest"`
Expected: PASS.

- [ ] **Step 6: Refresh labels wherever lists refresh**

In `src/Admin/SettingsPage.php`, add the import:

```php
use Notifuse\WP\Api\WorkspaceRepository;
```

In `testConnection()`, on the success path — replace the existing `$this->connections->save( $connection->withDiscoveredLists( … ) );` call with:

```php
		$refreshed = $connection->withDiscoveredLists(
			array_map( static fn( $list ): array => $list->toArray(), $lists ),
			time()
		);

		// Labels are a display hint, so a failure here is silent: the editor
		// falls back to bare slot names and nothing else changes. Never let
		// this turn a working connection test into a failed one.
		$labels = ( new WorkspaceRepository(
			new Client( $connection->base_url, $connection->api_key ),
			$connection->workspace_id
		) )->customFieldLabels();

		if ( ! is_wp_error( $labels ) ) {
			$refreshed = $refreshed->withCustomFieldLabels( $labels );
		}

		$this->connections->save( $refreshed );
```

Apply the same shape in `src/Rest/ListsController.php::refresh()`, and expose the map in `handle()`'s payload:

```php
					'custom_field_labels' => $connection->custom_field_labels,
```

- [ ] **Step 7: Test the editor payload**

Append to `tests/Rest/ListsControllerTest.php`:

```php
	public function test_the_payload_exposes_the_custom_field_labels(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		( new ConnectionRepository( new Encryption() ) )->save(
			new Connection(
				id: 'conn_labels',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				custom_field_labels: array( 'custom_string_1' => 'Company' )
			)
		);

		$response = rest_do_request( new WP_REST_Request( 'GET', '/notifuse/v1/connections' ) );

		$row = current(
			array_filter( $response->get_data(), static fn( array $c ): bool => 'conn_labels' === $c['id'] )
		);

		$this->assertSame( array( 'custom_string_1' => 'Company' ), $row['custom_field_labels'] );
	}
```

`ListsControllerTest` has no repository property — it saves inline in `set_up()` — and the route's permission callback requires `edit_posts`, so the user must be set explicitly. `Connection`, `ConnectionRepository`, `Encryption` and `WP_REST_Request` are all already imported in that file.

- [ ] **Step 8: Run the full suite**

Run: `npm run test:php`
Expected: PASS.

- [ ] **Step 9: Commit**

```bash
git add src/Connections/Connection.php src/Connections/ConnectionRepository.php \
        src/Admin/SettingsPage.php src/Rest/ListsController.php \
        tests/Connections/ConnectionRepositoryTest.php tests/Admin/SettingsPageTest.php \
        tests/Rest/ListsControllerTest.php
git commit -m "feat: cache workspace custom field labels on the connection"
```

---

### Task 7: Render the fields and the signed document

**Files:**
- Modify: `src/Block/block.json` (attributes)
- Modify: `src/Block/render.php`
- Modify: `src/Block/view.js`
- Test: `tests/Block/RenderTest.php` (append)

**Interfaces:**
- Consumes: `CustomFields::isSlot()`; `FieldSignature::document()`, `sign()`, `FIELDS_INPUT`, `SIGNATURE_INPUT`.
- Produces: the `customFields` block attribute — `array<int, array{slot: string, label: string, required: bool}>`; form inputs named `custom_string_N`; the two hidden signature inputs.

- [ ] **Step 1: Write the failing tests**

Append to `tests/Block/RenderTest.php`. Match the existing helper that renders the block — the sketch below assumes one named `render()`.

```php
	public function test_an_enabled_slot_renders_a_labelled_input(): void {
		$html = $this->render(
			array(
				'connectionId' => 'conn_test',
				'listId'       => 'news',
				'customFields' => array(
					array( 'slot' => 'custom_string_1', 'label' => 'Company', 'required' => false ),
				),
			)
		);

		$this->assertStringContainsString( 'name="custom_string_1"', $html );
		$this->assertStringContainsString( 'Company', $html );
	}

	public function test_a_required_slot_renders_the_required_attribute(): void {
		$html = $this->render(
			array(
				'connectionId' => 'conn_test',
				'listId'       => 'news',
				'customFields' => array(
					array( 'slot' => 'custom_string_1', 'label' => 'Company', 'required' => true ),
				),
			)
		);

		$this->assertMatchesRegularExpression( '/name="custom_string_1"[^>]*required/s', $html );
	}

	public function test_an_unknown_slot_is_not_rendered(): void {
		$html = $this->render(
			array(
				'connectionId' => 'conn_test',
				'listId'       => 'news',
				'customFields' => array(
					array( 'slot' => 'custom_number_1', 'label' => 'Score' ),
				),
			)
		);

		$this->assertStringNotContainsString( 'custom_number_1', $html );
	}

	public function test_the_rendered_signature_verifies_against_the_rendered_document(): void {
		$html = $this->render(
			array(
				'connectionId' => 'conn_test',
				'listId'       => 'news',
				'customFields' => array(
					array( 'slot' => 'custom_string_1', 'label' => 'Company', 'required' => true ),
				),
			)
		);

		preg_match( '/name="notifuse_fields"\s+value=\'([^\']*)\'/', $html, $document );
		preg_match( '/name="notifuse_sig"\s+value="([^"]*)"/', $html, $signature );

		$this->assertNotEmpty( $document[1] ?? '' );
		$this->assertNotEmpty( $signature[1] ?? '' );

		$this->assertSame(
			array( 'custom_string_1' => true ),
			( new \Notifuse\WP\Subscribe\FieldSignature() )->verify(
				html_entity_decode( $document[1], ENT_QUOTES ),
				$signature[1]
			)
		);
	}

	public function test_a_block_with_no_custom_fields_still_emits_a_signed_empty_document(): void {
		$html = $this->render( array( 'connectionId' => 'conn_test', 'listId' => 'news' ) );

		$this->assertStringContainsString( 'name="notifuse_fields"', $html );
		$this->assertStringContainsString( 'name="notifuse_sig"', $html );
	}
```

> The two `preg_match` patterns must match the quoting `render.php` actually emits. If the assertions fail on quoting rather than on content, fix the pattern, not the markup.

- [ ] **Step 2: Run the tests to verify they fail**

Run: `npm run test:php -- --filter RenderTest`
Expected: FAIL — no `custom_string_1` input and no hidden signature inputs.

- [ ] **Step 3: Add the block attribute**

In `src/Block/block.json`, add to `"attributes"`:

```json
    "customFields":     { "type": "array",  "default": [] },
```

- [ ] **Step 4: Render the fields and the document**

In `src/Block/render.php`, add the imports next to the existing `use Notifuse\WP\Security\Honeypot;`:

```php
use Notifuse\WP\Subscribe\CustomFields;
use Notifuse\WP\Subscribe\FieldSignature;
```

After `$notifuse_style` is set, normalise the attribute:

```php
// Normalised here rather than trusted: post content is editable by any user
// who can edit the post, and the signed document must only ever describe
// slots this plugin actually supports.
$notifuse_custom = array();
foreach ( (array) ( $attributes['customFields'] ?? array() ) as $notifuse_entry ) {
	if ( ! is_array( $notifuse_entry ) ) {
		continue;
	}

	$notifuse_slot = (string) ( $notifuse_entry['slot'] ?? '' );

	if ( ! CustomFields::isSlot( $notifuse_slot ) ) {
		continue;
	}

	$notifuse_custom[ $notifuse_slot ] = array(
		'slot'     => $notifuse_slot,
		'label'    => (string) ( $notifuse_entry['label'] ?? '' ),
		'required' => ! empty( $notifuse_entry['required'] ),
	);
}

$notifuse_custom    = array_values( $notifuse_custom );
$notifuse_signature = new FieldSignature();
$notifuse_document  = $notifuse_signature->document( $notifuse_custom );
```

Render the inputs — insert this between the last-name block and the email block, so custom fields sit above the email input:

```php
			foreach ( $notifuse_custom as $notifuse_index => $notifuse_entry ) {
				$notifuse_field(
					$notifuse_entry['slot'],
					'text',
					$notifuse_entry['label'],
					'',
					$notifuse_instance . '-custom-' . $notifuse_index,
					$notifuse_entry['required'],
					// "off" rather than a real token: what a slot means is
					// site-specific, so any guess ("organization", "url") would
					// have browsers autofilling unrelated saved values into it.
					'off'
				);
			}
```

Emit the hidden inputs alongside the existing honeypot timestamp input:

```php
		<input
			type="hidden"
			name="<?php echo esc_attr( FieldSignature::FIELDS_INPUT ); ?>"
			value='<?php echo esc_attr( $notifuse_document ); ?>'
		/>

		<input
			type="hidden"
			name="<?php echo esc_attr( FieldSignature::SIGNATURE_INPUT ); ?>"
			value="<?php echo esc_attr( $notifuse_signature->sign( $notifuse_document ) ); ?>"
		/>
```

- [ ] **Step 5: Collect the values client-side**

In `src/Block/view.js`, inside `handleSubmit`, extend the `body` object. Add after the existing `last_name` line:

```js
		custom: Object.fromEntries(
			Array.from( data.entries() ).filter( ( [ key ] ) =>
				key.startsWith( 'custom_string_' )
			)
		),
		notifuse_fields: data.get( 'notifuse_fields' ) || '',
		notifuse_sig: data.get( 'notifuse_sig' ) || '',
```

- [ ] **Step 6: Run the tests to verify they pass**

Run: `npm run test:php -- --filter RenderTest`
Expected: PASS.

- [ ] **Step 7: Build and run the full suite**

Run: `npm run build && npm run test:php`
Expected: build succeeds, full suite passes.

- [ ] **Step 8: Commit**

```bash
git add src/Block/block.json src/Block/render.php src/Block/view.js tests/Block/RenderTest.php
git commit -m "feat: render custom string fields and their signed configuration"
```

---

### Task 8: Editor panel

No PHP test covers `edit.js` — this repo has no JS test harness, and adding one is out of scope. Verification is manual, specified in Step 3.

**Files:**
- Modify: `src/Block/edit.js`

**Interfaces:**
- Consumes: the `custom_field_labels` map from the `/notifuse/v1/connections` payload (Task 6); the `customFields` attribute (Task 7).
- Produces: nothing other tasks depend on.

- [ ] **Step 1: Add the panel**

In `src/Block/edit.js`, add `customFields` to the destructured `attributes`, then add this constant above the component:

```js
const CUSTOM_SLOTS = [ 1, 2, 3, 4, 5 ].map( ( n ) => `custom_string_${ n }` );
```

Inside the component, after `const list = …`:

```js
	const customFieldLabels = connection?.custom_field_labels || {};

	const toggleSlot = ( slot, enabled ) => {
		if ( ! enabled ) {
			setAttributes( {
				customFields: customFields.filter( ( f ) => f.slot !== slot ),
			} );
			return;
		}

		setAttributes( {
			customFields: [
				...customFields,
				{
					slot,
					// Seed from the workspace label so the common case needs
					// no typing at all.
					label: customFieldLabels[ slot ] || '',
					required: false,
				},
			].sort( ( a, b ) => a.slot.localeCompare( b.slot ) ),
		} );
	};

	const updateSlot = ( slot, patch ) => {
		setAttributes( {
			customFields: customFields.map( ( f ) =>
				f.slot === slot ? { ...f, ...patch } : f
			),
		} );
	};
```

Add this `PanelBody` immediately after the existing `Fields` panel:

```jsx
				<PanelBody
					title={ __( 'Custom fields', 'notifuse-wp' ) }
					initialOpen={ false }
				>
					<p>
						{ __(
							'Notifuse contacts have five fixed text slots. Turn on the ones this form should capture.',
							'notifuse-wp'
						) }
					</p>

					{ CUSTOM_SLOTS.map( ( slot ) => {
						const entry = customFields.find( ( f ) => f.slot === slot );
						const workspaceLabel = customFieldLabels[ slot ];

						return (
							<div key={ slot }>
								<ToggleControl
									label={
										workspaceLabel
											? `${ slot } — ${ workspaceLabel }`
											: slot
									}
									checked={ !! entry }
									onChange={ ( on ) => toggleSlot( slot, on ) }
								/>

								{ entry && (
									<>
										<TextControl
											label={ __( 'Label', 'notifuse-wp' ) }
											value={ entry.label }
											onChange={ ( label ) =>
												updateSlot( slot, { label } )
											}
										/>
										<ToggleControl
											label={ __( 'Required', 'notifuse-wp' ) }
											checked={ !! entry.required }
											onChange={ ( required ) =>
												updateSlot( slot, { required } )
											}
										/>
									</>
								) }
							</div>
						);
					} ) }

					{ customFields.length > 0 && (
						<Notice status="info" isDismissible={ false }>
							{ __(
								'Custom fields appear above the email input, in slot order.',
								'notifuse-wp'
							) }
						</Notice>
					) }
				</PanelBody>
```

- [ ] **Step 2: Make the preview data-driven**

In the block preview markup, insert between the last-name field and the email field:

```jsx
					{ customFields.map( ( field ) => (
						<div
							key={ field.slot }
							className="wp-block-notifuse-signup__field"
						>
							<label>{ field.label }</label>
							<input type="text" disabled />
						</div>
					) ) }
```

- [ ] **Step 3: Build and verify manually**

Run: `npm run build && npm run env:start`

Then, in the editor:
1. Insert a Notifuse Signup block, pick a connection and list.
2. Open **Custom fields**. Confirm five toggles appear, annotated with workspace labels if the connection has any.
3. Enable `custom_string_1`, set a label, mark it required. Confirm the preview gains a field above the email input.
4. Enable `custom_string_3`, then disable `custom_string_1`. Confirm only `custom_string_3` remains in the preview.
5. Save, view the post on the front end, and submit with the required field blank. Expect the form to stay put with *"Please fill in all required fields."*
6. Submit with it filled. Expect the configured success message, and the value visible on the contact in the Notifuse console.

- [ ] **Step 4: Commit**

```bash
git add src/Block/edit.js
git commit -m "feat: add the custom fields panel to the block editor"
```

---

### Task 9: Show captured values in the signups table

**Files:**
- Modify: `src/Admin/SignupsListTable.php` (`column_email()`, around lines 150-163)
- Test: `tests/Admin/SignupsListTableTest.php` (append)

**Interfaces:**
- Consumes: `payload_json` from the row (`query()` is already `SELECT *`); `Connection::$custom_field_labels` (Task 6).
- Produces: nothing other tasks depend on.

- [ ] **Step 1: Write the failing tests**

Append to `tests/Admin/SignupsListTableTest.php`. The fixture already exposes a `listTable()` helper (line 54) that builds the table with a real `ConnectionRepository`; `$this->table` is the `SignupTable`, not the list table. These tests call `column_email()` directly rather than rendering the whole table, so no row needs to be seeded.

```php
	public function test_captured_values_render_with_their_workspace_labels(): void {
		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => (string) wp_json_encode( array( 'custom_string_1' => 'Acme' ) ),
			)
		);

		$this->assertStringContainsString( '<details', $html );
		$this->assertStringContainsString( 'Acme', $html );
	}

	public function test_a_row_without_captured_values_renders_no_detail(): void {
		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => null,
			)
		);

		$this->assertStringNotContainsString( '<details', $html );
	}

	public function test_malformed_payload_json_renders_no_detail(): void {
		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => 'not json',
			)
		);

		$this->assertStringNotContainsString( '<details', $html );
	}

	public function test_captured_values_are_escaped(): void {
		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => (string) wp_json_encode(
					array( 'custom_string_1' => '<script>alert(1)</script>' )
				),
			)
		);

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_an_unlabelled_slot_falls_back_to_its_raw_key(): void {
		$html = $this->listTable()->column_email(
			array(
				'email'         => 'ada@example.com',
				'connection_id' => 'conn_test',
				'payload_json'  => (string) wp_json_encode( array( 'custom_string_5' => 'Acme' ) ),
			)
		);

		$this->assertStringContainsString( 'custom_string_5', $html );
	}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `npm run test:php -- --filter SignupsListTableTest`
Expected: FAIL — no `<details>` in the output.

- [ ] **Step 3: Render the detail**

In `src/Admin/SignupsListTable.php`, rework `column_email()` so the existing link logic is preserved and the detail is appended:

```php
	/**
	 * @param array<string, mixed> $item
	 */
	public function column_email( array $item ): string {
		$connection = $this->connections->find( (string) $item['connection_id'] );

		$email = null === $connection
			? esc_html( (string) $item['email'] )
			: sprintf(
				'<a href="%s" target="_blank" rel="noopener">%s</a>',
				esc_url( ( new Links( $connection ) )->contact( (string) $item['email'] ) ),
				esc_html( (string) $item['email'] )
			);

		return $email . $this->customFieldDetail( $item, $connection );
	}

	/**
	 * Captured custom field values, or an empty string when there are none.
	 *
	 * Rendered as a <details> inside the email cell rather than as its own
	 * column: five arbitrary slots cannot become five columns without
	 * wrecking the table on narrow screens, and most rows carry none. The
	 * native element is keyboard-accessible without any JavaScript.
	 *
	 * @param array<string, mixed> $item
	 */
	private function customFieldDetail( array $item, ?Connection $connection ): string {
		$decoded = json_decode( (string) ( $item['payload_json'] ?? '' ), true );

		if ( ! is_array( $decoded ) || array() === $decoded ) {
			return '';
		}

		$labels = null !== $connection ? $connection->custom_field_labels : array();

		$rows = '';
		foreach ( $decoded as $slot => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$rows .= sprintf(
				'<dt>%s</dt><dd>%s</dd>',
				esc_html( (string) ( $labels[ (string) $slot ] ?? $slot ) ),
				esc_html( (string) $value )
			);
		}

		if ( '' === $rows ) {
			return '';
		}

		return sprintf(
			'<details class="notifuse-signup-custom"><summary>%s</summary><dl>%s</dl></details>',
			esc_html(
				sprintf(
					/* translators: %d: number of captured custom field values. */
					_n( '%d custom field', '%d custom fields', count( $decoded ), 'notifuse-wp' ),
					count( $decoded )
				)
			),
			$rows
		);
	}
```

Add the import:

```php
use Notifuse\WP\Connections\Connection;
```

- [ ] **Step 4: Run the tests to verify they pass**

Run: `npm run test:php -- --filter SignupsListTableTest`
Expected: PASS.

- [ ] **Step 5: Run the full suite**

Run: `npm run test:php`
Expected: PASS, all tests.

- [ ] **Step 6: Commit**

```bash
git add src/Admin/SignupsListTable.php tests/Admin/SignupsListTableTest.php
git commit -m "feat: show captured custom field values in the signups table"
```

---

## Verification

After Task 9, confirm the whole feature end to end:

- [ ] `npm run test:php` — full suite green.
- [ ] `npm run build` — no build errors.
- [ ] Manual pass from Task 8 Step 3, repeated on a **private** list to confirm custom fields ride the authenticated endpoint too.
- [ ] Forge check: submit with a `custom` key the form does not expose (browser devtools, edit the request body) and confirm the value does **not** appear on the Notifuse contact, while the signup itself still succeeds.
- [ ] Cache check: with a full-page cache plugin active, load a page with the block twice and confirm both renders carry the same `notifuse_sig`, and that a submission from the cached page still works.
