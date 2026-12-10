import { formatPence } from "./money";

/** The amounts set in the admin (Settings), so the answers always match what the site does. */
export interface FaqAmounts { minDepositPence: number; minCardPence: number; minWithdrawalPence: number }

export function faqs(s: FaqAmounts): [string, string, string][] {
  return [
    ["Entering", "How Do I Enter A Competition?", "Pick a competition, choose how many tickets you want and pay from your wallet or by card through our secure Cashflows checkout. You can also enter free by post."],
    ["Instant wins", "How Do Instant Wins Work?", "Every ticket plays a game. Every outcome is fixed before the competition opens and sealed with a public fingerprint — the game just reveals your result."],
    ["Instant wins", "Can I See The Winning Numbers?", "Yes. Every instant prize’s winning ticket number is on the competition page from the start, with whether it’s been won and by whom. Tickets are given out at random when you pay, so knowing a number never helps anyone get it."],
    ["Entering", "Can I See Who Has Entered?", "Yes. Every competition’s entry list is open from the first sale and updates as tickets sell: each ticket number with a masked name, and whether it was paid, free or by post."],
    ["Live draws", "When Are Live Draws?", "Each live draw page shows its draw date and time. Winners are picked at random using a public randomness source, and anyone can verify the result."],
    ["Wallet", "How Do I Get My Winnings?", `Cash and site credit prizes land in your wallet straight away; we contact you about any other prize. Use cash winnings to play again, or withdraw them to your bank once you have ${formatPence(s.minWithdrawalPence)} or more.`],
    ["Wallet", "What’s The Minimum Top Up?", `${formatPence(s.minDepositPence)}. Card payments at checkout start at ${formatPence(s.minCardPence)} — smaller orders can be paid from your wallet.`],
    ["Entering", "Is There A Free Way To Enter?", "Yes — every competition has a free postal entry route with exactly the same chance of winning."],
    ["Account", "Who Can Play?", "UK residents aged 18 and over."],
    ["Account", "Can I Set Spending Limits?", "Yes. Go to Account › Safer Play to set a daily, weekly or monthly spending limit, take a break or self-exclude. A lower limit applies straight away; a higher one after 24 hours."],
  ];
}

export const FAQ_CATEGORIES = ["Entering", "Instant wins", "Live draws", "Wallet", "Account"];
