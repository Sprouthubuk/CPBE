# Admin Guide

The admin is at `/admin`. Every admin signs in with a password and an authenticator app code. What you see
depends on your role:

| Role | Can use |
|---|---|
| Admin | Everything, including Settings and the team (admin roles) |
| Manager | Competitions, draws, postal entries, winners, players, orders, ID checks, messages, finance, marketing, content, reports |
| Finance | Orders, withdrawals, finance (disputes, reconciliation, costs), reports |
| Marketing | Promotions and programmes, content, reports |
| Customer support | Players, orders, ID checks, postal entries, contact messages |

Admins and staff can't enter competitions. Every change that matters (credit, holds, roles, refunds, draws,
imports) asks for a reason where it should and is written to the admin log.

## Competitions

**Competitions → New.** Fill in the title, description, picture, price, maximum tickets, opening and closing
times, category, prize value and cash alternative.

- **Limit per player:** leave it empty for no limit.
- **Skill question:** every paid entry needs one. Write the question and the answers, then tick the right answer.
- **Bundles** (draws only): choose the tiers to offer. One of them can be badged "Our Pick".

**Instant wins.** Choose the reveal game, then add the prizes (name, value, type, quantity). For a long list, save
the competition first and use **Import prizes (CSV)**. The file needs the columns:

```
name,value,type,quantity
£500 Cash,500,cash,1
£5 Site Credit,5,site_credit,50
Air Fryer,89.99,physical,2
```

**Publish.** Publishing hands the terms to Verity. From then on, the price, tickets, closing time and prizes are
fixed. Verity also picks which tickets win the instant prizes, so the winning numbers can be shown publicly and
checked.

## Draws

Closed draws appear in **Competitions → Live Draw**.

- **Draw now** asks Verity for the result as soon as the drand round it committed to is out. This is usually within
  a minute of closing. If you don't press it, Verity draws on its own.
- **Open reveal** opens a full-screen page to share on the live stream. Press "Reveal Winner" and the ticket number
  spins and lands on the real winner. If there are several places, press it once for each.

Every draw has a public record at `/verify/{ref}`, and its entry list is at `/entry-lists`.

**Competitions → Winner Photos.** Add a draw winner's photo and a link to the draw video. A photo only appears on
`/winners` once you tick that the winner agreed to it.

## Postal entries

To log envelopes, open **Competitions → Postal Entries**.

- **One at a time:** choose the competition, enter the account email on the entry and the time the envelope was
  received.
- **In bulk:** use **Import envelopes (CSV)** with the columns `email,received_at`. Times are UK time, for example
  `21/11/2026 14:30`.

- **By reference:** players get a reference for each competition on its page (for example `PE7K 3M9Q 2R`) to write
  on their envelope. A CSV with `reference,received_at` (and an optional envelope `id`) matches them without an email.
  The postal entry provider can also send them straight in (needs `POSTAL_PROVIDER_TOKEN`).

- **Your provider's own file:** set its layout up once in **Postal File Formats** (which column holds the reference or
  email, the date and time, its envelope id, the separator and any unusual date format). Then choose it under "File
  layout" when importing. A repeated envelope id is never entered twice.

The exact same file can't be imported twice by mistake: the second time nothing is entered and you're told when it
was first imported. If it really is a new batch, tick "it really is a new batch" and import it again.

Every envelope is recorded as entered or refused, with the reason.

## Players and wallets

On **Players**, a player's menu has these actions:

- Add wallet credit and Remove wallet credit. Both need a reason, and you confirm them by typing the amount again,
  for example `REMOVE 5.00`. You can't remove more than the balance holds.
- Adjust loyalty points.
- Holds.
- Admin roles (admins only).

**ID Checks** and **Prize Claims** handle winner verification and sending out prizes. "Mark sent" appears on a
claim only once the winner's photo ID is approved in ID Checks. If the Terms make a win void (for example the ID
shows the winner is under 18), press **Void** on the claim and give the reason; any cash already paid into their
wallet is taken back separately from Players → Remove from wallet.

## Promotions and programmes

- **Promo Codes:** a fixed amount or a percentage. You can set a minimum spend, a start and expiry date, total uses
  and uses per player.
- **Loyalty Programmes:** points per £1, bonus events, tiers, expiry and rewards. Switch each programme on or off.
- **Membership Tiers:** price, perks (free entries, monthly credit, early access, extra points) and who can join.
  **Members** lists every membership.
- **Referral Schemes:** who can refer, the qualifying action, rewards for both sides, levels, limits and dates.
  Referrals stay off until switched on in Settings.
- **Experiments:** A/B tests and their results.

## Disputes

On **Orders → Log a dispute**, record the reference, amount, reason and respond-by date. **Evidence pack** opens a
printable page with everything about the order. Save it as a PDF from the browser.

## Refunds

On **Orders → Record a refund** (finance area), give the reason. Pay the card part back in Cashflows yourself: this
records it. What it does:

- The order shows as refunded to the player, and its referral and loyalty rewards are reversed.
- Anything paid from the wallet goes back to the balances it came from.
- Its tickets come out of any draw still open. If a draw has closed, or an instant win was already played, the
  tickets stay and the order is flagged so you can decide.
- A refunded top-up takes its money back out of the wallet. Anything already spent is flagged with the amount.
- A membership payment: the membership carries on until you end it under Memberships.

A chargeback marked Lost or Accepted does the same, except the wallet part isn't given back (only the card was).
Reports count refunds on the day they're recorded.

## Reports

- **Business:** company, competitions, finished competitions, customers, marketing, operations, instant wins,
  promotions, programmes, finance and cohorts. Each has Excel, CSV and PDF exports, plus a printable page. Every
  report shows when it was last updated.
  - **Competitions:** live and upcoming, with pace against the saved plan, forecast profit against the plan, and the
    tickets (or the price for the rest) needed to reach your target margin (Settings → AI Pricing Assistant).
  - **Finished:** every competition that closed in the period, with revenue, prizes, fees, other costs, gross
    profit, profit and margin, against its plan and against the average margin of earlier ones. Choose "All time" to
    look back at any competition. The overview shows the best and worst three.
- **Graphs:** every dashboard tab and the Profit Planner show graphs beside the figures (hover a bar or point for its
  exact figure); the printable page and the PDF report include them too.
- **Sales trend for one competition:** on the Overview's Sales Trend, pick a competition to see its own hourly, daily
  or weekly sales. Competitions with a saved plan also show "Plan by now" and "Planned profit" on the Competitions graphs.
- **Profit Planner:** model a competition before launch: break-even, profit at every sell-through, the price for a
  20%, 30% or your own target margin, and the tickets or price for a target profit. Set the expected sell-through,
  then **Save as plan** to the competition so the dashboard can track it. Load a live competition to try a different
  price, prize or promotion (what-if).
- **Reconciliation:** match orders against Cashflows settlements.
- **Cost Entries:** costs the system can't see. Meta and Google Ads spend are imported every hour once their access is
  set up; enter anything else (and costs for one competition) here.
- **Alert Rules** and **Report Schedules:** email alerts and regular reports. Fraud alerts: declined card payments in
  an hour, several accounts from one device, one card used by several accounts.
- **Daily Totals** and **Journal** on Business Reports: daily figures and journal lines to import into accounting
  software.
- **Player Protection** (Players & Money): signs of harm the system has spotted (big spending, many top-ups, many
  cards, back from a break, limit raised or reached). Review each one; put the account on hold if needed.

## Launch Competitions

The first 30 days (SOW 3.2) are in `backend/resources/launch/`. Once the prizes and dates are approved, run
`php artisan platform:launch-plan resources/launch/launch-plan.csv --start=<launch date>` on the server. This creates every
competition as an unpublished draft with its plan saved, and gives each instant win its prizes. `--dry-run` checks the
file first. Add images and wording to each draft, then publish it.

## Competitions: pricing, members and plain information

- **Automatic Pricing & Offers:** rules that change the price, add "buy X get Y free" or hold tickets back, while their
  dates and trigger match (time left, % sold, sales in the last 24 hours). The first matching rule wins. The maximum
  tickets never change after publishing.
- **Skill question:** switch it on per competition; it's off unless you do.
- **Members only / member discount:** set on the competition and the membership tier. Postal entry stays open to all.
- **How to watch / How winners are announced / Live stream link:** shown "At A Glance" on the page, with a "Watch The
  Draw Live" button; empty uses the defaults in Settings. Once drawn, the winners and the draw record show on the page.
- **Show % sold / Show ticket limit:** switch either off on a competition and players no longer see it (the number left
  goes too, since it would give the limit away). Everything still shows in the admin.
- **Watch on this page:** paste the embed link from Restream, YouTube or Facebook (or set a default in Settings) and
  the competition page shows the stream in a player that only starts when the visitor presses play. With a
  multistream service such as Restream, one broadcast goes to Facebook, TikTok and the website at once.
- **Every change is logged:** saving a competition records who changed which fields, from what to what, and when
  (Audit Log), live competitions included.
- **Donations:** name the cause and set any of a fixed amount, an amount per ticket sold, milestones (an extra amount
  at a number of tickets sold) and a target. Choose what players see: the donation, the target, the progress bar and
  the milestones. Donations count as a cost everywhere in the reports: profit so far and forecast, break-even, tickets
  for the target margin, each sell-through, the finished review and the Profit Planner (loading a competition brings
  its donation with it).
- **Pricing Assistant** (Competitions): Claude checks live competitions (every hour by default) and suggests one change
  to the price, bonus tickets or bundles, with the reason and the expected effect on profit. You can also ask about any
  competition. **Approve** puts it live as a pricing rule at the top of the competition's rules (you choose the offer
  name players see); **Reject** changes nothing. Only competition figures are sent, never anything about a player.

## Support & Complaints

Every message from the contact form gets a reference (shown to the player and emailed to them) and lands in
**Support & Complaints** as a question or a complaint, with any order number. New and in-progress messages show first.
Add internal notes (players never see them), change the status (New, In progress, Resolved, Closed) and send a
response, which is emailed to the player and kept with the date and who sent it. Every step is in the audit trail.

## Staff access

On a player marked as staff, **Admin access** sets the role and, with "Choose exactly what they can see", each area
of the admin on its own. Leave out Players and money to show the reports as figures only, without names or emails.
For figures only, leave out "Players and who they are", Marketing and the areas marked "personal by nature":
reports, orders, disputes, memberships, loyalty and referrals then show "Player N" instead of names or emails, the
orders export has no emails, and customer segments can't be exported.
**Staff Logins** (Team) lists every admin and staff login and logout with the time and address. A session that simply times out has no logout line;
the next login shows when they came back.

## Seasonal design

Settings → Seasonal Design: pick Christmas, Black Friday or your own colour, add a banner line (and optional link or
picture from the seasonal folder) and an end date. The site changes straight away and goes back to normal on the end
date by itself.

## Settings

Admins only.

- The sales switch (off until launch).
- The announcement bar. The message can link only to a page on this site.
- Social links.
- Meta, Google and Weglot IDs.
- Payment fees, revenue target and promotional budget.
- Feature switches.
- Player protection (Voluntary Code): the monthly credit card cap (at most £250) and the harm thresholds.
- Data Export: a full copy of the database goes to your own storage on the 1st of each month; **Export All Data Now**
  sends one at once.
- **AI Pricing Assistant:** automatic checks on or off, how often, and the target margin used across the reports.
- **API Tokens** and **Webhooks** (Site, an optional extra: switched on in Settings → API & Webhooks once bought): give your own tools read access to competitions, orders, players, postal
  entries and daily totals, and send them events as they happen (see `docs/api.md`). A token is shown once.
