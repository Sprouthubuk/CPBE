/**
 * Overnight review: when the API failed (nginx's HTML 502 page, or no answer at all), pages crashed with a raw error
 * or waited forever. Now the visitor gets a proper "back soon" page with a 503, quickly, and nothing internal shows.
 */
import { afterAll, beforeAll, describe, expect, it } from "vitest";
import { startSite, type Site } from "./harness";

describe("when the API is down", () => {
  let broken: Site;
  let hanging: Site;
  let gone: Site;
  beforeAll(async () => {
    broken = await startSite("mock", { broken: "/api/competitions" });
    hanging = await startSite("mock", { broken: "/api/competitions=hang", apiTimeoutMs: 1500 });
    gone = await startSite("mock", { broken: "/api/competitions=404" });
  }, 60000);
  afterAll(async () => { await broken.stop(); await hanging.stop(); await gone.stop(); });

  it("an HTML error page from nginx gives the visitor a friendly page, not a crash", async () => {
    for (const p of ["/", "/competitions", "/competitions/pro-dartboard-bundle"]) {
      const res = await fetch(broken.origin + p);
      const html = await res.text();
      expect(res.status, p).toBe(503);
      expect(html, p).toContain("Back In A Moment");
      expect(html, p).not.toMatch(/SyntaxError|Unexpected token|at .*\.mjs/);
      expect(res.headers.get("cache-control"), p).toContain("no-store");
    }
  });

  it("a backend that never answers gives up quickly instead of hanging the page", async () => {
    const t = Date.now();
    const res = await fetch(hanging.origin + "/competitions");
    expect(res.status).toBe(503);
    expect(Date.now() - t).toBeLessThan(8000);
  }, 20000);

  it("something the page needs that has gone gives the not-found page, not an error", async () => {
    const res = await fetch(gone.origin + "/competitions");
    expect(res.status).toBe(404);
    expect(await res.text()).toContain("This Page Has");
  });

  it("other pages still work", async () => {
    expect((await fetch(broken.origin + "/faq")).status).toBe(200);
  });
});
