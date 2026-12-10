// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import OrderView from "../../src/islands/OrderView";
import type { OrderView as Order } from "../../src/lib/types";

afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

const order: Order = {
  number: "CP-1", status: "paid", needsAttention: false, totalPence: 500, cardPence: 500, walletPence: 0, trackValuePence: 500,
  paidAt: "2026-12-09T10:00:00Z", toPlay: 0,
  lines: [{ competitionId: "c1", slug: "c1", title: "Cash", image: "", imageSmall: "", imageSrcset: null, type: "draw", quantity: 5, paidQuantity: 5,
    freeQuantity: 0, bundleLabel: null, tickets: [1, 2, 3, 4, 5], drawAt: null }],
};

describe("order page: another live draw from the wallet", () => {
  it("a retry after a failed attempt sends the same request id, so the server can't take the money twice", async () => {
    const checkoutIds: string[] = [];
    let attempts = 0;
    vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
      const json = (body: unknown) => new Response(JSON.stringify(body), { status: 200, headers: { "Content-Type": "application/json" } });
      if (url.includes("/api/competitions")) {
        return json({ data: [{ id: "c2", slug: "c2", title: "Watch", status: "live", imageSmall: "", featuredBundle: { id: 7, label: "Our Pick", tickets: 12, pricePence: 1000 } }] });
      }
      if (url.includes("/api/basket/price")) return json({ problems: [], lines: [], walletCovers: true, totalPence: 1000 });
      if (url.includes("/api/checkout")) {
        checkoutIds.push(JSON.parse(String(init?.body)).requestId);
        attempts++;
        if (attempts === 1) throw new TypeError("Failed to fetch"); // the answer was lost on the way back
        return json({ order: { number: "CP-2", status: "paid" }, next: "done", redirectUrl: null });
      }
      return json({});
    }));
    vi.stubGlobal("location", { ...window.location, assign: vi.fn() });

    render(<OrderView number="CP-1" initial={order} />);
    fireEvent.click(await screen.findByRole("button", { name: "Get This Bundle" }));
    fireEvent.click(await screen.findByTestId("next-draw-pay"));
    await screen.findByRole("alert");
    fireEvent.click(await screen.findByTestId("next-draw-pay"));
    await waitFor(() => expect(checkoutIds).toHaveLength(2));
    expect(checkoutIds[0]).toBeTruthy();
    expect(checkoutIds[1]).toBe(checkoutIds[0]);
  });
});

describe("order page: a refunded order", () => {
  // Overnight review: a refunded order fell through to the paid view (tickets, "play" buttons). Now it says it was refunded.
  it("says it was refunded and shows no tickets or games", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ data: [] }), { status: 200, headers: { "Content-Type": "application/json" } })));
    render(<OrderView number="CP-1" initial={{ ...order, status: "refunded" }} />);
    const box = await screen.findByTestId("order-refunded");
    expect(box.textContent).toContain("Order Refunded");
    expect(screen.queryByText("1")).toBeNull();
  });
});

describe("order page: a card payment Cashflows hasn't confirmed", () => {
  it("after two minutes of checking it says so, instead of spinning for ever", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ ...order, status: "pending_payment", lines: [] }), { status: 200, headers: { "Content-Type": "application/json" } })));
      render(<OrderView number="CP-1" initial={{ ...order, status: "pending_payment" }} />);
      for (let i = 0; i < 45; i++) await vi.advanceTimersByTimeAsync(3000);
      const box = await screen.findByTestId("order-pending");
      expect(box.textContent).toContain("still waiting");
      expect(box.textContent).toContain("CP-1");
    } finally {
      vi.useRealTimers();
    }
  });
});
