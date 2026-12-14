# LinkPilot

LinkPilot is a Laravel and React publishing console for owned short links and publishable link-in-bio pages.

## Buyer installation and operations

Fresh server installations use the isolated `/install` setup page: place a freshly generated 64-character hexadecimal key in `storage/app/private/installer.key` using the hosting file manager or CLI, then follow the steps in [`documentation/index.html`](documentation/index.html). The page explains readiness, blank-database setup, first administrator creation, scheduler and queue requirements, backups, upgrades, CLI setup and recovery. The web installer refuses non-empty databases, existing configuration, cached bootstrap files and half-finished setups, and never installs demo data. The same guide is the source for the public HTML documentation the seller publishes alongside the item.

Repository-only tooling stays out of the buyer package. Build the release ZIP with:

```bash
yarn build:zip
```

`yarn build:zip` uses local PHP 8.4+, Composer, Node and zip when they are installed; otherwise it builds a disposable Docker builder from `docker/php/Dockerfile` and runs the same packager there. When `uploads/GeoLite2-City.mmdb` is missing and a MaxMind key is configured, it downloads the database first with the same updater. The script stages an explicit allowlist, runs the production build with lockfiles, collects browser and map notices into `documentation/`, asserts the archive layout and writes `dist/linkpilot-1.0.0-codecanyon.zip`. It never zips the working tree, so `.env`, databases, private storage, uploads, development references and local scratch files cannot leak into the download. Refresh the committed browser notices with `node scripts/collect-release-notices.cjs . documentation/THIRD_PARTY_NOTICES.txt` when dependencies change.

### Tag releases

Update `ReleaseManifest::VERSION`, then push a matching version tag to build the same archive on GitHub:

```bash
git tag v1.0.0
git push origin v1.0.0
```

`.github/workflows/codecanyon-release.yml` accepts tags with or without the `v` prefix. It requires the tag to match `ReleaseManifest::VERSION`, uploads `dist/*.zip` as a workflow artifact, and creates or updates the GitHub release with that archive attached. Manual workflow runs build the artifact without creating a release. The MaxMind key and GeoLite database are not needed and are never bundled.

The GeoLite2 City database is optional, licensed by MaxMind and never bundled. Refresh the local copy at `uploads/GeoLite2-City.mmdb` with `npm run geolite:update` after setting `MAXMIND_LICENSE_KEY` in `.env`.

## Included workflows

- Create, edit, pause, delete, and inspect owned short links.
- Group owned short links in private folders.
- Schedule link availability and require an access code before a public redirect.
- Create direct-URL or owned-link QR campaigns, control delivery, and download SVG, PNG, JPEG, or WebP.
- Follow an active short URL and record one privacy-minimal click event.
- Create multiple bio pages, order named outbound buttons, and publish only active buttons at `/bio/{handle}`.
- Publish branded link pages with managed destination items at `/pages/{slug}`.
- Serve an active CTA overlay as an interstitial before a short link redirects.
- Verify owned custom domains and route short links through the resolved host.
- Attach fixed Meta Pixel or GA4 integrations to published pages after consent.
- Review consent-gated account analytics and per-link insights.
- Register signed webhook endpoints for consented events with retry handling.
- Review workspace subscription billing and plan limits at `/account-settings/billing`.
- Administer account status, administrator access, and local entitlements at `/admin`.

## QR campaigns

The authenticated QR dashboard at `/dashboard/qr-codes` manages persistent campaigns.
Campaigns target either an HTTP(S) URL or a link in the active workspace. Active,
schedule, access-code, and maximum-scan controls run before a scan is recorded.
Share metadata, allowlisted visual styles, and private logos are campaign
configuration. Each existing and newly created short link also has one derived
QR at `GET /dashboard/links/{link}/qr-code.svg`; that legacy asset encodes the
link’s canonical public URL. Persisted campaign downloads encode `/q/{code}` so
QR controls and scan analytics cannot be bypassed. Linked campaigns record one
QR scan and defer final link checks and click recording to the short-link route.
Historical link clicks are never backfilled as QR scans.

New campaigns include a live style preview. It encodes a non-live preview URL;
the scan-ready campaign URL is created only after saving.

SVG, PNG, JPEG, and WebP assets are generated locally. The PHP image requires GD
with PNG, JPEG, and WebP support; Composer declares `ext-gd`. Uploaded logos stay
on Laravel’s private local disk at `storage/app/private/qr-logos/` and are never
accepted as public storage paths. Production deployments must configure a durable
private disk or mount for that path and verify persistence across restarts; the
development Compose bind mount is not a production durability guarantee.

## Plans, billing, and workspace usage

Every workspace starts on Free. Effective access resolves in order: a current
administrator override, a valid Stripe subscription, a paid active PayPal
subscription, then Free. Historical provider price mappings preserve access
when the current catalog price changes. Downgrades preserve existing content.

Workspace owners choose Stripe or PayPal on `/account-settings/billing`.
Stripe subscriptions are managed in the Stripe billing portal. PayPal
subscriptions can be cancelled from billing; cancellation stops the
subscription and paid access immediately. Only one provider checkout or
subscription may be in progress for a workspace. A pending checkout can be
resumed or cancelled on the billing page.

Configure billing under **Admin → Settings → Payment gateways**:

1. Enable billing, select the currency, and acknowledge the platform's tax
   policy. Configure Stripe's publishable key, secret key, and signing secret
   if using Stripe.
2. For PayPal, choose sandbox or live mode and enter the REST application's
   client ID, client secret, and webhook ID. The secret is encrypted and is not
   returned to the browser. Set `APP_URL` to the public HTTPS origin.
3. Register the displayed PayPal webhook URL (`/paypal/webhook`) for all event
   types, or at least `BILLING.SUBSCRIPTION.ACTIVATED`, `.UPDATED`,
   `.CANCELLED`, `.EXPIRED`, `.SUSPENDED`, `.PAYMENT.FAILED`, and
   `PAYMENT.SALE.COMPLETED`. Checkout verifies the webhook URL and event
   subscriptions with PayPal before creating a subscription.
4. In PayPal, create a product and an active, fixed-price recurring plan for
   each desired monthly or yearly interval. Plans must have one indefinite
   regular cycle, a supported two-decimal currency, and no trial, setup fee, or
   additional tax. In **Admin → Plans**, use **Verify and sync** for each
   Stripe price and PayPal plan ID. When both providers are configured for an
   interval, their amounts and currencies must match. PayPal prices are checked
   again before checkout because PayPal plans can change.

Stripe activates access through its signed Cashier webhook at
`/stripe/webhook`; PayPal events are verified with PayPal and reconciled
against the provider's current subscription details. A return URL never grants
access. If PayPal notification delivery is delayed, the owner can use
**Refresh PayPal status** on the billing page to retrieve and verify the
workspace's subscription directly. Existing Stripe checkouts created before
deploying this change are not tracked by the new cross-provider checkout guard;
wait for them to complete or expire before enabling PayPal.

Optional Google sign-in is hidden unless `GOOGLE_AUTH_ENABLED=true` and both Google OAuth credentials are set. Existing email addresses are never auto-linked; connect Google from account settings while signed in.

## Local test accounts

Seed the local accounts used for manual testing:

```bash
docker compose -f compose.yaml -f compose.dev.yaml run --rm app php artisan db:seed --force
```

- `user@linkpilot.test` — owner on the `pro` plan with one of every module's
  content: folders, short links, a pending custom domain, a tracking pixel, a
  published bio page and link page, an active CTA overlay, a signed webhook, and
  click history.
- `admin@linkpilot.test` — the account to grant platform administrator access to
  with `linkpilot:grant-admin` (see below). Seeding never sets `is_admin`.

The seeder converges both accounts' credentials and plans on every run and
creates the content only on first run, so re-seeding never duplicates records.
The local password for both accounts is supplied in the run handoff rather than
stored in this repository.

## Environment configuration

| Variable                                                                                       | Purpose                                                                                                                            |
| ---------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- |
| `LINKPILOT_DEFAULT_HOSTS`                                                                      | Comma-separated hostname aliases the app answers on, beyond the canonical host in `APP_URL`.                                       |
| `LINKPILOT_COUNTRY_HEADER`                                                                     | Optional country-code header set by the trusted country proxy.                                                                     |
| `LINKPILOT_COUNTRY_PROXY_CIDRS`                                                                | Comma-separated proxy CIDRs matched against the socket peer address (`REMOTE_ADDR`).                                               |
| `PUBLIC_PRIVACY_URL`                                                                           | Privacy-policy link for public consent; required before production lead capture (lead consent is separate from analytics consent). |
| `LINKPILOT_MEDIA_DISK`                                                                         | Laravel disk for workspace media; configure durable private storage for production (no direct public disk URLs).                   |
| `CONTENT_MEDIA_RETENTION_DAYS`                                                                 | Active-media lifetime before daily pruning (365 days by default).                                                                  |
| `MAXMIND_LICENSE_KEY`                                                                          | MaxMind key used only by `npm run geolite:update`; it and the downloaded database are excluded from the release ZIP.               |
| `ANALYTICS_HASH_KEY`, `ANALYTICS_HASH_KEY_VERSION`                                             | Secret and version label used to hash visitor identifiers; rotate the key and bump the version together.                           |
| `ANALYTICS_GEOIP_DATABASE`                                                                     | Absolute path to an operator-provided local MaxMind `.mmdb`; unavailable files disable country lookup.                             |
| `ANALYTICS_RETENTION_DAYS`                                                                     | Retention window for consent-gated analytics events before `linkpilot:prune-analytics` removes them.                               |
| `WEBHOOK_RETRY_DELAYS`                                                                         | Comma-separated retry delays in seconds for failed webhook deliveries (`60,300` by default).                                       |
| `WEBHOOK_CONNECT_TIMEOUT`, `WEBHOOK_TIMEOUT`                                                   | Connection and total timeouts for a delivery attempt.                                                                              |
| `WEBHOOK_MAX_ATTEMPTS`                                                                         | Attempts per delivery before it is marked failed.                                                                                  |
| `WEBHOOK_EXCERPT_BYTES`                                                                        | Response bytes retained as a non-sensitive delivery excerpt.                                                                       |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | Standard Laravel mail transport; local default writes mail to the log.                                                             |

Country targeting stays disabled when either country setting is blank. Configure
it only when a trusted proxy overwrites the selected header and connects directly
from the listed CIDRs. LinkPilot checks the socket peer address; forwarded client
address headers never grant trust. An untrusted or invalid country is treated as
unknown and uses the link's default target.

`ANALYTICS_GEOIP_DATABASE` points to a local MaxMind GeoLite2 Country or City
`.mmdb` file. Point it at `uploads/GeoLite2-City.mmdb` (or an absolute path),
refresh that file with `npm run geolite:update`, and keep the database and
license key out of version control. Obtain and update the database under its
applicable license. LinkPilot performs no remote GeoIP lookup. An empty,
unreadable, or corrupt file leaves country results unavailable.

`APP_URL` is the canonical origin used in password-reset links. Normal web
routes answer only on that host and `LINKPILOT_DEFAULT_HOSTS`; a claimed custom
domain is limited to its domain challenge and public short-link routes.

Custom domains are verified with a DNS TXT record (`_linkpilot-verify.<host>`)
or an HTTPS challenge document served at
`/.well-known/linkpilot-domain/<token>`, then a TLS check. The scheduler runs
`linkpilot:verify-custom-domains`, `linkpilot:prune-analytics`,
`linkpilot:prune-content-media`, and `linkpilot:prune-link-page-leads` daily.
Run Laravel's scheduler every minute in production (for example, cron
`schedule:run`) so these maintenance jobs execute. Each can also be run manually.

Content media uses `LINKPILOT_MEDIA_DISK` and must remain on durable private
storage; eligible published blocks are delivered through LinkPilot routes.
`CONTENT_MEDIA_RETENTION_DAYS` defaults to 365 days, after which active media is
permanently pruned. PDF uploads rely on the hosting provider's malware scanning;
no local scanner is required. Production lead capture requires
`PUBLIC_PRIVACY_URL`; lead-collection consent is distinct from analytics
tracking consent, and accepted lead values are permanently purged after 30 days.
Tracking pixels are limited to fixed Meta Pixel and GA4 integrations — arbitrary
third-party scripts are not accepted. Resources are scoped to the active
workspace. Workspace membership and invitations control access; the workspace
owner and administrators retain their existing management authority.

## Administration

Grant administrator access only to an existing local account:

```bash
docker compose run --rm app php artisan linkpilot:grant-admin user@example.test
```

The content inventories at `/admin` expose metadata only. A separately granted
resource-specific manage permission opens the selected record's editor in its
own workspace; it does not add the administrator as a workspace member.
Support retains metadata-only access by default. `/admin/roles` can create
custom roles, but an administrator cannot delegate permissions they do not
hold. Deploy the role-permission migration and restart every web and queue
worker before assigning custom roles.

Account email changes require re-verification. File display names can be changed
without modifying upload provenance or bytes, and localization overrides can be
reset to their English fallback. Suspending an account clears its database
sessions and remember token while leaving already-public content available.

## Webhooks

Each account can register HTTPS endpoints that receive consented analytics
events for that account. `Pro` accounts may keep five webhooks; the `Free`
plan allows none.

Deliveries are queued, so a worker must be running:

```bash
docker compose up app queue
```

Every delivery is a JSON `POST` signed with HMAC-SHA256 over the raw body:

```bash
X-LinkPilot-Signature: sha256=<hex digest>
X-LinkPilot-Event: link.clicked
X-LinkPilot-Timestamp: 2026-01-01T00:00:00Z
User-Agent: LinkPilot-Webhooks/1.0
```

LinkPilot signs with the secret printed once when a webhook is created or its
secret is rotated; secrets are stored encrypted and never shown again. Endpoints
must be public HTTPS URLs without embedded credentials, and non-public
addresses (loopback, private, link-local, reserved) are rejected and re-checked
before every attempt, so deliveries never reach an internal host. Failed
deliveries retry with the delays in `WEBHOOK_RETRY_DELAYS` before the delivery
is marked failed; the retry schedule and timeouts live under `services.linkpilot.webhooks`.

## Versioned API

The bearer-token API is rooted at `/api/v1`. Create and revoke credentials in
`/account-settings/api-keys`; every token is permanently bound to the workspace
selected when it was created.

The raw token appears only in the creation response. Store it in a secret
manager; subsequent key listings expose metadata only. Revoke and replace a
lost token.

| Ability                               | Access                           |
| ------------------------------------- | -------------------------------- |
| `links:read`, `links:write`           | Read or manage short links       |
| `bio-pages:read`, `bio-pages:write`   | Read or manage bio pages         |
| `link-pages:read`, `link-pages:write` | Read or manage link pages        |
| `analytics:read`                      | Download workspace analytics CSV |
| `webhooks:read`, `webhooks:write`     | Read or manage webhook endpoints |
| `events:write`                        | Ingest declared custom events    |

Send tokens as `Authorization: Bearer <token>`. Collection endpoints use
`per_page` (default 50, maximum 100) and opaque `cursor` values. On POST create
requests, an optional `Idempotency-Key` replays the original response for an
identical request; using the same key for a different request returns `409`.
Keys are scoped to the token and workspace and expire after 24 hours.

Custom events must be declared and active in the token's workspace. Ingestion
accepts a resource reference, not an arbitrary event payload, and stores no
visitor hash, IP address, user agent, country, or UTM dimensions. Analytics CSV
exports also omit visitor hashes. Webhook secrets are returned only by the
creation response; subsequent reads omit them.

Scramble generates the API reference at `/docs/api` and OpenAPI JSON at
`/docs/api.json` in local and testing environments. The default token rate limit
is 60 requests per minute, configurable with `API_RATE_LIMIT_PER_MINUTE`.

## Notifications and optional email

In-app notifications are stored in the database and work without email.
Category email is sent only when the recipient enables that category and an
SMTP transport is configured. Delivery is SMTP-only and administrator-owned in
the settings console under **Email**; without an SMTP host the log mailer
writes messages to the application log rather than sending externally. Send a
test message from the console and verify deliverability before relying on email
notifications.

## Docker development runtime

Docker Engine with Docker Compose v2 is required. The default local database
is SQLite at `database/database.sqlite`. Development uses `compose.dev.yaml`
as an overlay so the app, queue worker, Vite server, and scheduler run
together:

```bash
docker compose -f compose.yaml -f compose.dev.yaml up -d app queue vite scheduler
```

The host `.env` is persistent and operator-owned. Copy the template only when
the file does not exist, then keep its generated `APP_KEY`; no container
startup command creates or replaces that key.

For localhost-only use, keep `APP_URL=http://localhost:8000`,
`VITE_HMR_HOST=localhost`, and `VITE_HMR_PORT=5173`. For LAN access, use the
development machine's browser-reachable address and list localhost as an
accepted alias, for example:

```dotenv
APP_URL=http://192.168.100.19:8000
LINKPILOT_DEFAULT_HOSTS=localhost,127.0.0.1
VITE_HMR_HOST=192.168.100.19
VITE_HMR_PORT=5173
```

`APP_URL` remains the canonical origin used in generated links.
`LINKPILOT_DEFAULT_HOSTS` accepts additional browser hostnames, and
`VITE_HMR_HOST` must be reachable by every browser that opens the app. Vite
still binds inside Docker to `0.0.0.0`; generated asset and HMR URLs use the
browser-reachable host instead.

### First run

```bash
cp .env.example .env
touch database/database.sqlite
docker compose -f compose.yaml -f compose.dev.yaml build app
docker compose -f compose.yaml -f compose.dev.yaml run --rm --no-deps app composer install
docker compose -f compose.yaml -f compose.dev.yaml run --rm --no-deps app npm install
docker compose -f compose.yaml -f compose.dev.yaml run --rm --no-deps app php artisan key:generate
docker compose -f compose.yaml -f compose.dev.yaml run --rm --no-deps app php artisan migrate --force
docker compose -f compose.yaml -f compose.dev.yaml run --rm --no-deps app php artisan db:seed --force
docker compose -f compose.yaml -f compose.dev.yaml run --rm --no-deps app php artisan linkpilot:grant-admin admin@linkpilot.test
docker compose -f compose.yaml -f compose.dev.yaml up -d app queue vite scheduler
```

Run `cp` and `key:generate` only for a new local environment. Existing
operators should start at the build/install or migration step without
overwriting `.env`. `DemoAccountSeeder` converges `user@linkpilot.test` and
`admin@linkpilot.test`; their shared local-only password is supplied in the
run handoff and is never stored in tracked configuration. Seeding does not
grant administrator access, so the explicit grant command is required.

After pulling schema changes, rerun:

```bash
docker compose -f compose.yaml -f compose.dev.yaml run --rm app php artisan migrate --force
```

Open LinkPilot at [http://localhost:8000](http://localhost:8000), or at the
configured LAN `APP_URL`. Runtime email is SMTP-only and configured by an
administrator in the settings console under **Email**.

Stop only this development stack with:

```bash
docker compose -f compose.yaml -f compose.dev.yaml down
```

## Verification commands

```bash
docker compose run --rm -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: -e DB_URL= app php artisan test
docker compose run --rm app npm run build
```

## Production asset rebuild

After changing React or CSS source, rebuild the Vite manifest:

```bash
docker compose run --rm app npm run build
```
