// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import ContactForm from "../../src/islands/ContactForm";

afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

describe("contact and complaints form (SOW 2.21)", () => {
  it("sends a complaint with its order number and shows the reference", async () => {
    let sent: Record<string, unknown> = {};
    vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
      if (!url.includes("/api/contact")) return new Response(null, { status: 204 }); // the CSRF cookie first
      sent = JSON.parse(String(init?.body));
      return new Response(JSON.stringify({ reference: "C7KQ2XWA" }), { status: 201, headers: { "Content-Type": "application/json" } });
    }));
    render(<ContactForm name="Pat" email="pat@example.com" />);
    fireEvent.click(screen.getByLabelText("A complaint"));
    fireEvent.change(screen.getByLabelText(/Order number/), { target: { value: " CP-1234 " } });
    fireEvent.change(screen.getByLabelText("What happened?"), { target: { value: "My prize hasn’t arrived after three weeks." } });
    fireEvent.click(screen.getByRole("button", { name: "Send Message" }));

    const done = await screen.findByTestId("contact-sent");
    expect(done.textContent).toContain("Complaint Received");
    expect(done.textContent).toContain("Your reference is C7KQ2XWA");
    expect(done.querySelector('a[href="/legal/complaints"]')).not.toBeNull();
    expect(sent).toMatchObject({ kind: "complaint", orderNumber: "CP-1234", name: "Pat" });
  });
});
