// @vitest-environment jsdom
/**
 * Deep scan: a monthly limit typed at sign-up that isn't an amount ("fifty", "£5o") was sent as null, so the account
 * was made with no limit and the player believed they had one. Now it's checked first and nothing is sent.
 */
import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { JoinForm } from "../../src/islands/AuthForms";

afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

describe("join form", () => {
  it("won't create the account with a spending limit it can't read", async () => {
    const fetch = vi.fn(async () => new Response("{}", { status: 201 }));
    vi.stubGlobal("fetch", fetch);
    render(<JoinForm next={null} />);
    fireEvent.change(screen.getByLabelText("First name"), { target: { value: "Jo" } });
    fireEvent.change(screen.getByLabelText("Last name"), { target: { value: "Bloggs" } });
    fireEvent.change(screen.getByLabelText("Email"), { target: { value: "jo@example.com" } });
    fireEvent.change(screen.getByLabelText("Password"), { target: { value: "longenough" } });
    fireEvent.change(screen.getByLabelText("Day"), { target: { value: "1" } });
    fireEvent.change(screen.getByLabelText("Month"), { target: { value: "1" } });
    fireEvent.change(screen.getByLabelText("Year"), { target: { value: "1990" } });
    fireEvent.change(screen.getByLabelText("Monthly spending limit (optional)"), { target: { value: "fifty" } });
    fireEvent.click(screen.getByRole("button", { name: "Create Account" }));
    expect(await screen.findByText(/Enter the limit in pounds/)).toBeTruthy();
    expect(fetch).not.toHaveBeenCalled();
  });
});
