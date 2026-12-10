/** Full-coverage audit: changing the brand in one file used to pass the launch check while ~20 pages still said "Brand Name". */
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { launchProblems } from "../../launch-check.mjs";

const repo = path.resolve(__dirname, "../../..");

describe("the launch check", () => {
  it("finds the placeholder brand in pages, components, emails and legal wording, not just the two settings files", () => {
    const p = launchProblems(repo);
    expect(p).toContain('frontend/src/pages/join.astro: "Brand Name"');
    expect(p).toContain("frontend/src/lib/company.ts: TBC");
    expect(p.some((x) => x.startsWith("backend/resources/legal/"))).toBe(true);
    expect(p.some((x) => x.startsWith("backend/resources/views/"))).toBe(true);
  });
  it("passes once nothing is left", () => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), "launch-"));
    fs.mkdirSync(path.join(root, "frontend/src/lib"), { recursive: true });
    fs.writeFileSync(path.join(root, "frontend/src/lib/company.ts"), 'export const COMPANY = { tradingName: "Prize Co" };');
    fs.mkdirSync(path.join(root, "backend/resources/legal"), { recursive: true });
    fs.writeFileSync(path.join(root, "backend/resources/legal/terms.html"), "<p>Prize Co terms</p>");
    expect(launchProblems(root)).toEqual([]);
  });
});
