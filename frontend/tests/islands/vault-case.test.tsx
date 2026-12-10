// @vitest-environment jsdom
/** Full-coverage audit: a competition that hides its % sold (SOW 2.2) must never read "null% sold" in a Vault Case. */
import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import VaultCaseBuilder from "../../src/islands/VaultCaseBuilder";

afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

const line = (id: string, soldPercent: number | null) => ({
  competitionId: id, slug: id, title: `Draw ${id}`, image: "/x.webp", imageSmall: "/x.webp", imageSrcset: null, soldPercent, unitPence: 100,
  bundleId: null, bundleLabel: null, singles: 5, paidQuantity: 5, freeQuantity: 0, bonusQuantity: 0, tickets: 5, linePence: 500, notice: null,
});

describe("the Vault Case", () => {
  it("leaves out the % sold of a draw that hides it", async () => {
    document.cookie = "XSRF-TOKEN=t; Path=/";
    vi.stubGlobal("matchMedia", () => ({ matches: true }));
    vi.stubGlobal("fetch", vi.fn(async () => Response.json({ id: "a".repeat(32), mode: "surprise", budgetPence: 1000, totalPence: 1000, unusedPence: 0,
      tickets: 10, bonusTickets: 0, expiresAt: new Date().toISOString(), lines: [line("c1", null), line("c2", 40)], basketLines: [] })));
    render(<VaultCaseBuilder chipsPence={[500, 1000]} minPence={500} maxPence={5000} bonusPct={0} />);
    fireEvent.click(screen.getByTestId("gb-shake"));
    const lines = await screen.findAllByTestId("gb-line");
    expect(lines[0].textContent).not.toContain("null");
    expect(lines[0].textContent).not.toContain("% sold");
    expect(lines[1].textContent).toContain("40% sold");
  });
});
