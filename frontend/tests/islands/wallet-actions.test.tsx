// @vitest-environment jsdom
/**
 * Deep scan: after asking to withdraw, the form still offered the whole winnings balance as withdrawable (the money
 * had already left it), so a second request for it was refused. What's shown now drops by the amount requested.
 */
import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import WalletActions from "../../src/islands/WalletActions";

afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

describe("withdrawing winnings", () => {
  it("shows what's left to withdraw once a request is sent", async () => {
    document.cookie = "XSRF-TOKEN=tok";
    vi.stubGlobal("fetch", vi.fn(async (url: string) => {
      if (url.includes("csrf-cookie")) return new Response(null, { status: 204 });
      if (url.endsWith("/api/me/withdrawals")) return new Response(null, { status: 201 });
      return new Response("{}", { status: 404 });
    }));
    render(<WalletActions minDepositPence={500} maxTopUpPence={50000} minWithdrawalPence={1000} withdrawablePence={3000} blocked={null} idCheck="verified" idCheckNote={null} />);
    expect(screen.getByText("£30.00 withdrawable")).toBeTruthy();
    fireEvent.change(screen.getByLabelText("Amount", { selector: "input" }), { target: { value: "25" } });
    fireEvent.change(screen.getByLabelText("Name on the bank account"), { target: { value: "Jo Bloggs" } });
    fireEvent.change(screen.getByLabelText("Sort code"), { target: { value: "123456" } });
    fireEvent.change(screen.getByLabelText("Account number"), { target: { value: "12345678" } });
    fireEvent.click(screen.getByRole("button", { name: /Request Withdrawal/ }));
    await waitFor(() => expect(screen.getByText("£5.00 withdrawable")).toBeTruthy());
    expect(screen.queryByTestId("withdraw-form")).toBeNull();
    expect(screen.getByRole("status").textContent).toContain("Request sent");
  });
});
