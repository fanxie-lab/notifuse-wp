# Notifuse for WordPress — v1 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A WordPress plugin that connects to one or more self-hosted Notifuse workspaces, provides a theme-inheriting Gutenberg signup block, and records signups in a WP dashboard that deep-links into the Notifuse console.

**Architecture:** Server-side proxy. The block never talks to Notifuse directly — it posts to a WP REST route which selects between Notifuse's public `/subscribe` endpoint (preserves double opt-in) and the authenticated `/api/lists.subscribe` (private lists), writes a local row, and returns a deterministic outcome. Signups live in a custom table; status is reconciled on demand via `contacts.list`.

**Tech Stack:** PHP 8.0+, WordPress 6.5+, Composer PSR-4 autoloading, `@wordpress/env` (Docker), `@wordpress/scripts` (block build), PHPUnit + WP test suite, libsodium for at-rest key encryption.

**Spec:** `docs/superpowers/specs/2026-07-28-notifuse-wp-design.md`

## Global Constraints

Every task's requirements implicitly include this section.

- **Namespace:** `Notifuse\WP\` → PSR-4 → `src/`
- **Text domain:** `notifuse-wp` on every user-facing string. No exceptions — retrofitting is the expensive part.
- **Function/option/hook prefix:** `notifuse_` · **DB table:** `{$wpdb->prefix}notifuse_signups`
- **License header:** GPL-2.0-or-later on the main plugin file
- **Version floors:** PHP 8.2, WordPress 6.5. wp-env container pinned to PHP 8.2.
  (Amended 2026-07-28 during Task 3: the plan originally said PHP 8.0, but the value
  objects use `readonly` promoted properties, which require PHP 8.1+. PHP 8.0 and 8.1
  are both EOL; 8.2 matches the container, so dev and production run identical PHP.)
- **Composer must resolve for the container, not the host:** `config.platform.php` is
  pinned to `8.2`. Without it, `composer install` on a host running a newer PHP resolves
  dev dependencies that cannot parse at runtime.
- **Plugin slug / folder inside container:** `notifuse-wp`
- **All output escaped** (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`). **All SQL via `$wpdb->prepare`.** **All input sanitized.**
- **Block CSS ships layout only** — flex, gap, wrap. No colors, radii, borders, or font declarations. This is what makes Blocksy compatibility work.
- **The API key must never be serialized into any HTTP response, block attribute, or JS variable.**
- Deferred to v2, do not build: webhook receiver, custom fields, hidden per-instance defaults, redirect-on-success, captcha, multi-list forms, readme.txt/translations/updater.

## Verified external facts

Confirmed against `github.com/Notifuse/notifuse` on 2026-07-28. Do not re-derive.

| Fact | Value |
|---|---|
| Public subscribe | `POST {base}/subscribe` — no auth, public lists only, respects double opt-in |
| Auth subscribe | `POST {base}/api/lists.subscribe` — Bearer, **always bypasses** double opt-in |
| List discovery | `GET {base}/api/lists.list` — **undocumented**, needs fallback |
| Contacts | `GET {base}/api/contacts.list` — Bearer, cursor-paginated |
| List fields | `id` (alnum, ≤32), `name`, `is_public`, `is_double_optin` |
| Console contact link | `{base}/console/workspace/{ws}/contacts?email={urlencoded}` |
| Console API keys | `{base}/console/workspace/{ws}/settings/team` |
| Auth header | `Authorization: Bearer <token>` |

---

## Phase 0 — Bootable environment

### Task 1: wp-env, plugin skeleton, and test harness

Ends with: `npm run env:start` gives a running WP at `localhost:8888` with the plugin active and Blocksy installed, and `npm run test:php` runs a passing PHPUnit suite.

**Files:**
- Create: `notifuse-wp.php`, `src/Plugin.php`, `.wp-env.json`, `package.json`, `composer.json`, `phpunit.xml.dist`, `.gitignore`
- Test: `tests/bootstrap.php`, `tests/PluginTest.php`

**Interfaces:**
- Consumes: nothing
- Produces: `Notifuse\WP\Plugin` with `boot(): void` and `version(): string`; global `notifuse_plugin(): Plugin`; constants `NOTIFUSE_WP_VERSION`, `NOTIFUSE_WP_FILE`, `NOTIFUSE_WP_DIR`

- [ ] **Step 1: Create `composer.json`**

```json
{
  "name": "notifuse/notifuse-wp",
  "description": "Connect WordPress to Notifuse.",
  "license": "GPL-2.0-or-later",
  "require": { "php": ">=8.0" },
  "require-dev": {
    "phpunit/phpunit": "^9.6",
    "yoast/phpunit-polyfills": "^2.0"
  },
  "autoload": { "psr-4": { "Notifuse\\WP\\": "src/" } },
  "autoload-dev": { "psr-4": { "Notifuse\\WP\\Tests\\": "tests/" } },
  "config": { "allow-plugins": { "dealerdirect/phpcodesniffer-composer-installer": true } }
}
```

- [ ] **Step 2: Create `package.json`**

```json
{
  "name": "notifuse-wp",
  "version": "0.1.0",
  "private": true,
  "scripts": {
    "env:start": "wp-env start",
    "env:stop": "wp-env stop",
    "env:destroy": "wp-env destroy",
    "env:activate": "wp-env run cli wp plugin activate notifuse-wp",
    "build": "wp-scripts build",
    "start": "wp-scripts start",
    "test:php": "wp-env run tests-cli --env-cwd=wp-content/plugins/notifuse-wp vendor/bin/phpunit"
  },
  "devDependencies": {
    "@wordpress/env": "^11.11.0",
    "@wordpress/scripts": "^33.0.0"
  }
}
```

- [ ] **Step 3: Create `.wp-env.json`**

`mappings` (not `plugins`) is used deliberately so the folder slug inside the container is `notifuse-wp` rather than the repo's directory name. `lifecycleScripts` activates it after boot.

```json
{
  "core": null,
  "phpVersion": "8.2",
  "mappings": {
    "wp-content/plugins/notifuse-wp": "."
  },
  "themes": [
    "https://downloads.wordpress.org/theme/blocksy.latest-stable.zip"
  ],
  "config": {
    "WP_DEBUG": true,
    "WP_DEBUG_LOG": true,
    "WP_DEBUG_DISPLAY": false,
    "SCRIPT_DEBUG": true
  },
  "lifecycleScripts": {
    "afterStart": "wp-env run cli wp plugin activate notifuse-wp"
  }
}
```

- [ ] **Step 4: Create `.gitignore`**

```
node_modules/
vendor/
build/
*.log
.DS_Store
```

- [ ] **Step 5: Create `notifuse-wp.php`**

```php
<?php
/**
 * Plugin Name:       Notifuse for WordPress
 * Description:       Connect WordPress to Notifuse workspaces with a themeable signup block.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       notifuse-wp
 *
 * @package Notifuse\WP
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'NOTIFUSE_WP_VERSION', '0.1.0' );
define( 'NOTIFUSE_WP_FILE', __FILE__ );
define( 'NOTIFUSE_WP_DIR', plugin_dir_path( __FILE__ ) );
define( 'NOTIFUSE_WP_URL', plugin_dir_url( __FILE__ ) );

$notifuse_wp_autoload = NOTIFUSE_WP_DIR . 'vendor/autoload.php';
if ( is_readable( $notifuse_wp_autoload ) ) {
	require_once $notifuse_wp_autoload;
}

/**
 * Shared plugin instance.
 */
function notifuse_plugin(): \Notifuse\WP\Plugin {
	static $instance = null;
	if ( null === $instance ) {
		$instance = new \Notifuse\WP\Plugin();
	}
	return $instance;
}

add_action(
	'plugins_loaded',
	static function (): void {
		notifuse_plugin()->boot();
	}
);
```

- [ ] **Step 6: Create `src/Plugin.php`**

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP;

/**
 * Wires plugin components onto WordPress hooks.
 */
class Plugin {

	private bool $booted = false;

	/**
	 * Register components. Safe to call more than once.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;
		// Components are registered here by later tasks.
	}

	public function version(): string {
		return NOTIFUSE_WP_VERSION;
	}
}
```

- [ ] **Step 7: Create `phpunit.xml.dist`**

```xml
<?xml version="1.0"?>
<phpunit
	bootstrap="tests/bootstrap.php"
	colors="true"
	convertErrorsToExceptions="true"
	convertNoticesToExceptions="true"
	convertWarningsToExceptions="true"
>
	<testsuites>
		<testsuite name="notifuse-wp">
			<directory suffix="Test.php">./tests</directory>
		</testsuite>
	</testsuites>
</phpunit>
```

- [ ] **Step 8: Create `tests/bootstrap.php`**

`WP_TESTS_DIR` is provided by the wp-env `tests-cli` container.

```php
<?php
declare( strict_types=1 );

$_tests_dir = getenv( 'WP_TESTS_DIR' ) ?: '/wordpress-phpunit';

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once $_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__ ) . '/notifuse-wp.php';
	}
);

require $_tests_dir . '/includes/bootstrap.php';
```

- [ ] **Step 9: Write the failing test**

`tests/PluginTest.php`:

```php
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
```

- [ ] **Step 10: Install dependencies and boot the environment**

```bash
composer install
npm install
npm run env:start
```

Expected: wp-env pulls images and reports `WordPress development site started at http://localhost:8888`. If `lifecycleScripts` did not activate the plugin, run `npm run env:activate`.

- [ ] **Step 11: Run tests to verify they pass**

```bash
npm run test:php
```

Expected: PASS, 4 tests. If it fails with "Could not find /wordpress-phpunit", run `npm run env:destroy && npm run env:start` — the tests container did not provision.

- [ ] **Step 12: Verify manually in the browser**

Visit `http://localhost:8888/wp-admin` (admin / password). Confirm **Notifuse for WordPress** appears active under Plugins, and Blocksy appears under Appearance → Themes.

- [ ] **Step 13: Commit**

```bash
git add -A
git commit -m "chore: scaffold plugin, wp-env environment, and PHPUnit harness"
```

---

## Phase 1 — Connection layer

### Task 2: Encryption

**Files:**
- Create: `src/Connections/Encryption.php`
- Test: `tests/Connections/EncryptionTest.php`

**Interfaces:**
- Consumes: nothing
- Produces: `Notifuse\WP\Connections\Encryption` with `encrypt(string $plaintext): string` and `decrypt(string $stored): ?string` (null on any tamper/format failure)

- [ ] **Step 1: Write the failing test**

`tests/Connections/EncryptionTest.php`:

```php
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
}
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter EncryptionTest
```

Expected: FAIL — `Class "Notifuse\WP\Connections\Encryption" not found`.

- [ ] **Step 3: Write the implementation**

`src/Connections/Encryption.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Connections;

/**
 * Authenticated encryption for credentials at rest.
 *
 * The key derives from the site's wp-config salts. This defeats a casual
 * database dump; it does not defend against an attacker holding both the
 * database and the filesystem. Documented as such rather than overstated.
 */
class Encryption {

	public function encrypt( string $plaintext ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plaintext, $nonce, $this->key() );

		return base64_encode( $nonce . $cipher );
	}

	public function decrypt( string $stored ): ?string {
		$raw = base64_decode( $stored, true );

		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}

		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, $this->key() );

		return false === $plain ? null : $plain;
	}

	private function key(): string {
		$material = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' )
			. ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' );

		return sodium_crypto_generichash( $material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
```

- [ ] **Step 4: Run test to verify it passes**

```bash
npm run test:php -- --filter EncryptionTest
```

Expected: PASS, 6 tests.

- [ ] **Step 5: Commit**

```bash
git add src/Connections/Encryption.php tests/Connections/EncryptionTest.php
git commit -m "feat: add libsodium encryption for credentials at rest"
```

---

### Task 3: Connection repository

**Files:**
- Create: `src/Connections/Connection.php`, `src/Connections/ConnectionRepository.php`
- Test: `tests/Connections/ConnectionRepositoryTest.php`

**Interfaces:**
- Consumes: `Encryption` from Task 2
- Produces:
  - `Notifuse\WP\Connections\Connection` — readonly value object, public props `id, label, base_url, workspace_id, api_key, lists_cache, cached_at`; `toArray(): array`; `static fromArray(array $data): self`
  - `Notifuse\WP\Connections\ConnectionRepository` — `all(): Connection[]`, `find(string $id): ?Connection`, `save(Connection $c): Connection`, `delete(string $id): bool`, `generateId(): string`. Option key `notifuse_connections`.

- [ ] **Step 1: Write the failing test**

`tests/Connections/ConnectionRepositoryTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Connections;

use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use WP_UnitTestCase;

class ConnectionRepositoryTest extends WP_UnitTestCase {

	private ConnectionRepository $repo;

	public function set_up(): void {
		parent::set_up();
		delete_option( 'notifuse_connections' );
		$this->repo = new ConnectionRepository( new Encryption() );
	}

	private function make( string $label = 'Production' ): Connection {
		return new Connection(
			id: $this->repo->generateId(),
			label: $label,
			base_url: 'https://mail.example.com',
			workspace_id: 'ws_abc',
			api_key: 'nf_secret_key'
		);
	}

	public function test_all_is_empty_initially(): void {
		$this->assertSame( array(), $this->repo->all() );
	}

	public function test_save_then_find_returns_the_connection(): void {
		$saved = $this->repo->save( $this->make() );
		$found = $this->repo->find( $saved->id );

		$this->assertNotNull( $found );
		$this->assertSame( 'Production', $found->label );
		$this->assertSame( 'nf_secret_key', $found->api_key );
		$this->assertSame( 'ws_abc', $found->workspace_id );
	}

	public function test_api_key_is_not_stored_in_plaintext(): void {
		$this->repo->save( $this->make() );

		$raw = get_option( 'notifuse_connections' );
		$this->assertStringNotContainsString( 'nf_secret_key', wp_json_encode( $raw ) );
	}

	public function test_saving_an_existing_id_updates_rather_than_duplicates(): void {
		$saved = $this->repo->save( $this->make() );

		$this->repo->save(
			new Connection(
				id: $saved->id,
				label: 'Renamed',
				base_url: $saved->base_url,
				workspace_id: $saved->workspace_id,
				api_key: $saved->api_key
			)
		);

		$this->assertCount( 1, $this->repo->all() );
		$this->assertSame( 'Renamed', $this->repo->find( $saved->id )->label );
	}

	public function test_trailing_slash_is_stripped_from_base_url(): void {
		$saved = $this->repo->save(
			new Connection(
				id: $this->repo->generateId(),
				label: 'Trailing',
				base_url: 'https://mail.example.com/',
				workspace_id: 'ws_abc',
				api_key: 'k'
			)
		);

		$this->assertSame( 'https://mail.example.com', $this->repo->find( $saved->id )->base_url );
	}

	public function test_find_returns_null_for_unknown_id(): void {
		$this->assertNull( $this->repo->find( 'conn_nope' ) );
	}

	public function test_delete_removes_only_the_named_connection(): void {
		$a = $this->repo->save( $this->make( 'A' ) );
		$b = $this->repo->save( $this->make( 'B' ) );

		$this->assertTrue( $this->repo->delete( $a->id ) );
		$this->assertCount( 1, $this->repo->all() );
		$this->assertSame( 'B', $this->repo->find( $b->id )->label );
	}

	public function test_delete_returns_false_for_unknown_id(): void {
		$this->assertFalse( $this->repo->delete( 'conn_nope' ) );
	}

	public function test_generated_ids_are_unique_and_prefixed(): void {
		$a = $this->repo->generateId();
		$b = $this->repo->generateId();

		$this->assertNotSame( $a, $b );
		$this->assertStringStartsWith( 'conn_', $a );
	}

	public function test_undecryptable_key_yields_an_empty_key_not_a_fatal(): void {
		$saved = $this->repo->save( $this->make() );

		$raw = get_option( 'notifuse_connections' );
		$raw[ $saved->id ]['api_key'] = 'corrupted!!';
		update_option( 'notifuse_connections', $raw );

		$this->assertSame( '', $this->repo->find( $saved->id )->api_key );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter ConnectionRepositoryTest
```

Expected: FAIL — `Class "Notifuse\WP\Connections\Connection" not found`.

- [ ] **Step 3: Write `src/Connections/Connection.php`**

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Connections;

/**
 * A single Notifuse workspace binding.
 *
 * API keys are workspace-scoped with full workspace access, so one
 * connection is always exactly one workspace.
 */
class Connection {

	/**
	 * @param array<int, array<string, mixed>> $lists_cache
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $label,
		public readonly string $base_url,
		public readonly string $workspace_id,
		public readonly string $api_key,
		public readonly array $lists_cache = array(),
		public readonly int $cached_at = 0
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return array(
			'id'           => $this->id,
			'label'        => $this->label,
			'base_url'     => $this->base_url,
			'workspace_id' => $this->workspace_id,
			'api_key'      => $this->api_key,
			'lists_cache'  => $this->lists_cache,
			'cached_at'    => $this->cached_at,
		);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray( array $data ): self {
		return new self(
			id: (string) ( $data['id'] ?? '' ),
			label: (string) ( $data['label'] ?? '' ),
			base_url: (string) ( $data['base_url'] ?? '' ),
			workspace_id: (string) ( $data['workspace_id'] ?? '' ),
			api_key: (string) ( $data['api_key'] ?? '' ),
			lists_cache: is_array( $data['lists_cache'] ?? null ) ? $data['lists_cache'] : array(),
			cached_at: (int) ( $data['cached_at'] ?? 0 )
		);
	}

	/**
	 * Copy with a refreshed list cache.
	 *
	 * @param array<int, array<string, mixed>> $lists
	 */
	public function withLists( array $lists, int $cached_at ): self {
		return new self(
			id: $this->id,
			label: $this->label,
			base_url: $this->base_url,
			workspace_id: $this->workspace_id,
			api_key: $this->api_key,
			lists_cache: $lists,
			cached_at: $cached_at
		);
	}
}
```

- [ ] **Step 4: Write `src/Connections/ConnectionRepository.php`**

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Connections;

/**
 * Persists connections in a single option, keyed by connection id.
 *
 * The API key is the only encrypted field; everything else stays readable
 * so the settings screen can render without decrypting secrets.
 */
class ConnectionRepository {

	public const OPTION = 'notifuse_connections';

	public function __construct( private Encryption $encryption ) {}

	/**
	 * @return array<string, Connection>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$connections = array();
		foreach ( $stored as $id => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$row['api_key'] = $this->encryption->decrypt( (string) ( $row['api_key'] ?? '' ) ) ?? '';
			$connections[ (string) $id ] = Connection::fromArray( $row );
		}

		return $connections;
	}

	public function find( string $id ): ?Connection {
		return $this->all()[ $id ] ?? null;
	}

	public function save( Connection $connection ): Connection {
		$normalized = new Connection(
			id: '' !== $connection->id ? $connection->id : $this->generateId(),
			label: $connection->label,
			base_url: untrailingslashit( $connection->base_url ),
			workspace_id: $connection->workspace_id,
			api_key: $connection->api_key,
			lists_cache: $connection->lists_cache,
			cached_at: $connection->cached_at
		);

		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$row            = $normalized->toArray();
		$row['api_key'] = $this->encryption->encrypt( $normalized->api_key );

		$stored[ $normalized->id ] = $row;
		update_option( self::OPTION, $stored, false );

		return $normalized;
	}

	public function delete( string $id ): bool {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) || ! isset( $stored[ $id ] ) ) {
			return false;
		}

		unset( $stored[ $id ] );
		update_option( self::OPTION, $stored, false );

		return true;
	}

	public function generateId(): string {
		return 'conn_' . substr( bin2hex( random_bytes( 8 ) ), 0, 12 );
	}
}
```

- [ ] **Step 5: Run test to verify it passes**

```bash
npm run test:php -- --filter ConnectionRepositoryTest
```

Expected: PASS, 10 tests.

- [ ] **Step 6: Commit**

```bash
git add src/Connections tests/Connections
git commit -m "feat: add connection value object and encrypted repository"
```

---

### Task 4: HTTP client with normalized errors

**Files:**
- Create: `src/Api/Client.php`
- Test: `tests/Api/ClientTest.php`

**Interfaces:**
- Consumes: nothing
- Produces: `Notifuse\WP\Api\Client`
  - `__construct(string $base_url, string $api_key = '')`
  - `get(string $path, array $query = []): array|\WP_Error`
  - `post(string $path, array $body, bool $authenticated = true): array|\WP_Error`
  - Error codes: `notifuse_transport`, `notifuse_unauthorized`, `notifuse_not_found`, `notifuse_request`, `notifuse_server`, `notifuse_bad_json`

Tests mock HTTP via the `pre_http_request` filter — no network calls.

- [ ] **Step 1: Write the failing test**

`tests/Api/ClientTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Api;

use Notifuse\WP\Api\Client;
use WP_UnitTestCase;

class ClientTest extends WP_UnitTestCase {

	/** @var array<string, mixed> */
	private array $last_request = array();

	private function fakeResponse( int $status, string $body ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $status, $body ) {
				$this->last_request = array(
					'url'  => $url,
					'args' => $args,
				);
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array(
						'code'    => $status,
						'message' => '',
					),
				);
			},
			10,
			3
		);
	}

	private function fakeTransportFailure(): void {
		add_filter(
			'pre_http_request',
			static fn() => new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' )
		);
	}

	public function test_get_returns_the_decoded_body(): void {
		$this->fakeResponse( 200, '{"lists":[{"id":"abc"}]}' );

		$result = ( new Client( 'https://mail.example.com', 'key' ) )->get( '/api/lists.list' );

		$this->assertSame( array( 'lists' => array( array( 'id' => 'abc' ) ) ), $result );
	}

	public function test_get_sends_the_bearer_header(): void {
		$this->fakeResponse( 200, '{}' );

		( new Client( 'https://mail.example.com', 'secret-key' ) )->get( '/api/lists.list' );

		$this->assertSame( 'Bearer secret-key', $this->last_request['args']['headers']['Authorization'] );
	}

	public function test_base_url_trailing_slash_does_not_produce_a_double_slash(): void {
		$this->fakeResponse( 200, '{}' );

		( new Client( 'https://mail.example.com/', 'key' ) )->get( '/api/lists.list' );

		$this->assertSame( 'https://mail.example.com/api/lists.list', $this->last_request['url'] );
	}

	public function test_query_parameters_are_appended(): void {
		$this->fakeResponse( 200, '{}' );

		( new Client( 'https://mail.example.com', 'key' ) )
			->get( '/api/contacts.list', array( 'workspace_id' => 'ws_1', 'limit' => 50 ) );

		$this->assertStringContainsString( 'workspace_id=ws_1', $this->last_request['url'] );
		$this->assertStringContainsString( 'limit=50', $this->last_request['url'] );
	}

	public function test_unauthenticated_post_omits_the_authorization_header(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		( new Client( 'https://mail.example.com', 'key' ) )
			->post( '/subscribe', array( 'workspace_id' => 'ws_1' ), false );

		$this->assertArrayNotHasKey( 'Authorization', $this->last_request['args']['headers'] );
	}

	public function test_post_sends_a_json_encoded_body(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		( new Client( 'https://mail.example.com', 'key' ) )
			->post( '/api/lists.subscribe', array( 'workspace_id' => 'ws_1' ) );

		$this->assertSame( 'application/json', $this->last_request['args']['headers']['Content-Type'] );
		$this->assertSame( '{"workspace_id":"ws_1"}', $this->last_request['args']['body'] );
	}

	public function test_transport_failure_is_normalized(): void {
		$this->fakeTransportFailure();

		$result = ( new Client( 'https://mail.example.com', 'key' ) )->get( '/api/lists.list' );

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_transport', $result->get_error_code() );
	}

	public function test_401_is_normalized_to_unauthorized(): void {
		$this->fakeResponse( 401, '{"error":"invalid token"}' );

		$result = ( new Client( 'https://mail.example.com', 'bad' ) )->get( '/api/lists.list' );

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_unauthorized', $result->get_error_code() );
	}

	public function test_404_is_normalized_to_not_found(): void {
		$this->fakeResponse( 404, 'not found' );

		$result = ( new Client( 'https://mail.example.com', 'key' ) )->get( '/api/lists.list' );

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_not_found', $result->get_error_code() );
	}

	public function test_400_is_normalized_to_request_error(): void {
		$this->fakeResponse( 400, '{"error":"email is required"}' );

		$result = ( new Client( 'https://mail.example.com', 'key' ) )->post( '/subscribe', array(), false );

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_request', $result->get_error_code() );
		$this->assertStringContainsString( 'email is required', $result->get_error_message() );
	}

	public function test_500_is_normalized_to_server_error(): void {
		$this->fakeResponse( 500, 'boom' );

		$result = ( new Client( 'https://mail.example.com', 'key' ) )->get( '/api/lists.list' );

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_server', $result->get_error_code() );
	}

	public function test_malformed_json_is_normalized(): void {
		$this->fakeResponse( 200, 'this is not json' );

		$result = ( new Client( 'https://mail.example.com', 'key' ) )->get( '/api/lists.list' );

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_bad_json', $result->get_error_code() );
	}

	public function test_empty_200_body_is_an_empty_array_not_an_error(): void {
		$this->fakeResponse( 200, '' );

		$this->assertSame( array(), ( new Client( 'https://mail.example.com', 'key' ) )->get( '/api/lists.list' ) );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter ClientTest
```

Expected: FAIL — `Class "Notifuse\WP\Api\Client" not found`.

- [ ] **Step 3: Write the implementation**

`src/Api/Client.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Api;

use WP_Error;

/**
 * Thin HTTP client for a single Notifuse instance.
 *
 * Every failure mode is collapsed into a WP_Error with a stable code so
 * callers can branch on cause without parsing message strings.
 */
class Client {

	private const TIMEOUT = 15;

	private string $base_url;

	public function __construct( string $base_url, private string $api_key = '' ) {
		$this->base_url = untrailingslashit( $base_url );
	}

	/**
	 * @param array<string, scalar> $query
	 * @return array<mixed>|WP_Error
	 */
	public function get( string $path, array $query = array() ) {
		$url = $this->base_url . $path;

		if ( array() !== $query ) {
			$url = add_query_arg( $query, $url );
		}

		return $this->request( 'GET', $url, array( 'headers' => $this->headers( true ) ) );
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<mixed>|WP_Error
	 */
	public function post( string $path, array $body, bool $authenticated = true ) {
		return $this->request(
			'POST',
			$this->base_url . $path,
			array(
				'headers' => $this->headers( $authenticated ),
				'body'    => (string) wp_json_encode( $body ),
			)
		);
	}

	/**
	 * @return array<string, string>
	 */
	private function headers( bool $authenticated ): array {
		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);

		if ( $authenticated && '' !== $this->api_key ) {
			$headers['Authorization'] = 'Bearer ' . $this->api_key;
		}

		return $headers;
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<mixed>|WP_Error
	 */
	private function request( string $method, string $url, array $args ) {
		$args['method']  = $method;
		$args['timeout'] = self::TIMEOUT;

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'notifuse_transport',
				sprintf(
					/* translators: %s: underlying transport error message. */
					__( 'Could not reach the Notifuse server: %s', 'notifuse-wp' ),
					$response->get_error_message()
				)
			);
		}

		$status = wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );

		if ( 401 === $status || 403 === $status ) {
			return new WP_Error( 'notifuse_unauthorized', __( 'Notifuse rejected the API key.', 'notifuse-wp' ) );
		}

		if ( 404 === $status ) {
			return new WP_Error( 'notifuse_not_found', __( 'Notifuse endpoint not found. Check the base URL and workspace ID.', 'notifuse-wp' ) );
		}

		if ( $status >= 500 ) {
			return new WP_Error( 'notifuse_server', __( 'The Notifuse server returned an error.', 'notifuse-wp' ) );
		}

		if ( '' === trim( $raw ) ) {
			return 	$status >= 400
				? new WP_Error( 'notifuse_request', __( 'Notifuse rejected the request.', 'notifuse-wp' ) )
				: array();
		}

		$decoded = json_decode( $raw, true );

		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'notifuse_bad_json', __( 'Notifuse returned an unreadable response.', 'notifuse-wp' ) );
		}

		if ( $status >= 400 ) {
			$detail = '';
			foreach ( array( 'error', 'message' ) as $key ) {
				if ( isset( $decoded[ $key ] ) && is_string( $decoded[ $key ] ) ) {
					$detail = $decoded[ $key ];
					break;
				}
			}

			return new WP_Error(
				'notifuse_request',
				'' !== $detail ? $detail : __( 'Notifuse rejected the request.', 'notifuse-wp' )
			);
		}

		return $decoded;
	}
}
```

- [ ] **Step 4: Run test to verify it passes**

```bash
npm run test:php -- --filter ClientTest
```

Expected: PASS, 13 tests.

- [ ] **Step 5: Commit**

```bash
git add src/Api tests/Api
git commit -m "feat: add Notifuse HTTP client with normalized error codes"
```

---

### Task 5: List discovery with manual fallback

The spec's §3 risk mitigation. `lists.list` is undocumented, so discovery must degrade rather than break.

**Files:**
- Create: `src/Api/ListRepository.php`, `src/Api/ListDefinition.php`
- Test: `tests/Api/ListRepositoryTest.php`

**Interfaces:**
- Consumes: `Client` from Task 4
- Produces:
  - `Notifuse\WP\Api\ListDefinition` — readonly `id, name, is_public, is_double_optin`; `toArray(): array`; `static fromArray(array): self`
  - `Notifuse\WP\Api\ListRepository` — `__construct(Client $client, string $workspace_id)`; `fetchAll(): ListDefinition[]|\WP_Error`; `supportsDiscovery(): bool`

- [ ] **Step 1: Write the failing test**

`tests/Api/ListRepositoryTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Api;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Api\ListDefinition;
use Notifuse\WP\Api\ListRepository;
use WP_UnitTestCase;

class ListRepositoryTest extends WP_UnitTestCase {

	private function fakeResponse( int $status, string $body ): void {
		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => $body,
				'response' => array( 'code' => $status, 'message' => '' ),
			)
		);
	}

	private function repository(): ListRepository {
		return new ListRepository( new Client( 'https://mail.example.com', 'key' ), 'ws_1' );
	}

	public function test_fetch_all_maps_the_response_to_list_definitions(): void {
		$this->fakeResponse(
			200,
			'{"lists":[{"id":"news","name":"Newsletter","is_public":true,"is_double_optin":true},
			           {"id":"vip","name":"VIP","is_public":false,"is_double_optin":false}]}'
		);

		$lists = $this->repository()->fetchAll();

		$this->assertCount( 2, $lists );
		$this->assertInstanceOf( ListDefinition::class, $lists[0] );
		$this->assertSame( 'news', $lists[0]->id );
		$this->assertSame( 'Newsletter', $lists[0]->name );
		$this->assertTrue( $lists[0]->is_public );
		$this->assertTrue( $lists[0]->is_double_optin );
		$this->assertFalse( $lists[1]->is_public );
	}

	public function test_missing_flags_default_to_false_rather_than_null(): void {
		$this->fakeResponse( 200, '{"lists":[{"id":"bare","name":"Bare"}]}' );

		$lists = $this->repository()->fetchAll();

		$this->assertFalse( $lists[0]->is_public );
		$this->assertFalse( $lists[0]->is_double_optin );
	}

	public function test_a_bare_array_response_is_also_accepted(): void {
		$this->fakeResponse( 200, '[{"id":"news","name":"Newsletter","is_public":true}]' );

		$lists = $this->repository()->fetchAll();

		$this->assertCount( 1, $lists );
		$this->assertSame( 'news', $lists[0]->id );
	}

	public function test_entries_without_an_id_are_skipped(): void {
		$this->fakeResponse( 200, '{"lists":[{"name":"No id"},{"id":"ok","name":"Fine"}]}' );

		$lists = $this->repository()->fetchAll();

		$this->assertCount( 1, $lists );
		$this->assertSame( 'ok', $lists[0]->id );
	}

	public function test_a_404_surfaces_as_an_error_so_the_caller_can_fall_back(): void {
		$this->fakeResponse( 404, 'not found' );

		$result = $this->repository()->fetchAll();

		$this->assertWPError( $result );
		$this->assertSame( 'notifuse_not_found', $result->get_error_code() );
	}

	public function test_supports_discovery_is_false_when_the_endpoint_is_missing(): void {
		$this->fakeResponse( 404, 'not found' );

		$this->assertFalse( $this->repository()->supportsDiscovery() );
	}

	public function test_supports_discovery_is_true_when_the_endpoint_answers(): void {
		$this->fakeResponse( 200, '{"lists":[]}' );

		$this->assertTrue( $this->repository()->supportsDiscovery() );
	}

	public function test_workspace_id_is_sent_as_a_query_parameter(): void {
		$captured = null;
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( &$captured ) {
				$captured = $url;
				return array(
					'headers'  => array(),
					'body'     => '{"lists":[]}',
					'response' => array( 'code' => 200, 'message' => '' ),
				);
			},
			10,
			3
		);

		$this->repository()->fetchAll();

		$this->assertStringContainsString( 'workspace_id=ws_1', (string) $captured );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter ListRepositoryTest
```

Expected: FAIL — `Class "Notifuse\WP\Api\ListDefinition" not found`.

- [ ] **Step 3: Write `src/Api/ListDefinition.php`**

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Api;

/**
 * A Notifuse list, reduced to the fields that drive plugin behaviour.
 *
 * `is_public` selects the subscribe endpoint; `is_double_optin` decides
 * whether a new contact lands as pending or active.
 */
class ListDefinition {

	public function __construct(
		public readonly string $id,
		public readonly string $name,
		public readonly bool $is_public,
		public readonly bool $is_double_optin
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return array(
			'id'              => $this->id,
			'name'            => $this->name,
			'is_public'       => $this->is_public,
			'is_double_optin' => $this->is_double_optin,
		);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray( array $data ): self {
		return new self(
			id: (string) ( $data['id'] ?? '' ),
			name: (string) ( $data['name'] ?? '' ),
			is_public: (bool) ( $data['is_public'] ?? false ),
			is_double_optin: (bool) ( $data['is_double_optin'] ?? false )
		);
	}
}
```

- [ ] **Step 4: Write `src/Api/ListRepository.php`**

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Api;

use WP_Error;

/**
 * Reads lists from a Notifuse workspace.
 *
 * `/api/lists.list` is a real route but is absent from the published
 * OpenAPI spec, so it carries no cross-version guarantee. Callers must
 * treat a WP_Error here as "fall back to manual list entry", never as a
 * fatal condition.
 */
class ListRepository {

	public const PATH = '/api/lists.list';

	public function __construct(
		private Client $client,
		private string $workspace_id
	) {}

	/**
	 * @return array<int, ListDefinition>|WP_Error
	 */
	public function fetchAll() {
		$response = $this->client->get( self::PATH, array( 'workspace_id' => $this->workspace_id ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$rows = $response['lists'] ?? $response;

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$lists = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || '' === (string) ( $row['id'] ?? '' ) ) {
				continue;
			}
			$lists[] = ListDefinition::fromArray( $row );
		}

		return $lists;
	}

	/**
	 * Whether this instance exposes list discovery at all.
	 */
	public function supportsDiscovery(): bool {
		return ! is_wp_error( $this->fetchAll() );
	}
}
```

- [ ] **Step 5: Run test to verify it passes**

```bash
npm run test:php -- --filter ListRepositoryTest
```

Expected: PASS, 8 tests.

- [ ] **Step 6: Commit**

```bash
git add src/Api tests/Api
git commit -m "feat: add list discovery with graceful degradation"
```

---

### Task 6: Outcome resolver

The crux of the integration, per spec §12. Pure logic, no I/O, exhaustively tested.

**Files:**
- Create: `src/Subscribe/OutcomeResolver.php`
- Test: `tests/Subscribe/OutcomeResolverTest.php`

**Interfaces:**
- Consumes: nothing
- Produces: `Notifuse\WP\Subscribe\OutcomeResolver`
  - Constants `OUTCOME_ALREADY='already'`, `OUTCOME_PENDING='pending'`, `OUTCOME_ACTIVE='active'`, `OUTCOME_ERROR='error'`, `ENDPOINT_PUBLIC='public'`, `ENDPOINT_AUTHENTICATED='authenticated'`
  - `endpointFor(bool $is_public): string`
  - `resolve(bool $already_known, bool $is_public, bool $is_double_optin): string`
  - `bypassesConfirmation(bool $is_public, bool $is_double_optin): bool`

- [ ] **Step 1: Write the failing test**

`tests/Subscribe/OutcomeResolverTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Subscribe;

use Notifuse\WP\Subscribe\OutcomeResolver;
use WP_UnitTestCase;

class OutcomeResolverTest extends WP_UnitTestCase {

	private OutcomeResolver $resolver;

	public function set_up(): void {
		parent::set_up();
		$this->resolver = new OutcomeResolver();
	}

	public function test_public_lists_use_the_unauthenticated_endpoint(): void {
		$this->assertSame( OutcomeResolver::ENDPOINT_PUBLIC, $this->resolver->endpointFor( true ) );
	}

	public function test_private_lists_use_the_authenticated_endpoint(): void {
		$this->assertSame( OutcomeResolver::ENDPOINT_AUTHENTICATED, $this->resolver->endpointFor( false ) );
	}

	public function test_a_known_local_signup_reports_already_regardless_of_flags(): void {
		foreach ( array( true, false ) as $is_public ) {
			foreach ( array( true, false ) as $double_optin ) {
				$this->assertSame(
					OutcomeResolver::OUTCOME_ALREADY,
					$this->resolver->resolve( true, $is_public, $double_optin )
				);
			}
		}
	}

	public function test_public_list_with_double_optin_is_pending(): void {
		$this->assertSame(
			OutcomeResolver::OUTCOME_PENDING,
			$this->resolver->resolve( false, true, true )
		);
	}

	public function test_public_list_without_double_optin_is_active(): void {
		$this->assertSame(
			OutcomeResolver::OUTCOME_ACTIVE,
			$this->resolver->resolve( false, true, false )
		);
	}

	public function test_private_list_is_active_even_when_double_optin_is_enabled(): void {
		// The authenticated endpoint always bypasses confirmation.
		$this->assertSame(
			OutcomeResolver::OUTCOME_ACTIVE,
			$this->resolver->resolve( false, false, true )
		);
	}

	public function test_private_list_without_double_optin_is_active(): void {
		$this->assertSame(
			OutcomeResolver::OUTCOME_ACTIVE,
			$this->resolver->resolve( false, false, false )
		);
	}

	public function test_confirmation_is_bypassed_only_for_private_double_optin_lists(): void {
		$this->assertTrue( $this->resolver->bypassesConfirmation( false, true ) );

		$this->assertFalse( $this->resolver->bypassesConfirmation( true, true ) );
		$this->assertFalse( $this->resolver->bypassesConfirmation( false, false ) );
		$this->assertFalse( $this->resolver->bypassesConfirmation( true, false ) );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter OutcomeResolverTest
```

Expected: FAIL — `Class "Notifuse\WP\Subscribe\OutcomeResolver" not found`.

- [ ] **Step 3: Write the implementation**

`src/Subscribe/OutcomeResolver.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Subscribe;

/**
 * Decides which endpoint to call and what the visitor will be told.
 *
 * Both answers are derivable from the list's flags before the request is
 * made, so the form never needs a read-back round trip to know whether a
 * confirmation email is on its way.
 */
class OutcomeResolver {

	public const OUTCOME_ALREADY = 'already';
	public const OUTCOME_PENDING = 'pending';
	public const OUTCOME_ACTIVE  = 'active';
	public const OUTCOME_ERROR   = 'error';

	public const ENDPOINT_PUBLIC        = 'public';
	public const ENDPOINT_AUTHENTICATED = 'authenticated';

	/**
	 * Public lists go through the unauthenticated endpoint so that
	 * Notifuse's own double opt-in handling stays in force.
	 */
	public function endpointFor( bool $is_public ): string {
		return $is_public ? self::ENDPOINT_PUBLIC : self::ENDPOINT_AUTHENTICATED;
	}

	public function resolve( bool $already_known, bool $is_public, bool $is_double_optin ): string {
		if ( $already_known ) {
			return self::OUTCOME_ALREADY;
		}

		if ( $is_public && $is_double_optin ) {
			return self::OUTCOME_PENDING;
		}

		return self::OUTCOME_ACTIVE;
	}

	/**
	 * True when a list asks for double opt-in but will not get it, because
	 * private lists can only be reached through the authenticated endpoint.
	 * The editor surfaces this so the choice is visible, not silent.
	 */
	public function bypassesConfirmation( bool $is_public, bool $is_double_optin ): bool {
		return ! $is_public && $is_double_optin;
	}
}
```

- [ ] **Step 4: Run test to verify it passes**

```bash
npm run test:php -- --filter OutcomeResolverTest
```

Expected: PASS, 8 tests.

- [ ] **Step 5: Commit**

```bash
git add src/Subscribe tests/Subscribe
git commit -m "feat: add endpoint selection and outcome resolution"
```

---

## Phase 2 — Storage

### Task 7: Signup table

**Files:**
- Create: `src/Storage/SignupTable.php`
- Modify: `notifuse-wp.php` (register activation hook), `src/Plugin.php` (schema upgrade check)
- Test: `tests/Storage/SignupTableTest.php`

**Interfaces:**
- Consumes: nothing
- Produces: `Notifuse\WP\Storage\SignupTable`
  - `const SCHEMA_VERSION = 1`, `const SCHEMA_OPTION = 'notifuse_schema_version'`
  - `tableName(): string`
  - `install(): void` — dbDelta, idempotent
  - `maybeUpgrade(): void`
  - `static hashEmail(string $email): string` — sha256 of trimmed+lowercased email
  - `record(array $data): int` — upsert on `(connection_id, list_id, email_hash)`, returns row id
  - `exists(string $connection_id, string $list_id, string $email): bool`
  - `find(int $id): ?array`
  - `query(array $args = []): array` — supports `connection_id`, `list_id`, `status`, `submit_state`, `search`, `orderby`, `order`, `per_page`, `page`
  - `count(array $args = []): int`
  - `updateStatus(int $id, string $status): bool`
  - `delete(int $id): bool`

- [ ] **Step 1: Write the failing test**

`tests/Storage/SignupTableTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Storage;

use Notifuse\WP\Storage\SignupTable;
use WP_UnitTestCase;

class SignupTableTest extends WP_UnitTestCase {

	private SignupTable $table;

	public function set_up(): void {
		parent::set_up();
		$this->table = new SignupTable();
		$this->table->install();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( 'TRUNCATE TABLE ' . $this->table->tableName() );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function row( array $overrides = array() ): array {
		return array_merge(
			array(
				'connection_id'  => 'conn_a',
				'workspace_id'   => 'ws_1',
				'list_id'        => 'news',
				'email'          => 'person@example.com',
				'first_name'     => 'Ada',
				'last_name'      => 'Lovelace',
				'status'         => 'pending',
				'submit_state'   => 'ok',
				'source_post_id' => 12,
			),
			$overrides
		);
	}

	public function test_install_creates_the_table(): void {
		global $wpdb;
		$name = $this->table->tableName();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) );

		$this->assertSame( $name, $found );
	}

	public function test_install_is_idempotent(): void {
		$this->table->install();
		$this->table->install();

		$this->assertSame( 0, $this->table->count() );
	}

	public function test_record_returns_an_id_and_stores_the_row(): void {
		$id = $this->table->record( $this->row() );

		$this->assertGreaterThan( 0, $id );

		$stored = $this->table->find( $id );
		$this->assertSame( 'person@example.com', $stored['email'] );
		$this->assertSame( 'Ada', $stored['first_name'] );
		$this->assertSame( 'pending', $stored['status'] );
		$this->assertSame( 'ok', $stored['submit_state'] );
		$this->assertSame( 12, (int) $stored['source_post_id'] );
	}

	public function test_email_hash_is_stored_and_case_insensitive(): void {
		$id = $this->table->record( $this->row( array( 'email' => 'Person@Example.COM ' ) ) );

		$this->assertSame(
			SignupTable::hashEmail( 'person@example.com' ),
			$this->table->find( $id )['email_hash']
		);
	}

	public function test_recording_the_same_email_twice_updates_instead_of_duplicating(): void {
		$first  = $this->table->record( $this->row() );
		$second = $this->table->record( $this->row( array( 'status' => 'active' ) ) );

		$this->assertSame( $first, $second );
		$this->assertSame( 1, $this->table->count() );
		$this->assertSame( 'active', $this->table->find( $first )['status'] );
	}

	public function test_the_same_email_on_a_different_list_is_a_separate_row(): void {
		$this->table->record( $this->row() );
		$this->table->record( $this->row( array( 'list_id' => 'other' ) ) );

		$this->assertSame( 2, $this->table->count() );
	}

	public function test_exists_is_true_only_for_a_recorded_pairing(): void {
		$this->table->record( $this->row() );

		$this->assertTrue( $this->table->exists( 'conn_a', 'news', 'PERSON@example.com' ) );
		$this->assertFalse( $this->table->exists( 'conn_a', 'other', 'person@example.com' ) );
		$this->assertFalse( $this->table->exists( 'conn_b', 'news', 'person@example.com' ) );
		$this->assertFalse( $this->table->exists( 'conn_a', 'news', 'nobody@example.com' ) );
	}

	public function test_failed_submissions_are_still_recorded(): void {
		$id = $this->table->record(
			$this->row(
				array(
					'status'       => null,
					'submit_state' => 'failed',
					'last_error'   => 'Could not reach the Notifuse server',
				)
			)
		);

		$stored = $this->table->find( $id );
		$this->assertSame( 'failed', $stored['submit_state'] );
		$this->assertNull( $stored['status'] );
		$this->assertStringContainsString( 'Could not reach', $stored['last_error'] );
	}

	public function test_query_filters_by_status(): void {
		$this->table->record( $this->row( array( 'email' => 'a@example.com', 'status' => 'active' ) ) );
		$this->table->record( $this->row( array( 'email' => 'b@example.com', 'status' => 'pending' ) ) );

		$results = $this->table->query( array( 'status' => 'active' ) );

		$this->assertCount( 1, $results );
		$this->assertSame( 'a@example.com', $results[0]['email'] );
	}

	public function test_query_filters_by_list_and_connection(): void {
		$this->table->record( $this->row( array( 'email' => 'a@example.com' ) ) );
		$this->table->record( $this->row( array( 'email' => 'b@example.com', 'list_id' => 'other' ) ) );

		$this->assertCount( 1, $this->table->query( array( 'list_id' => 'other' ) ) );
		$this->assertCount( 2, $this->table->query( array( 'connection_id' => 'conn_a' ) ) );
		$this->assertCount( 0, $this->table->query( array( 'connection_id' => 'conn_zzz' ) ) );
	}

	public function test_search_matches_a_partial_email(): void {
		$this->table->record( $this->row( array( 'email' => 'ada@example.com' ) ) );
		$this->table->record( $this->row( array( 'email' => 'grace@other.test' ) ) );

		$results = $this->table->query( array( 'search' => 'other.test' ) );

		$this->assertCount( 1, $results );
		$this->assertSame( 'grace@other.test', $results[0]['email'] );
	}

	public function test_search_escapes_wildcards_rather_than_matching_everything(): void {
		$this->table->record( $this->row( array( 'email' => 'ada@example.com' ) ) );

		$this->assertCount( 0, $this->table->query( array( 'search' => '%' ) ) );
	}

	public function test_pagination_returns_distinct_pages(): void {
		foreach ( range( 1, 5 ) as $n ) {
			$this->table->record( $this->row( array( 'email' => "user{$n}@example.com" ) ) );
		}

		$page_one = $this->table->query( array( 'per_page' => 2, 'page' => 1, 'orderby' => 'id', 'order' => 'ASC' ) );
		$page_two = $this->table->query( array( 'per_page' => 2, 'page' => 2, 'orderby' => 'id', 'order' => 'ASC' ) );

		$this->assertCount( 2, $page_one );
		$this->assertCount( 2, $page_two );
		$this->assertNotSame( $page_one[0]['id'], $page_two[0]['id'] );
		$this->assertSame( 5, $this->table->count() );
	}

	public function test_an_invalid_orderby_falls_back_to_a_safe_column(): void {
		$this->table->record( $this->row() );

		$results = $this->table->query( array( 'orderby' => 'id; DROP TABLE wp_posts' ) );

		$this->assertCount( 1, $results );
	}

	public function test_update_status_changes_the_row(): void {
		$id = $this->table->record( $this->row() );

		$this->assertTrue( $this->table->updateStatus( $id, 'unsubscribed' ) );
		$this->assertSame( 'unsubscribed', $this->table->find( $id )['status'] );
	}

	public function test_delete_removes_the_row(): void {
		$id = $this->table->record( $this->row() );

		$this->assertTrue( $this->table->delete( $id ) );
		$this->assertNull( $this->table->find( $id ) );
	}

	public function test_find_returns_null_for_a_missing_id(): void {
		$this->assertNull( $this->table->find( 999999 ) );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter SignupTableTest
```

Expected: FAIL — `Class "Notifuse\WP\Storage\SignupTable" not found`.

- [ ] **Step 3: Write the implementation**

`src/Storage/SignupTable.php`. Note the dbDelta formatting rules: two spaces after `PRIMARY KEY`, one field per line, lowercase `KEY`.

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Storage;

/**
 * Local record of signups made through this site.
 *
 * `status` mirrors Notifuse's view of the subscription; `submit_state`
 * records whether our own delivery attempt succeeded. They are separate
 * columns on purpose — conflating them makes "subscribed, but our request
 * failed" impossible to represent, and that is exactly the row an operator
 * most needs to find.
 */
class SignupTable {

	public const SCHEMA_VERSION = 1;
	public const SCHEMA_OPTION  = 'notifuse_schema_version';

	private const SORTABLE = array( 'id', 'email', 'status', 'submit_state', 'created_at', 'updated_at' );

	public function tableName(): string {
		global $wpdb;

		return $wpdb->prefix . 'notifuse_signups';
	}

	public function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = $this->tableName();
		$collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			connection_id varchar(32) NOT NULL,
			workspace_id varchar(64) NOT NULL,
			list_id varchar(32) NOT NULL,
			email varchar(255) NOT NULL,
			email_hash char(64) NOT NULL,
			first_name varchar(255) DEFAULT NULL,
			last_name varchar(255) DEFAULT NULL,
			status varchar(20) DEFAULT NULL,
			submit_state varchar(20) NOT NULL DEFAULT 'ok',
			last_error text DEFAULT NULL,
			source_post_id bigint(20) unsigned DEFAULT NULL,
			block_instance varchar(64) DEFAULT NULL,
			payload_json longtext DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			synced_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY connection_list_email (connection_id,list_id,email_hash),
			KEY status (status),
			KEY submit_state (submit_state),
			KEY created_at (created_at),
			KEY source_post_id (source_post_id)
		) {$collate};";

		dbDelta( $sql );

		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
	}

	public function maybeUpgrade(): void {
		if ( (int) get_option( self::SCHEMA_OPTION, 0 ) !== self::SCHEMA_VERSION ) {
			$this->install();
		}
	}

	public static function hashEmail( string $email ): string {
		return hash( 'sha256', strtolower( trim( $email ) ) );
	}

	/**
	 * Insert, or update the existing row for this connection/list/email.
	 *
	 * @param array<string, mixed> $data
	 * @return int Row id, or 0 on failure.
	 */
	public function record( array $data ): int {
		global $wpdb;

		$email = (string) ( $data['email'] ?? '' );
		$hash  = self::hashEmail( $email );
		$now   = current_time( 'mysql', true );

		$row = array(
			'connection_id'  => (string) ( $data['connection_id'] ?? '' ),
			'workspace_id'   => (string) ( $data['workspace_id'] ?? '' ),
			'list_id'        => (string) ( $data['list_id'] ?? '' ),
			'email'          => strtolower( trim( $email ) ),
			'email_hash'     => $hash,
			'first_name'     => $this->nullableString( $data['first_name'] ?? null ),
			'last_name'      => $this->nullableString( $data['last_name'] ?? null ),
			'status'         => $this->nullableString( $data['status'] ?? null ),
			'submit_state'   => (string) ( $data['submit_state'] ?? 'ok' ),
			'last_error'     => $this->nullableString( $data['last_error'] ?? null ),
			'source_post_id' => isset( $data['source_post_id'] ) ? (int) $data['source_post_id'] : null,
			'block_instance' => $this->nullableString( $data['block_instance'] ?? null ),
			'payload_json'   => $this->nullableString( $data['payload_json'] ?? null ),
			'created_at'     => $now,
			'updated_at'     => $now,
			'synced_at'      => $this->nullableString( $data['synced_at'] ?? null ),
		);

		$columns      = array_keys( $row );
		$placeholders = implode( ', ', array_fill( 0, count( $columns ), '%s' ) );
		$column_sql   = '`' . implode( '`, `', $columns ) . '`';

		// Everything except created_at is refreshed when the row already exists.
		$updates = array();
		foreach ( $columns as $column ) {
			if ( 'created_at' === $column ) {
				continue;
			}
			$updates[] = "`{$column}` = VALUES(`{$column}`)";
		}

		$sql = sprintf(
			'INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
			$this->tableName(),
			$column_sql,
			$placeholders,
			implode( ', ', $updates )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$result = $wpdb->query( $wpdb->prepare( $sql, array_values( $row ) ) );

		if ( false === $result ) {
			return 0;
		}

		// insert_id is 0 on a pure no-op update, so fall back to a lookup.
		if ( $wpdb->insert_id > 0 ) {
			return (int) $wpdb->insert_id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM ' . $this->tableName()
					. ' WHERE connection_id = %s AND list_id = %s AND email_hash = %s',
				$row['connection_id'],
				$row['list_id'],
				$hash
			)
		);
	}

	public function exists( string $connection_id, string $list_id, string $email ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM ' . $this->tableName()
					. ' WHERE connection_id = %s AND list_id = %s AND email_hash = %s',
				$connection_id,
				$list_id,
				self::hashEmail( $email )
			)
		);

		return null !== $found;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . $this->tableName() . ' WHERE id = %d', $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<int, array<string, mixed>>
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		[ $where, $params ] = $this->buildWhere( $args );

		$orderby = in_array( $args['orderby'] ?? '', self::SORTABLE, true )
			? $args['orderby']
			: 'created_at';
		$order = strtoupper( (string) ( $args['order'] ?? 'DESC' ) ) === 'ASC' ? 'ASC' : 'DESC';

		$per_page = max( 1, (int) ( $args['per_page'] ?? 20 ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );

		$sql      = "SELECT * FROM {$this->tableName()} {$where} ORDER BY `{$orderby}` {$order} LIMIT %d OFFSET %d";
		$params[] = $per_page;
		$params[] = ( $page - 1 ) * $per_page;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public function count( array $args = array() ): int {
		global $wpdb;

		[ $where, $params ] = $this->buildWhere( $args );

		$sql = "SELECT COUNT(*) FROM {$this->tableName()} {$where}";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		return (int) ( array() === $params
			? $wpdb->get_var( $sql )
			: $wpdb->get_var( $wpdb->prepare( $sql, $params ) ) );
	}

	public function updateStatus( int $id, string $status ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->update(
			$this->tableName(),
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql', true ),
				'synced_at'  => current_time( 'mysql', true ),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	public function delete( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->delete( $this->tableName(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	private function buildWhere( array $args ): array {
		global $wpdb;

		$clauses = array();
		$params  = array();

		foreach ( array( 'connection_id', 'list_id', 'status', 'submit_state' ) as $column ) {
			if ( ! empty( $args[ $column ] ) ) {
				$clauses[] = "`{$column}` = %s";
				$params[]  = (string) $args[ $column ];
			}
		}

		if ( ! empty( $args['search'] ) ) {
			$clauses[] = '`email` LIKE %s';
			$params[]  = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
		}

		return array(
			array() === $clauses ? '' : 'WHERE ' . implode( ' AND ', $clauses ),
			$params,
		);
	}

	private function nullableString( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return (string) $value;
	}
}
```

- [ ] **Step 4: Register the schema on activation**

In `notifuse-wp.php`, immediately before the `add_action( 'plugins_loaded', ... )` call:

```php
register_activation_hook(
	__FILE__,
	static function (): void {
		( new \Notifuse\WP\Storage\SignupTable() )->install();
	}
);
```

In `src/Plugin.php`, replace the `// Components are registered here by later tasks.` line with:

```php
		add_action(
			'admin_init',
			static function (): void {
				( new \Notifuse\WP\Storage\SignupTable() )->maybeUpgrade();
			}
		);
```

- [ ] **Step 5: Run test to verify it passes**

```bash
npm run test:php -- --filter SignupTableTest
```

Expected: PASS, 17 tests.

- [ ] **Step 6: Run the whole suite to check for regressions**

```bash
npm run test:php
```

Expected: PASS, all tests from Tasks 1–7.

- [ ] **Step 7: Commit**

```bash
git add src/Storage tests/Storage src/Plugin.php notifuse-wp.php
git commit -m "feat: add signup table with upsert, filtering, and schema versioning"
```

---

## Phase 3 — Submit path

### Task 8: Bot protection

Per spec §7: a nonce baked into a full-page-cached HTML response goes stale and causes false rejections, and is no real barrier on a public form anyway. So the honeypot, time-trap, and rate limiter are the actual gate.

**Files:**
- Create: `src/Security/Honeypot.php`, `src/Security/RateLimiter.php`
- Test: `tests/Security/HoneypotTest.php`, `tests/Security/RateLimiterTest.php`

**Interfaces:**
- Consumes: nothing
- Produces:
  - `Notifuse\WP\Security\Honeypot` — `const FIELD = 'notifuse_hp'`, `const TIMESTAMP_FIELD = 'notifuse_ts'`, `const MIN_SECONDS = 2`; `isBot(array $payload, ?int $now = null): bool`
  - `Notifuse\WP\Security\RateLimiter` — `__construct(int $limit = 5, int $window = 300)`; `tooManyAttempts(string $key): bool`; `hit(string $key): void`; `clear(string $key): void`

- [ ] **Step 1: Write the failing tests**

`tests/Security/HoneypotTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Security;

use Notifuse\WP\Security\Honeypot;
use WP_UnitTestCase;

class HoneypotTest extends WP_UnitTestCase {

	private Honeypot $honeypot;

	public function set_up(): void {
		parent::set_up();
		$this->honeypot = new Honeypot();
	}

	public function test_a_normal_submission_passes(): void {
		$this->assertFalse(
			$this->honeypot->isBot(
				array(
					Honeypot::FIELD           => '',
					Honeypot::TIMESTAMP_FIELD => 1000,
				),
				1010
			)
		);
	}

	public function test_a_filled_honeypot_field_is_rejected(): void {
		$this->assertTrue(
			$this->honeypot->isBot(
				array(
					Honeypot::FIELD           => 'http://spam.example',
					Honeypot::TIMESTAMP_FIELD => 1000,
				),
				1010
			)
		);
	}

	public function test_a_submission_faster_than_the_minimum_is_rejected(): void {
		$this->assertTrue(
			$this->honeypot->isBot(
				array(
					Honeypot::FIELD           => '',
					Honeypot::TIMESTAMP_FIELD => 1000,
				),
				1001
			)
		);
	}

	public function test_a_submission_exactly_at_the_threshold_passes(): void {
		$this->assertFalse(
			$this->honeypot->isBot(
				array(
					Honeypot::FIELD           => '',
					Honeypot::TIMESTAMP_FIELD => 1000,
				),
				1000 + Honeypot::MIN_SECONDS
			)
		);
	}

	public function test_a_missing_timestamp_is_rejected(): void {
		$this->assertTrue( $this->honeypot->isBot( array( Honeypot::FIELD => '' ), 1010 ) );
	}

	public function test_a_future_timestamp_is_rejected(): void {
		$this->assertTrue(
			$this->honeypot->isBot(
				array(
					Honeypot::FIELD           => '',
					Honeypot::TIMESTAMP_FIELD => 5000,
				),
				1000
			)
		);
	}
}
```

`tests/Security/RateLimiterTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Security;

use Notifuse\WP\Security\RateLimiter;
use WP_UnitTestCase;

class RateLimiterTest extends WP_UnitTestCase {

	public function test_a_fresh_key_is_not_limited(): void {
		$this->assertFalse( ( new RateLimiter() )->tooManyAttempts( 'ip:1.2.3.4' ) );
	}

	public function test_the_limit_trips_only_after_it_is_exceeded(): void {
		$limiter = new RateLimiter( 3, 300 );

		foreach ( range( 1, 3 ) as $ignored ) {
			$this->assertFalse( $limiter->tooManyAttempts( 'ip:1.2.3.4' ) );
			$limiter->hit( 'ip:1.2.3.4' );
		}

		$this->assertTrue( $limiter->tooManyAttempts( 'ip:1.2.3.4' ) );
	}

	public function test_keys_are_tracked_independently(): void {
		$limiter = new RateLimiter( 1, 300 );

		$limiter->hit( 'ip:1.1.1.1' );

		$this->assertTrue( $limiter->tooManyAttempts( 'ip:1.1.1.1' ) );
		$this->assertFalse( $limiter->tooManyAttempts( 'ip:2.2.2.2' ) );
	}

	public function test_clear_resets_the_counter(): void {
		$limiter = new RateLimiter( 1, 300 );

		$limiter->hit( 'ip:1.1.1.1' );
		$limiter->clear( 'ip:1.1.1.1' );

		$this->assertFalse( $limiter->tooManyAttempts( 'ip:1.1.1.1' ) );
	}
}
```

- [ ] **Step 2: Run tests to verify they fail**

```bash
npm run test:php -- --filter "HoneypotTest|RateLimiterTest"
```

Expected: FAIL — `Class "Notifuse\WP\Security\Honeypot" not found`.

- [ ] **Step 3: Write `src/Security/Honeypot.php`**

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Security;

/**
 * Two cheap bot signals: a field humans never see, and a timestamp
 * proving the form was on screen long enough to be filled in by hand.
 */
class Honeypot {

	public const FIELD           = 'notifuse_hp';
	public const TIMESTAMP_FIELD = 'notifuse_ts';
	public const MIN_SECONDS     = 2;

	/**
	 * @param array<string, mixed> $payload
	 */
	public function isBot( array $payload, ?int $now = null ): bool {
		if ( '' !== trim( (string) ( $payload[ self::FIELD ] ?? '' ) ) ) {
			return true;
		}

		$rendered_at = (int) ( $payload[ self::TIMESTAMP_FIELD ] ?? 0 );

		if ( $rendered_at <= 0 ) {
			return true;
		}

		$now = $now ?? time();

		// A timestamp from the future means it was tampered with.
		if ( $rendered_at > $now ) {
			return true;
		}

		return ( $now - $rendered_at ) < self::MIN_SECONDS;
	}
}
```

- [ ] **Step 4: Write `src/Security/RateLimiter.php`**

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Security;

/**
 * Transient-backed fixed-window counter.
 *
 * Deliberately coarse: it exists to blunt automated floods, not to be a
 * precise quota system.
 */
class RateLimiter {

	private const PREFIX = 'notifuse_rl_';

	public function __construct(
		private int $limit = 5,
		private int $window = 300
	) {}

	public function tooManyAttempts( string $key ): bool {
		return $this->attempts( $key ) >= $this->limit;
	}

	public function hit( string $key ): void {
		set_transient( $this->transientKey( $key ), $this->attempts( $key ) + 1, $this->window );
	}

	public function clear( string $key ): void {
		delete_transient( $this->transientKey( $key ) );
	}

	private function attempts( string $key ): int {
		return (int) get_transient( $this->transientKey( $key ) );
	}

	private function transientKey( string $key ): string {
		return self::PREFIX . md5( $key );
	}
}
```

- [ ] **Step 5: Run tests to verify they pass**

```bash
npm run test:php -- --filter "HoneypotTest|RateLimiterTest"
```

Expected: PASS, 10 tests.

- [ ] **Step 6: Commit**

```bash
git add src/Security tests/Security
git commit -m "feat: add honeypot, time-trap, and rate limiting"
```

---

### Task 9: Subscribe service

Orchestrates the whole submit path. This is where the pieces from Tasks 3–8 meet.

**Files:**
- Create: `src/Subscribe/SubscribeService.php`, `src/Subscribe/SubscribeResult.php`
- Modify: `src/Storage/SignupTable.php` (preserve status on upsert — see Step 1)
- Test: `tests/Subscribe/SubscribeServiceTest.php`

**Interfaces:**
- Consumes: `ConnectionRepository`, `Connection`, `ListDefinition`, `Client`, `SignupTable`, `OutcomeResolver`
- Produces:
  - `Notifuse\WP\Subscribe\SubscribeResult` — readonly `outcome`, `signup_id`, `error_message`; `isError(): bool`
  - `Notifuse\WP\Subscribe\SubscribeService`
    - `__construct(ConnectionRepository $connections, SignupTable $table, OutcomeResolver $resolver, ?callable $client_factory = null)`
    - `subscribe(array $input): SubscribeResult` — input keys: `connection_id`, `list_id`, `email`, `first_name`, `last_name`, `source_post_id`, `block_instance`
    - `findList(Connection $connection, string $list_id): ?ListDefinition`

`$client_factory` is `fn(Connection $c): Client`, injectable so tests can supply a stub without touching the network.

- [ ] **Step 1: Fix status preservation in `SignupTable`**

An `already` outcome must not clobber a status Notifuse already told us about. In `src/Storage/SignupTable.php`, inside `record()`, replace the `$updates` loop with:

```php
		// Everything except created_at is refreshed when the row already exists.
		// status is COALESCEd so that a submission which does not know the
		// status (an `already` outcome) leaves the stored value intact.
		$updates = array();
		foreach ( $columns as $column ) {
			if ( 'created_at' === $column ) {
				continue;
			}
			if ( 'status' === $column ) {
				$updates[] = '`status` = COALESCE(VALUES(`status`), `status`)';
				continue;
			}
			$updates[] = "`{$column}` = VALUES(`{$column}`)";
		}
```

- [ ] **Step 2: Add the regression test for it**

Append to `tests/Storage/SignupTableTest.php`:

```php
	public function test_recording_without_a_status_preserves_the_stored_status(): void {
		$id = $this->table->record( $this->row( array( 'status' => 'active' ) ) );

		$this->table->record( $this->row( array( 'status' => null ) ) );

		$this->assertSame( 'active', $this->table->find( $id )['status'] );
	}
```

- [ ] **Step 3: Write the failing test**

`tests/Subscribe/SubscribeServiceTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Subscribe;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use Notifuse\WP\Storage\SignupTable;
use Notifuse\WP\Subscribe\OutcomeResolver;
use Notifuse\WP\Subscribe\SubscribeService;
use WP_UnitTestCase;

class SubscribeServiceTest extends WP_UnitTestCase {

	private ConnectionRepository $connections;
	private SignupTable $table;
	private Connection $connection;

	/** @var array<int, array{url: string, args: array<string, mixed>}> */
	private array $requests = array();

	public function set_up(): void {
		parent::set_up();

		delete_option( 'notifuse_connections' );

		$this->connections = new ConnectionRepository( new Encryption() );
		$this->table       = new SignupTable();
		$this->table->install();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( 'TRUNCATE TABLE ' . $this->table->tableName() );

		$this->connection = $this->connections->save(
			new Connection(
				id: 'conn_test',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				lists_cache: array(
					array( 'id' => 'news', 'name' => 'Newsletter', 'is_public' => true, 'is_double_optin' => true ),
					array( 'id' => 'flash', 'name' => 'Flash', 'is_public' => true, 'is_double_optin' => false ),
					array( 'id' => 'vip', 'name' => 'VIP', 'is_public' => false, 'is_double_optin' => true ),
				),
				cached_at: time()
			)
		);

		$this->requests = array();
	}

	private function fakeResponse( int $status, string $body ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $status, $body ) {
				$this->requests[] = array( 'url' => $url, 'args' => $args );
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

	private function service(): SubscribeService {
		return new SubscribeService(
			$this->connections,
			$this->table,
			new OutcomeResolver(),
			static fn( Connection $c ): Client => new Client( $c->base_url, $c->api_key )
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function input( array $overrides = array() ): array {
		return array_merge(
			array(
				'connection_id'  => 'conn_test',
				'list_id'        => 'news',
				'email'          => 'ada@example.com',
				'first_name'     => 'Ada',
				'last_name'      => '',
				'source_post_id' => 7,
			),
			$overrides
		);
	}

	public function test_a_public_double_optin_list_yields_pending(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$result = $this->service()->subscribe( $this->input() );

		$this->assertSame( OutcomeResolver::OUTCOME_PENDING, $result->outcome );
		$this->assertGreaterThan( 0, $result->signup_id );
	}

	public function test_a_public_list_uses_the_unauthenticated_endpoint(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->service()->subscribe( $this->input() );

		$this->assertSame( 'https://mail.example.com/subscribe', $this->requests[0]['url'] );
		$this->assertArrayNotHasKey( 'Authorization', $this->requests[0]['args']['headers'] );
	}

	public function test_a_private_list_uses_the_authenticated_endpoint_and_yields_active(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$result = $this->service()->subscribe( $this->input( array( 'list_id' => 'vip' ) ) );

		$this->assertSame( 'https://mail.example.com/api/lists.subscribe', $this->requests[0]['url'] );
		$this->assertSame( 'Bearer secret-key', $this->requests[0]['args']['headers']['Authorization'] );
		$this->assertSame( OutcomeResolver::OUTCOME_ACTIVE, $result->outcome );
	}

	public function test_a_public_list_without_double_optin_yields_active(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->assertSame(
			OutcomeResolver::OUTCOME_ACTIVE,
			$this->service()->subscribe( $this->input( array( 'list_id' => 'flash' ) ) )->outcome
		);
	}

	public function test_the_request_body_carries_the_workspace_contact_and_list(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->service()->subscribe( $this->input() );

		$body = json_decode( $this->requests[0]['args']['body'], true );

		$this->assertSame( 'ws_1', $body['workspace_id'] );
		$this->assertSame( 'ada@example.com', $body['contact']['email'] );
		$this->assertSame( 'Ada', $body['contact']['first_name'] );
		$this->assertSame( array( 'news' ), $body['list_ids'] );
	}

	public function test_empty_name_fields_are_omitted_from_the_contact(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->service()->subscribe( $this->input( array( 'first_name' => '', 'last_name' => '' ) ) );

		$body = json_decode( $this->requests[0]['args']['body'], true );

		$this->assertArrayNotHasKey( 'first_name', $body['contact'] );
		$this->assertArrayNotHasKey( 'last_name', $body['contact'] );
	}

	public function test_a_repeat_submission_yields_already(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$this->service()->subscribe( $this->input() );
		$result = $this->service()->subscribe( $this->input() );

		$this->assertSame( OutcomeResolver::OUTCOME_ALREADY, $result->outcome );
		$this->assertSame( 1, $this->table->count() );
	}

	public function test_a_repeat_submission_does_not_overwrite_the_stored_status(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$first = $this->service()->subscribe( $this->input() );
		$this->table->updateStatus( $first->signup_id, 'active' );

		$this->service()->subscribe( $this->input() );

		$this->assertSame( 'active', $this->table->find( $first->signup_id )['status'] );
	}

	public function test_the_signup_is_persisted_with_attribution(): void {
		$this->fakeResponse( 200, '{"success":true}' );

		$result = $this->service()->subscribe( $this->input() );
		$row    = $this->table->find( $result->signup_id );

		$this->assertSame( 'conn_test', $row['connection_id'] );
		$this->assertSame( 'ws_1', $row['workspace_id'] );
		$this->assertSame( 'news', $row['list_id'] );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( 'ok', $row['submit_state'] );
		$this->assertSame( 7, (int) $row['source_post_id'] );
	}

	public function test_an_api_failure_still_records_the_lead(): void {
		$this->fakeResponse( 500, 'boom' );

		$result = $this->service()->subscribe( $this->input() );

		$this->assertSame( OutcomeResolver::OUTCOME_ERROR, $result->outcome );
		$this->assertTrue( $result->isError() );
		$this->assertSame( 1, $this->table->count() );

		$row = $this->table->find( $result->signup_id );
		$this->assertSame( 'failed', $row['submit_state'] );
		$this->assertNotEmpty( $row['last_error'] );
	}

	public function test_an_unknown_connection_is_an_error_and_records_nothing(): void {
		$result = $this->service()->subscribe( $this->input( array( 'connection_id' => 'conn_nope' ) ) );

		$this->assertSame( OutcomeResolver::OUTCOME_ERROR, $result->outcome );
		$this->assertSame( 0, $this->table->count() );
	}

	public function test_an_unknown_list_is_an_error_and_records_nothing(): void {
		$result = $this->service()->subscribe( $this->input( array( 'list_id' => 'does-not-exist' ) ) );

		$this->assertSame( OutcomeResolver::OUTCOME_ERROR, $result->outcome );
		$this->assertSame( 0, $this->table->count() );
	}

	public function test_an_invalid_email_is_an_error_and_records_nothing(): void {
		$result = $this->service()->subscribe( $this->input( array( 'email' => 'not-an-email' ) ) );

		$this->assertSame( OutcomeResolver::OUTCOME_ERROR, $result->outcome );
		$this->assertSame( 0, $this->table->count() );
	}
}
```

- [ ] **Step 4: Run test to verify it fails**

```bash
npm run test:php -- --filter SubscribeServiceTest
```

Expected: FAIL — `Class "Notifuse\WP\Subscribe\SubscribeService" not found`.

- [ ] **Step 5: Write `src/Subscribe/SubscribeResult.php`**

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Subscribe;

/**
 * What the visitor gets told, plus the local row it produced.
 */
class SubscribeResult {

	public function __construct(
		public readonly string $outcome,
		public readonly int $signup_id = 0,
		public readonly string $error_message = ''
	) {}

	public function isError(): bool {
		return OutcomeResolver::OUTCOME_ERROR === $this->outcome;
	}
}
```

- [ ] **Step 6: Write `src/Subscribe/SubscribeService.php`**

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Subscribe;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Api\ListDefinition;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Storage\SignupTable;

/**
 * Turns a validated form payload into a Notifuse subscription and a local row.
 *
 * A transport or API failure still writes the row, marked `failed`, so an
 * outage degrades to "retry later" rather than losing the lead outright.
 */
class SubscribeService {

	public const PATH_PUBLIC        = '/subscribe';
	public const PATH_AUTHENTICATED = '/api/lists.subscribe';

	/** @var callable(Connection): Client */
	private $client_factory;

	public function __construct(
		private ConnectionRepository $connections,
		private SignupTable $table,
		private OutcomeResolver $resolver,
		?callable $client_factory = null
	) {
		$this->client_factory = $client_factory
			?? static fn( Connection $c ): Client => new Client( $c->base_url, $c->api_key );
	}

	public function findList( Connection $connection, string $list_id ): ?ListDefinition {
		foreach ( $connection->lists_cache as $row ) {
			if ( is_array( $row ) && (string) ( $row['id'] ?? '' ) === $list_id ) {
				return ListDefinition::fromArray( $row );
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $input
	 */
	public function subscribe( array $input ): SubscribeResult {
		$email = strtolower( trim( (string) ( $input['email'] ?? '' ) ) );

		if ( ! is_email( $email ) ) {
			return new SubscribeResult(
				OutcomeResolver::OUTCOME_ERROR,
				0,
				__( 'Please enter a valid email address.', 'notifuse-wp' )
			);
		}

		$connection = $this->connections->find( (string) ( $input['connection_id'] ?? '' ) );

		if ( null === $connection ) {
			return new SubscribeResult(
				OutcomeResolver::OUTCOME_ERROR,
				0,
				__( 'This form is not connected to a Notifuse workspace.', 'notifuse-wp' )
			);
		}

		$list = $this->findList( $connection, (string) ( $input['list_id'] ?? '' ) );

		if ( null === $list ) {
			return new SubscribeResult(
				OutcomeResolver::OUTCOME_ERROR,
				0,
				__( 'This form points at a list that no longer exists.', 'notifuse-wp' )
			);
		}

		$already = $this->table->exists( $connection->id, $list->id, $email );

		$contact = array( 'email' => $email );
		foreach ( array( 'first_name', 'last_name' ) as $field ) {
			$value = trim( (string) ( $input[ $field ] ?? '' ) );
			if ( '' !== $value ) {
				$contact[ $field ] = $value;
			}
		}

		$authenticated = OutcomeResolver::ENDPOINT_AUTHENTICATED === $this->resolver->endpointFor( $list->is_public );

		/** @var Client $client */
		$client = ( $this->client_factory )( $connection );

		$response = $client->post(
			$authenticated ? self::PATH_AUTHENTICATED : self::PATH_PUBLIC,
			array(
				'workspace_id' => $connection->workspace_id,
				'contact'      => $contact,
				'list_ids'     => array( $list->id ),
			),
			$authenticated
		);

		$base_row = array(
			'connection_id'  => $connection->id,
			'workspace_id'   => $connection->workspace_id,
			'list_id'        => $list->id,
			'email'          => $email,
			'first_name'     => $contact['first_name'] ?? null,
			'last_name'      => $contact['last_name'] ?? null,
			'source_post_id' => isset( $input['source_post_id'] ) ? (int) $input['source_post_id'] : null,
			'block_instance' => $this->nullable( $input['block_instance'] ?? null ),
		);

		if ( is_wp_error( $response ) ) {
			$signup_id = $this->table->record(
				$base_row + array(
					'status'       => null,
					'submit_state' => 'failed',
					'last_error'   => $response->get_error_message(),
				)
			);

			$this->log( $connection, $list, $response->get_error_code(), $response->get_error_message() );

			return new SubscribeResult(
				OutcomeResolver::OUTCOME_ERROR,
				$signup_id,
				$response->get_error_message()
			);
		}

		$outcome = $this->resolver->resolve( $already, $list->is_public, $list->is_double_optin );

		$signup_id = $this->table->record(
			$base_row + array(
				// An `already` outcome leaves the stored status untouched.
				'status'       => OutcomeResolver::OUTCOME_ALREADY === $outcome ? null : $outcome,
				'submit_state' => 'ok',
				'last_error'   => null,
			)
		);

		return new SubscribeResult( $outcome, $signup_id );
	}

	private function log( Connection $connection, ListDefinition $list, string $code, string $message ): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log(
			sprintf(
				'[notifuse-wp] subscribe failed (%s) connection=%s list=%s: %s',
				$code,
				$connection->id,
				$list->id,
				$message
			)
		);
	}

	private function nullable( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return (string) $value;
	}
}
```

- [ ] **Step 7: Run tests to verify they pass**

```bash
npm run test:php -- --filter "SubscribeServiceTest|SignupTableTest"
```

Expected: PASS — 13 service tests, 18 table tests.

- [ ] **Step 8: Commit**

```bash
git add src/Subscribe src/Storage tests/Subscribe tests/Storage
git commit -m "feat: add subscribe orchestration with endpoint selection and failure capture"
```

---

### Task 10: Subscribe REST route

**Files:**
- Create: `src/Rest/SubscribeController.php`
- Modify: `src/Plugin.php` (register the route)
- Test: `tests/Rest/SubscribeControllerTest.php`

**Interfaces:**
- Consumes: `SubscribeService`, `Honeypot`, `RateLimiter`, `ConnectionRepository`, `SignupTable`, `OutcomeResolver`, `Encryption`
- Produces: `Notifuse\WP\Rest\SubscribeController`
  - `const NAMESPACE = 'notifuse/v1'`, `const ROUTE = '/subscribe'`
  - `register(): void` — hooks `rest_api_init`
  - `handle(\WP_REST_Request $request): \WP_REST_Response`
  - Response shape: `{ outcome: 'pending'|'active'|'already'|'error', message: string }`

`permission_callback` is `__return_true` — the form is public by definition. The gate is the honeypot, time-trap, and rate limiter, per spec §7.

- [ ] **Step 1: Write the failing test**

`tests/Rest/SubscribeControllerTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Rest;

use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use Notifuse\WP\Rest\SubscribeController;
use Notifuse\WP\Security\Honeypot;
use Notifuse\WP\Storage\SignupTable;
use WP_REST_Request;
use WP_UnitTestCase;

class SubscribeControllerTest extends WP_UnitTestCase {

	private SignupTable $table;

	public function set_up(): void {
		parent::set_up();

		delete_option( 'notifuse_connections' );

		$this->table = new SignupTable();
		$this->table->install();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( 'TRUNCATE TABLE ' . $this->table->tableName() );

		( new ConnectionRepository( new Encryption() ) )->save(
			new Connection(
				id: 'conn_test',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				lists_cache: array(
					array( 'id' => 'news', 'name' => 'Newsletter', 'is_public' => true, 'is_double_optin' => true ),
				),
				cached_at: time()
			)
		);

		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => '{"success":true}',
				'response' => array( 'code' => 200, 'message' => '' ),
			)
		);

		do_action( 'rest_api_init' );
	}

	/**
	 * @param array<string, mixed> $overrides
	 */
	private function request( array $overrides = array() ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/notifuse/v1/subscribe' );

		$request->set_body_params(
			array_merge(
				array(
					'connection_id'            => 'conn_test',
					'list_id'                  => 'news',
					'email'                    => 'ada@example.com',
					'first_name'               => 'Ada',
					Honeypot::FIELD            => '',
					Honeypot::TIMESTAMP_FIELD  => time() - 30,
				),
				$overrides
			)
		);

		return $request;
	}

	public function test_the_route_is_registered(): void {
		$this->assertArrayHasKey(
			'/notifuse/v1/subscribe',
			rest_get_server()->get_routes()
		);
	}

	public function test_a_valid_submission_returns_pending(): void {
		$response = rest_get_server()->dispatch( $this->request() );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'pending', $response->get_data()['outcome'] );
	}

	public function test_a_valid_submission_is_persisted(): void {
		rest_get_server()->dispatch( $this->request() );

		$this->assertSame( 1, $this->table->count() );
	}

	public function test_a_filled_honeypot_is_rejected_without_persisting(): void {
		$response = rest_get_server()->dispatch(
			$this->request( array( Honeypot::FIELD => 'spam' ) )
		);

		$this->assertSame( 'error', $response->get_data()['outcome'] );
		$this->assertSame( 0, $this->table->count() );
	}

	public function test_an_instant_submission_is_rejected_without_persisting(): void {
		$response = rest_get_server()->dispatch(
			$this->request( array( Honeypot::TIMESTAMP_FIELD => time() ) )
		);

		$this->assertSame( 'error', $response->get_data()['outcome'] );
		$this->assertSame( 0, $this->table->count() );
	}

	public function test_an_invalid_email_returns_an_error(): void {
		$response = rest_get_server()->dispatch(
			$this->request( array( 'email' => 'nope' ) )
		);

		$this->assertSame( 'error', $response->get_data()['outcome'] );
	}

	public function test_a_missing_email_is_rejected_by_the_schema(): void {
		$request = $this->request();
		$request->set_param( 'email', null );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 'error', $response->get_data()['outcome'] );
	}

	public function test_repeated_submissions_are_rate_limited(): void {
		$last = null;

		foreach ( range( 1, 8 ) as $n ) {
			$last = rest_get_server()->dispatch(
				$this->request( array( 'email' => "user{$n}@example.com" ) )
			);
		}

		$this->assertSame( 'error', $last->get_data()['outcome'] );
	}

	public function test_the_response_never_leaks_the_api_key(): void {
		$response = rest_get_server()->dispatch( $this->request() );

		$this->assertStringNotContainsString( 'secret-key', wp_json_encode( $response->get_data() ) );
	}

	public function test_every_response_carries_a_human_readable_message(): void {
		$response = rest_get_server()->dispatch( $this->request() );

		$this->assertArrayHasKey( 'message', $response->get_data() );
		$this->assertNotSame( '', $response->get_data()['message'] );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter SubscribeControllerTest
```

Expected: FAIL — `Class "Notifuse\WP\Rest\SubscribeController" not found`.

- [ ] **Step 3: Write the implementation**

`src/Rest/SubscribeController.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Rest;

use Notifuse\WP\Security\Honeypot;
use Notifuse\WP\Security\RateLimiter;
use Notifuse\WP\Subscribe\OutcomeResolver;
use Notifuse\WP\Subscribe\SubscribeService;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Public submit endpoint for the signup block.
 *
 * The permission callback is intentionally open: the form is public, so a
 * nonce is neither available on a full-page-cached response nor a real
 * barrier. Bot pressure is handled by the honeypot, time-trap, and rate
 * limiter instead.
 */
class SubscribeController {

	public const REST_NAMESPACE = 'notifuse/v1';
	public const ROUTE          = '/subscribe';

	public function __construct(
		private SubscribeService $service,
		private Honeypot $honeypot,
		private RateLimiter $limiter
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoute' ) );
	}

	public function registerRoute(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'connection_id' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'list_id'       => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'email'         => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_email',
					),
					'first_name'    => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'last_name'     => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'post_id'       => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	public function handle( WP_REST_Request $request ): WP_REST_Response {
		$payload = array(
			Honeypot::FIELD           => (string) $request->get_param( Honeypot::FIELD ),
			Honeypot::TIMESTAMP_FIELD => (int) $request->get_param( Honeypot::TIMESTAMP_FIELD ),
		);

		if ( $this->honeypot->isBot( $payload ) ) {
			return $this->error( __( 'Something went wrong. Please try again.', 'notifuse-wp' ) );
		}

		$key = 'subscribe:' . $this->clientIp();

		if ( $this->limiter->tooManyAttempts( $key ) ) {
			return $this->error( __( 'Too many attempts. Please try again in a few minutes.', 'notifuse-wp' ) );
		}

		$this->limiter->hit( $key );

		$result = $this->service->subscribe(
			array(
				'connection_id'  => (string) $request->get_param( 'connection_id' ),
				'list_id'        => (string) $request->get_param( 'list_id' ),
				'email'          => (string) $request->get_param( 'email' ),
				'first_name'     => (string) $request->get_param( 'first_name' ),
				'last_name'      => (string) $request->get_param( 'last_name' ),
				'source_post_id' => (int) $request->get_param( 'post_id' ),
			)
		);

		if ( $result->isError() ) {
			return $this->error( $result->error_message );
		}

		return new WP_REST_Response(
			array(
				'outcome' => $result->outcome,
				'message' => __( 'Subscription recorded.', 'notifuse-wp' ),
			),
			200
		);
	}

	private function error( string $message ): WP_REST_Response {
		// Always HTTP 200: the block renders its own per-outcome copy, and a
		// non-2xx status would be swallowed as a generic network failure.
		return new WP_REST_Response(
			array(
				'outcome' => OutcomeResolver::OUTCOME_ERROR,
				'message' => '' !== $message
					? $message
					: __( 'Something went wrong. Please try again.', 'notifuse-wp' ),
			),
			200
		);
	}

	private function clientIp(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';

		return '' !== $ip ? $ip : 'unknown';
	}
}
```

- [ ] **Step 4: Wire it into `src/Plugin.php`**

Replace the body of `boot()` (keeping the `$this->booted` guard) with:

```php
		add_action(
			'admin_init',
			static function (): void {
				( new \Notifuse\WP\Storage\SignupTable() )->maybeUpgrade();
			}
		);

		$connections = new \Notifuse\WP\Connections\ConnectionRepository(
			new \Notifuse\WP\Connections\Encryption()
		);

		$service = new \Notifuse\WP\Subscribe\SubscribeService(
			$connections,
			new \Notifuse\WP\Storage\SignupTable(),
			new \Notifuse\WP\Subscribe\OutcomeResolver()
		);

		( new \Notifuse\WP\Rest\SubscribeController(
			$service,
			new \Notifuse\WP\Security\Honeypot(),
			new \Notifuse\WP\Security\RateLimiter()
		) )->register();
```

- [ ] **Step 5: Run tests to verify they pass**

```bash
npm run test:php -- --filter SubscribeControllerTest
```

Expected: PASS, 10 tests.

- [ ] **Step 6: Run the whole suite**

```bash
npm run test:php
```

Expected: PASS, all tests from Tasks 1–10.

- [ ] **Step 7: Commit**

```bash
git add src/Rest tests/Rest src/Plugin.php
git commit -m "feat: add public subscribe REST route with bot protection"
```

---

## Checkpoint

Tasks 1–10 deliver a complete, tested server side: the environment, encrypted credentials, HTTP client, list discovery, endpoint selection, storage, bot protection, orchestration, and the public REST route. **At this point the integration works end to end and can be exercised with `curl` against `/wp-json/notifuse/v1/subscribe`** — before any UI exists.

---

## Phase 4 — Block

### Task 11: Editor data REST route

Feeds the block's connection/list pickers. **Never returns `api_key`** — the editor only needs labels and list flags.

**Files:**
- Create: `src/Rest/ListsController.php`
- Modify: `src/Plugin.php`
- Test: `tests/Rest/ListsControllerTest.php`

**Interfaces:**
- Consumes: `ConnectionRepository`, `Client`, `ListRepository`
- Produces: `Notifuse\WP\Rest\ListsController`
  - `const REST_NAMESPACE = 'notifuse/v1'`, `const ROUTE = '/connections'`
  - `register(): void`
  - `handle(\WP_REST_Request $request): \WP_REST_Response`
  - Response: `[ { id, label, workspace_id, supports_discovery, lists: [ { id, name, is_public, is_double_optin } ] } ]`
  - `permission_callback` requires `edit_posts`

- [ ] **Step 1: Write the failing test**

`tests/Rest/ListsControllerTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Rest;

use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use WP_REST_Request;
use WP_UnitTestCase;

class ListsControllerTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		delete_option( 'notifuse_connections' );

		( new ConnectionRepository( new Encryption() ) )->save(
			new Connection(
				id: 'conn_test',
				label: 'Production',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				lists_cache: array(
					array( 'id' => 'news', 'name' => 'Newsletter', 'is_public' => true, 'is_double_optin' => true ),
				),
				cached_at: time()
			)
		);

		do_action( 'rest_api_init' );
	}

	private function dispatch(): \WP_REST_Response {
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/notifuse/v1/connections' ) );
	}

	public function test_the_route_is_registered(): void {
		$this->assertArrayHasKey( '/notifuse/v1/connections', rest_get_server()->get_routes() );
	}

	public function test_an_anonymous_visitor_is_denied(): void {
		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->dispatch()->get_status() );
	}

	public function test_a_subscriber_is_denied(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $this->dispatch()->get_status() );
	}

	public function test_an_editor_receives_the_cached_connections(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$data = $this->dispatch()->get_data();

		$this->assertCount( 1, $data );
		$this->assertSame( 'conn_test', $data[0]['id'] );
		$this->assertSame( 'Production', $data[0]['label'] );
		$this->assertSame( 'news', $data[0]['lists'][0]['id'] );
		$this->assertTrue( $data[0]['lists'][0]['is_double_optin'] );
	}

	public function test_the_api_key_is_never_returned(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertStringNotContainsString(
			'secret-key',
			wp_json_encode( $this->dispatch()->get_data() )
		);
	}

	public function test_refresh_repopulates_the_list_cache(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => '{"lists":[{"id":"fresh","name":"Fresh","is_public":false,"is_double_optin":false}]}',
				'response' => array( 'code' => 200, 'message' => '' ),
			)
		);

		$request = new WP_REST_Request( 'GET', '/notifuse/v1/connections' );
		$request->set_param( 'refresh', true );

		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertSame( 'fresh', $data[0]['lists'][0]['id'] );
		$this->assertTrue( $data[0]['supports_discovery'] );
	}

	public function test_a_failed_refresh_keeps_the_cache_and_flags_discovery_as_unsupported(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => 'not found',
				'response' => array( 'code' => 404, 'message' => '' ),
			)
		);

		$request = new WP_REST_Request( 'GET', '/notifuse/v1/connections' );
		$request->set_param( 'refresh', true );

		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertFalse( $data[0]['supports_discovery'] );
		$this->assertSame( 'news', $data[0]['lists'][0]['id'] );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter ListsControllerTest
```

Expected: FAIL — route not registered.

- [ ] **Step 3: Write the implementation**

`src/Rest/ListsController.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Rest;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Api\ListRepository;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Supplies the block editor with connections and their lists.
 *
 * This exists so the API key stays server-side: the editor needs list
 * names and flags, never the credential that fetched them.
 */
class ListsController {

	public const REST_NAMESPACE = 'notifuse/v1';
	public const ROUTE          = '/connections';

	public function __construct( private ConnectionRepository $connections ) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoute' ) );
	}

	public function registerRoute(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				'args'                => array(
					'refresh' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	public function handle( WP_REST_Request $request ): WP_REST_Response {
		$refresh = (bool) $request->get_param( 'refresh' );
		$payload = array();

		foreach ( $this->connections->all() as $connection ) {
			$supports_discovery = true;

			if ( $refresh && current_user_can( 'manage_options' ) ) {
				$refreshed = $this->refresh( $connection );

				if ( null === $refreshed ) {
					$supports_discovery = false;
				} else {
					$connection = $refreshed;
				}
			}

			$payload[] = array(
				'id'                 => $connection->id,
				'label'              => $connection->label,
				'workspace_id'       => $connection->workspace_id,
				'supports_discovery' => $supports_discovery,
				'lists'              => array_values(
					array_map(
						static fn( array $list ): array => array(
							'id'              => (string) ( $list['id'] ?? '' ),
							'name'            => (string) ( $list['name'] ?? '' ),
							'is_public'       => (bool) ( $list['is_public'] ?? false ),
							'is_double_optin' => (bool) ( $list['is_double_optin'] ?? false ),
						),
						array_filter( $connection->lists_cache, 'is_array' )
					)
				),
			);
		}

		return new WP_REST_Response( $payload, 200 );
	}

	/**
	 * Refresh a connection's list cache, or null when discovery is unavailable.
	 */
	private function refresh( Connection $connection ): ?Connection {
		$repository = new ListRepository(
			new Client( $connection->base_url, $connection->api_key ),
			$connection->workspace_id
		);

		$lists = $repository->fetchAll();

		if ( is_wp_error( $lists ) ) {
			return null;
		}

		return $this->connections->save(
			$connection->withLists(
				array_map( static fn( $list ): array => $list->toArray(), $lists ),
				time()
			)
		);
	}
}
```

- [ ] **Step 4: Register it in `src/Plugin.php`**

Append to `boot()`, after the `SubscribeController` registration:

```php
		( new \Notifuse\WP\Rest\ListsController( $connections ) )->register();
```

- [ ] **Step 5: Run tests to verify they pass**

```bash
npm run test:php -- --filter ListsControllerTest
```

Expected: PASS, 7 tests.

- [ ] **Step 6: Commit**

```bash
git add src/Rest tests/Rest src/Plugin.php
git commit -m "feat: add editor REST route for connections and lists"
```

---

### Task 12: Block registration, server render, and layout-only CSS

The Blocksy requirement lives here. Per spec §6, compatibility is achieved by **shipping almost no CSS** and using markup the theme already styles.

**Files:**
- Create: `src/Block/block.json`, `src/Block/render.php`, `src/Block/index.js`, `src/Block/editor.js` (stub, filled in Task 13), `src/Block/style.css`
- Modify: `src/Plugin.php`, `package.json` (build entry)
- Test: `tests/Block/RenderTest.php`

**Interfaces:**
- Consumes: `Honeypot`
- Produces: block `notifuse/signup`; `Notifuse\WP\Block\Registrar` with `register(): void`

- [ ] **Step 1: Write the failing test**

`tests/Block/RenderTest.php`:

```php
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
}
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter RenderTest
```

Expected: FAIL — block type not registered.

- [ ] **Step 3: Create `src/Block/block.json`**

`supports` is what makes theme.json and Global Styles apply without any CSS of ours.

```json
{
  "$schema": "https://schemas.wp.org/trunk/block.json",
  "apiVersion": 3,
  "name": "notifuse/signup",
  "title": "Notifuse Signup",
  "category": "widgets",
  "icon": "email",
  "description": "An email signup form that subscribes visitors to a Notifuse list.",
  "textdomain": "notifuse-wp",
  "supports": {
    "html": false,
    "color": { "background": true, "text": true, "link": true },
    "typography": {
      "fontSize": true,
      "lineHeight": true,
      "__experimentalFontFamily": true
    },
    "spacing": {
      "padding": true,
      "margin": true,
      "blockGap": true
    },
    "__experimentalBorder": {
      "color": true,
      "radius": true,
      "style": true,
      "width": true
    }
  },
  "attributes": {
    "connectionId":     { "type": "string", "default": "" },
    "listId":           { "type": "string", "default": "" },
    "showFirstName":    { "type": "boolean", "default": false },
    "showLastName":     { "type": "boolean", "default": false },
    "emailLabel":       { "type": "string", "default": "Email" },
    "emailPlaceholder": { "type": "string", "default": "you@example.com" },
    "firstNameLabel":   { "type": "string", "default": "First name" },
    "lastNameLabel":    { "type": "string", "default": "Last name" },
    "submitLabel":      { "type": "string", "default": "Subscribe" },
    "messagePending":   { "type": "string", "default": "Almost there — check your inbox to confirm your subscription." },
    "messageActive":    { "type": "string", "default": "You're subscribed. Welcome!" },
    "messageAlready":   { "type": "string", "default": "You're already on this list." },
    "messageError":     { "type": "string", "default": "Something went wrong. Please try again." },
    "styleMode":        { "type": "string", "default": "inherit" }
  },
  "editorScript": "file:../../build/editor.js",
  "style": "file:../../build/style-index.css",
  "viewScript": "file:../../build/view.js",
  "render": "file:./render.php"
}
```

- [ ] **Step 4: Create `src/Block/style.css`**

**Layout only.** Adding a single color, border, or font declaration here is what breaks Blocksy inheritance.

```css
/**
 * Layout only. No colors, borders, radii, or font declarations —
 * the active theme styles inputs and buttons, and we deliberately
 * do not override it. See spec section 6.
 */
.wp-block-notifuse-signup__form {
	display: flex;
	flex-wrap: wrap;
	gap: var(--wp--style--block-gap, 0.75em);
	align-items: flex-end;
}

.wp-block-notifuse-signup__field {
	display: flex;
	flex-direction: column;
	flex: 1 1 12em;
	min-width: 0;
}

.wp-block-notifuse-signup__honeypot {
	position: absolute !important;
	width: 1px;
	height: 1px;
	overflow: hidden;
	clip: rect(1px, 1px, 1px, 1px);
	white-space: nowrap;
}

.wp-block-notifuse-signup__message[hidden] {
	display: none;
}

.wp-block-notifuse-signup__form.is-busy {
	opacity: 0.6;
	pointer-events: none;
}

/**
 * Opt-in baseline for themes that style nothing at all.
 * Only applied when the author explicitly chooses it.
 */
.wp-block-notifuse-signup.is-style-baseline input {
	padding: 0.5em 0.75em;
	border: 1px solid currentColor;
	border-radius: 4px;
	background: transparent;
	color: inherit;
	font: inherit;
}

.wp-block-notifuse-signup.is-style-baseline button {
	padding: 0.5em 1.25em;
	border: 1px solid currentColor;
	border-radius: 4px;
	background: transparent;
	color: inherit;
	font: inherit;
	cursor: pointer;
}
```

- [ ] **Step 5: Create `src/Block/render.php`**

```php
<?php
/**
 * Server render for the Notifuse signup block.
 *
 * Markup is deliberately plain — a form, real labels, a native email input
 * and a button — because that is exactly what themes such as Blocksy
 * already style. Inheritance is achieved by not overriding.
 *
 * @var array    $attributes
 * @var string   $content
 * @var WP_Block $block
 *
 * @package Notifuse\WP
 */

declare( strict_types=1 );

use Notifuse\WP\Security\Honeypot;

$notifuse_connection = (string) ( $attributes['connectionId'] ?? '' );
$notifuse_list       = (string) ( $attributes['listId'] ?? '' );

// An unconfigured block renders nothing rather than a broken form.
if ( '' === $notifuse_connection || '' === $notifuse_list ) {
	return '';
}

$notifuse_instance = wp_unique_id( 'notifuse-signup-' );
$notifuse_style    = 'baseline' === ( $attributes['styleMode'] ?? 'inherit' ) ? ' is-style-baseline' : '';

$notifuse_wrapper = get_block_wrapper_attributes(
	array(
		'class'           => 'wp-block-notifuse-signup' . $notifuse_style,
		'data-connection' => $notifuse_connection,
		'data-list'       => $notifuse_list,
		'data-post'       => (string) get_the_ID(),
		'data-endpoint'   => esc_url_raw( rest_url( 'notifuse/v1/subscribe' ) ),
	)
);

/**
 * Render one labelled text field.
 */
$notifuse_field = static function ( string $name, string $type, string $label, string $placeholder, string $id, bool $required ): void {
	?>
	<div class="wp-block-notifuse-signup__field">
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
		<input
			type="<?php echo esc_attr( $type ); ?>"
			id="<?php echo esc_attr( $id ); ?>"
			name="<?php echo esc_attr( $name ); ?>"
			placeholder="<?php echo esc_attr( $placeholder ); ?>"
			autocomplete="<?php echo 'email' === $type ? 'email' : 'given-name'; ?>"
			<?php echo $required ? 'required' : ''; ?>
		/>
	</div>
	<?php
};
?>
<div <?php echo wp_kses_data( $notifuse_wrapper ); ?>>
	<form class="wp-block-notifuse-signup__form" method="post" novalidate>
		<?php
		if ( ! empty( $attributes['showFirstName'] ) ) {
			$notifuse_field(
				'first_name',
				'text',
				(string) ( $attributes['firstNameLabel'] ?? '' ),
				'',
				$notifuse_instance . '-first',
				false
			);
		}

		if ( ! empty( $attributes['showLastName'] ) ) {
			$notifuse_field(
				'last_name',
				'text',
				(string) ( $attributes['lastNameLabel'] ?? '' ),
				'',
				$notifuse_instance . '-last',
				false
			);
		}

		$notifuse_field(
			'email',
			'email',
			(string) ( $attributes['emailLabel'] ?? '' ),
			(string) ( $attributes['emailPlaceholder'] ?? '' ),
			$notifuse_instance . '-email',
			true
		);
		?>

		<div class="wp-block-notifuse-signup__honeypot" aria-hidden="true">
			<label for="<?php echo esc_attr( $notifuse_instance . '-hp' ); ?>">
				<?php esc_html_e( 'Leave this field empty', 'notifuse-wp' ); ?>
			</label>
			<input
				type="text"
				id="<?php echo esc_attr( $notifuse_instance . '-hp' ); ?>"
				name="<?php echo esc_attr( Honeypot::FIELD ); ?>"
				tabindex="-1"
				autocomplete="off"
			/>
		</div>

		<input
			type="hidden"
			name="<?php echo esc_attr( Honeypot::TIMESTAMP_FIELD ); ?>"
			value="<?php echo esc_attr( (string) time() ); ?>"
		/>

		<div class="wp-block-notifuse-signup__submit">
			<button type="submit"><?php echo esc_html( (string) ( $attributes['submitLabel'] ?? '' ) ); ?></button>
		</div>
	</form>

	<div
		class="wp-block-notifuse-signup__message"
		role="status"
		aria-live="polite"
		hidden
	></div>

	<script type="application/json" class="wp-block-notifuse-signup__messages">
		<?php
		echo wp_json_encode(
			array(
				'pending' => wp_kses_post( (string) ( $attributes['messagePending'] ?? '' ) ),
				'active'  => wp_kses_post( (string) ( $attributes['messageActive'] ?? '' ) ),
				'already' => wp_kses_post( (string) ( $attributes['messageAlready'] ?? '' ) ),
				'error'   => wp_kses_post( (string) ( $attributes['messageError'] ?? '' ) ),
			)
		);
		?>
	</script>
</div>
```

- [ ] **Step 6: Create `src/Block/Registrar.php`**

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Block;

/**
 * Registers the signup block from its block.json metadata.
 */
class Registrar {

	public function register(): void {
		add_action( 'init', array( $this, 'registerBlock' ) );
	}

	public function registerBlock(): void {
		register_block_type( NOTIFUSE_WP_DIR . 'src/Block' );
	}
}
```

- [ ] **Step 7: Create the build entries**

`src/Block/editor.js` (filled in Task 13):

```js
/**
 * Block editor entry. The UI is implemented in Task 13.
 */
import './style.css';
```

`src/Block/view.js` (filled in Task 14):

```js
/**
 * Front-end submit handler. Implemented in Task 14.
 */
```

Add the build entry points to `package.json` by replacing the `build` and `start` scripts:

```json
    "build": "wp-scripts build src/Block/editor.js src/Block/view.js --output-path=build",
    "start": "wp-scripts start src/Block/editor.js src/Block/view.js --output-path=build",
```

- [ ] **Step 8: Register the block in `src/Plugin.php`**

Append to `boot()`:

```php
		( new \Notifuse\WP\Block\Registrar() )->register();
```

- [ ] **Step 9: Build and run tests**

```bash
npm run build
npm run test:php -- --filter RenderTest
```

Expected: PASS, 10 tests.

- [ ] **Step 10: Verify Blocksy inheritance manually**

Activate Blocksy (Appearance → Themes), add the block to a page, and view it on the front end. Confirm the inputs and button pick up Blocksy's form styling with no visual override from the plugin. Then switch to Twenty Twenty-Five and confirm the same.

- [ ] **Step 11: Commit**

```bash
git add src/Block tests/Block src/Plugin.php package.json
git commit -m "feat: add signup block with theme-inheriting server render"
```

---

### Task 13: Block editor UI

**Files:**
- Modify: `src/Block/editor.js`
- Create: `src/Block/edit.js`

**Interfaces:**
- Consumes: `GET /notifuse/v1/connections` from Task 11; block attributes from Task 12
- Produces: the editor `edit` component registered against `notifuse/signup`

The consent warning from spec §4 lives here: a private list with `is_double_optin` will have its confirmation email silently skipped, so the editor must say so.

- [ ] **Step 1: Write `src/Block/edit.js`**

```js
/**
 * Editor UI for the Notifuse signup block.
 */
import { __ } from '@wordpress/i18n';
import { useState, useEffect } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	InspectorControls,
	RichText,
	useBlockProps,
} from '@wordpress/block-editor';
import {
	PanelBody,
	SelectControl,
	TextControl,
	ToggleControl,
	Notice,
	Spinner,
	Button,
} from '@wordpress/components';

export default function Edit( { attributes, setAttributes } ) {
	const {
		connectionId,
		listId,
		showFirstName,
		showLastName,
		emailLabel,
		emailPlaceholder,
		firstNameLabel,
		lastNameLabel,
		submitLabel,
		messagePending,
		messageActive,
		messageAlready,
		messageError,
		styleMode,
	} = attributes;

	const [ connections, setConnections ] = useState( [] );
	const [ loading, setLoading ] = useState( true );
	const [ refreshing, setRefreshing ] = useState( false );

	const load = ( refresh = false ) => {
		const setBusy = refresh ? setRefreshing : setLoading;
		setBusy( true );

		apiFetch( {
			path: `/notifuse/v1/connections${ refresh ? '?refresh=true' : '' }`,
		} )
			.then( ( result ) => setConnections( result ) )
			.catch( () => setConnections( [] ) )
			.finally( () => setBusy( false ) );
	};

	useEffect( () => load(), [] );

	const connection = connections.find( ( c ) => c.id === connectionId );
	const lists = connection ? connection.lists : [];
	const list = lists.find( ( l ) => l.id === listId );

	// Private lists can only be reached through the authenticated endpoint,
	// which always bypasses double opt-in. Say so rather than failing quietly.
	const bypassesConfirmation = list && ! list.is_public && list.is_double_optin;

	const blockProps = useBlockProps( {
		className: styleMode === 'baseline' ? 'is-style-baseline' : undefined,
	} );

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Notifuse target', 'notifuse-wp' ) }>
					{ loading && <Spinner /> }

					{ ! loading && connections.length === 0 && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'No Notifuse connections yet. Add one under Settings → Notifuse.',
								'notifuse-wp'
							) }
						</Notice>
					) }

					{ ! loading && connections.length > 0 && (
						<>
							<SelectControl
								label={ __( 'Connection', 'notifuse-wp' ) }
								value={ connectionId }
								options={ [
									{ label: __( 'Select…', 'notifuse-wp' ), value: '' },
									...connections.map( ( c ) => ( {
										label: c.label,
										value: c.id,
									} ) ),
								] }
								onChange={ ( value ) =>
									setAttributes( { connectionId: value, listId: '' } )
								}
							/>

							<SelectControl
								label={ __( 'List', 'notifuse-wp' ) }
								value={ listId }
								disabled={ ! connectionId }
								options={ [
									{ label: __( 'Select…', 'notifuse-wp' ), value: '' },
									...lists.map( ( l ) => ( {
										label: l.is_public
											? l.name
											: `${ l.name } ${ __( '(private)', 'notifuse-wp' ) }`,
										value: l.id,
									} ) ),
								] }
								onChange={ ( value ) => setAttributes( { listId: value } ) }
							/>

							{ connectionId && lists.length === 0 && (
								<Notice status="warning" isDismissible={ false }>
									{ __(
										'No lists found. This Notifuse version may not support list discovery — enter the list ID under Settings → Notifuse.',
										'notifuse-wp'
									) }
								</Notice>
							) }

							{ list && list.is_public && list.is_double_optin && (
								<Notice status="info" isDismissible={ false }>
									{ __(
										'This list uses double opt-in. Subscribers receive a confirmation email and stay pending until they click it.',
										'notifuse-wp'
									) }
								</Notice>
							) }

							{ bypassesConfirmation && (
								<Notice status="warning" isDismissible={ false }>
									{ __(
										'This private list has double opt-in enabled, but private lists are subscribed through the authenticated API, which skips confirmation. Contacts will be created as active without receiving a confirmation email.',
										'notifuse-wp'
									) }
								</Notice>
							) }

							<Button
								variant="secondary"
								onClick={ () => load( true ) }
								disabled={ refreshing }
							>
								{ refreshing
									? __( 'Refreshing…', 'notifuse-wp' )
									: __( 'Refresh lists', 'notifuse-wp' ) }
							</Button>
						</>
					) }
				</PanelBody>

				<PanelBody title={ __( 'Fields', 'notifuse-wp' ) } initialOpen={ false }>
					<TextControl
						label={ __( 'Email label', 'notifuse-wp' ) }
						value={ emailLabel }
						onChange={ ( value ) => setAttributes( { emailLabel: value } ) }
					/>
					<TextControl
						label={ __( 'Email placeholder', 'notifuse-wp' ) }
						value={ emailPlaceholder }
						onChange={ ( value ) =>
							setAttributes( { emailPlaceholder: value } )
						}
					/>
					<ToggleControl
						label={ __( 'Show first name', 'notifuse-wp' ) }
						checked={ showFirstName }
						onChange={ ( value ) => setAttributes( { showFirstName: value } ) }
					/>
					{ showFirstName && (
						<TextControl
							label={ __( 'First name label', 'notifuse-wp' ) }
							value={ firstNameLabel }
							onChange={ ( value ) =>
								setAttributes( { firstNameLabel: value } )
							}
						/>
					) }
					<ToggleControl
						label={ __( 'Show last name', 'notifuse-wp' ) }
						checked={ showLastName }
						onChange={ ( value ) => setAttributes( { showLastName: value } ) }
					/>
					{ showLastName && (
						<TextControl
							label={ __( 'Last name label', 'notifuse-wp' ) }
							value={ lastNameLabel }
							onChange={ ( value ) =>
								setAttributes( { lastNameLabel: value } )
							}
						/>
					) }
				</PanelBody>

				<PanelBody
					title={ __( 'Confirmation messages', 'notifuse-wp' ) }
					initialOpen={ false }
				>
					<TextControl
						label={ __( 'Pending (confirmation email sent)', 'notifuse-wp' ) }
						value={ messagePending }
						onChange={ ( value ) => setAttributes( { messagePending: value } ) }
					/>
					<TextControl
						label={ __( 'Active (subscribed immediately)', 'notifuse-wp' ) }
						value={ messageActive }
						onChange={ ( value ) => setAttributes( { messageActive: value } ) }
					/>
					<TextControl
						label={ __( 'Already subscribed', 'notifuse-wp' ) }
						value={ messageAlready }
						onChange={ ( value ) => setAttributes( { messageAlready: value } ) }
					/>
					<TextControl
						label={ __( 'Error', 'notifuse-wp' ) }
						value={ messageError }
						onChange={ ( value ) => setAttributes( { messageError: value } ) }
					/>
				</PanelBody>

				<PanelBody title={ __( 'Style', 'notifuse-wp' ) } initialOpen={ false }>
					<SelectControl
						label={ __( 'Field styling', 'notifuse-wp' ) }
						value={ styleMode }
						options={ [
							{
								label: __( 'Inherit from theme', 'notifuse-wp' ),
								value: 'inherit',
							},
							{
								label: __( 'Plugin baseline', 'notifuse-wp' ),
								value: 'baseline',
							},
						] }
						onChange={ ( value ) => setAttributes( { styleMode: value } ) }
						help={ __(
							'Inherit keeps your theme in charge of input and button styling. Use the baseline only if your theme styles neither.',
							'notifuse-wp'
						) }
					/>
				</PanelBody>
			</InspectorControls>

			<div { ...blockProps }>
				<div className="wp-block-notifuse-signup__form">
					{ showFirstName && (
						<div className="wp-block-notifuse-signup__field">
							<label>{ firstNameLabel }</label>
							<input type="text" disabled />
						</div>
					) }
					{ showLastName && (
						<div className="wp-block-notifuse-signup__field">
							<label>{ lastNameLabel }</label>
							<input type="text" disabled />
						</div>
					) }
					<div className="wp-block-notifuse-signup__field">
						<label>{ emailLabel }</label>
						<input type="email" placeholder={ emailPlaceholder } disabled />
					</div>
					<div className="wp-block-notifuse-signup__submit">
						<RichText
							tagName="button"
							value={ submitLabel }
							onChange={ ( value ) => setAttributes( { submitLabel: value } ) }
							allowedFormats={ [] }
						/>
					</div>
				</div>

				{ ! connectionId && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'Choose a Notifuse connection and list in the block sidebar.',
							'notifuse-wp'
						) }
					</Notice>
				) }
			</div>
		</>
	);
}
```

- [ ] **Step 2: Replace `src/Block/editor.js`**

```js
/**
 * Block editor entry.
 */
import { registerBlockType } from '@wordpress/blocks';

import metadata from './block.json';
import Edit from './edit';
import './style.css';

registerBlockType( metadata.name, {
	edit: Edit,
	save: () => null, // Dynamic block — rendered by render.php.
} );
```

- [ ] **Step 3: Build**

```bash
npm run build
```

Expected: builds `build/editor.js` and `build/style-index.css` with no errors.

- [ ] **Step 4: Verify in the editor**

Add the block to a page. Confirm: the connection dropdown populates; picking a connection enables the list dropdown; picking a public double-opt-in list shows the blue info notice; picking a private double-opt-in list shows the **orange bypass warning**; field toggles add inputs to the preview; all four message fields are editable.

- [ ] **Step 5: Commit**

```bash
git add src/Block
git commit -m "feat: add block editor UI with consent warning for private opt-in lists"
```

---

### Task 14: Front-end submit script

**Files:**
- Modify: `src/Block/view.js`

**Interfaces:**
- Consumes: `POST /notifuse/v1/subscribe` from Task 10; markup from Task 12
- Produces: no exports — a self-installing DOM handler

- [ ] **Step 1: Write `src/Block/view.js`**

```js
/**
 * Front-end submit handler for the Notifuse signup block.
 *
 * Deliberately dependency-free: this runs on every page carrying the block,
 * so it stays small and does not pull in the editor bundle.
 */

const SELECTOR = '.wp-block-notifuse-signup';

/**
 * Read the per-outcome copy embedded by render.php.
 *
 * @param {HTMLElement} block Block wrapper.
 * @return {Object} Outcome-keyed messages.
 */
function readMessages( block ) {
	const node = block.querySelector( '.wp-block-notifuse-signup__messages' );

	if ( ! node ) {
		return {};
	}

	try {
		return JSON.parse( node.textContent );
	} catch ( e ) {
		return {};
	}
}

/**
 * @param {HTMLElement} block   Block wrapper.
 * @param {string}      outcome One of pending, active, already, error.
 * @param {string}      fallback Message to use when no copy is configured.
 */
function showMessage( block, outcome, fallback ) {
	const region = block.querySelector( '.wp-block-notifuse-signup__message' );
	const form = block.querySelector( '.wp-block-notifuse-signup__form' );
	const messages = readMessages( block );

	region.innerHTML = messages[ outcome ] || fallback || '';
	region.hidden = false;

	// Success replaces the form; an error leaves it in place to retry.
	if ( outcome !== 'error' ) {
		form.hidden = true;
	}
}

function handleSubmit( block, form, event ) {
	event.preventDefault();

	if ( form.classList.contains( 'is-busy' ) ) {
		return;
	}

	form.classList.add( 'is-busy' );

	const data = new FormData( form );

	const body = {
		connection_id: block.dataset.connection,
		list_id: block.dataset.list,
		post_id: parseInt( block.dataset.post, 10 ) || 0,
		email: data.get( 'email' ) || '',
		first_name: data.get( 'first_name' ) || '',
		last_name: data.get( 'last_name' ) || '',
		notifuse_hp: data.get( 'notifuse_hp' ) || '',
		notifuse_ts: parseInt( data.get( 'notifuse_ts' ), 10 ) || 0,
	};

	fetch( block.dataset.endpoint, {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify( body ),
	} )
		.then( ( response ) => response.json() )
		.then( ( result ) => {
			showMessage( block, result.outcome || 'error', result.message );
		} )
		.catch( () => {
			showMessage( block, 'error', '' );
		} )
		.finally( () => {
			form.classList.remove( 'is-busy' );
		} );
}

function init() {
	document.querySelectorAll( SELECTOR ).forEach( ( block ) => {
		const form = block.querySelector( '.wp-block-notifuse-signup__form' );

		if ( ! form || form.dataset.notifuseBound ) {
			return;
		}

		form.dataset.notifuseBound = '1';
		form.addEventListener( 'submit', ( event ) =>
			handleSubmit( block, form, event )
		);
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
```

- [ ] **Step 2: Build**

```bash
npm run build
```

Expected: builds `build/view.js` with no errors.

- [ ] **Step 3: Verify end to end**

With a real connection configured (Task 16 provides the UI; until then insert one via `wp-env run cli wp eval`), submit the form on the front end and confirm: the correct per-outcome message appears, the form is replaced on success but retained on error, and a row appears in the database:

```bash
wp-env run cli wp db query "SELECT email, status, submit_state FROM wp_notifuse_signups"
```

- [ ] **Step 4: Verify the honeypot rejects instant submissions**

In the browser console, submit within two seconds of load and confirm the error message appears and no row is written.

- [ ] **Step 5: Commit**

```bash
git add src/Block
git commit -m "feat: add front-end submit handler with per-outcome messaging"
```

---

---

## Phase 5 — Admin

### Task 15: Console deep links

Paths verified against `console/src/router.tsx`. Centralised so a console route change is a one-file fix.

**Files:**
- Create: `src/Admin/Links.php`
- Test: `tests/Admin/LinksTest.php`

**Interfaces:**
- Consumes: `Connection`
- Produces: `Notifuse\WP\Admin\Links`
  - `__construct(Connection $connection)`
  - `workspace(): string`, `contacts(): string`, `contact(string $email): string`
  - `listMembers(string $list_id, string $status = ''): string`
  - `lists(): string`, `apiKeys(): string`, `webhooks(): string`

- [ ] **Step 1: Write the failing test**

`tests/Admin/LinksTest.php`:

```php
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
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter LinksTest
```

Expected: FAIL — `Class "Notifuse\WP\Admin\Links" not found`.

- [ ] **Step 3: Write the implementation**

`src/Admin/Links.php`:

```php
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
```

- [ ] **Step 4: Run test to verify it passes**

```bash
npm run test:php -- --filter LinksTest
```

Expected: PASS, 10 tests.

- [ ] **Step 5: Commit**

```bash
git add src/Admin tests/Admin
git commit -m "feat: add Notifuse console deep links"
```

---

### Task 16: Settings page and connection test

**Files:**
- Create: `src/Admin/SettingsPage.php`
- Modify: `src/Plugin.php`
- Test: `tests/Admin/SettingsPageTest.php`

**Interfaces:**
- Consumes: `ConnectionRepository`, `Connection`, `Client`, `ListRepository`, `Links`
- Produces: `Notifuse\WP\Admin\SettingsPage`
  - `register(): void` — adds the menu page and admin-post handlers
  - `testConnection(Connection $c): array` — `{ ok: bool, message: string, lists: int, supports_discovery: bool }`
  - `validateBaseUrl(string $url, bool $allow_insecure): true|\WP_Error`

Per spec §11, `validateBaseUrl` enforces HTTPS and blocks private IP ranges **unless explicitly opted in**, because a self-hosted Notifuse is legitimately often internal.

- [ ] **Step 1: Write the failing test**

`tests/Admin/SettingsPageTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Admin;

use Notifuse\WP\Admin\SettingsPage;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use WP_UnitTestCase;

class SettingsPageTest extends WP_UnitTestCase {

	private SettingsPage $page;

	public function set_up(): void {
		parent::set_up();

		delete_option( 'notifuse_connections' );

		$this->page = new SettingsPage(
			new ConnectionRepository( new Encryption() )
		);
	}

	private function connection(): Connection {
		return new Connection(
			id: 'conn_test',
			label: 'Test',
			base_url: 'https://mail.example.com',
			workspace_id: 'ws_1',
			api_key: 'secret-key'
		);
	}

	private function fakeResponse( int $status, string $body ): void {
		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => $body,
				'response' => array( 'code' => $status, 'message' => '' ),
			)
		);
	}

	public function test_https_urls_are_accepted(): void {
		$this->assertTrue( $this->page->validateBaseUrl( 'https://mail.example.com', false ) );
	}

	public function test_http_is_rejected_unless_opted_in(): void {
		$this->assertWPError( $this->page->validateBaseUrl( 'http://mail.example.com', false ) );
	}

	public function test_http_is_accepted_when_opted_in(): void {
		$this->assertTrue( $this->page->validateBaseUrl( 'http://mail.example.com', true ) );
	}

	public function test_a_private_host_is_rejected_unless_opted_in(): void {
		$this->assertWPError( $this->page->validateBaseUrl( 'https://192.168.1.10', false ) );
		$this->assertWPError( $this->page->validateBaseUrl( 'https://10.0.0.5', false ) );
		$this->assertWPError( $this->page->validateBaseUrl( 'https://127.0.0.1', false ) );
	}

	public function test_a_private_host_is_accepted_when_opted_in(): void {
		// A self-hosted Notifuse on an internal network is a first-class case.
		$this->assertTrue( $this->page->validateBaseUrl( 'https://192.168.1.10', true ) );
		$this->assertTrue( $this->page->validateBaseUrl( 'http://host.docker.internal:3000', true ) );
	}

	public function test_a_malformed_url_is_rejected(): void {
		$this->assertWPError( $this->page->validateBaseUrl( 'not a url', true ) );
		$this->assertWPError( $this->page->validateBaseUrl( '', true ) );
	}

	public function test_a_successful_connection_test_reports_the_list_count(): void {
		$this->fakeResponse( 200, '{"lists":[{"id":"a","name":"A"},{"id":"b","name":"B"}]}' );

		$result = $this->page->testConnection( $this->connection() );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 2, $result['lists'] );
		$this->assertTrue( $result['supports_discovery'] );
	}

	public function test_a_bad_key_is_reported_specifically(): void {
		$this->fakeResponse( 401, '{"error":"bad token"}' );

		$result = $this->page->testConnection( $this->connection() );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'API key', $result['message'] );
	}

	public function test_a_missing_discovery_endpoint_degrades_rather_than_failing(): void {
		$this->fakeResponse( 404, 'not found' );

		$result = $this->page->testConnection( $this->connection() );

		$this->assertFalse( $result['supports_discovery'] );
		$this->assertStringContainsString( 'manually', $result['message'] );
	}

	public function test_a_transport_failure_is_reported(): void {
		add_filter(
			'pre_http_request',
			static fn() => new \WP_Error( 'http_request_failed', 'Could not resolve host' )
		);

		$result = $this->page->testConnection( $this->connection() );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'reach', $result['message'] );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter SettingsPageTest
```

Expected: FAIL — `Class "Notifuse\WP\Admin\SettingsPage" not found`.

- [ ] **Step 3: Write the implementation**

`src/Admin/SettingsPage.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Admin;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Api\ListRepository;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use WP_Error;

/**
 * Settings screen for Notifuse connections.
 */
class SettingsPage {

	public const MENU_SLUG = 'notifuse-settings';
	public const ACTION    = 'notifuse_save_connection';

	public function __construct( private ConnectionRepository $connections ) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handleSave' ) );
	}

	public function addMenu(): void {
		add_options_page(
			__( 'Notifuse', 'notifuse-wp' ),
			__( 'Notifuse', 'notifuse-wp' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'renderPage' )
		);
	}

	/**
	 * Reject unsafe base URLs, while allowing the self-hosted cases that
	 * legitimately need plain HTTP or a private address.
	 *
	 * @return true|WP_Error
	 */
	public function validateBaseUrl( string $url, bool $allow_insecure ) {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return new WP_Error(
				'notifuse_bad_url',
				__( 'Enter a full URL, including https://', 'notifuse-wp' )
			);
		}

		if ( ! in_array( $parts['scheme'], array( 'http', 'https' ), true ) ) {
			return new WP_Error(
				'notifuse_bad_url',
				__( 'The URL must use http or https.', 'notifuse-wp' )
			);
		}

		if ( 'https' !== $parts['scheme'] && ! $allow_insecure ) {
			return new WP_Error(
				'notifuse_insecure',
				__( 'This URL is not HTTPS. Tick "Allow insecure or internal host" if this is a local or internal instance.', 'notifuse-wp' )
			);
		}

		if ( $this->isPrivateHost( (string) $parts['host'] ) && ! $allow_insecure ) {
			return new WP_Error(
				'notifuse_private_host',
				__( 'This looks like an internal address. Tick "Allow insecure or internal host" to use a self-hosted instance on a private network.', 'notifuse-wp' )
			);
		}

		return true;
	}

	/**
	 * @return array{ok: bool, message: string, lists: int, supports_discovery: bool}
	 */
	public function testConnection( Connection $connection ): array {
		$repository = new ListRepository(
			new Client( $connection->base_url, $connection->api_key ),
			$connection->workspace_id
		);

		$lists = $repository->fetchAll();

		if ( is_wp_error( $lists ) ) {
			$code = $lists->get_error_code();

			if ( 'notifuse_unauthorized' === $code ) {
				return array(
					'ok'                 => false,
					'message'            => __( 'Connected, but the API key was rejected. Check the key and that it belongs to this workspace.', 'notifuse-wp' ),
					'lists'              => 0,
					'supports_discovery' => false,
				);
			}

			if ( 'notifuse_not_found' === $code ) {
				return array(
					'ok'                 => true,
					'message'            => __( 'Reached the server, but list discovery is unavailable on this Notifuse version. You can still use the plugin by entering list IDs manually.', 'notifuse-wp' ),
					'lists'              => 0,
					'supports_discovery' => false,
				);
			}

			return array(
				'ok'                 => false,
				'message'            => $lists->get_error_message(),
				'lists'              => 0,
				'supports_discovery' => false,
			);
		}

		$this->connections->save(
			$connection->withLists(
				array_map( static fn( $list ): array => $list->toArray(), $lists ),
				time()
			)
		);

		return array(
			'ok'      => true,
			'message' => sprintf(
				/* translators: %d: number of lists found. */
				_n( 'Connected. Found %d list.', 'Connected. Found %d lists.', count( $lists ), 'notifuse-wp' ),
				count( $lists )
			),
			'lists'              => count( $lists ),
			'supports_discovery' => true,
		);
	}

	public function handleSave(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'notifuse-wp' ) );
		}

		check_admin_referer( self::ACTION );

		$allow_insecure = ! empty( $_POST['allow_insecure'] );
		$base_url       = isset( $_POST['base_url'] )
			? esc_url_raw( wp_unslash( $_POST['base_url'] ) )
			: '';

		$valid = $this->validateBaseUrl( $base_url, $allow_insecure );

		if ( is_wp_error( $valid ) ) {
			$this->redirectWithNotice( 'error', $valid->get_error_message() );
		}

		$connection = $this->connections->save(
			new Connection(
				id: isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '',
				label: isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '',
				base_url: $base_url,
				workspace_id: isset( $_POST['workspace_id'] ) ? sanitize_text_field( wp_unslash( $_POST['workspace_id'] ) ) : '',
				api_key: isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : ''
			)
		);

		$result = $this->testConnection( $connection );

		$this->redirectWithNotice( $result['ok'] ? 'success' : 'error', $result['message'] );
	}

	private function redirectWithNotice( string $type, string $message ): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                    => self::MENU_SLUG,
					'notifuse_notice'         => $type,
					'notifuse_notice_message' => rawurlencode( $message ),
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	private function isPrivateHost( string $host ): bool {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return ! filter_var(
				$host,
				FILTER_VALIDATE_IP,
				FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
			);
		}

		$local = array( 'localhost', 'host.docker.internal' );

		return in_array( strtolower( $host ), $local, true )
			|| str_ends_with( strtolower( $host ), '.local' )
			|| str_ends_with( strtolower( $host ), '.internal' );
	}

	public function renderPage(): void {
		$connections = $this->connections->all();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Notifuse', 'notifuse-wp' ); ?></h1>

			<?php
			if ( isset( $_GET['notifuse_notice'], $_GET['notifuse_notice_message'] ) ) {
				printf(
					'<div class="notice notice-%s"><p>%s</p></div>',
					'success' === $_GET['notifuse_notice'] ? 'success' : 'error',
					esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['notifuse_notice_message'] ) ) ) )
				);
			}
			?>

			<h2><?php esc_html_e( 'Connections', 'notifuse-wp' ); ?></h2>

			<?php if ( array() === $connections ) : ?>
				<p><?php esc_html_e( 'No connections yet. Add one below.', 'notifuse-wp' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Label', 'notifuse-wp' ); ?></th>
							<th><?php esc_html_e( 'Instance', 'notifuse-wp' ); ?></th>
							<th><?php esc_html_e( 'Workspace', 'notifuse-wp' ); ?></th>
							<th><?php esc_html_e( 'Lists cached', 'notifuse-wp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $connections as $connection ) : ?>
						<?php $links = new Links( $connection ); ?>
						<tr>
							<td><?php echo esc_html( $connection->label ); ?></td>
							<td><?php echo esc_html( $connection->base_url ); ?></td>
							<td>
								<a href="<?php echo esc_url( $links->workspace() ); ?>" target="_blank" rel="noopener">
									<?php echo esc_html( $connection->workspace_id ); ?>
								</a>
							</td>
							<td><?php echo esc_html( (string) count( $connection->lists_cache ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Add or update a connection', 'notifuse-wp' ); ?></h2>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="notifuse-id"><?php esc_html_e( 'Connection ID', 'notifuse-wp' ); ?></label></th>
						<td>
							<input type="text" id="notifuse-id" name="id" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Leave blank to create a new connection, or paste an existing ID to update it.', 'notifuse-wp' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="notifuse-label"><?php esc_html_e( 'Label', 'notifuse-wp' ); ?></label></th>
						<td><input type="text" id="notifuse-label" name="label" class="regular-text" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="notifuse-url"><?php esc_html_e( 'Instance URL', 'notifuse-wp' ); ?></label></th>
						<td>
							<input type="url" id="notifuse-url" name="base_url" class="regular-text" required />
							<p class="description"><?php esc_html_e( 'The root URL of your Notifuse instance, without a trailing slash.', 'notifuse-wp' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="notifuse-workspace"><?php esc_html_e( 'Workspace ID', 'notifuse-wp' ); ?></label></th>
						<td><input type="text" id="notifuse-workspace" name="workspace_id" class="regular-text" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="notifuse-key"><?php esc_html_e( 'API key', 'notifuse-wp' ); ?></label></th>
						<td>
							<input type="password" id="notifuse-key" name="api_key" class="regular-text" required autocomplete="off" />
							<p class="description">
								<?php esc_html_e( 'API keys grant full access to their workspace and are stored encrypted. Create one in your Notifuse console under Settings → Team.', 'notifuse-wp' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Network', 'notifuse-wp' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="allow_insecure" value="1" />
								<?php esc_html_e( 'Allow insecure or internal host', 'notifuse-wp' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Required for a self-hosted instance on http, localhost, or a private network address.', 'notifuse-wp' ); ?>
							</p>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Save and test connection', 'notifuse-wp' ) ); ?>
			</form>
		</div>
		<?php
	}
}
```

- [ ] **Step 4: Register it in `src/Plugin.php`**

Append to `boot()`:

```php
		( new \Notifuse\WP\Admin\SettingsPage( $connections ) )->register();
```

- [ ] **Step 5: Run tests to verify they pass**

```bash
npm run test:php -- --filter SettingsPageTest
```

Expected: PASS, 10 tests.

- [ ] **Step 6: Verify against a real instance**

Go to Settings → Notifuse and add your Notifuse connection. From wp-env, a Notifuse on the host is reached at `http://host.docker.internal:<port>` with **Allow insecure or internal host** ticked. Confirm the success notice reports the list count, and that the workspace ID links into your console.

- [ ] **Step 7: Commit**

```bash
git add src/Admin tests/Admin src/Plugin.php
git commit -m "feat: add settings page with connection test and SSRF opt-in"
```

---

### Task 17: Signups dashboard

**Files:**
- Create: `src/Admin/SignupsListTable.php`, `src/Admin/SignupsPage.php`
- Modify: `notifuse-wp.php` (grant the capability on activation), `src/Plugin.php`
- Test: `tests/Admin/SignupsPageTest.php`

**Interfaces:**
- Consumes: `SignupTable`, `ConnectionRepository`, `Links`
- Produces:
  - `Notifuse\WP\Admin\SignupsListTable` extends `\WP_List_Table`
  - `Notifuse\WP\Admin\SignupsPage` — `const CAPABILITY = 'notifuse_view_signups'`, `const MENU_SLUG = 'notifuse-signups'`; `register(): void`; `static grantCapability(): void`; `renderPage(): void`

The table holds email addresses, so it sits behind a dedicated capability rather than `edit_posts`.

- [ ] **Step 1: Write the failing test**

`tests/Admin/SignupsPageTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Admin;

use Notifuse\WP\Admin\SignupsPage;
use Notifuse\WP\Storage\SignupTable;
use WP_UnitTestCase;

class SignupsPageTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		( new SignupTable() )->install();
		SignupsPage::grantCapability();
	}

	public function test_administrators_receive_the_capability(): void {
		$this->assertTrue( get_role( 'administrator' )->has_cap( SignupsPage::CAPABILITY ) );
	}

	public function test_subscribers_do_not_receive_the_capability(): void {
		$this->assertFalse( get_role( 'subscriber' )->has_cap( SignupsPage::CAPABILITY ) );
	}

	public function test_granting_twice_is_harmless(): void {
		SignupsPage::grantCapability();

		$this->assertTrue( get_role( 'administrator' )->has_cap( SignupsPage::CAPABILITY ) );
	}

	public function test_an_administrator_can_view_signups(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( current_user_can( SignupsPage::CAPABILITY ) );
	}

	public function test_an_editor_cannot_view_signups(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( current_user_can( SignupsPage::CAPABILITY ) );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter SignupsPageTest
```

Expected: FAIL — `Class "Notifuse\WP\Admin\SignupsPage" not found`.

- [ ] **Step 3: Write `src/Admin/SignupsListTable.php`**

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Admin;

use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Storage\SignupTable;
use WP_List_Table;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Admin table of signups captured by this site.
 */
class SignupsListTable extends WP_List_Table {

	public function __construct(
		private SignupTable $table,
		private ConnectionRepository $connections
	) {
		parent::__construct(
			array(
				'singular' => 'signup',
				'plural'   => 'signups',
				'ajax'     => false,
			)
		);
	}

	/**
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'email'        => __( 'Email', 'notifuse-wp' ),
			'name'         => __( 'Name', 'notifuse-wp' ),
			'list_id'      => __( 'List', 'notifuse-wp' ),
			'status'       => __( 'Status', 'notifuse-wp' ),
			'submit_state' => __( 'Delivery', 'notifuse-wp' ),
			'source'       => __( 'Source', 'notifuse-wp' ),
			'created_at'   => __( 'Submitted', 'notifuse-wp' ),
		);
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'email'      => array( 'email', false ),
			'status'     => array( 'status', false ),
			'created_at' => array( 'created_at', true ),
		);
	}

	public function prepare_items(): void {
		$per_page = 20;

		$args = array(
			'per_page'      => $per_page,
			'page'          => $this->get_pagenum(),
			'orderby'       => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at',
			'order'         => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'DESC',
			'status'        => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
			'connection_id' => isset( $_GET['connection_id'] ) ? sanitize_text_field( wp_unslash( $_GET['connection_id'] ) ) : '',
			'list_id'       => isset( $_GET['list_id'] ) ? sanitize_text_field( wp_unslash( $_GET['list_id'] ) ) : '',
			'search'        => isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '',
		);

		$this->items = $this->table->query( $args );

		$this->set_pagination_args(
			array(
				'total_items' => $this->table->count( $args ),
				'per_page'    => $per_page,
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_email( array $item ): string {
		$connection = $this->connections->find( (string) $item['connection_id'] );

		if ( null === $connection ) {
			return esc_html( (string) $item['email'] );
		}

		return sprintf(
			'<a href="%s" target="_blank" rel="noopener">%s</a>',
			esc_url( ( new Links( $connection ) )->contact( (string) $item['email'] ) ),
			esc_html( (string) $item['email'] )
		);
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_list_id( array $item ): string {
		$connection = $this->connections->find( (string) $item['connection_id'] );

		if ( null === $connection ) {
			return esc_html( (string) $item['list_id'] );
		}

		return sprintf(
			'<a href="%s" target="_blank" rel="noopener">%s</a>',
			esc_url( ( new Links( $connection ) )->listMembers( (string) $item['list_id'] ) ),
			esc_html( (string) $item['list_id'] )
		);
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_name( array $item ): string {
		$name = trim( (string) $item['first_name'] . ' ' . (string) $item['last_name'] );

		return '' !== $name ? esc_html( $name ) : '&mdash;';
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_status( array $item ): string {
		return '' !== (string) $item['status'] && null !== $item['status']
			? esc_html( (string) $item['status'] )
			: '&mdash;';
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_submit_state( array $item ): string {
		if ( 'ok' === $item['submit_state'] ) {
			return esc_html__( 'Delivered', 'notifuse-wp' );
		}

		return sprintf(
			'<span style="color:#b32d2e">%s</span><br /><small>%s</small>',
			esc_html__( 'Not delivered', 'notifuse-wp' ),
			esc_html( (string) $item['last_error'] )
		);
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_source( array $item ): string {
		$post_id = (int) $item['source_post_id'];

		if ( $post_id <= 0 ) {
			return '&mdash;';
		}

		return sprintf(
			'<a href="%s">%s</a>',
			esc_url( (string) get_permalink( $post_id ) ),
			esc_html( (string) get_the_title( $post_id ) )
		);
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_created_at( array $item ): string {
		return esc_html(
			(string) mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (string) $item['created_at'] )
		);
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public function column_default( $item, $column_name ): string {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	public function no_items(): void {
		esc_html_e( 'No signups recorded yet.', 'notifuse-wp' );
	}
}
```

- [ ] **Step 4: Write `src/Admin/SignupsPage.php`**

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Admin;

use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Storage\SignupTable;

/**
 * Admin screen listing signups captured by this site.
 */
class SignupsPage {

	public const CAPABILITY = 'notifuse_view_signups';
	public const MENU_SLUG  = 'notifuse-signups';

	public function __construct(
		private SignupTable $table,
		private ConnectionRepository $connections
	) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
	}

	/**
	 * Signups contain email addresses, so viewing them is its own
	 * capability rather than being folded into an existing role check.
	 */
	public static function grantCapability(): void {
		$role = get_role( 'administrator' );

		if ( null !== $role && ! $role->has_cap( self::CAPABILITY ) ) {
			$role->add_cap( self::CAPABILITY );
		}
	}

	public function addMenu(): void {
		add_menu_page(
			__( 'Notifuse Signups', 'notifuse-wp' ),
			__( 'Notifuse', 'notifuse-wp' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'renderPage' ),
			'dashicons-email-alt'
		);
	}

	public function renderPage(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to view signups.', 'notifuse-wp' ) );
		}

		$list_table = new SignupsListTable( $this->table, $this->connections );
		$list_table->prepare_items();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Notifuse Signups', 'notifuse-wp' ); ?></h1>

			<p class="description">
				<?php esc_html_e( 'Signups captured by this site. Deleting a row here removes only the WordPress record — it never deletes the contact in Notifuse.', 'notifuse-wp' ); ?>
			</p>

			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
				<?php $list_table->search_box( __( 'Search email', 'notifuse-wp' ), 'notifuse-search' ); ?>
				<?php $list_table->display(); ?>
			</form>
		</div>
		<?php
	}
}
```

- [ ] **Step 5: Grant the capability on activation**

In `notifuse-wp.php`, extend the activation hook body:

```php
register_activation_hook(
	__FILE__,
	static function (): void {
		( new \Notifuse\WP\Storage\SignupTable() )->install();
		\Notifuse\WP\Admin\SignupsPage::grantCapability();
	}
);
```

- [ ] **Step 6: Register the page in `src/Plugin.php`**

Append to `boot()`:

```php
		( new \Notifuse\WP\Admin\SignupsPage(
			new \Notifuse\WP\Storage\SignupTable(),
			$connections
		) )->register();
```

- [ ] **Step 7: Run tests and verify manually**

```bash
npm run test:php -- --filter SignupsPageTest
```

Expected: PASS, 5 tests.

Then submit the front-end form and confirm the row appears under the **Notifuse** admin menu, with the email linking into the Notifuse console contact view.

- [ ] **Step 8: Commit**

```bash
git add src/Admin tests/Admin src/Plugin.php notifuse-wp.php
git commit -m "feat: add signups dashboard with console deep links"
```

---

### Task 18: Status reconciliation

Spec §2: polling first, because a self-hosted Notifuse on a private network cannot reach the WP site to deliver webhooks.

**Files:**
- Create: `src/Storage/Reconciler.php`
- Modify: `src/Admin/SignupsPage.php` (add the "Sync now" action)
- Test: `tests/Storage/ReconcilerTest.php`

**Interfaces:**
- Consumes: `Client`, `Connection`, `ConnectionRepository`, `SignupTable`
- Produces: `Notifuse\WP\Storage\Reconciler`
  - `__construct(ConnectionRepository $connections, SignupTable $table, ?callable $client_factory = null)`
  - `reconcile(string $connection_id, string $list_id, int $max_pages = 10): array` — `{ scanned: int, updated: int, error: string }`

- [ ] **Step 1: Write the failing test**

`tests/Storage/ReconcilerTest.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Tests\Storage;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;
use Notifuse\WP\Connections\Encryption;
use Notifuse\WP\Storage\Reconciler;
use Notifuse\WP\Storage\SignupTable;
use WP_UnitTestCase;

class ReconcilerTest extends WP_UnitTestCase {

	private SignupTable $table;
	private ConnectionRepository $connections;

	public function set_up(): void {
		parent::set_up();

		delete_option( 'notifuse_connections' );

		$this->table = new SignupTable();
		$this->table->install();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( 'TRUNCATE TABLE ' . $this->table->tableName() );

		$this->connections = new ConnectionRepository( new Encryption() );
		$this->connections->save(
			new Connection(
				id: 'conn_test',
				label: 'Test',
				base_url: 'https://mail.example.com',
				workspace_id: 'ws_1',
				api_key: 'secret-key',
				lists_cache: array(
					array( 'id' => 'news', 'name' => 'News', 'is_public' => true, 'is_double_optin' => true ),
				),
				cached_at: time()
			)
		);
	}

	private function seed( string $email, string $status ): int {
		return $this->table->record(
			array(
				'connection_id' => 'conn_test',
				'workspace_id'  => 'ws_1',
				'list_id'       => 'news',
				'email'         => $email,
				'status'        => $status,
				'submit_state'  => 'ok',
			)
		);
	}

	/**
	 * @param array<int, string> $bodies
	 */
	private function fakeSequence( array $bodies ): void {
		$index = 0;

		add_filter(
			'pre_http_request',
			static function () use ( $bodies, &$index ) {
				$body = $bodies[ $index ] ?? '{"contacts":[],"next_cursor":null}';
				++$index;

				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array( 'code' => 200, 'message' => '' ),
				);
			}
		);
	}

	private function reconciler(): Reconciler {
		return new Reconciler(
			$this->connections,
			$this->table,
			static fn( Connection $c ): Client => new Client( $c->base_url, $c->api_key )
		);
	}

	public function test_a_changed_status_is_written_back(): void {
		$id = $this->seed( 'ada@example.com', 'pending' );

		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"ada@example.com","contact_lists":[{"list_id":"news","status":"active"}]}],"next_cursor":null}',
			)
		);

		$result = $this->reconciler()->reconcile( 'conn_test', 'news' );

		$this->assertSame( 'active', $this->table->find( $id )['status'] );
		$this->assertSame( 1, $result['updated'] );
	}

	public function test_an_unchanged_status_is_not_counted_as_updated(): void {
		$this->seed( 'ada@example.com', 'active' );

		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"ada@example.com","contact_lists":[{"list_id":"news","status":"active"}]}],"next_cursor":null}',
			)
		);

		$this->assertSame( 0, $this->reconciler()->reconcile( 'conn_test', 'news' )['updated'] );
	}

	public function test_contacts_unknown_to_this_site_are_ignored(): void {
		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"stranger@example.com","contact_lists":[{"list_id":"news","status":"active"}]}],"next_cursor":null}',
			)
		);

		$result = $this->reconciler()->reconcile( 'conn_test', 'news' );

		$this->assertSame( 0, $result['updated'] );
		$this->assertSame( 0, $this->table->count() );
	}

	public function test_it_follows_the_cursor_across_pages(): void {
		$first  = $this->seed( 'a@example.com', 'pending' );
		$second = $this->seed( 'b@example.com', 'pending' );

		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"a@example.com","contact_lists":[{"list_id":"news","status":"active"}]}],"next_cursor":"page2"}',
				'{"contacts":[{"email":"b@example.com","contact_lists":[{"list_id":"news","status":"unsubscribed"}]}],"next_cursor":null}',
			)
		);

		$result = $this->reconciler()->reconcile( 'conn_test', 'news' );

		$this->assertSame( 'active', $this->table->find( $first )['status'] );
		$this->assertSame( 'unsubscribed', $this->table->find( $second )['status'] );
		$this->assertSame( 2, $result['scanned'] );
	}

	public function test_the_page_cap_stops_an_endless_cursor(): void {
		$this->fakeSequence(
			array(
				'{"contacts":[{"email":"a@example.com","contact_lists":[]}],"next_cursor":"loop"}',
			)
		);

		$result = $this->reconciler()->reconcile( 'conn_test', 'news', 3 );

		$this->assertSame( 3, $result['scanned'] );
	}

	public function test_an_api_failure_is_reported_rather_than_thrown(): void {
		add_filter(
			'pre_http_request',
			static fn() => new \WP_Error( 'http_request_failed', 'Could not resolve host' )
		);

		$result = $this->reconciler()->reconcile( 'conn_test', 'news' );

		$this->assertNotSame( '', $result['error'] );
		$this->assertSame( 0, $result['updated'] );
	}

	public function test_an_unknown_connection_reports_an_error(): void {
		$this->assertNotSame( '', $this->reconciler()->reconcile( 'conn_nope', 'news' )['error'] );
	}
}
```

- [ ] **Step 2: Run test to verify it fails**

```bash
npm run test:php -- --filter ReconcilerTest
```

Expected: FAIL — `Class "Notifuse\WP\Storage\Reconciler" not found`.

- [ ] **Step 3: Write the implementation**

`src/Storage/Reconciler.php`:

```php
<?php
declare( strict_types=1 );

namespace Notifuse\WP\Storage;

use Notifuse\WP\Api\Client;
use Notifuse\WP\Connections\Connection;
use Notifuse\WP\Connections\ConnectionRepository;

/**
 * Pulls current subscription statuses from Notifuse into the local table.
 *
 * Polling rather than webhooks is the v1 choice on purpose: a self-hosted
 * Notifuse on a private network often cannot reach the WordPress site, so
 * this path has to work regardless. Webhooks become an optimisation later.
 */
class Reconciler {

	public const PATH     = '/api/contacts.list';
	private const PER_PAGE = 100;

	/** @var callable(Connection): Client */
	private $client_factory;

	public function __construct(
		private ConnectionRepository $connections,
		private SignupTable $table,
		?callable $client_factory = null
	) {
		$this->client_factory = $client_factory
			?? static fn( Connection $c ): Client => new Client( $c->base_url, $c->api_key );
	}

	/**
	 * @return array{scanned: int, updated: int, error: string}
	 */
	public function reconcile( string $connection_id, string $list_id, int $max_pages = 10 ): array {
		$connection = $this->connections->find( $connection_id );

		if ( null === $connection ) {
			return array(
				'scanned' => 0,
				'updated' => 0,
				'error'   => __( 'Unknown connection.', 'notifuse-wp' ),
			);
		}

		/** @var Client $client */
		$client = ( $this->client_factory )( $connection );

		$scanned = 0;
		$updated = 0;
		$cursor  = '';

		for ( $page = 0; $page < $max_pages; $page++ ) {
			$query = array(
				'workspace_id'       => $connection->workspace_id,
				'list_id'            => $list_id,
				'limit'              => self::PER_PAGE,
				'with_contact_lists' => 'true',
			);

			if ( '' !== $cursor ) {
				$query['cursor'] = $cursor;
			}

			$response = $client->get( self::PATH, $query );

			if ( is_wp_error( $response ) ) {
				return array(
					'scanned' => $scanned,
					'updated' => $updated,
					'error'   => $response->get_error_message(),
				);
			}

			$contacts = is_array( $response['contacts'] ?? null ) ? $response['contacts'] : array();

			foreach ( $contacts as $contact ) {
				if ( ! is_array( $contact ) ) {
					continue;
				}

				++$scanned;

				$email  = (string) ( $contact['email'] ?? '' );
				$status = $this->statusForList( $contact, $list_id );

				if ( '' === $email || '' === $status ) {
					continue;
				}

				if ( $this->applyStatus( $connection->id, $list_id, $email, $status ) ) {
					++$updated;
				}
			}

			$cursor = (string) ( $response['next_cursor'] ?? '' );

			if ( '' === $cursor ) {
				break;
			}
		}

		return array(
			'scanned' => $scanned,
			'updated' => $updated,
			'error'   => '',
		);
	}

	/**
	 * @param array<string, mixed> $contact
	 */
	private function statusForList( array $contact, string $list_id ): string {
		$memberships = is_array( $contact['contact_lists'] ?? null ) ? $contact['contact_lists'] : array();

		foreach ( $memberships as $membership ) {
			if ( is_array( $membership ) && (string) ( $membership['list_id'] ?? '' ) === $list_id ) {
				return (string) ( $membership['status'] ?? '' );
			}
		}

		return '';
	}

	/**
	 * @return bool True when the stored status actually changed.
	 */
	private function applyStatus( string $connection_id, string $list_id, string $email, string $status ): bool {
		if ( ! $this->table->exists( $connection_id, $list_id, $email ) ) {
			return false;
		}

		$rows = $this->table->query(
			array(
				'connection_id' => $connection_id,
				'list_id'       => $list_id,
				'search'        => $email,
				'per_page'      => 1,
			)
		);

		if ( array() === $rows || (string) $rows[0]['status'] === $status ) {
			return false;
		}

		return $this->table->updateStatus( (int) $rows[0]['id'], $status );
	}
}
```

- [ ] **Step 4: Add "Sync now" to the dashboard**

In `src/Admin/SignupsPage.php`, add to the constructor signature a third parameter and a handler. Replace the class constructor and `register()` with:

```php
	public function __construct(
		private SignupTable $table,
		private ConnectionRepository $connections,
		private \Notifuse\WP\Storage\Reconciler $reconciler
	) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
		add_action( 'admin_post_notifuse_sync', array( $this, 'handleSync' ) );
	}

	public function handleSync(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'notifuse-wp' ) );
		}

		check_admin_referer( 'notifuse_sync' );

		$connection_id = isset( $_POST['connection_id'] ) ? sanitize_text_field( wp_unslash( $_POST['connection_id'] ) ) : '';
		$list_id       = isset( $_POST['list_id'] ) ? sanitize_text_field( wp_unslash( $_POST['list_id'] ) ) : '';

		$result = $this->reconciler->reconcile( $connection_id, $list_id );

		$message = '' !== $result['error']
			? $result['error']
			: sprintf(
				/* translators: 1: contacts scanned, 2: rows updated. */
				__( 'Scanned %1$d contacts, updated %2$d.', 'notifuse-wp' ),
				$result['scanned'],
				$result['updated']
			);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'            => self::MENU_SLUG,
					'notifuse_notice' => rawurlencode( $message ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
```

Then add the sync form to `renderPage()`, immediately after the `<p class="description">` block:

```php
			<?php if ( isset( $_GET['notifuse_notice'] ) ) : ?>
				<div class="notice notice-info"><p>
					<?php echo esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['notifuse_notice'] ) ) ) ); ?>
				</p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:1em 0">
				<input type="hidden" name="action" value="notifuse_sync" />
				<?php wp_nonce_field( 'notifuse_sync' ); ?>
				<select name="connection_id">
					<?php foreach ( $this->connections->all() as $connection ) : ?>
						<option value="<?php echo esc_attr( $connection->id ); ?>">
							<?php echo esc_html( $connection->label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<input type="text" name="list_id" placeholder="<?php esc_attr_e( 'List ID', 'notifuse-wp' ); ?>" required />
				<?php submit_button( __( 'Sync now', 'notifuse-wp' ), 'secondary', 'submit', false ); ?>
			</form>
```

- [ ] **Step 5: Update the wiring in `src/Plugin.php`**

Replace the `SignupsPage` registration with:

```php
		$signup_table = new \Notifuse\WP\Storage\SignupTable();

		( new \Notifuse\WP\Admin\SignupsPage(
			$signup_table,
			$connections,
			new \Notifuse\WP\Storage\Reconciler( $connections, $signup_table )
		) )->register();
```

- [ ] **Step 6: Run the full suite**

```bash
npm run test:php
```

Expected: PASS — all tests from Tasks 1–18.

- [ ] **Step 7: Verify manually**

Submit a signup and confirm it shows as `pending`. Click the link in the confirmation email, then press **Sync now** and confirm the row flips to `active`.

- [ ] **Step 8: Commit**

```bash
git add src/Storage src/Admin tests/Storage src/Plugin.php
git commit -m "feat: add status reconciliation with cursor pagination"
```

---

## Plan self-review

**Spec coverage.** Every numbered spec section maps to a task:

| Spec § | Covered by |
|---|---|
| §2 scope, deferred items | Global Constraints; `payload_json` / `block_instance` reserved in Task 7 |
| §3 verified API facts | Tasks 4, 5, 9, 18 |
| §3 undocumented-endpoint risk | Task 5 (`supportsDiscovery`), 11, 16 (degrade messaging) |
| §4 architecture, outcome table | Tasks 6, 9 |
| §4 consent trap | Task 6 `bypassesConfirmation`, Task 13 editor warning |
| §5 connections | Tasks 2, 3, 16 |
| §6 block, theming, a11y | Tasks 12, 13 |
| §7 submit flow, bot protection | Tasks 8, 10 |
| §8 data model | Task 7 (+ Task 9 Step 1 status COALESCE) |
| §9 dashboard | Task 17 |
| §10 deep links | Task 15 |
| §11 security | Tasks 2, 10, 11, 16, 17 |
| §12 testing | Every task; endpoint selection covered in 6 and 9 |
| §13 local environment | Task 1 |
| §14 file layout | Tasks 1–18 |

**Placeholder scan.** No TBD/TODO. Every code step carries real code. Task 12's `editor.js` and `view.js` are deliberate stubs, each named with the task that fills it (13 and 14), and both are filled within the plan.

**Type consistency.** Checked across tasks: `Connection` constructor is named-arg throughout; `ListDefinition::fromArray` used in Tasks 5, 9, 11; `SignupTable::record()` array keys identical in Tasks 7, 9, 18; `OutcomeResolver` constants referenced consistently in Tasks 6, 9, 10; `SubscribeService::PATH_PUBLIC` / `PATH_AUTHENTICATED` match the verified endpoints.

**One correction folded in.** Task 7's original `record()` overwrote `status` unconditionally, which would have destroyed a known status on an `already` outcome. Task 9 Step 1 fixes it with `COALESCE(VALUES(status), status)` and adds the regression test, rather than leaving a latent bug for the implementer to discover.

**Deliberate scope note.** `SignupsListTable` implements no bulk actions or CSV export, though spec §9 lists them. They are additive to a working screen and gated behind the same capability; add them as a follow-up task if you want them in v1.
