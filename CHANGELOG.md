# Changelog

All notable changes to this project are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Nothing yet.

## [0.1.0] — 2026-07-29

First release.

### Added

- **Connections.** Settings screen holding any number of Notifuse workspace bindings — label, base URL, workspace ID, API key. Keys are encrypted at rest with libsodium, keyed from the site's wp-config salts.
- **List discovery,** run as part of the connection test, with manual list entry and hand-set public / double-opt-in flags for Notifuse versions that don't expose the list endpoint.
- **Notifuse Signup block.** Plain, theme-inheriting markup with real labels and a native email input; optional first and last name fields; per-outcome confirmation copy for pending, active, already-subscribed, and error; an opt-in baseline stylesheet for themes that style nothing.
- **Custom fields.** The five `custom_string_N` contact slots, each configurable as either a visitor-filled input or a fixed value set in the editor and hidden from the form. Workspace custom field labels are shown in the editor when the instance exposes them.
- **Server-side submit proxy.** Selects Notifuse's public `/subscribe` endpoint for public lists, preserving double opt-in, or the authenticated `lists.subscribe` for private ones. The API key never reaches the browser. The editor warns when a private list has double opt-in enabled, since that path always bypasses confirmation.
- **Local signup records.** Every submission is written to a custom table, including failed ones, so a Notifuse outage degrades to "retry later" instead of losing the lead. Notifuse's subscription status and our own delivery outcome are stored as separate columns.
- **Signups dashboard.** Sortable, filterable list table with email search, CSV export, bulk delete, deep links into the Notifuse console, and captured custom field values as an expandable detail. Gated on a dedicated `notifuse_view_signups` capability.
- **Status reconciliation.** A manual *Sync now* that pages through Notifuse with cursor pagination and updates stored statuses, reporting honestly when a run is truncated.
- **Uninstall cleanup.** `uninstall.php` drops the signups table and removes stored credentials, options, and the custom capability.

### Security

- **Bot mitigation** without nonces, which are unavailable on full-page-cached responses and no barrier on a public form: a honeypot field, a two-second minimum dwell time tolerant of skewed clocks, and per-IP rate limiting filterable via `notifuse_subscribe_client_ip` for sites behind a proxy.
- **SSRF guard** on the connection base URL, rejecting non-HTTPS schemes and hosts resolving into private address ranges — including alternate IP notations — behind an explicit opt-in for local development.
- **Signed custom field configuration.** The block emits an HMAC over the slots it declares, so a request to the unauthenticated submit endpoint cannot write into a slot no form on the site exposes. Fixed values travel inside that signature rather than a hidden input, leaving no unsigned copy in the page to tamper with. Verification failure drops the custom fields and still records the signup.
- Signing **fails closed** when the site's salts are unusable, rather than falling back to a key derivable from the published source.

[Unreleased]: ../../compare/v0.1.0...HEAD
[0.1.0]: ../../releases/tag/v0.1.0
