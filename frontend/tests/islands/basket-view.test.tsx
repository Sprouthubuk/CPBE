// @vitest-environment jsdom
/**
 * Deep scan: a basket holding a competition that no longer exists (removed before it was published) priced with
 * "A competition in your basket is no longer available." and no line to remove, so checkout was blocked for good.
 * Now the basket drops what the server no longer knows, and the rest can be bought.
 */
import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, render, screen, waitFor } from "@testing-library/react";
import BasketView from "../../src/islands/BasketView";
import { readBasket } from "../../src/lib/basket";

afterEach(() => { cleanup(); vi.unstubAllGlobals(); localStorage.clear(); });

describe("basket", () => {
  it("drops a competition that no longer exists, so the rest can still be bought", async () => {
    localStorage.setItem("cp-basket-v1", JSON.stringify([{ competitionId: "gone", quantity: 3 }, { competitionId: "c1", quantity: 2 }]));
    document.cookie = "XSRF-TOKEN=tok";
    vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
      if (url.includes("csrf-cookie")) return new Response(null, { status: 204 });
      if (url.endsWith("/api/basket/price")) {
        const ids = (JSON.parse(String(init?.body)).lines as { competitionId: string }[]).map((l) => l.competitionId);
        const line = { competitionId: "c1", slug: "c1", title: "Cash", imageSmall: "", type: "draw", quantity: 2, paidQuantity: 2, freeQuantity: 0, bonusQuantity: 0,
          unitPence: 100, linePence: 200, problem: null, bundleId: null, bundleLabel: null, upgrade: null };
        return Response.json({ lines: [line], subtotalPence: 200, discountPence: 0, totalPence: 200, walletCovers: false, walletCanPayPence: 0, promo: null,
          problems: ids.includes("gone") ? ["A competition in your basket is no longer available."] : [] });
      }
      return Response.json({ data: [] });
    }));
    render(<BasketView signedIn />);
    await waitFor(() => expect(readBasket()).toEqual([{ competitionId: "c1", quantity: 2 }]));
    await waitFor(() => expect(screen.queryByRole("alert")).toBeNull());
    expect(screen.getByRole("link", { name: /Checkout/ }).getAttribute("aria-disabled")).toBeNull();
  });
});
