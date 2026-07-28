# Notifuse for WordPress — Design

**Date:** 2026-07-28
**Status:** Approved design, pre-implementation
**Scope:** v1 — private use, wp.org later

---

## 1. Purpose

A WordPress plugin that connects a site to one or more [Notifuse](https://notifuse.com)
workspaces, provides a Gutenberg signup block that inherits the active theme's styling,
and gives site admins a WP-side record of signups that deep-links back into the Notifuse
console.

Notifuse is self-hosted-first. **Supporting arbitrary self-hosted instances is a
first-class constraint**, not an afterthought: no hardcoded hostnames, no assumed API
version, no assumption that the Notifuse box can reach the WP site.

---

## 2. Scope

### v1 ships

- Connection settings: multiple `{label, base_url, workspace_id, api_key}` entries
- Connection test + list discovery (with manual fallback)
- Gutenberg block: email + optional first/last name, single target list
- Theme-inheriting styling (Blocksy-compatible)
- Server-side proxy submit with automatic public/private endpoint selection
- Per-outcome confirmation messages
- Local signup table
- Admin list table with "Sync now" reconciliation
- Deep links into the Notifuse console

### Explicitly deferred

| Deferred | Notes |
|---|---|
| Webhook receiver | v2. Schema and reconcile logic designed to accept it. |
| Custom fields (5 string / 5 number / 5 datetime / 5 JSON) | `payload_json` column reserved. |
| Per-block-instance hidden default values | `block_instance` column reserved. |
| Redirect-on-success | Confirmed out of v1. |
| Captcha / Turnstile | Honeypot + rate limit only in v1. |
| Multiple lists per form | API takes `list_ids[]`, so it is cheap later. |
| wp.org packaging | readme.txt, translation files, updater. |

### Done in v1 despite being "wp.org concerns"

Near-free now, expensive to retrofit: text domain on every user-facing string,
consistent `notifuse_` / `Notifuse\` prefixing, GPL-2.0+ header, `uninstall.php`.

---

## 3. Verified Notifuse API facts

All verified against `github.com/Notifuse/notifuse` and `docs.notifuse.com` on
2026-07-28. **Everything in this section is checked, not assumed.**

### Endpoints

| Endpoint | Auth | Notes |
|---|---|---|
| `POST {base}/subscribe` | none | Public lists only. **Respects** `is_double_optin`. |
| `POST {base}/api/lists.subscribe` | Bearer | Public + private. **Always bypasses** double opt-in → `active`. |
| `GET {base}/api/contacts.list` | Bearer | Cursor-paginated. Filters incl. `list_id`, `contact_list_status`. |
| `GET {base}/api/lists.list` | Bearer | **Undocumented** — real route, absent from OpenAPI spec. |
| `GET {base}/api/lists.get` | Bearer | **Undocumented.** |
| `POST {base}/api/contactLists.updateStatus` | Bearer | Only modifies *existing* memberships. |

Auth header: `Authorization: Bearer <token>`.

### `List` model (`internal/domain/list.go`)

```go
ID              string // alphanumeric, max 32 chars
Name            string // max 255
IsDoubleOptin   bool   // json: is_double_optin
IsPublic        bool   // json: is_public
Description     string
```

### Subscription statuses

`active`, `pending`, `unsubscribed`, `bounced`, `complained`. Only `active` receives
broadcasts.

### Console routes (`console/src/router.tsx`, TanStack Router)

Base path `/console`, workspace-scoped under `/console/workspace/$workspaceId`.
The `/contacts` route validates search params including `email`, `list_id`,
`contact_list_status`, `segments`, `limit`.

Settings sections: `team`, `integrations`, `webhooks`, `custom-fields`, `general`,
`smtp-bridge`, `blog`, `danger-zone`. API key management lives under `team`
(docs page "Admins & API Keys"). `/settings` redirects to `/settings/team`.

### Risk: undocumented dependency

`lists.list` / `lists.get` are absent from the OpenAPI spec, so they carry no
compatibility guarantee across self-hosted versions.

**Mitigation:** probe at connection-test time. If list discovery fails, the block
falls back to **manual list ID entry** plus manual `is_public` / `is_double_optin`
toggles. The plugin must never become unusable because a convenience endpoint moved.

---

## 4. Architecture

```
WordPress                              Notifuse ({base_url})
─────────────────────────────────      ─────────────────────────────────────────
Settings: connections[]           ───► GET  /api/lists.list      probe + cache
  {label, base_url,                         (fallback: manual entry)
   workspace_id, api_key}

Block editor                      ───► WP REST /notifuse/v1/lists
                                        (auth: edit_posts; key stays server-side)

Block front end
  └─► WP REST POST /notifuse/v1/subscribe
        ├─ honeypot + time-trap + per-IP rate limit
        ├─ sanitize + validate email
        ├─ look up cached list flags
        ├─ is_public  ──► POST {base}/subscribe            → pending | active
        │  private    ──► POST {base}/api/lists.subscribe   → active
        ├─ INSERT/UPDATE wp_notifuse_signups
        └─► { outcome: pending | active | already | error }

Admin  ──► WP_List_Table over wp_notifuse_signups
           ├─ "Sync now"  ──► GET /api/contacts.list  (reconcile status)
           └─ deep links  ──► {base}/console/workspace/{ws}/...
```

### Outcome determination

Deterministic, no extra round trip:

| Condition | Outcome |
|---|---|
| Local row exists for `(connection, list, email)` | `already` |
| `is_public && is_double_optin` | `pending` |
| `is_public && !is_double_optin` | `active` |
| `!is_public` (authenticated path) | `active` |
| Transport/API failure | `error` |

`already` is derived from local state, so it only recognises signups made through this
site. A contact who subscribed by another channel reads as a fresh signup. Accepted
tradeoff for v1 — the alternative is a `contacts.list` read-back on every submit, which
doubles submit latency for a cosmetic message difference.

### Consent trap — must be surfaced

A **private** list with `is_double_optin: true` will have its confirmation email
silently skipped, because the authenticated endpoint always bypasses opt-in. The editor
must show an inline warning when such a list is selected, stating that contacts will be
created as `active` without confirmation. Do not fail silently.

---

## 5. Connections

Stored as a single option, `notifuse_connections`. Each entry:

```php
[
  'id'           => 'conn_a1b2c3',   // generated, stable
  'label'        => 'Production',
  'base_url'     => 'https://mail.example.com',
  'workspace_id' => 'ws_xxx',
  'api_key'      => '<encrypted>',
  'lists_cache'  => [ /* id, name, is_public, is_double_optin */ ],
  'cached_at'    => 1753689600,
]
```

Because API keys are workspace-bound with full workspace access, **one key per
workspace** is inherent, not a design choice. Modelling connections as a list also
supports multiple instances (staging/prod, self-hosted + cloud) for the same effort.

**Connection test** reports specific diagnostics, not a generic failure: DNS/TLS error,
401 (bad key), 404 (wrong workspace or wrong base path), or list-endpoint-missing
(degrade to manual mode).

---

## 6. Block

**Dynamic block** (`render.php`), not static save. Rationale: a static save would bake
stale list metadata and a stale nonce into post content.

### Attributes

| Attribute | Purpose |
|---|---|
| `connectionId`, `listId` | target |
| `showFirstName`, `showLastName` | field toggles |
| `labels`, `placeholders`, `required` | per-field copy |
| `submitLabel` | button text |
| `messagePending/Active/Already/Error` | RichText, per-outcome |
| `styleMode` | `inherit` \| `baseline` |

### Theming — the Blocksy requirement

"100% compatible with Blocksy" resolves to **don't fight the theme**. Blocksy already
styles `input[type=email]` and `button` globally, so inheritance is achieved by *not
overriding*:

- Semantic markup only: `<form>`, `<label>`, `<input type="email">`, `<button>`
- Opt into core block supports — `color`, `typography`, `spacing`, `border`, layout —
  so `theme.json` and Global Styles apply for free
- Plugin stylesheet ships **layout only**: flex row, gap, wrap. No colors, radii,
  borders, or fonts.
- `styleMode: baseline` provides minimal neutral styling for themes that style nothing
- Colors emit WP's generated classes / custom properties, never hardcoded inline hex,
  so Global Styles still cascade

Default layout is a single inline row (email + button), wrapping on narrow viewports.

**Accessibility:** every input has a real `<label>` (visually hidden if the design calls
for placeholder-only); the confirmation region is `aria-live="polite"`; errors are tied
to inputs via `aria-describedby`.

**Verification matrix:** Blocksy, Twenty Twenty-Five, and one classic theme.

---

## 7. Submit flow

`POST /wp-json/notifuse/v1/subscribe` — `permission_callback` must be
`__return_true`, since the form is public by definition.

### Bot protection, and why not nonces

On a full-page-cached site, a nonce baked into HTML goes stale and produces false
rejections. A nonce is also no real barrier on a public form, since anyone can fetch a
page to obtain one. So:

- **Primary:** honeypot field, time-trap (reject sub-2s submissions), per-IP rate limit
  via transients
- **Opportunistic:** nonce verified when present and valid; never the sole gate
- Deferred: Turnstile/captcha

### Failure handling

A failed submission is **still written locally** with `submit_state = 'failed'` and the
error recorded. A Notifuse outage never loses a lead; the row surfaces in the dashboard
with a retry action.

Raw API errors are never shown to visitors — they see `messageError`. Full detail goes
to a capped log, and to `error_log()` when `WP_DEBUG` is on.

---

## 8. Data model

`{$wpdb->prefix}notifuse_signups`, created via `dbDelta`:

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED AUTO_INCREMENT | PK |
| `connection_id` | VARCHAR(32) | |
| `workspace_id` | VARCHAR(64) | |
| `list_id` | VARCHAR(32) | matches Notifuse's max |
| `email` | VARCHAR(255) | |
| `email_hash` | CHAR(64) | sha256 of lowercased email; index key |
| `first_name` | VARCHAR(255) NULL | |
| `last_name` | VARCHAR(255) NULL | |
| `status` | VARCHAR(20) NULL | mirrors Notifuse `contact_list_status` |
| `submit_state` | VARCHAR(20) NOT NULL | `ok` \| `failed` \| `pending_retry` |
| `last_error` | TEXT NULL | |
| `source_post_id` | BIGINT UNSIGNED NULL | attribution |
| `block_instance` | VARCHAR(64) NULL | **reserved** for hidden-defaults phase |
| `payload_json` | LONGTEXT NULL | **reserved** for custom-fields phase |
| `created_at` | DATETIME | |
| `updated_at` | DATETIME | |
| `synced_at` | DATETIME NULL | |

**Keys:** `UNIQUE (connection_id, list_id, email_hash)`; indexes on `status`,
`created_at`, `source_post_id`.

`status` and `submit_state` are deliberately separate: one is Notifuse's view of the
subscription, the other is whether *our* delivery attempt succeeded. Conflating them
makes "subscribed but our request failed" unrepresentable.

The unique key at 32+32+64 chars stays well under InnoDB's 3072-byte index limit.

---

## 9. Admin dashboard

`WP_List_Table` over the local table.

- **Columns:** email, name, list, status, submitted, source page
- **Filters:** connection, list, status, date range
- **Search:** email (via `email_hash` for exact, `LIKE` for partial)
- **Row actions:** view in Notifuse, retry (failed rows only)
- **Bulk:** delete local rows, export CSV
- **"Sync now":** batches through `contacts.list` filtered by `list_id`, updating
  `status` and `synced_at`. Cursor-paginated, chunked, resumable.

Deleting a local row deletes **only the WP record** — never the Notifuse contact. This
must be stated in the confirm dialog.

**Capabilities:** `manage_options` for settings; a dedicated `notifuse_view_signups`
capability (granted to administrator on activation) for the dashboard, since the table
contains PII.

---

## 10. Deep links

Built centrally in `Admin/Links.php` from the connection's `base_url`. All paths
verified against `console/src/router.tsx`.

| Target | Path |
|---|---|
| Workspace root | `/console/workspace/{ws}` |
| Contacts | `/console/workspace/{ws}/contacts` |
| Specific contact | `/console/workspace/{ws}/contacts?email={urlencoded}` |
| List members by status | `/console/workspace/{ws}/contacts?list_id={id}&contact_list_status={status}` |
| Lists | `/console/workspace/{ws}/lists` |
| API keys (settings help) | `/console/workspace/{ws}/settings/team` |
| Webhooks (v2) | `/console/workspace/{ws}/settings/webhooks` |

Centralising these means a console route change is a one-file fix. Unknown targets
degrade to the workspace root rather than emitting a broken URL.

---

## 11. Security

- **API key never reaches the browser.** The editor's list picker goes through an
  authenticated WP REST proxy.
- Key encrypted at rest with a key derived from wp-config salts. **Honest limitation:**
  this defeats a casual DB dump, not an attacker holding both database and filesystem.
  Documented as such rather than described as "encrypted" without qualification.
- `base_url` validated: HTTPS enforced, with an **explicit opt-in** for plain HTTP and
  for private/internal IP ranges — a self-hosted instance is legitimately often on an
  internal network, so a blanket SSRF block would break the primary use case. Opt-in
  makes the risk a deliberate, visible choice.
- All output escaped; all input sanitized; `$wpdb->prepare` throughout.
- Capability checks on every admin and REST route.
- CSV export gated behind the same capability as viewing.

---

## 12. Testing

PHPUnit against the WP test suite, HTTP mocked via the `pre_http_request` filter.

**Highest-value coverage — endpoint selection.** Getting it wrong either leaks private
lists through an unauthenticated endpoint or silently destroys double opt-in. Explicit
cases for all four flag combinations of `is_public` × `is_double_optin`.

Also covered:

- Connection repository CRUD, key encryption round-trip
- API client error normalization (DNS, TLS, 401, 404, 500, malformed JSON, timeout)
- Outcome determination table from §4
- Table schema creation and upgrade path
- Reconcile logic including cursor exhaustion and partial failure
- Rate limiter and honeypot rejection paths
- Graceful degradation when `lists.list` is unavailable

Manual: the theme matrix from §6.

---

## 13. Local development environment

`@wordpress/env` (wp-env), Docker-based. Repo root *is* the plugin, so it maps directly.

`.wp-env.json`:

```json
{
  "core": null,
  "plugins": ["."],
  "themes": [
    "https://downloads.wordpress.org/theme/blocksy.latest-stable.zip"
  ],
  "config": {
    "WP_DEBUG": true,
    "WP_DEBUG_LOG": true,
    "WP_DEBUG_DISPLAY": false,
    "SCRIPT_DEBUG": true
  }
}
```

Pulling Blocksy from wordpress.org makes the §6 compatibility matrix **reproducible
rather than manual** — the primary theming requirement gets verified in the same
environment every time.

wp-env provides two instances: development on `:8888` and a separate test instance on
`:8889`, which is what the PHPUnit suite in §12 runs against.

### Docker networking — the part that bites

WordPress runs inside a container, so "localhost" is the container, not the host. This
directly affects testing against a self-hosted Notifuse:

| Notifuse location | `base_url` to use from wp-env |
|---|---|
| Host machine | `http://host.docker.internal:<port>` |
| Its own Docker stack | shared Docker network, or host-published port via `host.docker.internal` |
| Remote / cloud | normal public URL |

This is precisely why §11 requires **explicit opt-in for plain HTTP and private IP
ranges** — the default local setup trips both at once, and a blanket SSRF block would
make local development impossible.

For v2 webhooks the traffic reverses (Notifuse → WP), requiring WP to be reachable from
the Notifuse container — a shared network or a tunnel. Another reason the polling-first
decision in §2 is the right ordering: v1 is testable locally without any of that.

### Scripts

`package.json` carries `@wordpress/env` and `@wordpress/scripts` (the latter builds the
block):

| Script | Purpose |
|---|---|
| `npm run env:start` / `env:stop` | lifecycle |
| `npm run build` / `start` | block build, watch mode |
| `npm run test:php` | PHPUnit inside the tests container |

---

## 14. File layout

Small, single-purpose files:

```
notifuse-wp.php              bootstrap, autoload, activation
uninstall.php
.wp-env.json                 local Docker environment (§13)
package.json                 @wordpress/env, @wordpress/scripts
composer.json                autoload, PHPUnit
phpunit.xml.dist
src/
  Connections/ConnectionRepository.php
  Connections/Encryption.php
  Api/Client.php             wp_remote_*, auth, error normalization
  Api/Endpoints.php          path constants, capability probe
  Rest/SubscribeController.php
  Rest/ListsController.php
  Storage/SignupTable.php    schema, insert, query
  Storage/Reconciler.php     contacts.list sync
  Block/                     block.json, edit.js, render.php
  Admin/SettingsPage.php
  Admin/SignupsListTable.php
  Admin/Links.php            console deep links
  Security/RateLimiter.php
  Security/Honeypot.php
assets/css/form.css          layout only
```

---

## 15. Open items

1. Console route paths verified against `main`. Re-verify against the specific
   self-hosted version in use before release.
2. `lists.list` / `lists.get` are undocumented; the manual-entry fallback (§3) is the
   guard, and should be tested by simulating a 404 from those routes.
3. Notifuse `workspace_id` format not confirmed; `VARCHAR(64)` chosen with headroom.
