# Scope map: final SOW and Terms (9 December 2026) → code

The signed Statement of Work (RaffleLabs Bespoke Package, Sprout Hub Limited for Hamid Reza Mousavizadeh, dated
9 December 2026, replacing the 1 December version) lists the deliverables in sections 2 and 3; the Terms of the same
date set the legal and commercial basis. The Record of Agreed Points (9 December 2026) shows where each of the Client's
amendments landed, including the points added on 9 December (marked "9 Dec" below). This file
maps every deliverable to where it lives. Anything not here is a change request (SOW 8.1, Terms 10.1).

Status: **Built** = done and covered by tests · **Needs Liam/Client** = waiting on an input, account or decision ·
**Not code** = a design, document or service deliverable outside the repo · **Optional extra** = priced in SOW 4,
built but switched off until bought.

## 2. Platform (each heading 2.1–2.21 is a "Feature" for the free change after Acceptance, SOW 8.2)

| SOW | Item | Where | Status |
|---|---|---|---|
| 2.1 | Bespoke design, all page designs, 2 revision rounds, no RaffleLabs/Sprout Hub branding (Terms 24.1) | Every page exists (`frontend/src/pages`) in a temporary neutral look (`src/styles.css`). "Brand Name" and "LOGO TBC" are placeholders; `no-old-brand.test.ts` | Needs Liam/Client (brand and design) |
| 2.1 | Easy for little computer experience or limited English; open competitions found and entered in a few steps; short checkout | Mobile-first pages, `journey.test.ts`, `mobile-audit.test.ts` | Built |
| 2.1 | Each competition shows how to enter, price, when the draw is, how to watch, how the winner is announced | `[slug].astro` "At A Glance" (`watch_info`, `stream_url`, `announce_info`) | Built |
| 2.1 | Seasonal designs (Christmas, Black Friday, a custom theme) set from the admin without a developer (9 Dec) | Settings → Seasonal Design (`Settings::season`, `/api/site` `season`, `SeasonBar.astro`, `data-season`); ends on its own at the chosen date | Built |
| 2.2 | Create, edit, schedule, close competitions; title, description, images, prize value, cash alternative, price, max tickets, max per player, dates, category | Admin → Competitions (`CompetitionResource`; category = tags) | Built |
| 2.2 | Optional skill question, off unless switched on | `competitions.skill_enabled` | Built |
| 2.2 | Countdowns, sold, remaining, % bars | Cards and competition pages | Built |
| 2.2 | Show or hide the % sold and the ticket limit on each competition (9 Dec) | `competitions.show_sold_percent`, `show_ticket_limit`; hidden values are never sent (`CompetitionPresenter`) | Built |
| 2.2 | Bundles per competition | `App\Services\Bundles`, Admin → Bundle Tiers | Built |
| 2.2 | Category filters; sort by ending soon, newest, price | `/competitions` | Built |
| 2.2 | Rule locking (prize, max tickets, closing date, draw method); price and offer changes still possible from the admin or offer rules, all in the audit trail | `Competition::LOCKED_WHEN_PUBLISHED`; price changes as price rules (`CompetitionPriceRule`, logged) | Built |
| 2.3 | Multi-competition basket, checkout, confirmation pages and emails | `Orders`, `/basket`, `/checkout`, `OrderConfirmed` | Built |
| 2.3 | Apple Pay and Google Pay where the provider enables them | Cashflows hosted payment page | Needs Liam (Cashflows to enable; check with the debit-only rule, amendment 11) |
| 2.3 | Discount codes: fixed or %, total and per-player limits, expiry, minimum spend | `PromoCode`, `Pricing::promo` | Built |
| 2.3 | Site credit, fully or partly | `Wallet::spendForOrder` | Built |
| 2.3 | Automatic ticket numbers, no overselling | Verity inside the payment-confirm transaction | Built |
| 2.4 | Live draw console with animated reveal | Admin → Live Draw | Built |
| 2.4 | Draw time and live stream on each competition page; winner shown straight after the draw | `stream_url` (or Settings default) as "Watch The Draw Live" (a link, never an embed); `drawResult` on the competition page; `/winners` | Built |
| 2.4 | Watch the draw live on the website as well as Facebook and TikTok (multistream, 9 Dec) | `competitions.stream_embed_url` (or Settings default), players from Restream, YouTube or Facebook only (`CompetitionPresenter::STREAM_PLAYERS`); click-to-play (`LiveStream.astro`), so nothing loads until pressed | Built; the multistream subscription (e.g. Restream) is the Client's |
| 2.4 | Automatic draws | `verity:process-due` | Built |
| 2.4 | Draw record (entries, winning ticket, date/time), exportable for independent checking | `/verify/{ref}` with "Download the draw record" (JSON); `/entry-lists` | Built |
| 2.5 | Instant wins on any competition; winning tickets set in advance or uploaded by CSV | Verity fixes them at publish; "Import prizes (CSV)" (see note 1) | Built |
| 2.5 | Cash, site credit, physical prizes | Prize `type` | Built |
| 2.5 | Six reveal games (Bingo Card, Coin Drop, Scratch Card, Slots, Wheel Spin, Gems), chosen per competition | `src/games/` (12 in all) | Built (classic look until the design) |
| 2.5 | Awarded and remaining, public and in admin | Competition page, winning numbers, Business Reports | Built |
| 2.6 | Wallet in account and header; credit from instant wins, loyalty, referrals, subscriptions, admin; spent at checkout; full history; admin add/remove with reason | `Wallet`, `/account/wallet`, Players actions | Built |
| 2.7 | Free postal route on every competition, explained before purchase, same chance | `PostalBox`, `/free-entry`, top bar, cards, basket, checkout, footer | Built |
| 2.7 | Unique reference to write on the entry; automatic matching from the provider's file, in the provider's format | `PostalReference`, `Postal::importCsv`; Admin → Postal File Formats saves any provider's layout (columns, separator, date format) with no code change | Built; set up the chosen provider's format once |
| 2.7 | Admin intake page | Admin → Postal Entries | Built |
| 2.7 | Postal entries count towards the maximum | Verity shares the ticket pool | Built |
| — | A live connection to a provider's systems (SOW 4: out of scope) | `/api/webhooks/postal` exists but answers 404 unless `POSTAL_PROVIDER_TOKEN` is set | Out of scope: leave unset unless quoted |
| 2.8 | Daily, weekly, monthly limits, cool-off, self-exclusion; enforced at checkout | `PlayCheck`, `/account/safer-play` | Built |
| 2.8 | Date of birth and 18+ at sign-up; under-18 winners void | Registration; ID Checks; Prize Claims → Void (logged); withdrawals need approved ID | Built |
| 2.9 | Winners upload photo ID; admin approves/rejects with a note; fulfilment tracked | `/account/verify-id`, ID Checks, Prize Claims ("Mark sent" only after the ID is approved) | Built |
| 2.9 | Public winners page: photo, first name and initial, prize, draw date | `/winners`, Winner Photos (photo only with consent) | Built |
| 2.10 | Accounts: sign up, log in, reset; tickets, orders, wallet, loyalty, referrals, memberships, postal reference, safer play, details | `/account/*` | Built |
| 2.11 | Loyalty programmes: points per £1, bonus events (sign-up, birthday, competition), tiers, expiry, rewards (credit, free/bonus entries, custom), basket estimate, admin adjust, reporting | `App\Services\Loyalty`, Admin → Loyalty | Built |
| 2.12 | Memberships and subscriptions: tiers, prices, periods, eligibility; benefits (entries, ticket discount, credit, early/exclusive access, extra points); recurring billing; join, upgrade, downgrade, cancel; failed renewals pause benefits; admin | `App\Services\Memberships`, `MembershipTier.ticket_discount_pct`, `members_only_tier_ids` | Built (live recurring billing tested once Cashflows is live) |
| 2.13 | Referral codes and links; schemes (who, qualifying action, rewards, limits, dates); members; reversal on refund/chargeback; multi-level | `App\Services\Referrals`, Admin → Referral Schemes | Built (off by default: `feature_referrals`) |
| 2.14 | Master dashboard, drill-down, role-based access, mobile, real-time platform data, last-updated time on every report | Business Dashboard (`wire:poll.60s`), report pages' "Last updated", `App\Support\Roles` | Built |
| 2.14 | Actual vs forecast; costs not yet recorded identified | "Missing costs" box; actual/estimated/forecast on Costs | Built |
| 2.14 | Company: sales by period, gross and net revenue, VAT, discounts, refunds, entries by type, each cost, gross profit, profit, margin, targets and previous periods | `Reports::company` | Built |
| 2.14 | Competitions: live and upcoming, remaining, % sold, revenue per ticket, speed, forecast sell-through and date, break-even, profit, 30–100% scenarios, at risk, best and worst | Competitions tab, At Risk, Best and Worst Performers | Built |
| 2.14 | Customers: new, active, repeat, inactive, AOV, LTV, retention, repeat rate | Customers tab | Built |
| 2.14 | Marketing: spend, ROAS, cost per new customer, conversion, revenue and profit by channel, from Meta and Google plus manual spend | Marketing tab; Meta and Google Ads spend imported hourly (`platform:conversion --ad-spend`) | Built; Needs Liam (Meta and Google Ads API access) |
| 2.14 | Operations: failed payments, pending orders, verifications waiting, prize fulfilment, instant wins awarded/remaining, system errors, urgent tasks, unusual activity | Operations tab, "Needs Someone Now" | Built |
| 2.14 | Before: profit planner (prize, cash alternative, guaranteed prizes, price, max tickets, bundles, promos, discounts, marketing, VAT, fees; break-even; profit by sell-through; losses; tickets and price for a target profit or margin incl. 20% and 30%; side by side) | Profit Planner (`ProfitPlanner::model`: `priceFor`, `forTargetMargin`, `forTargetProfit`) | Built |
| 2.14 | During: against the plan, hourly/daily/weekly trends, forecast sell-out and revenue, what-if, tickets and price for the target | "Save as plan"; Competitions tab "Pace vs plan", "Forecast vs plan", "For target margin"; load a live competition into the planner for what-if | Built |
| 2.14 | After: each finished competition's revenue, each cost, gross profit and margin against the plan and previous competitions; any earlier competition reviewable | "Finished" tab (`Reports::finished`), Excel and PDF | Built |
| 2.14 | Detailed: promotions and bundles; instant wins by game; customers (frequency, high-value, inactivity, preferred categories, referrals, cohorts, segments to email/SMS); programmes; finance (reconciliation, refunds, chargebacks, wallets, fulfilment); entries by type without double counting | Detailed Reports and Customers tabs, Reconciliation | Built |
| 2.14 | Graphs as well as figures in the dashboards and in the before/during/after analysis (9 Dec) | `<x-report-chart>` (server-drawn SVG, also in the PDF): sales trend (all, or one competition: hourly/daily/weekly), period against previous, costs, sold vs forecast vs plan by now, profit vs forecast vs planned, profit at each sell-through, finished revenue/costs/profit and margin, customer frequency and lapse, Profit Planner | Built |
| 2.14 | Alerts (break-even risk, at risk, underperforming, marketing cost, promo budget, unusual activity, repeated failed payments) | Alert Rules (`AlertRule::KINDS`) | Built |
| 2.14 | Excel, CSV and PDF exports incl. order level; scheduled reports by email; daily totals for accounting software | Export buttons (real PDFs via DomPDF), Report Schedules, Daily Totals and Journal | Built |
| 2.15 | Disputes and printable evidence pack (incl. skill answer) | Admin → Disputes, `/admin/evidence/{order}` | Built |
| 2.16 | Secure admin, admin and staff roles; manage everything listed incl. offer rules and pricing recommendations; full audit trail; announcement bar and featured | Filament `/admin` with 2FA and roles; `admin_actions` | Built |
| 2.16 | Per-person staff permissions (including figures only, without player details) and a log of each staff login and logout (9 Dec) | Players → Admin access (`users.admin_permissions`, `Roles::can`); without the players area every list, widget and export shows "Player N" (`App\Filament\Support\Person`); Team → Staff Logins (`staff_logins`) | Built |
| 2.2, 2.16 | Every change to a competition in the audit trail, live ones included | `EditCompetition::logChanges` (`competition.changed`, each field before and after) | Built |
| 2.16 | Refunds recorded in the admin and processed through the payment provider | Orders → Record a refund (`Orders::recordRefund`: wallet part back, tickets withdrawn from open draws through Verity, top-ups taken back out of the wallet, rewards reversed, logged); chargebacks lost use the same path | Built |
| 2.17 | Language switcher on every page incl. checkout, accounts, games and messages; English official | Weglot (`Layout.astro`), personal details kept out; footer note; Terms 18.5 and Website Terms 5.1 | Built; Needs Liam (Weglot key) |
| 2.18 | Upsells, one-click repeat, abandoned checkout recovery (with consent), recommendations, A/B tests, revenue and profit per tool | `App\Services\Conversion`, Experiments | Built |
| 2.19 | Automated offer rules by date/time or tickets sold; change or switch off any time; every change in the audit trail | `CompetitionPriceRule`, `PriceRules` | Built |
| 2.19 | AI pricing assistant (Claude): recommendations for price, bundles and offers with reason and expected profit effect; scheduled checks (up to hourly) and on request; approved before going live; competition figures only, no personal data | `App\Services\PricingAssistant`, Competitions → Pricing Assistant, `platform:pricing-assistant`, Settings → AI Pricing Assistant | Built; Needs Liam (`ANTHROPIC_API_KEY`) |
| 2.20 | Donations per competition: cause, fixed amount, amount per ticket, milestones, target; each shown or hidden; counted as a cost in profit (9 Dec) | `App\Services\Donations`, competition → Donations, `DonationPanel.astro`; Reports subtract donations from profit and forecasts | Built |
| 2.21 | Contact and complaints: reference, status, internal notes, response, dates, email confirmation (9 Dec) | `ContactMessage` (reference, kind, status), `App\Services\Support`, Admin → Support & Complaints, `ContactReceived` / `ContactReplied` emails | Built |

## 3. Brand, launch, integrations, training

| SOW | Item | Status |
|---|---|---|
| 3.1 | Logo (3 concepts, 2 rounds), palette, type, guidelines, social images, files | Not code (design work) |
| 3.2 | Launch strategy, 30-day calendar, first 30 days of competitions loaded | Draft strategy (Docs: "Launch Strategy and First 30 Days"); `backend/resources/launch/` (22 competitions, instant prize tables), loaded as drafts by `platform:launch-plan --start=<date>` | Built; Needs the Client's approval of prizes and dates |
| 3.3 | Cashflows application, connection and testing | Built (`CashflowsGateway`); draft business plan (Docs: "Business Plan for the Payment Provider Application"); Needs the company details, then the application |
| 3.3 | Transactional email with sender and domain verification | Built; Needs Liam (service and DNS) |
| 3.3 | Email marketing: players, consent, segments and purchase activity synced | Built (`MarketingSync`); Needs the Client's choice |
| 3.3 | SMS marketing with consent and opt-out | Built; Needs the Client's provider |
| 3.3 | Meta Pixel, Conversions API, ad spend; RMG application | Built; application pack drafted (Docs: "Meta Online Gambling and Games Authorisation Pack"); needs the company, the live site and a solicitor's letter |
| 3.3 | Google Analytics, Tag Manager (Client's own access), Search Console, Ads conversions and spend | Built (`src/lib/google.ts`; spend via the Google Ads API) |
| 3.3 | Language switcher, AI pricing assistant, postal entry file import | See 2.17, 2.19, 2.7 |
| 3.3 / 4 | API with webhooks: **optional extra at £1,500** | Built (amendments work) but **off by default**: Settings → API & Webhooks (`feature_platform_api`) | Optional extra |
| 3.3 | Other direct integrations (CRM, support, accounting tools) | Quoted under change control |
| 3.4 | Training, admin guide, source, database export, deployment docs | `docs/admin-guide.md`; training plan (Docs: "Admin Training Session Plan"); `deploy/README.md` (setup, backups, restore, handover, moving host) |
| 3.5 | Templates: competition T&Cs, free postal entry terms, website terms of use, privacy, cookie, responsible-play policy | `backend/resources/legal/` (terms, free-entry, website-terms, privacy, cookies, player-protection = Responsible Play Policy, complaints) | Drafts; Needs the Client's approval |
| 3.6 | Introductions | Not code |

## 10. Hosting items that touch the code

| Item | Where | Status |
|---|---|---|
| Daily backups kept 30 days | Forge / host | Needs Liam |
| Monthly full database export to the Client's storage, and on request (10.2, Terms 12.6) | `DataExport`, `platform:export-data`, Settings → Data Export | Built; Needs the Client's bucket |
| AI running costs under normal use (scheduled checks up to hourly per live competition) | `pricing_assistant_every_hours` (default 1) | Built |
| Restore targets, entries recorded and drawn after an outage (Terms 12.10) | Verity records every entry in the payment transaction | Built |

## Terms items that touch the code

| Terms | Item | Status |
|---|---|---|
| 9.2 | Sprout Hub's own testing of the main journeys, plus a load test at draw close with a written summary | Test suites; `frontend/scripts/load-test.mjs` writes the summary. Run it on the preview before delivery |
| 15.3 / Schedule 2 | Components list before the second payment | Draft: `docs/components.md` |
| 16 / Schedule 1 | Sub-processors listed before Launch | Draft: `docs/sub-processors.md` |
| 17.1 | Built to follow the prize draw Voluntary Code | Amendment 11 work (`CardRules`, limits prompt, `HarmSignals`, guard), Responsible Play Policy |
| 24.1 | No RaffleLabs or Sprout Hub branding on the public site | `no-old-brand.test.ts`; no supplier names in `frontend/src` |

## Notes

1. **Instant-win CSV.** "Set in advance or uploaded by CSV": Verity sets winning tickets in advance from a committed
   seed and publishes them, which is what makes the draw provable. A CSV naming ticket numbers would mean we chose
   the winners, so the CSV imports the prize table instead. Agree this reading with the Client.
2. **Postal CSV format.** Without a saved format: `email,received_at`, or `reference,received_at[,id]`. Once the
   Client picks a provider, save its layout once in Admin → Postal File Formats; no code change is needed.
3. **Early access** (memberships) applies to competitions published after a tier with early access exists, because
   Verity's opening time is fixed at publish.
4. **Maximum tickets** never change after publish (rule locking, SOW 2.2); staged release in the offer rules holds
   tickets back instead.
