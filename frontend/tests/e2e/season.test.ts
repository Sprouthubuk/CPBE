import { afterAll, describe, expect, it } from "vitest";
import { Browser, startSite, text, type Site } from "./harness";

// SOW 2.1 (9 Dec 2026): a seasonal look switched on and off from the admin (here, by the mock's MOCK_SEASON).
const sites: Site[] = [];
afterAll(async () => { for (const s of sites) await s.stop(); });

describe("seasonal designs", () => {
  it("Christmas: a banner in its colour, linking where the admin chose, on every page", async () => {
    const site = await startSite("mock", { season: "christmas" });
    sites.push(site);
    const b = new Browser(site.origin);
    for (const path of ["/", "/competitions", "/competitions/pro-dartboard-bundle", "/basket"]) {
      const html = (await b.page(path)).html;
      expect(html).toContain('data-season="christmas"');
      expect(html).toMatch(/<a[^>]*class="season-bar season-christmas"[^>]*href="\/competitions"/);
      expect(text(html)).toContain("Christmas Competitions Are Live");
    }
  }, 60_000);

  it("Black Friday: dark text on its light gold, no link when none is set", async () => {
    const site = await startSite("mock", { season: "black_friday" });
    sites.push(site);
    const html = (await new Browser(site.origin).page("/")).html;
    expect(html).toContain("--season-ink:#07090A");
    expect(html).toMatch(/<div[^>]*class="season-bar season-black_friday"/);
    expect(text(html)).toContain("Black Friday Offers Are On");
  }, 60_000);

  it("off: nothing seasonal at all", async () => {
    const site = await startSite("mock");
    sites.push(site);
    const html = (await new Browser(site.origin).page("/")).html;
    expect(html).not.toContain("season-bar");
    expect(html).not.toContain("data-season=");
  }, 60_000);
});
