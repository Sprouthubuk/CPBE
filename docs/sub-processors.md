# Sub-processors (Terms Schedule 1) — DRAFT

Terms Schedule 1: Sprout Hub lists its sub-processors and their locations **before Launch**, and gives the Client 30
days' notice of any change (clause 16.3e). Services the Client contracts with directly are the Client's own processors.

| Sub-processor | What it does with personal data | Location | Status |
|---|---|---|---|
| Hosting and database provider (via Laravel Forge) | Stores and runs the Platform and its database | TBC (Liam: provider and region) | To confirm |
| Backup storage | Daily backups, kept 30 days | TBC | To confirm |
| Transactional email service (Resend, or the service chosen) | Sends account, order, draw and winner emails | TBC (Resend: check the EU region) | To confirm |
| Weglot (translation tool, SOW 2.17) | Receives the text of pages a visitor asks to translate. Names, email addresses and balances are marked so they are not sent | France / EU | Listed in the draft privacy policy |
| Sentry (error monitoring) | Error reports; set to send no personal data | TBC | To confirm the setting and region |

**Not a sub-processor:** Anthropic (AI pricing assistant). Only competition-level figures are sent, never player
personal data (Schedule 1, SOW 2.19; enforced by `PricingAssistant::FIGURE_KEYS` and `PricingAssistantTest`).

**The Client's own processors** (contracted by the Client): Cashflows, the email and SMS marketing platforms, Meta,
Google, the postal entry provider, and the storage the monthly export goes to.
