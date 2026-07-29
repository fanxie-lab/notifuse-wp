# Notifuse custom fields — Design

Supersedes the "Custom fields" row in the v1 design's *Explicitly deferred*
table, which reserved the `payload_json` column for exactly this work.

Companion to `2026-07-28-notifuse-wp-design.md`. Section numbers below are
local to this document; references to the v1 spec are marked as such.

---

## 1. Purpose

Let a signup block capture values beyond email / first name / last name and
write them into Notifuse contact custom fields.

**In scope:** the five `custom_string_N` slots.

**Out of scope, deliberately:**

| Deferred | Reason |
|---|---|
| `custom_number_1..5` | `*NullableFloat64`. `(float) ''` is `0.0` in PHP, so an untouched optional field silently writes a real zero. Needs a distinct "absent" representation plus locale decimal handling. |
| `custom_datetime_1..5` | `*NullableTime`, RFC3339. `<input type="date">` yields `2026-07-29`, which Go's parser rejects. Needs conversion and a site-timezone-vs-UTC decision. |
| `custom_json_1..5` | Arbitrary JSON from anonymous visitors on an unauthenticated endpoint, with no upside for a signup form. Recommend never shipping this. |

Adding number and datetime later is additive: the attribute shape, signature
scheme, storage, and admin display designed here all carry a `type` through
without rework.

---

## 2. Verified Notifuse API facts

Checked against `github.com/Notifuse/notifuse` on 2026-07-29. **Everything in
this section is checked, not assumed.**

### Contact custom field slots (`internal/domain/contact.go`)

| Field | Type | JSON tag |
|---|---|---|
| `CustomString1..5` | `*NullableString` | `custom_string_1..5,omitempty` |
| `CustomNumber1..5` | `*NullableFloat64` | `custom_number_1..5,omitempty` |
| `CustomDatetime1..5` | `*NullableTime` | `custom_datetime_1..5,omitempty` |
| `CustomJSON1..5` | `*NullableJSON` | `custom_json_1..5,omitempty` |

Five slots per type, fixed. They are **not** arbitrary named fields — the
editor UI must reflect that.

### Both subscribe endpoints accept them

`internal/http/public_handler.go:158` decodes the **public** `/subscribe`
body into `domain.SubscribeToListsRequest` — the same type the authenticated
`/api/lists.subscribe` uses. Its `Contact` is a full `domain.Contact`,
custom slots included. Confirmed independently by
`openapi/components/schemas/contact.yaml#/SubscribeToListsRequest`.

**Consequence:** the public/private endpoint split that dominates the v1
design does not recur here. Custom fields behave identically on the
double-opt-in path and the authenticated path. No branching required.

### Storage width (`internal/database/init.go:98`)

`custom_string_1..5` are `VARCHAR(255)` in **Postgres**, which raises an
error on overflow rather than truncating the way MySQL does in non-strict
mode. Values must therefore be capped at 255 **characters** on our side —
`mb_substr`, not `substr` — or a long paste becomes a failed signup.

### Merge semantics

`Contact.Merge()` updates only non-nil fields. A repeat signup updates the
slots it sends and leaves every other contact attribute intact. Omitting a
slot is therefore safe and is not the same as clearing it.

### Label discovery

`WorkspaceSettings.CustomFieldLabels` is a `map[string]string`
(`internal/domain/workspace.go:367`), validated against exactly the 20 valid
slot keys (`ValidateCustomFieldLabels`, same file:508).

Read via `GET /api/workspaces.get?id={workspace_id}` — note the query
parameter is `id`, **not** `workspace_id`. Response envelope is
`{"workspace": {"settings": {"custom_field_labels": {…}}}}`
(`internal/http/workspace_handler.go:139`).

Auth: the route is wrapped in the same `RequireAuth` middleware as
`contacts.list` and `lists.list` (`workspace_handler.go:50`), and that
middleware accepts a non-`user` token type without a session claim
(`middleware/auth.go`). The API key the plugin already stores authenticates
here unchanged.

### Risk: second undocumented dependency

`workspaces.get` is absent from `openapi/openapi.yaml`, which documents only
`contacts.*`, `lists.subscribe`, `contactLists.updateStatus`, `broadcasts.*`,
`templates.*`, `customEvents.import`, `transactional.send`, and
`webhookSubscriptions.*`. Same compatibility risk class as `lists.list`.

**Mitigation:** unlike lists, this dependency is *not* load-bearing. Labels
are a display hint in the editor. If the route moves or fails, the editor
shows bare slot names and everything else works. No fallback UI is warranted
— see §6.

---

## 3. Scope of change

| Area | Change |
|---|---|
| `src/Block/block.json` | One new `customFields` array attribute |
| `src/Block/edit.js` | New panel; preview loop becomes data-driven |
| `src/Block/render.php` | Loop custom fields; emit two hidden signature inputs |
| `src/Block/view.js` | Collect `custom_string_N` generically; pass hidden fields |
| `src/Subscribe/CustomFields.php` | **New.** Slot vocabulary, allowlist filter, required check |
| `src/Subscribe/FieldSignature.php` | **New.** HMAC over the field config |
| `src/Subscribe/SubscribeService.php` | Verify, filter, enforce required, merge into contact, write `payload_json` |
| `src/Rest/SubscribeController.php` | `custom`, `notifuse_fields`, `notifuse_sig` args |
| `src/Api/WorkspaceRepository.php` | **New.** Label discovery |
| `src/Connections/Connection.php` | New cached label map + wither |
| `src/Connections/ConnectionRepository.php` | Carry the label map through `save()` |
| `src/Rest/ListsController.php` | Refresh + expose labels |
| `src/Admin/SettingsPage.php` | Refresh labels alongside lists on connection test |
| `src/Admin/SignupsListTable.php` | Render captured values |
| `src/Storage/SignupTable.php` | **No change.** See §6. |
| `uninstall.php` | **No change.** See §6. |

---

## 4. Block

### Attribute

```json
"customFields": {
  "type": "array",
  "default": [],
  "items": { "type": "object" }
}
```

Entries are `{ slot, label, required }`. Only *enabled* slots appear. One
array attribute rather than fifteen flat ones, because the flat shape
(`showCustomString1`, `customString1Label`, `customString1Required`, …) does
not survive adding number and datetime later.

`slot` is validated against the fixed set `custom_string_1..5` in the editor
and again on the server. It is never free text.

### Editor

A new `Custom fields` panel in `edit.js`: five fixed `ToggleControl` rows,
one per slot, each revealing a `TextControl` for the visitor-facing label and
a `Required` toggle. This mirrors the existing `showFirstName` /
`firstNameLabel` shape exactly.

```
▾ Custom fields

  [●] custom_string_1 — Company
      Label  [ Company          ]
      [ ] Required

  [ ] custom_string_2 — Referral source

  [ ] custom_string_3
```

Text after `—` is the Notifuse workspace label when discovery supplied one
(§6), absent otherwise.

Fixed rows rather than an add/remove repeater because the slots *are* fixed —
a repeater would model a flexibility the API does not have, at roughly double
the editor code. **Accepted trade-off:** form field order follows slot
number, so an author wanting Company above Referral must pick slots in that
order. Revisit only if it draws real complaints.

The editor preview stops being three hardcoded divs and iterates
`[first?, last?, ...customFields, email]`.

### Render

`render.php` already defines a `$notifuse_field` closure taking
name/type/label/placeholder/id/required/autocomplete. Custom fields reuse it
unchanged with `name="custom_string_N"`, `type="text"`, and
`autocomplete="off"` — what a slot means is site-specific, so any real token
would have browsers autofilling unrelated saved values into it.

---

## 5. Trust boundary

### The problem

`/wp-json/notifuse/v1/subscribe` is deliberately unauthenticated. v1 spec §7
explains why: the form is public, and a nonce is neither available on a
full-page-cached response nor a real barrier. Today the worst an anonymous
caller can do is post an email to a list already configured on the site.

With custom fields, an unconstrained endpoint would let anyone write
arbitrary values into any of the five slots — including slots the site uses
for segmentation, on a site whose forms expose none of them.

### The mechanism

`render.php` emits two hidden inputs:

```html
<input type="hidden" name="notifuse_fields"
       value='[{"s":"custom_string_1","r":true},{"s":"custom_string_3","r":false}]'>
<input type="hidden" name="notifuse_sig" value="a7f3…">
```

The signed document is the enabled slots with their required flags, sorted by
slot for a stable serialisation. `Subscribe\FieldSignature` computes
`hash_hmac('sha256', $json, $key)` and verifies with `hash_equals`.

It mirrors `Connections\Encryption`'s shape — key material derived from the
wp-config salts, injectable through the constructor so the missing-salt path
stays testable. That injectability is not decorative; `Encryption` documents
it for the same reason.

Labels are **not** signed. They are display-only, and keeping them out means
no author-controlled text is reflected in a response (§7).

Required flags **are** signed. The form carries `novalidate`, so nothing
enforces required client-side; the server does, exactly as it already does
for a blank email. Enforcement needs a tamper-proof view of which slots were
required.

### What this does and does not do

- **Does:** stop an attacker writing into a slot that no block on the site
  exposes.
- **Does not:** stop garbage in a slot a real form does expose. Nothing can —
  it is an open form. The honeypot, time-trap, and rate limiter remain the
  only defence there, unchanged.
- **Cache-safe:** the signature covers the block's configuration, not the
  visitor, so it is byte-identical for every visitor and survives full-page
  caching. This is the same constraint that shaped `view.js`'s timestamp
  handling.

Stated at this precision on purpose. `Encryption`'s docblock sets the
precedent: describe the actual guarantee, never overstate it.

### Failure behaviour

A missing, malformed, or mismatched signature **drops the custom fields and
proceeds with the signup** — the row is still written and the contact still
subscribed. v1 spec §7 holds that an outage never loses a lead; a bad
signature must not either. The event logs through the existing `WP_DEBUG`
path in `SubscribeService::log()`.

---

## 6. Data flow

### Submit

1. `view.js` collects `custom_string_N` inputs from the `FormData` it already
   builds, and passes `notifuse_fields` / `notifuse_sig` through untouched.
2. `SubscribeController` declares three new args, all following the existing
   "deliberately not marked `required`" rule so the always-200
   `{outcome, message}` contract survives:
   - `custom` — object. Sanitizer keeps only keys matching
     `custom_string_[1-5]` and applies `sanitize_text_field`.
   - `notifuse_fields`, `notifuse_sig` — strings, named to match their form
     inputs the way `Honeypot::FIELD` already does. `notifuse_fields` takes
     no `sanitize_callback`: it is canonical JSON whose bytes must reach the
     HMAC verbatim, and it is only ever hashed and decoded, never rendered.
3. `SubscribeService::subscribe()`:
   - verifies the signature over `notifuse_fields`;
   - intersects posted keys with the verified allowlist;
   - trims and drops empty values;
   - caps each surviving value with `mb_substr($v, 0, 255)`;
   - fails with `OUTCOME_ERROR` if a signed-required slot is empty;
   - merges survivors into `$contact` alongside `email` / `first_name` /
     `last_name`;
   - puts the accepted map into `$base_row['payload_json']` as JSON.

The 255-character cap lives in the service, not the controller's sanitizer,
so it holds for every caller rather than only for requests arriving through
the REST route. The service is what hands the value to Notifuse, so it is
what must guarantee the width.

Because it lands in `$base_row`, `payload_json` is written on the success
path *and* on both failure paths — unknown list, and transport/API error.
That is the point: those rows exist so a lead survives an outage, and a row
that dropped its captured values would not be a recoverable lead.

### Storage

**`SignupTable` needs no change.** `payload_json longtext DEFAULT NULL`
already exists in the `CREATE TABLE`, and `record()` already accepts and
writes `payload_json` (`SignupTable.php:103`). `SCHEMA_VERSION` stays at
**1** — there is no migration.

**`uninstall.php` needs no change.** `payload_json` lives in the table that
uninstall already drops, so the PII path is covered.

### Required-field error copy

A blank required custom field returns a generic *"Please fill in all
required fields."* — not the field's label. Labels are unsigned author text;
reflecting them into a response would be an avoidable injection surface for
no user benefit, since the browser highlights the empty field anyway.

---

## 7. Label discovery

`Api\WorkspaceRepository` mirrors `ListRepository`'s shape: one `GET`, parse,
return `array<string, string>` or `WP_Error`, memoised per instance.

Cached on `Connection` through a new constructor parameter defaulting to
`array()`, so `fromArray()` still reads options written before this change —
back-compat matters here because connections are stored, not derived. A
`withCustomFieldLabels()` wither parallels `withDiscoveredLists()`.

Refreshed wherever lists already refresh: the Settings connection test and
`ListsController::refresh()`. Exposed to the editor in the `/connections`
payload alongside `lists`.

On `WP_Error`: leave the cached map untouched, surface no warning, and let
the editor show bare slot names. **No manual-fallback UI.** The lists
fallback exists because a missing list ID makes the block unusable; a missing
*label* costs the author a glance at their Notifuse settings. Building
fallback UI for it would add a surface with nothing behind it.

---

## 8. Admin

`SignupsListTable` renders a `<details><summary>` inside the existing email
cell when a row has a non-empty `payload_json`:

```
david@example.com
  ▸ 2 custom fields
```

Expanded, a `<dl>` of label/value pairs. Labels come from the connection's
cached map, falling back to the raw slot key.

No new column, no expand/collapse JavaScript. Five arbitrary slots cannot
become five columns without wrecking the table on narrow screens, most rows
will have none, and `<details>` is keyboard-accessible for free. Values are
escaped with `esc_html()` — they are visitor input.

---

## 9. Testing

At the repo's established ~1:1 test-to-source ratio.

| Unit | Cases |
|---|---|
| `FieldSignature` | sign/verify round-trip; tampered document; tampered signature; malformed JSON; missing/placeholder salts |
| `SubscribeService` | allowlist intersection; posted slot absent from the signed set is dropped; tampered signature drops fields **but still records and subscribes**; blank signed-required slot returns `OUTCOME_ERROR`; 255-character cap on multibyte input; `payload_json` written on success, unknown-list, and transport-error paths; omitted slot is not sent as empty |
| `SubscribeController` | non-matching keys stripped; `sanitize_text_field` applied; always-200 contract preserved when args are absent |
| `WorkspaceRepository` | parses the `workspace.settings.custom_field_labels` envelope; `WP_Error` passthrough; missing `settings` key; non-map value |
| `Connection` | round-trips with and without a label map (back-compat with pre-change options) |
| `render.php` | hidden inputs present and correctly encoded; fields render in slot order; no custom markup when none enabled |
| `SignupsListTable` | detail renders only when values exist; values escaped; unknown slot falls back to raw key |

---

## 10. Estimate

Roughly **1 day** of implementation plus tests, given that the endpoint
split, the schema column, and the discovery pattern are all already solved.

The three places likeliest to consume more than expected: the editor preview
loop (currently three hardcoded divs), the `<details>` markup inside
`WP_List_Table`'s escaping conventions, and `Connection`'s back-compat
round-trip tests.
