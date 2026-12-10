/** Full-coverage audit: the FAQ stated fixed amounts (£20, £5, £1) the admin can change, a weekly-only limit and an old-site move. */
import { describe, expect, it } from "vitest";
import { faqs } from "../../src/lib/faqs";

describe("the FAQs", () => {
  it("state the amounts set in the admin", () => {
    const text = faqs({ minDepositPence: 1000, minCardPence: 200, minWithdrawalPence: 2500 }).map(([, q, a]) => `${q} ${a}`).join(" ");
    expect(text).toContain("£25");
    expect(text).toContain("£10");
    expect(text).toContain("£2");
    expect(text).not.toMatch(/£20\b|£5\b|£1\b/);
  });
  it("cover every spending limit and promise no move from another site", () => {
    const text = faqs({ minDepositPence: 500, minCardPence: 100, minWithdrawalPence: 2000 }).map(([, q, a]) => `${q} ${a}`).join(" ");
    expect(text).toMatch(/daily, weekly or monthly/);
    expect(text).not.toMatch(/old site/i);
  });
});
