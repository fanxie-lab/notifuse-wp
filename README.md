# Notifuse for WordPress

Connect WordPress to a [Notifuse](https://notifuse.com) workspace with a themeable signup block.

Visitors subscribe through a block you drop into any post, page, or template. Submissions are proxied server-side — the browser never sees your API key — and every signup is also recorded locally, so an outage degrades to "retry later" rather than losing the lead.

## Requirements

| | |
|---|---|
| WordPress | 6.5 or later |
| PHP | 8.2 or later, with the `sodium` extension |
| Notifuse | A reachable instance and a workspace-scoped API key |

`sodium` is a hard requirement, not a nicety: it encrypts API keys at rest.

## Installing

Download `notifuse-wp-<version>.zip` from the [releases page](../../releases) and install it through **Plugins → Add New → Upload Plugin**.

Do not install from a `git clone`. The repository does not track `build/` or `vendor/`, and the plugin needs both — the release zip is built with them included.

## Setting up a connection

Under **Settings → Notifuse**, add a connection with:

- **Label** — how you'll recognise it in the block editor
- **Base URL** — your Notifuse instance, e.g. `https://mail.example.com`
- **Workspace ID**
- **API key** — created in Notifuse under *Settings → Team*

Saving runs a connection test, which also discovers the workspace's lists and custom field labels. If your Notifuse version doesn't expose list discovery, add list IDs by hand and set their public / double-opt-in flags yourself.

HTTPS is required, and URLs resolving to private address ranges are rejected. Both can be waived with the **allow insecure** checkbox — intended for local development, and it disables an SSRF guard, so leave it off in production.

## Using the block

Insert **Notifuse Signup**, then pick a connection and a list in the sidebar. The block renders nothing on the front end until both are set.

The markup is deliberately plain — a form, real `<label>` elements, a native email input, and a button — so your theme styles it without any help from us. If your theme styles neither inputs nor buttons, switch **Field styling** to *Plugin baseline*.

Public lists go through Notifuse's unauthenticated `/subscribe` endpoint, which respects double opt-in. Private lists must use the authenticated endpoint, which always bypasses confirmation and creates contacts as active — the editor warns you when a block is configured that way.

### Custom fields

Notifuse contacts carry five fixed text slots (`custom_string_1` … `custom_string_5`). Enable any of them under **Custom fields**, and choose per slot:

- **Set a fixed value off** — a labelled input the visitor fills in.
- **Set a fixed value on** — you type the value in the editor. It's sent with every submission from that block, and no input is rendered: visitors never see it and cannot change it.

Fixed values are useful for attribution — a campaign code, a landing page identifier, a lead source — without asking the visitor for anything.

Because the submit endpoint is public, the block signs the slot configuration it declares and the server accepts nothing else. A fixed value travels inside that signature rather than in a hidden input, so there is no unsigned copy in the page for anyone to tamper with. A visitor posting their own value for a preset slot is ignored.

Notifuse's number, datetime, and JSON slot families are not supported.

## Signups dashboard

**Notifuse** in the admin menu lists every signup this site captured: email, name, list, subscription status, whether our delivery attempted succeeded, and the page it came from. Captured custom field values appear as an expandable detail in the email cell.

`Status` and `Delivery` are separate on purpose. One is Notifuse's view of the subscription; the other is whether *our* request succeeded. Conflating them makes "subscribed, but our request failed" impossible to represent.

**Sync now** pages through Notifuse and updates the stored statuses. It's manual — nothing polls in the background.

Access is gated on a `notifuse_view_signups` capability, granted to administrators on activation.

## Bot mitigation

The submit endpoint has no nonce, and that's deliberate: a nonce isn't available on a full-page-cached response and isn't a real barrier on a public form. Instead there's a honeypot field, a two-second minimum dwell time, and per-IP rate limiting.

Behind a reverse proxy or CDN, `REMOTE_ADDR` is the proxy, so every visitor shares one rate-limit bucket. Return the real client IP from a header you actually trust:

```php
add_filter( 'notifuse_subscribe_client_ip', function () {
	return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
} );
```

Never read `X-Forwarded-For` unconditionally — it's trivially spoofable and would defeat rate limiting entirely.

## Uninstalling

Deleting the plugin runs `uninstall.php`, which drops the signups table, removes stored connections and options, and revokes the capability. Signup data is personal data; deletion is a real deletion.

## Development

```bash
composer install
npm install
npm run env:start        # wp-env, needs Docker
npm run env:activate
npm run start            # watch-mode block build
```

| Command | |
|---|---|
| `npm run build` | Production block build |
| `npm run test:php` | PHPUnit inside wp-env |
| `npm run test:php -- --filter SomeTest` | A single test class |

Docs live in `docs/superpowers/` — design specs and implementation plans, kept as a record of why things are the way they are.

## Releasing

Version lives in three places, and all three must agree or the release workflow fails:

- the `Version:` header in `notifuse-wp.php`
- `NOTIFUSE_WP_VERSION` in the same file
- `version` in `package.json`

Bump them, update `CHANGELOG.md`, then:

```bash
git tag v0.2.0
git push origin v0.2.0
```

Pushing the tag builds the plugin and publishes a GitHub release with the zip attached. See `.github/workflows/release.yml`.

## Not included

No WordPress.org packaging (`readme.txt`, translation files, update server), no webhook receiver, no captcha, and one list per form. Notifuse's API accepts multiple list IDs per subscribe call, so multi-list forms would be a small change.

## License

GPL-2.0-or-later.
