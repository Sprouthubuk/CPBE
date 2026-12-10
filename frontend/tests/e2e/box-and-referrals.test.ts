import { afterAll, beforeAll, describe, expect, it } from "vitest";
import { Browser, startSite, text, type Site } from "./harness";

let site: Site;
beforeAll(async () => { site = await startSite(); }, 60000);
afterAll(async () => { await site?.stop(); });

const uniq = () => `p${Date.now()}${Math.floor(Math.random() * 1e6)}@example.com`;
const COUNT_KEYS = ["maxTickets", "ticketsSold", "ticketsLeft", "remaining", "maxPerPerson", "maxEntries"];

describe("Vault Case", () => {
  it("the home page, the box page and draw pages show it while it's on", async () => {
    const b = new Browser(site.origin);
    expect((await b.page("/")).html).toContain('data-testid="vault-case"');
    const page = await b.page("/vault-case");
    expect(page.res.status).toBe(200);
    expect(text(page.html)).toContain("Vault Case");
    expect((await b.page("/competitions/tungsten-darts-set")).html).toContain('data-testid="gb-link"');
    // Not on instant wins: boxes are live draws only.
    expect((await b.page("/competitions/checkout-slots")).html).not.toContain('data-testid="gb-link"');
  });

  it("a box is never over budget, carries no ticket counts, and its bonus shows in the basket", async () => {
    const b = new Browser(site.origin);
    const r = await b.api("/api/vault-case", { budgetPence: 2000, mode: "surprise" });
    expect(r.status).toBe(201);
    expect(r.body.totalPence).toBeLessThanOrEqual(2000);
    expect(r.body.totalPence + r.body.unusedPence).toBe(2000);
    for (const k of COUNT_KEYS) expect(JSON.stringify(r.body)).not.toContain(k);
    expect((await b.api(`/api/vault-case/${r.body.id}/added`, {})).status).toBe(200);
    const priced = await b.api("/api/basket/price", { lines: r.body.basketLines });
    expect(priced.body.totalPence).toBe(r.body.totalPence);
    expect(priced.body.ticketCount).toBe(r.body.tickets);
    expect(priced.body.lines.filter((l: any) => l.bonusQuantity > 0).every((l: any) => l.source === "vault_case")).toBe(true);
    // Shaking again releases the old box.
    const again = await b.api("/api/vault-case", { budgetPence: 2000, mode: "big", replaces: r.body.id });
    expect(again.status).toBe(201);
  });

  it("refuses a budget outside the limits", async () => {
    const b = new Browser(site.origin);
    expect((await b.api("/api/vault-case", { budgetPence: 250, mode: "surprise" })).status).toBe(422);
    expect((await b.api("/api/vault-case", { budgetPence: 2000, mode: "cheapest" })).status).toBe(422);
  });
});

describe("Refer a Friend", () => {
  it("a share link fills in the join page with who invited you, and both sides get a voucher to use", async () => {
    const a = new Browser(site.origin);
    expect((await a.api("/api/auth/register", { firstName: "Alex", lastName: "Ref", email: uniq(), password: "correct-horse", dateOfBirth: "1990-05-05" })).status).toBe(201);
    const page = await a.page("/account/refer");
    expect(page.res.status).toBe(200);
    const mine = (await a.api("/api/me/referrals")).body;
    expect(mine.link).toContain(`/r/${mine.code}`);

    const f = new Browser(site.origin);
    const share = await f.get(`/r/${mine.code}`);
    expect(share.status).toBe(302);
    expect(share.headers.get("location")).toBe(`/join?ref=${mine.code}`);
    const join = await f.page(`/join?ref=${mine.code}`);
    expect(join.html).toContain('data-testid="invite-banner"');
    expect(text(join.html)).toContain("Alex invited you");
    // The terms the banner links to exist while Refer a Friend is on (full-coverage audit: they were a 404).
    const terms = await f.page("/legal/referral-terms");
    expect(terms.res.status).toBe(200);
    expect(text(join.html)).toContain("you get 3 free tickets");
    expect((await f.api("/api/auth/register", { firstName: "Fran", lastName: "Friend", email: uniq(), password: "correct-horse", dateOfBirth: "1991-05-05", referralCode: mine.code, deviceId: "dev-test-1" })).status).toBe(201);

    const v = (await a.api("/api/me/referrals")).body.vouchers[0];
    expect(v.status).toBe("available");
    const draws = await a.api(`/api/me/vouchers/${v.id}/draws`);
    // The draw picker lists competition summaries, which show the entry cap and entries left (owner, 22 Nov 2026);
    // per-person limits never.
    for (const k of ["maxPerPerson", "maxEntries", "ticketsSold"]) expect(JSON.stringify(draws.body)).not.toContain(k);
    const used = await a.api(`/api/me/vouchers/${v.id}/redeem`, { competitionId: "c-ninja" });
    expect(used.status).toBe(201);
    expect((await a.api(`/api/me/vouchers/${v.id}/redeem`, { competitionId: "c-ninja" })).status).toBe(422);
  });

  it("an unknown code is ignored on the join page", async () => {
    const b = new Browser(site.origin);
    const join = await b.page("/join?ref=NOTACODE");
    expect(join.res.status).toBe(200);
    expect(join.html).not.toContain('data-testid="invite-banner"');
  });
});
