/**
 * SOW 2.4 (9 Dec 2026) in a real browser: the draw's stream player on the competition page. Nothing is fetched from
 * the stream provider until the visitor presses play; then the player loads in the page, allowed by the CSP.
 * The provider is stood in for by a local answer (this machine can't reach it).
 */
import { expect, it } from "vitest";
import { chromium } from "playwright";
import { startSite } from "../e2e/harness";

it("the live stream loads only when play is pressed, and the CSP lets it in", async () => {
  const site = await startSite("mock");
  const b = await chromium.launch({ executablePath: "/usr/bin/google-chrome", args: ["--no-sandbox"] });
  try {
    const p = await b.newPage({ viewport: { width: 390, height: 844 } });
    const problems: string[] = [];
    const toProvider: string[] = [];
    p.on("console", (m) => { if (m.type() === "error") problems.push(m.text()); });
    p.on("pageerror", (e) => problems.push(e.message));
    await p.route("https://player.restream.io/**", (r) => {
      toProvider.push(r.request().url());
      return r.fulfill({ status: 200, contentType: "text/html", body: "<!doctype html><title>Player</title><p id=ok>stream ok</p>" });
    });

    await p.goto(site.origin + "/competitions/pro-dartboard-bundle", { waitUntil: "networkidle" });
    expect(toProvider, "nothing from the provider before play").toEqual([]);
    expect(await p.locator(".live-stream iframe").count()).toBe(0);

    await p.locator("[data-ls-play]").click();
    const frame = p.locator(".live-stream iframe");
    await expect.poll(() => frame.count()).toBe(1);
    expect(await frame.getAttribute("src")).toBe("https://player.restream.io/?token=example");
    expect(await frame.getAttribute("title")).toMatch(/^Live stream: /);
    await expect.poll(() => p.frames().find((f) => f.url().startsWith("https://player.restream.io/"))?.locator("#ok").textContent().catch(() => null)).toBe("stream ok");
    expect(toProvider.length).toBeGreaterThan(0);
    // (The mock API serves pictures from another port, which the CSP rightly blocks; only the frame matters here.)
    expect(problems.filter((t) => /frame-src|Refused to frame|Refused to display/i.test(t)), "the CSP allows the player").toEqual([]);
  } finally {
    await b.close();
    await site.stop();
  }
}, 60000);
