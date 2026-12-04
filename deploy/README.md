# Deploying on Laravel Forge

One server runs both halves: PHP-FPM serves Laravel, a Node daemon serves Astro, nginx in front
routes by path (`nginx.conf`). Same domain, so Sanctum cookies just work.

## One-off setup

1. **Server**: Forge app server (London, 4 GB), PHP 8.5 (with `gmp`, `intl`, `bcmath`), MySQL 8.4, Node 20+.
   In MySQL set `log_bin_trust_function_creators = 1` (Verity's triggers need it).
2. **Site**: `example.co.uk`, project type "General PHP / Laravel", web directory
   `/backend/public`, zero-downtime deployments on, repo `Sprouthubuk/CPBE`, branch `main`.
3. **Private Verity package**: Forge → Server → Composer credentials (or `auth.json`): a GitHub
   token with read access to `Sprouthubuk/verity-engine`.
4. **Environment**: paste `backend/.env.example` into Forge's environment editor and fill in
   the secrets (Cashflows, Resend, Verity keys). `SESSION_DOMAIN=example.co.uk`,
   `SANCTUM_STATEFUL_DOMAINS=example.co.uk`, `APP_URL=https://example.co.uk`.
5. **Nginx**: edit the site's config with `nginx.conf` — both blocks: the main site and the private
   listener on 127.0.0.1:8080 that Astro uses to reach Laravel.
6. **Background processes**: Astro and the queue worker (`astro-daemon.conf`).
7. **Scheduler**: Forge → Scheduler → `php artisan schedule:run` every minute (expires unpaid
   orders, Verity schedules, bonus expiry, health email).
8. **SSL**: Let's Encrypt.
9. **Deploy script**: `forge-deploy.sh`, with "Make .env variables available to deployment script" on.

## Fresh secrets and settings for Brand Name (never reuse another site's)

Liam adds every value in Forge himself; none goes in chat, a commit or a ticket.

| What | Where | How |
| --- | --- | --- |
| `APP_KEY` | Forge → Environment | `php artisan key:generate --show` on the server |
| Database | Forge → Database | a new MySQL database and user (`DB_DATABASE=platform`, own password) |
| `VERITY_SEED_KEY` | Forge → Environment | `php artisan verity:seal-seeds --new-key`, before the first competition; keep an offline copy, never change it |
| `VERITY_OWNER_PEPPER` | Forge → Environment | `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`; offline copy, never change it |
| `RESEND_API_KEY` | Resend | add and verify the `example.co.uk` domain (DNS records), then a key for it |
| `MAIL_FROM_ADDRESS`, `CONTACT_INBOX` | Forge → Environment | the support address, once confirmed |
| `CASHFLOWS_CONFIGURATION_ID`, `CASHFLOWS_API_KEY` | Cashflows | Brand Name's own merchant configuration (integration first, `CASHFLOWS_ENV=integration`) |
| `META_CAPI_TOKEN` | Meta Events Manager | a token for Brand Name's own dataset; the pixel id goes in Admin → Settings |
| Composer credentials | Forge → Server | a GitHub token that can read `Sprouthubuk/verity-engine` |
| `FRONTEND_URL` | Forge → Environment | the live address; the deploy script builds the site with it as `PUBLIC_SITE_URL` |
| `ANTHROPIC_API_KEY` | Anthropic console | the AI pricing assistant (SOW 2.19). Sprout Hub's key while it hosts the platform; on a move, the Client's own (Terms 22.3). `ANTHROPIC_MODEL` defaults to `claude-haiku-5-5` |
| `META_AD_ACCOUNT_ID`, `META_MARKETING_TOKEN` | Meta Business settings | a system user token with `ads_read` on the Client's ad account, for ad spend in the reports |
| `GOOGLE_ADS_*` | Google Ads API Center and Google Cloud | customer id, developer token, OAuth client id and secret, and a refresh token for a user with read access, for ad spend in the reports |
| `DATA_EXPORT_*` | The Client's S3-compatible bucket | the monthly full export (SOW 10.2). Keys from the Client; `DATA_EXPORT_PASSWORD` encrypts the zip (give the Client the password separately) |
| `POSTAL_PROVIDER_TOKEN` | — | leave empty: a live provider connection is out of scope (SOW 4). The provider's files import in Admin → Postal Entries |
| `SENTRY_LARAVEL_DSN` | Sentry | optional error monitoring; send no personal data |

## Checks after a deploy

- `https://example.co.uk/` loads; `/api/site` returns JSON; `/admin` shows Filament login.
- Sign in as a test player, buy one ticket from the wallet, play it.
- Cashflows sandbox: a card payment returns to `/order/CP-…` and confirms; a cancelled one puts
  the basket back.


## Backups and restore (SOW 10.2, Terms 12.5, 12.10)

- **Daily backups, kept 30 days:** Forge → Server → Database Backups: the platform database, daily at 02:30 UK,
  to an S3 bucket in Sprout Hub's account (UK or EU region), retention 30. Uploaded files (`backend-storage/app`,
  winner photos and ID documents) are backed up the same way with the bucket's own daily copy.
- **Monthly export to the Client:** `platform:export-data` runs on the 1st at 03:17 UK into the Client's own bucket
  (`DATA_EXPORT_*`); "Export All Data Now" in Settings sends one at any time. Check Settings → Data Export shows a
  recent "Last export".
- **Restore (target 1 hour on a draw or closing day, 4 hours otherwise):**
  1. Put the site in maintenance: `php artisan down --render="errors::503"` (the sales switch off in Settings too).
  2. Restore the latest backup to a new database, point `DB_DATABASE` at it, then `php artisan migrate --force`.
  3. `php artisan verity:check`: the draw records' fingerprint chain must pass before anything is drawn.
  4. Check every order paid since the backup against Cashflows (Reports → Reconciliation, or the gateway sync:
     `php artisan orders:sweep`). A paid order missing its tickets is flagged for a person, never refunded
     automatically (Terms 12.10: entries already made are recorded and included in the draw).
  5. `php artisan up`, then buy one ticket as a test player.

## Handover and moving host (SOW 3.4, Terms 15.9, 22)

Within 10 Working Days of the setup fee being paid in full (and again when hosting ends or on request):

1. **Source code and repository access:** add the Client's GitHub user to `Sprouthubuk/CPBE` (or transfer a copy of the
   repository to their organisation). The Verity package (`sprouthub/verity-engine`) is the Foundation, licensed
   under clause 15.2: give their developers a read token, or vendor it into their copy.
2. **Database export:** "Export All Data Now" (Settings), or `php artisan platform:export-data --disk=local` and hand
   over the zip from `storage/app/exports`. For a host move, a full `mysqldump` of the database as well (it keeps the
   ledger triggers and Verity's records intact).
3. **Deployment documentation:** this file, `forge-deploy.sh`, `nginx.conf`, `astro-daemon.conf`, `docs/api.md` and
   `docs/admin-guide.md`.
4. **Brand files:** the original editable files from the brand work (SOW 3.1).
5. **Components list:** `docs/components.md` (Terms Schedule 2), completed before the second payment.
6. **AI pricing assistant:** on a move, the Client creates an Anthropic account and sets their own
   `ANTHROPIC_API_KEY` (Terms 22.3).
7. **Keys that must move unchanged:** `VERITY_SEED_KEY` and `VERITY_OWNER_PEPPER` (from Liam's offline copy, never by
   email), `APP_KEY` (encrypted fields depend on it). Everything else is reissued in the Client's own accounts.
8. Sprout Hub deletes the Client Data from its systems 60 days after hosting ends, once the Client confirms it has its
   export (Terms 22.4); backups age out on their own.

## Scheduled jobs (all from `php artisan schedule:run` every minute)

| Job | When | What |
| --- | --- | --- |
| Verity | every minute | publish, close, draw on the drand beacon, redraws, audit chain checks |
| `orders:sweep` | 5 min | confirm or expire card payments with Cashflows (wallet part given back), re-check late payers |
| `players:housekeeping` | 15 min | limit raises after 24 hours, expired bonus credit and vouchers, birthday and expired loyalty points |
| `platform:memberships` | 15 min | renewals, failed payments pause benefits |
| `platform:reports` | hourly | alerts, scheduled report emails, harm signals |
| `platform:conversion --recover` | 15 min | abandoned checkout reminders (with consent) |
| `platform:conversion --segments` | 04:15 daily | segments to the email and SMS platforms |
| `platform:conversion --ad-spend` | hourly | Meta and Google Ads spend into Costs |
| `platform:end-prize-rules` | every minute | one end prize per person, redraws |
| `platform:meta-events` | every minute | Conversions API events (consent only) |
| `platform:webhooks` | every minute | webhook deliveries (only when the optional API is on) |
| `platform:pricing-assistant` | hourly | AI pricing checks of live competitions |
| `platform:export-data` | 1st, 03:17 UK | monthly full export to the Client's storage |

The queue worker (`astro-daemon.conf`) sends emails and runs the data export and player imports.

## Before delivery for testing (Terms 9.2)

Run the load test against the preview site and give the Client the summary it writes:

```bash
cd frontend
node scripts/load-test.mjs --site https://preview.example.co.uk --slug <a live competition> --users 300 --seconds 180 --out load-test.md
```
