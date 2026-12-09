import { describe, expect, it } from "vitest";
import { seasonInk } from "../../src/lib/season";

describe("seasonInk (SOW 2.1)", () => {
  it("puts dark text on light season colours and white on dark ones", () => {
    expect(seasonInk("#F5C542")).toBe("#07090A"); // Black Friday gold
    expect(seasonInk("#FFF6A0")).toBe("#07090A"); // a pale custom colour
    expect(seasonInk("#D7322B")).toBe("#FFFFFF"); // Christmas red
    expect(seasonInk("#0B3D2E")).toBe("#FFFFFF");
  });
  it("copes with a colour that isn't a hex value", () => {
    expect(["#07090A", "#FFFFFF"]).toContain(seasonInk("red"));
  });
});
