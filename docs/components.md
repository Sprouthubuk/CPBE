# Components list (Terms Schedule 2) — DRAFT

Terms clause 15.3: Sprout Hub completes this list **before the second payment is due**, naming the Foundation and
the main third-party components and their licences. Anything not listed here as the Foundation or a third-party
component was created specifically for the Platform and belongs to the Client once the setup fee is paid (15.1, 15.4).

Generated from `backend/composer.json` / `composer.lock` and `frontend/package.json` / `package-lock.json` on
2 December 2026. Re-run before the second payment so the versions match what is handed over (see the end of this file).

## Foundation (Sprout Hub Limited or its licensors; Client's permanent licence under clause 15.2)

| Component | What it is | Owner and licence | Client's rights |
|---|---|---|---|
| Verity draw engine (`sprouthub/verity-engine`, v3.1.0) | Fixes, allocates and draws results; public verification records; the `/verify` checker script | Sprout Hub Limited, proprietary | Permanent licence under clause 15.2 |
| RaffleLabs platform foundation | The base competition engine this build was customised from: wallet and ledger, orders and checkout, play checks, reveal game shell, admin structure | Sprout Hub Limited | Permanent licence under clause 15.2 |

**To confirm with Liam:** exactly which folders count as the Foundation. Everything in this repository that isn't the
Verity package or listed above is treated as created for the Client (clause 15.4), so list any other reused parts here.

## Main third-party components

| Component | Version | Licence | Used for |
|---|---|---|---|
| Laravel (`laravel/framework`) | v12.72.0 | MIT | Back end |
| Laravel Sanctum | v4.4.0 | MIT | Sign-in sessions for the website |
| Laravel Tinker | v2.11.1 | MIT | Server console |
| Filament | v4.17.4 | MIT | Admin |
| Laravel DomPDF (`barryvdh/laravel-dompdf`, with `dompdf/dompdf`) | v3.1.2 | MIT (dompdf: LGPL-2.1) | PDF exports |
| Flysystem S3 adapter | 3.35.3 | MIT | Monthly export to the Client's storage |
| Resend PHP | v1.18.0 | MIT | Transactional email |
| Sentry for Laravel | 4.30.0 | MIT | Error monitoring |
| BaconQrCode | v3.1.1 | BSD-2-Clause | Two-factor sign-in QR codes |
| Astro (with `@astrojs/node`, `@astrojs/react`) | 7.4.12 | MIT | Website |
| React, React DOM | 18.3.1 | MIT | Interactive parts of the website and the reveal games |
| GSAP | 3.15.1 | GreenSock Standard "no charge" licence | Reveal game animation |
| Howler | 2.2.4 | MIT | Reveal game sound |
| PixiJS | 8.23.0 | MIT | Listed in `package.json` (check it is still used before handover) |
| Barlow, Barlow Condensed, JetBrains Mono fonts | — | SIL Open Font Licence 1.1 (`frontend/public/fonts/OFL-*.txt`) | Typography |

Each licence above allows the Client to use, change and move the component with the Platform (clause 15.3). The
packages these depend on are listed with their licences in the two lock files, which are handed over with the code.

## Services (not components; accounts in the Client's name, Terms clause 5.11)

Cashflows, the transactional email service, the email and SMS marketing platforms, Meta, Google, Weglot and Anthropic
are services, not components. The Platform only connects to them.

## Regenerating

```bash
cd backend && composer licenses --no-dev
cd ../frontend && npx license-checker --production --summary
```
