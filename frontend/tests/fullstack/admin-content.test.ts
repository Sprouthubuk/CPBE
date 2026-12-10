import { afterAll, beforeAll, describe, expect, it } from "vitest";
import { Browser, startSite, text, type Site } from "../e2e/harness";

// Admin-set content reaching the real site (SOW 2.16 announcement bar, 2.9 winner photos).
let site: Site;
beforeAll(async () => {
  site = await startSite("laravel", { tinker: "App\\Models\\Setting::put('announcement_text', 'Double Draw Sunday'); App\\Models\\Setting::put('announcement_link', '/competitions'); App\\Models\\Setting::put('weglot_api_key', 'wg_abcdefghij1234');" });
}, 120000);
afterAll(async () => { await site?.stop(); });

describe("Admin content on the real site", () => {
  it("the top bar shows the admin's announcement beside the free postal route", async () => {
    const { html } = await new Browser(site.origin).page("/");
    expect(html).toMatch(/<a href="\/competitions" data-testid="announcement">Double Draw Sunday<\/a>/);
    expect(text(html)).toContain("Free postal entry on every comp");
  });

  it("Weglot (a third party that gets the page's text) loads only when the visitor asks, on every page, never with personal details", async () => {
    const { html } = await new Browser(site.origin).page("/");
    expect(html).not.toMatch(/<script[^>]+src="https:\/\/cdn\.weglot\.com/);
    expect(html).toMatch(/data-weglot-ok="1"/);
    expect(html).toMatch(/data-translate hidden>Translate This Site</);
    const login = await new Browser(site.origin).page("/login?next=/account");
    expect(login.html).toMatch(/data-weglot-ok="1"/);
    const b = new Browser(site.origin);
    expect((await b.api("/api/auth/login", { email: "player@example.com", password: "password123" })).status).toBe(200);
    // Amendment 9: translation on every page, including the account and checkout, with names and balances kept out.
    for (const p of ["/account", "/account/wallet", "/checkout"]) {
      const r = await b.page(p);
      expect(r.res.status, p).toBe(200);
      expect(r.html, p).toMatch(/data-weglot-ok="1"/);
      expect(r.html, p).not.toMatch(/<script[^>]+src="https:\/\/cdn\.weglot\.com/);
      if (p.startsWith("/account")) expect(r.html, p).toMatch(/<span data-wallet data-wg-notranslate translate="no">/);
    }
    const acc = (await b.page("/account")).html;
    expect(acc).toMatch(/data-wg-notranslate translate="no">[^<]+<\/span><\/h1>/);
    // Full-coverage audit: every balance and money figure about the player is kept out, not only the header's.
    expect(acc).toMatch(/data-testid="wallet-total"[^>]*data-wg-notranslate/);
    expect(acc).toMatch(/data-testid="total-won"[^>]*data-wg-notranslate/);
    const wal = (await b.page("/account/wallet")).html;
    expect(wal).toMatch(/data-testid="wallet-split"[^>]*data-wg-notranslate/);
    expect(wal).toMatch(/data-testid="wallet-activity-amount"[^>]*data-wg-notranslate/);
    // A page whose address carries an email or a live token (the password reset link) never starts Weglot, and the
    // email it shows is kept out too.
    const reset = await new Browser(site.origin).page("/reset-password?token=abc&email=pat%40example.com");
    expect(reset.html).toMatch(/(token\|email\|signature)/);
    expect(reset.html).toMatch(/data-wg-notranslate translate="no">pat@example.com</);
  });

  it("the winners page works with no winners yet and invents none", async () => {
    const { res, html } = await new Browser(site.origin).page("/winners");
    expect(res.status).toBe(200);
    expect(text(html)).toContain("coming soon");
  });
  it("logging out still signs this browser out when the server refuses it (an old security token, a tab left open)", async () => {
    // Overnight review: a refused logout (419) left the session in the browser, so "Log Out" on a shared computer did nothing.
    const b = new Browser(site.origin);
    await b.api("/api/auth/login", { email: "player@example.com", password: "password123" });
    b.jar.set("XSRF-TOKEN", "stale"); // Laravel refuses it (419)
    const res = await fetch(site.origin + "/logout", { method: "POST", headers: { Cookie: b.cookie(), Origin: site.origin, "Content-Type": "application/x-www-form-urlencoded" }, redirect: "manual" });
    expect(res.status).toBe(303);
    (b as unknown as { store: (r: Response) => void }).store(res);
    expect([...b.jar.keys()].some((k) => k.endsWith("_session")), "the session cookie is gone from this browser").toBe(false);
    expect((await b.get("/account")).status).toBe(302);
  });
});
