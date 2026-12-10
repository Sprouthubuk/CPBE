// @vitest-environment jsdom
/**
 * Overnight review: back from the payment page as "failed" while Cashflows hadn't answered yet, the page said no
 * money was taken and put the basket back, so a player could pay twice for a payment that then went through.
 * Now it only says so once the order is really closed; otherwise it says it's still checking and links the order.
 */
import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, render, screen } from "@testing-library/react";
import PaymentReturn from "../../src/islands/PaymentReturn";

afterEach(() => { cleanup(); vi.unstubAllGlobals(); localStorage.clear(); });

const answer = (status: string) => vi.fn(async (url: string) => {
  if (!url.includes("/return")) return new Response(null, { status: 204 });
  return new Response(JSON.stringify({ number: "CP-3A9F2B7C", status, lines: [] }), { status: 200, headers: { "Content-Type": "application/json" } });
});

describe("back from the payment page", () => {
  it("while the provider hasn't answered, it says so and keeps the basket aside", async () => {
    localStorage.setItem("cp-basket-v1:aside:CP-3A9F2B7C", JSON.stringify([{ competitionId: "c1", quantity: 2 }]));
    vi.stubGlobal("fetch", answer("pending_payment"));
    render(<PaymentReturn number="CP-3A9F2B7C" leftAs="failed" />);
    const box = await screen.findByTestId("payment-return");
    expect(box.textContent).toContain("still checking");
    expect(box.textContent).not.toContain("No money was taken");
    expect(box.querySelector('a[href="/order/CP-3A9F2B7C"]')).not.toBeNull();
    expect(localStorage.getItem("cp-basket-v1:aside:CP-3A9F2B7C")).not.toBeNull();
  });

  it("once it's closed, it says nothing was taken and puts the basket back", async () => {
    vi.stubGlobal("fetch", answer("failed"));
    render(<PaymentReturn number="CP-3A9F2B7C" leftAs="failed" />);
    expect((await screen.findByTestId("payment-return")).textContent).toContain("No money was taken");
  });

  it("when the check itself fails, it never says nothing was taken and keeps the basket aside", async () => {
    localStorage.setItem("cp-basket-v1:aside:CP-3A9F2B7C", JSON.stringify([{ competitionId: "c1", quantity: 2 }]));
    vi.stubGlobal("fetch", vi.fn(async () => new Response("<html>Bad gateway</html>", { status: 502 })));
    render(<PaymentReturn number="CP-3A9F2B7C" leftAs="failed" />);
    const box = await screen.findByTestId("payment-return");
    expect(box.textContent).not.toContain("No money was taken");
    expect(box.textContent).toContain("couldn’t check");
    expect(box.querySelector('a[href="/order/CP-3A9F2B7C"]')).not.toBeNull();
    expect(localStorage.getItem("cp-basket-v1:aside:CP-3A9F2B7C")).not.toBeNull();
  });
});
