<?php

namespace App\Services;

/**
 * The competition profit planner (SOW 2.14): model a competition before launch from prize cost, ticket price,
 * maximum tickets, bundles, promotions, discounts, marketing, VAT and payment fees; see break-even, profit at
 * each sell-through level and the sales needed for target margins. Money is whole pence.
 */
final class ProfitPlanner
{
    public const DEFAULTS = [
        'name' => 'Option', 'prizeCost' => 100000, 'ticketPrice' => 99, 'maxTickets' => 2000,
        'freeSharePct' => 10,     // share of tickets given free in bundles
        'promoSharePct' => 2,     // share of tickets given as vouchers / bonus
        'discountPct' => 0,       // average promo-code discount on paid tickets
        'marketing' => 10000,     // marketing spend for this competition
        'vatPct' => 0,            // VAT (or other tax) payable on ticket revenue, if any
        'feeBp' => 200,           // payment fee: basis points of card money (200 = 2%)
        'feeFixed' => 20,         // and pence per order
        'avgOrder' => 1000,       // average order value, for the per-order fee
        // Amendment 3: prizes paid whatever sells (e.g. instant wins guaranteed to drop), and cash alternatives.
        'guaranteedPrizes' => 0,  // paid out even at 0 sold, on top of prizeCost
        'cashAltValue' => 0,      // the cash alternative on offer (0 = none)
        'cashAltSharePct' => 0,   // share of winners expected to take it, instead of the prize
        // SOW 2.14: the sell-through you expect (the plan), and the margin or profit you're aiming for.
        'expectedSellPct' => 80,
        'targetMarginPct' => 30,
        'targetProfit' => 0,      // pence; 0 = none
        // SOW 2.20: a donation, as a competition sets it (App\Services\Donations): fixed, per ticket, and milestones
        // ('donationMilestones' => [['tickets' => n, 'pence' => p], ...], passed alongside these).
        'donationFixed' => 0,
        'donationPerTicket' => 0,
    ];

    /** @return array{levels: list<array<string, mixed>>, breakEvenPct: float|null, breakEvenTickets: int|null, for20: array|null, for30: array|null, fullProfit: int} */
    public static function model(array $in): array
    {
        $i = array_merge(self::DEFAULTS, array_filter($in, fn ($v) => $v !== null && $v !== ''));
        foreach (array_keys(self::DEFAULTS) as $k) {
            if ($k !== 'name') {
                $i[$k] = max(0, (int) $i[$k]);
            }
        }
        $i['donationMilestones'] = collect((array) ($in['donationMilestones'] ?? []))
            ->map(fn ($r) => ['tickets' => max(0, (int) ($r['tickets'] ?? 0)), 'pence' => max(0, (int) ($r['pence'] ?? 0))])
            ->filter(fn ($r) => $r['tickets'] > 0 && $r['pence'] > 0)->values()->all();
        $levels = [];
        foreach ([10, 20, 30, 40, 50, 60, 70, 80, 90, 100] as $pct) {
            $levels[] = ['pct' => $pct] + self::at($i, (int) floor($i['maxTickets'] * $pct / 100));
        }
        $breakEven = null;
        for ($t = 1; $t <= $i['maxTickets']; $t += max(1, intdiv($i['maxTickets'], 2000))) {
            if (self::at($i, $t)['profit'] >= 0) {
                $breakEven = $t;
                break;
            }
        }
        $target = function (int $margin) use ($i) {
            for ($t = 1; $t <= $i['maxTickets']; $t += max(1, intdiv($i['maxTickets'], 2000))) {
                $r = self::at($i, $t);
                if ($r['revenue'] > 0 && $margin * $r['revenue'] <= $r['profit'] * 100) {
                    return ['tickets' => $t, 'pct' => round($t * 100 / max(1, $i['maxTickets']), 1)];
                }
            }

            return null;
        };

        return [
            'levels' => $levels,
            'breakEvenTickets' => $breakEven,
            'breakEvenPct' => $breakEven !== null ? round($breakEven * 100 / max(1, $i['maxTickets']), 1) : null,
            'for20' => $target(20), 'for30' => $target(30),
            'fullProfit' => self::at($i, $i['maxTickets'])['profit'],
            // Amendment 3: the sell-through levels that lose money, and the worst of them.
            'lossScenarios' => array_values(array_filter($levels, fn ($l) => $l['profit'] < 0)),
            'worstLoss' => min(0, ...array_column($levels, 'profit')),
            'effectivePrice' => self::at($i, $i['maxTickets'])['effectivePrice'],
            // SOW 2.14: the plan at the expected sell-through, and the price each target needs at that sell-through.
            'expected' => ['pct' => min(100, $i['expectedSellPct'])] + self::at($i, $expectedSold = (int) floor($i['maxTickets'] * min(100, $i['expectedSellPct']) / 100)),
            'priceFor' => array_combine(
                $margins = array_values(array_unique([20, 30, min(90, $i['targetMarginPct'])])),
                array_map(fn ($mg) => self::priceFor($i, $expectedSold, fn ($r) => $r['revenue'] > 0 && $mg * $r['revenue'] <= $r['profit'] * 100), $margins)),
            'forTargetMargin' => $target(min(90, $i['targetMarginPct'])),
            'forTargetProfit' => $i['targetProfit'] > 0 ? [
                'tickets' => self::ticketsFor($i, fn ($r) => $r['profit'] >= $i['targetProfit']),
                'price' => self::priceFor($i, $expectedSold, fn ($r) => $r['profit'] >= $i['targetProfit']),
            ] : null,
        ];
    }

    /** Fewest tickets (at the planned price) for which $ok holds, or null. */
    private static function ticketsFor(array $i, callable $ok): ?int
    {
        for ($t = 1; $t <= $i['maxTickets']; $t += max(1, intdiv($i['maxTickets'], 2000))) {
            if ($ok(self::at($i, $t))) {
                return $t;
            }
        }

        return null;
    }

    /** Lowest ticket price (pence) for which $ok holds at $sold tickets, up to 50 times the planned price; null if none. */
    private static function priceFor(array $i, int $sold, callable $ok): ?int
    {
        if ($sold < 1) {
            return null;
        }
        $hi = max(100, $i['ticketPrice'] * 50);
        if (! $ok(self::at(['ticketPrice' => $hi] + $i, $sold))) {
            return null;
        }
        $lo = 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            $ok(self::at(['ticketPrice' => $mid] + $i, $sold)) ? $hi = $mid : $lo = $mid + 1;
        }

        return $lo;
    }

    /** Money at $sold tickets (all entries, paid and free). */
    private static function at(array $i, int $sold): array
    {
        $paid = (int) floor($sold * max(0, 100 - $i['freeSharePct'] - $i['promoSharePct']) / 100);
        $revenue = (int) round($paid * $i['ticketPrice'] * (100 - min(100, $i['discountPct'])) / 100);
        $vat = intdiv($revenue * $i['vatPct'], 100 + $i['vatPct']);
        $orders = $i['avgOrder'] > 0 ? (int) ceil($revenue / $i['avgOrder']) : 0;
        $fees = intdiv($revenue * $i['feeBp'], 10000) + $orders * $i['feeFixed'];
        $share = min(100, $i['cashAltSharePct']);
        $prize = $i['cashAltValue'] > 0 ? intdiv($i['prizeCost'] * (100 - $share) + $i['cashAltValue'] * $share, 100) : $i['prizeCost'];
        $donation = $i['donationFixed'] + $i['donationPerTicket'] * $sold
            + array_sum(array_map(fn ($m) => $sold >= $m['tickets'] ? $m['pence'] : 0, $i['donationMilestones'] ?? []));
        $costs = $prize + $i['guaranteedPrizes'] + $i['marketing'] + $vat + $fees + $donation;
        // The promotional tickets given away, valued at the ticket price (they earn nothing).
        $promoTickets = (int) floor($sold * min(100, $i['freeSharePct'] + $i['promoSharePct']) / 100);

        return ['sold' => $sold, 'paid' => $paid, 'promoTickets' => $promoTickets, 'promoValue' => $promoTickets * $i['ticketPrice'], 'revenue' => $revenue, 'vat' => $vat, 'fees' => $fees, 'prizes' => $prize + $i['guaranteedPrizes'], 'donation' => $donation, 'costs' => $costs,
            'profit' => $revenue - $costs, 'margin' => $revenue > 0 ? round(($revenue - $costs) * 100 / $revenue, 1) : null,
            'effectivePrice' => $sold > 0 ? intdiv($revenue, $sold) : 0];
    }
}
