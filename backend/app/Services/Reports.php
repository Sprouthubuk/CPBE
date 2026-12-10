<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\ContactMessage;
use App\Models\CostEntry;
use App\Models\Dispute;
use App\Models\HarmFlag;
use App\Models\IdCheck;
use App\Models\LedgerEntry;
use App\Models\LoyaltyEntry;
use App\Models\Membership;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\PostalEntry;
use App\Models\PricingRecommendation;
use App\Models\PrizeClaim;
use App\Models\Referral;
use App\Models\ReferralReward;
use App\Models\Setting;
use App\Models\SettlementLine;
use App\Models\User;
use App\Models\Withdrawal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sprouthub\Verity\Models\InstantPrize;
use Sprouthub\Verity\Models\Winner;

/**
 * Reporting and business intelligence (SOW 2.14). Every figure comes from the platform's own records
 * (orders, entries, wins, ledgers) plus costs entered by hand (CostEntry), which are kept apart as actual,
 * estimated or forecast. Money is whole pence. Periods are UK days.
 *
 * Definitions used throughout:
 * - Gross sales: what paid ticket orders cost (total_pence), before refunds. Memberships are shown separately.
 * - Real money: card + wallet cash + winnings; bonus credit is promotional and never counted as revenue.
 * - Net revenue: real money from ticket orders and memberships, less refunds and lost chargebacks.
 * - Costs: prizes (instant wins paid + draw prize costs for draws that finished) + estimated payment fees
 *   + bonus credit spent + manual costs. Profit = net revenue − costs.
 */
class Reports
{
    public const PERIODS = ['today' => 'Today', 'week' => 'Last 7 days', 'month' => 'Last 30 days', 'year' => 'Last 12 months', 'all' => 'All time'];

    public function __construct(private CompetitionState $state) {}

    /** @return array{0: Carbon, 1: Carbon, 2: Carbon, 3: Carbon} from, to, previous from, previous to (UTC) */
    public function range(string $period): array
    {
        $now = now('Europe/London');
        $from = match ($period) {
            'today' => $now->copy()->startOfDay(),
            'week' => $now->copy()->startOfDay()->subDays(6),
            'month' => $now->copy()->startOfDay()->subDays(29),
            'year' => $now->copy()->startOfDay()->subYear()->addDay(),
            default => Carbon::create(2020, 1, 1, 0, 0, 0, 'Europe/London'),
        };
        $len = $from->diffInSeconds($now);

        return [$from->copy()->utc(), $now->copy()->utc(), $from->copy()->subSeconds((int) $len)->utc(), $from->copy()->utc()];
    }

    /** Payment provider fee estimate for card money (setting: basis points + pence per payment, e.g. 200 + 20). */
    public static function cardFee(int $cardPence, int $payments): int
    {
        return intdiv($cardPence * max(0, Setting::int('payment_fee_bp')), 10000) + $payments * max(0, Setting::int('payment_fee_fixed_pence'));
    }

    private function paid(Carbon $from, Carbon $to, string $type = 'tickets')
    {
        return Order::query()->where('order_type', $type)->whereIn('status', ['paid', 'refunded'])->whereBetween('paid_at', [$from, $to]);
    }

    /** Company level: sales, revenue, entries by type, costs, profit and margin, against the previous period and target. */
    public function company(Carbon $from, Carbon $to): array
    {
        $o = fn () => $this->paid($from, $to);
        $gross = (int) $o()->sum('total_pence');
        $real = (int) $o()->selectRaw('COALESCE(SUM(card_pence + paid_deposit_pence + paid_winnings_pence), 0) s')->value('s');
        $bonusUsed = (int) $o()->sum('paid_bonus_pence');
        $discounts = (int) $o()->sum('discount_pence');
        // A refund gives back the card and wallet cash; a lost chargeback only the card (the wallet part isn't returned).
        $refundSum = "COALESCE(SUM(card_pence + CASE WHEN refund_kind = 'chargeback' THEN 0 ELSE paid_deposit_pence + paid_winnings_pence END), 0) s";
        // Ticket and membership payments refunded (memberships count in revenue, so their refunds come off it too).
        $refunds = (int) $o()->where('status', 'refunded')->selectRaw($refundSum)->value('s')
            + (int) $this->paid($from, $to, 'membership')->where('status', 'refunded')->selectRaw($refundSum)->value('s');
        $membershipRevenue = (int) $this->paid($from, $to, 'membership')->selectRaw('COALESCE(SUM(card_pence + paid_deposit_pence + paid_winnings_pence), 0) s')->value('s');
        $cardPence = (int) Order::query()->whereIn('status', ['paid', 'refunded'])->whereBetween('paid_at', [$from, $to])->sum('card_pence');
        $cardPayments = Order::query()->whereIn('status', ['paid', 'refunded'])->whereBetween('paid_at', [$from, $to])->where('card_pence', '>', 0)->count();

        $lines = OrderLine::query()->whereHas('order', fn ($q) => $q->whereIn('status', ['paid', 'refunded'])->whereBetween('paid_at', [$from, $to]));
        $paidEntries = (int) (clone $lines)->whereHas('order', fn ($q) => $q->where('total_pence', '>', 0))->sum('paid_quantity');
        $bundleFree = (int) (clone $lines)->sum('free_quantity');
        $bonusEntries = (int) (clone $lines)->sum('bonus_quantity');
        $promoEntries = (int) (clone $lines)->whereIn('source', ['voucher', 'loyalty', 'membership'])->sum('quantity')
            + (int) (clone $lines)->whereHas('order', fn ($q) => $q->where('total_pence', 0))->whereNull('source')->sum('quantity');
        $postal = PostalEntry::query()->where('status', 'entered')->whereBetween('received_at', [$from, $to])->count();
        // SOW 2.14: entries by how they were paid and by competition type, for audit. These sit inside the rows above,
        // so nothing is counted twice: credit-paid entries are the share of each paid line covered by bonus credit.
        $creditEntries = (int) round((float) OrderLine::query()->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->whereIn('orders.status', ['paid', 'refunded'])->whereBetween('orders.paid_at', [$from, $to])->where('orders.total_pence', '>', 0)->where('orders.paid_bonus_pence', '>', 0)
            ->selectRaw('COALESCE(SUM(order_lines.paid_quantity * 1.0 * orders.paid_bonus_pence / orders.total_pence), 0) s')->value('s'));
        $instantEntries = (int) (clone $lines)->whereHas('competition', fn ($q) => $q->where('type', 'instant'))->sum('quantity')
            + PostalEntry::query()->where('status', 'entered')->whereBetween('received_at', [$from, $to])->whereIn('competition_id', Competition::query()->where('type', 'instant')->select('id'))->count();

        $instantPrizes = (int) Winner::query()->where('type', 'instant')->where('status', 'active')->whereBetween('created_at', [$from, $to])->sum('prize_value_pence');
        $drawPrizes = (int) Competition::query()->where('type', 'draw')->whereNotNull('ended_at')->whereBetween('ended_at', [$from, $to])
            ->selectRaw('COALESCE(SUM(COALESCE(prize_cost_pence, end_prize_value_pence, 0)), 0) s')->value('s');
        $manual = CostEntry::query()->whereDate('date', '>=', $from->copy()->timezone('Europe/London')->toDateString())->whereDate('date', '<=', $to->copy()->timezone('Europe/London')->toDateString())->get();
        $fees = self::cardFee($cardPence, $cardPayments);
        $net = $real + $membershipRevenue - $refunds;
        // Amendment 3: VAT shown on its own (the rate, if any, is in Settings; prices include it).
        $vatPct = Setting::int('vat_pct');
        $vat = $vatPct > 0 ? intdiv(($real + $membershipRevenue - $refunds) * $vatPct, 100 + $vatPct) : 0;
        $costs = [
            'Instant-win prizes' => $instantPrizes,
            'Draw prizes' => $drawPrizes,
            'Payment fees (estimated)' => $fees,
            'Promotions (bonus credit used)' => $bonusUsed,
        ];
        if ($vatPct > 0) {
            $costs['VAT ('.$vatPct.'%)'] = $vat;
        }
        // SOW 2.20: donations for competitions that closed in the period, shown only once any competition donates.
        $donations = (int) Competition::query()->whereNotNull('donation_cause')->whereBetween('closes_at', [$from, $to->lt(now()) ? $to : now()])->get()
            ->sum(fn (Competition $c) => Donations::amountFor($c, $this->state->sold($c)));
        if ($donations > 0) {
            $costs['Donations'] = $donations;
        }
        foreach (CostEntry::CATEGORIES as $k => $label) {
            $costs[$label.' (entered)'] = (int) $manual->where('category', $k)->sum('amount_pence');
        }
        $totalCosts = array_sum($costs);
        $profit = $net - $totalCosts;
        $grossProfit = $net - $instantPrizes - $drawPrizes;

        return [
            'grossSales' => $gross, 'realMoney' => $real, 'bonusUsed' => $bonusUsed, 'discounts' => $discounts, 'refunds' => $refunds,
            'membershipRevenue' => $membershipRevenue, 'netRevenue' => $net, 'orders' => $o()->count(),
            'entries' => ['Paid' => $paidEntries, 'Bundle free' => $bundleFree, 'Bonus' => $bonusEntries, 'Promotional (vouchers)' => $promoEntries, 'Postal' => $postal],
            'costs' => $costs, 'totalCosts' => $totalCosts,
            'costBasis' => ['actual' => (int) $manual->where('basis', 'actual')->sum('amount_pence'), 'estimated' => (int) $manual->where('basis', 'estimated')->sum('amount_pence') + $fees,
                'forecast' => (int) $manual->where('basis', 'forecast')->sum('amount_pence')],
            'entryDetail' => ['Paid with site credit (within Paid)' => min($creditEntries, $paidEntries), 'In instant-win competitions (within all of the above)' => $instantEntries],
            'grossProfit' => $grossProfit, 'grossMarginPct' => $net > 0 ? round($grossProfit * 100 / $net, 1) : null,
            'profit' => $profit, 'marginPct' => $net > 0 ? round($profit * 100 / $net, 1) : null,
            'vat' => $vat, 'vatPct' => $vatPct,
            // Amendment 3: what each entry actually brought in, and costs the figures don't include yet.
            'effectivePerTicket' => ($all = $paidEntries + $bundleFree + $bonusEntries + $promoEntries) > 0 ? intdiv($net, $all) : null,
            'missingCosts' => $this->missingCosts($from, $to, $manual),
            'asOf' => now()->toIso8601String(),
        ];
    }

    /**
     * Amendment 3: costs that aren't recorded yet, so the profit shown is known to be incomplete: ended draws with no
     * prize cost, sales channels with revenue but no marketing spend entered, and no running costs this period.
     *
     * @return list<string>
     */
    public function missingCosts(Carbon $from, Carbon $to, ?Collection $manual = null): array
    {
        $out = [];
        foreach (Competition::query()->published()->where('type', 'draw')->whereNull('prize_cost_pence')->where('closes_at', '<=', now())->whereBetween('closes_at', [$from, $to])->pluck('title') as $t) {
            $out[] = "{$t}: no prize cost entered (using the prize value).";
        }
        $manual ??= CostEntry::query()->whereDate('date', '>=', $from->copy()->timezone('Europe/London')->toDateString())->whereDate('date', '<=', $to->copy()->timezone('Europe/London')->toDateString())->get();
        $spendChannels = $manual->where('category', 'marketing')->pluck('channel')->filter()->unique()->all();
        $paidChannels = $this->paid($from, $to)->whereNotNull('channel')->where('channel', '!=', 'direct')->distinct()->pluck('channel')->all();
        foreach (array_diff($paidChannels, $spendChannels) as $ch) {
            $out[] = "Sales came from {$ch} but no {$ch} spend is entered for the period.";
        }
        if ($manual->where('category', 'operating')->isEmpty()) {
            $out[] = 'No running costs entered for the period.';
        }

        return array_values($out);
    }

    /**
     * Amendment 2: daily totals for the accounts, one row per UK day: sales, refunds, site credit used, wallet
     * balances at the end of the day and payment provider fees. A plain CSV / Excel layout that accounting and
     * bookkeeping software imports (or the journal() layout below).
     *
     * @return list<array<string, int|string>>
     */
    public function dailyTotals(Carbon $from, Carbon $to): array
    {
        $tz = 'Europe/London';
        $days = [];
        for ($d = $from->copy()->timezone($tz)->startOfDay(); $d->lte($to->copy()->timezone($tz)); $d->addDay()) {
            $days[$d->toDateString()] = ['start' => $d->copy()->utc(), 'end' => $d->copy()->endOfDay()->utc()];
        }
        // Wallet balances: the opening balance, then each day's movements.
        $bal = fn (Carbon $before) => LedgerEntry::query()->where('created_at', '<', $before)->selectRaw("bucket, COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount_pence ELSE -amount_pence END), 0) s")->groupBy('bucket')->pluck('s', 'bucket');
        $running = $bal($from)->map(fn ($v) => (int) $v)->all();
        $rows = [];
        foreach ($days as $date => $w) {
            $o = Order::query()->whereIn('status', ['paid', 'refunded'])->whereBetween('paid_at', [$w['start'], $w['end']]);
            $tickets = (clone $o)->whereIn('order_type', ['tickets', 'membership']);
            $card = (int) (clone $o)->sum('card_pence');
            $payments = (clone $o)->where('card_pence', '>', 0)->count();
            $moves = LedgerEntry::query()->whereBetween('created_at', [$w['start'], $w['end']])
                ->selectRaw("bucket, COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount_pence ELSE -amount_pence END), 0) s")->groupBy('bucket')->pluck('s', 'bucket');
            foreach ($moves as $b => $v) {
                $running[$b] = ($running[$b] ?? 0) + (int) $v;
            }
            $rows[] = [
                'Date' => $date,
                'Sales (entries and memberships)' => (int) (clone $tickets)->sum('total_pence'),
                'Paid by card' => $card,
                'Paid from wallet cash and winnings' => (int) (clone $tickets)->selectRaw('COALESCE(SUM(paid_deposit_pence + paid_winnings_pence), 0) s')->value('s'),
                'Site credit used (bonus)' => (int) (clone $tickets)->sum('paid_bonus_pence'),
                'Promo code discounts' => (int) (clone $tickets)->sum('discount_pence'),
                'Wallet top-ups' => (int) (clone $o)->where('order_type', 'deposit')->sum('total_pence'),
                'Refunds' => (int) Order::query()->where('status', 'refunded')->whereRaw('COALESCE(refunded_at, updated_at) BETWEEN ? AND ?', [$w['start'], $w['end']])->sum('card_pence'),
                'Payment fees (estimated)' => self::cardFee($card, $payments),
                'Withdrawals paid' => (int) Withdrawal::query()->where('status', 'paid')->whereBetween('decided_at', [$w['start'], $w['end']])->sum('amount_pence'),
                'Wallet cash at end of day' => (int) ($running['deposit'] ?? 0),
                'Wallet winnings at end of day' => (int) ($running['winnings'] ?? 0),
                'Site credit at end of day' => (int) ($running['bonus'] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * The same days as journal lines (Date, Reference, Description, Account, Debit, Credit, in pounds), for software
     * that imports manual journals. Account names are generic: map them to the chart of accounts once.
     *
     * @return list<list<string|float>>
     */
    public function journal(Carbon $from, Carbon $to): array
    {
        $out = [['Date', 'Reference', 'Description', 'Account', 'Debit', 'Credit']];
        $p = fn (int $pence) => round($pence / 100, 2);
        foreach ($this->dailyTotals($from, $to) as $d) {
            $ref = 'DAY-'.str_replace('-', '', $d['Date']);
            $lines = [
                ['Card clearing', $d['Paid by card'], 0], ['Player wallets (cash and winnings)', $d['Paid from wallet cash and winnings'], 0],
                ['Promotional credit', $d['Site credit used (bonus)'], 0], ['Competition sales', 0, $d['Sales (entries and memberships)']],
                ['Card clearing', $d['Wallet top-ups'], 0], ['Player wallets (cash and winnings)', 0, $d['Wallet top-ups']],
                ['Refunds', $d['Refunds'], 0], ['Card clearing', 0, $d['Refunds']],
                ['Payment fees', $d['Payment fees (estimated)'], 0], ['Card clearing', 0, $d['Payment fees (estimated)']],
            ];
            foreach ($lines as [$acc, $dr, $cr]) {
                if ($dr > 0 || $cr > 0) {
                    $out[] = [$d['Date'], $ref, 'Daily totals '.$d['Date'], $acc, $p($dr), $p($cr)];
                }
            }
        }

        return $out;
    }

    /** Sales for today, this week, month, year and all time (the headline row). */
    public function headline(): array
    {
        $out = [];
        foreach (['today', 'week', 'month', 'year', 'all'] as $p) {
            [$f, $t] = $this->range($p);
            $out[$p] = (int) $this->paid($f, $t)->sum('total_pence');
        }
        $target = Setting::int('monthly_revenue_target_pence');
        $monthStart = now('Europe/London')->startOfMonth()->utc();
        $thisMonth = (int) $this->paid($monthStart, now())->sum('total_pence');

        return $out + ['target' => $target ?: null, 'thisMonth' => $thisMonth,
            'targetPct' => $target ? round($thisMonth * 100 / $target, 1) : null];
    }

    /**
     * Competition level: live and recently closed competitions with sales speed, forecast sell-through and
     * sell-out time, final revenue forecast, profit or loss and break-even.
     */
    public function competitions(): Collection
    {
        return Competition::query()->published()->where('closes_at', '>', now()->subDays(14))->with('prizes')->get()
            ->map(fn (Competition $c) => $this->competitionRow($c))->sortByDesc('revenue')->values();
    }

    /** One competition's live figures (the Competitions tab row; also what the pricing assistant sees). */
    public function competitionRow(Competition $c): array
    {
        $since = now()->subDay();
        $sold = $this->state->sold($c);
        $lines = OrderLine::query()->where('competition_id', $c->id)->whereHas('order', fn ($q) => $q->where('status', 'paid'));
        $revenue = (int) (clone $lines)->sum('line_pence');
        $last24 = (int) (clone $lines)->whereHas('order', fn ($q) => $q->where('paid_at', '>=', $since))->sum('quantity');
        $perHour = $last24 / 24;
        $hoursLeft = max(0, now()->diffInSeconds($c->closes_at, false) / 3600);
        $left = max(0, $c->max_tickets - $sold);
        $forecastSold = (int) min($c->max_tickets, $sold + floor($perHour * $hoursLeft));
        $sellOutAt = $perHour > 0 && $left > 0 ? now()->addSeconds((int) ($left / $perHour * 3600)) : null;
        $prizeCost = $c->isInstant()
            ? (int) $c->prizes->sum(fn ($p) => $p->value_pence * $p->quantity) + (int) ($c->end_prize_value_pence ?? 0) * max(1, (int) $c->end_prize_count)
            : (int) ($c->prize_cost_pence ?? $c->end_prize_value_pence ?? 0);
        $paidOut = $c->isInstant() && $c->verity_ref ? (int) Winner::query()->whereHas('competition', fn ($q) => $q->where('ref', $c->verity_ref))
            ->where('type', 'instant')->where('status', 'active')->sum('prize_value_pence') : 0;
        // Break-even counts the donation as a cost too (SOW 2.20): the fixed part, each ticket and each milestone.
        $breakEven = $c->price_pence > 0 ? Donations::ticketsToCover($c, $prizeCost, (float) $c->price_pence) : null;
        $forecastRevenue = $sold > 0 ? (int) round($revenue / max(1, $sold) * $forecastSold) : $forecastSold * $c->price_pence;

        return [
            'id' => $c->id, 'title' => $c->title, 'slug' => $c->slug, 'type' => $c->type, 'status' => $this->state->status($c),
            'closesAt' => $c->closes_at, 'sold' => $sold, 'max' => $c->max_tickets, 'soldPct' => $c->max_tickets ? round($sold * 100 / $c->max_tickets, 1) : 0,
            'revenue' => $revenue, 'perHour' => round($perHour, 1), 'sellOutAt' => $sellOutAt,
            'forecastSold' => $forecastSold, 'forecastPct' => $c->max_tickets ? round($forecastSold * 100 / $c->max_tickets, 1) : 0,
            'forecastRevenue' => $forecastRevenue, 'prizeCost' => $prizeCost, 'paidOut' => $paidOut,
            'breakEvenTickets' => $breakEven,
            // SOW 2.20: the donation is a cost like the prize (zero where the competition doesn't donate).
            'donation' => $donation = Donations::amountFor($c, $sold), 'forecastDonation' => $forecastDonation = Donations::amountFor($c, $forecastSold),
            'profitSoFar' => $revenue - ($c->isInstant() ? $paidOut : 0) - $donation,
            'forecastProfit' => $forecastRevenue - $prizeCost - $forecastDonation,
            'atRisk' => $breakEven !== null && $forecastSold < $breakEven && $hoursLeft > 0,
            // Amendment 3: what's left, what each entry really brought in, and profit at each sell-through.
            'left' => $left,
            'effectivePerTicket' => $sold > 0 ? intdiv($revenue, $sold) : null,
            'scenarios' => collect([30, 40, 50, 60, 70, 80, 90, 100])->mapWithKeys(function ($pct) use ($c, $sold, $revenue, $prizeCost) {
                $tickets = (int) floor($c->max_tickets * $pct / 100);
                $perTicket = $sold > 0 ? $revenue / $sold : (float) $c->price_pence;
                $rev = (int) round($perTicket * $tickets);
                $fees = self::cardFee($rev, (int) ceil($rev / 1000));

                return [$pct => $rev - $prizeCost - $fees - Donations::amountFor($c, $tickets)];
            })->all(),
            // SOW 2.14 (during): against the saved plan, and what it takes to reach the target margin.
            'plan' => self::againstPlan($c, $sold, $forecastSold, $forecastRevenue - $prizeCost - $forecastDonation),
            'target' => self::toTarget($c, $sold, $revenue, $forecastSold, $prizeCost),
        ];
    }

    /** Live or final figures read against the competition's saved plan (null without one). */
    public static function againstPlan(Competition $c, int $sold, int $forecastSold, int $forecastProfit): ?array
    {
        $p = $c->plan;
        if (! is_array($p) || ! isset($p['expectedSold'])) {
            return null;
        }
        $start = $c->opens_at ?? $c->published_at ?? $c->created_at;
        $span = max(1, $start->diffInSeconds($c->closes_at));
        $gone = min(1, max(0, $start->diffInSeconds(now(), false) / $span));
        $byNow = (int) round($p['expectedSold'] * $gone);

        return ['expectedSold' => (int) $p['expectedSold'], 'expectedRevenue' => (int) ($p['expectedRevenue'] ?? 0), 'expectedProfit' => (int) ($p['expectedProfit'] ?? 0),
            'soldByNow' => $byNow, 'pacePct' => $byNow > 0 ? round($sold * 100 / $byNow, 1) : null,
            'forecastVsPlanProfit' => $forecastProfit - (int) ($p['expectedProfit'] ?? 0), 'savedAt' => $p['savedAt'] ?? null];
    }

    /**
     * Tickets needed at today's revenue per ticket to reach the target margin (Settings), and the average price the
     * rest of the forecast sales would need for it. Payment fees are allowed for; null where it can't be reached.
     */
    public static function toTarget(Competition $c, int $sold, int $revenue, int $forecastSold, int $prizeCost): array
    {
        $t = Setting::int('pricing_target_margin_pct');
        $keep = 1 - $t / 100 - max(0, Setting::int('payment_fee_bp')) / 10000;
        // The donation (SOW 2.20) is a cost like the prize: at the forecast for the revenue and price needed, and at
        // each number of tickets for how many are needed.
        $needRevenue = $keep > 0 ? (int) ceil(($prizeCost + Donations::amountFor($c, $forecastSold)) / $keep) : null;
        $perTicket = $sold > 0 ? $revenue / $sold : (float) $c->price_pence;
        $tickets = $keep > 0 && $perTicket > 0 ? Donations::ticketsToCover($c, $prizeCost, $perTicket * $keep) : null;
        $restSold = max(0, $forecastSold - $sold);
        $price = $needRevenue !== null && $restSold > 0 ? (int) ceil(max(0, $needRevenue - $revenue) / $restSold) : null;

        return ['marginPct' => $t, 'revenue' => $needRevenue, 'tickets' => $tickets !== null && $tickets <= $c->max_tickets ? $tickets : null,
            'reachable' => $tickets !== null && $tickets <= $c->max_tickets, 'priceForRest' => $price];
    }

    /**
     * SOW 2.14 (after): every finished competition closing in the period: final revenue, each cost, gross profit,
     * profit and margin, against its plan and against the average of earlier competitions of the same type.
     */
    public function finished(Carbon $from, Carbon $to): Collection
    {
        $rows = Competition::query()->published()->where('closes_at', '<=', now())->whereBetween('closes_at', [$from, $to])->with('prizes')
            ->orderBy('closes_at')->limit(500)->get()->map(function (Competition $c) {
                $sold = $this->state->sold($c);
                $lines = OrderLine::query()->where('competition_id', $c->id)->whereHas('order', fn ($q) => $q->where('status', 'paid'));
                $revenue = (int) (clone $lines)->sum('line_pence');
                $orders = (int) (clone $lines)->distinct()->count('order_id');
                $prizes = $c->isInstant()
                    ? ($c->verity_ref ? (int) Winner::query()->whereHas('competition', fn ($q) => $q->where('ref', $c->verity_ref))->where('status', 'active')->sum('prize_value_pence') : 0)
                    : (int) ($c->prize_cost_pence ?? $c->end_prize_value_pence ?? 0);
                $fees = self::cardFee($revenue, $orders);
                $marketing = (int) CostEntry::query()->where('competition_id', $c->id)->sum('amount_pence');
                $donation = Donations::amountFor($c, $sold); // SOW 2.20: a cost of the competition
                $profit = $revenue - $prizes - $fees - $marketing - $donation;

                return ['id' => $c->id, 'title' => $c->title, 'type' => $c->type, 'closedAt' => $c->closes_at, 'sold' => $sold, 'max' => (int) $c->max_tickets,
                    'soldPct' => $c->max_tickets ? round($sold * 100 / $c->max_tickets, 1) : 0, 'revenue' => $revenue, 'prizes' => $prizes, 'fees' => $fees,
                    'otherCosts' => $marketing, 'donation' => $donation, 'grossProfit' => $revenue - $prizes, 'profit' => $profit,
                    'marginPct' => $revenue > 0 ? round($profit * 100 / $revenue, 1) : null,
                    'plannedProfit' => is_array($c->plan) ? (int) ($c->plan['expectedProfit'] ?? 0) : null];
            })->values();
        // Against earlier ones of the same type: the average margin of those that closed before it.
        $seen = [];

        return $rows->map(function (array $r) use (&$seen) {
            $earlier = $seen[$r['type']] ?? [];
            $r['vsPlan'] = $r['plannedProfit'] !== null ? $r['profit'] - $r['plannedProfit'] : null;
            $r['avgEarlierMarginPct'] = $earlier ? round(array_sum($earlier) / count($earlier), 1) : null;
            $r['vsEarlierPts'] = $r['avgEarlierMarginPct'] !== null && $r['marginPct'] !== null ? round($r['marginPct'] - $r['avgEarlierMarginPct'], 1) : null;
            if ($r['marginPct'] !== null) {
                $seen[$r['type']][] = $r['marginPct'];
            }

            return $r;
        })->reverse()->values();
    }

    /** Best and worst performers by profit among competitions finished in the period (three each). */
    public function performers(Carbon $from, Carbon $to): array
    {
        $all = $this->finished($from, $to)->sortByDesc('profit')->values();

        return ['best' => $all->take(3)->values()->all(), 'worst' => $all->count() > 3 ? $all->reverse()->take(3)->values()->all() : []];
    }

    /** Customer level: new, active, repeat and inactive players, AOV, lifetime value, retention and repeat purchase. */
    public function customers(Carbon $from, Carbon $to, Carbon $prevFrom, Carbon $prevTo): array
    {
        $buyers = fn (Carbon $f, Carbon $t) => Order::query()->where('order_type', 'tickets')->where('status', 'paid')->where('total_pence', '>', 0)
            ->whereBetween('paid_at', [$f, $t])->distinct()->pluck('user_id');
        $now = $buyers($from, $to);
        $prev = $buyers($prevFrom, $prevTo);
        $ordersNow = $this->paid($from, $to)->where('total_pence', '>', 0)->get(['user_id', 'total_pence']);
        $counts = $ordersNow->countBy('user_id');
        $everPaid = Order::query()->where('order_type', 'tickets')->where('status', 'paid')->where('total_pence', '>', 0);
        $lifetime = (clone $everPaid)->selectRaw('user_id, SUM(card_pence + paid_deposit_pence + paid_winnings_pence) s')->groupBy('user_id')->pluck('s');
        $recent = (clone $everPaid)->where('paid_at', '>=', now()->subDays(30))->distinct()->pluck('user_id');
        $everIds = (clone $everPaid)->distinct()->pluck('user_id');

        return [
            'registered' => User::query()->where('is_admin', false)->where('is_staff', false)->count(),
            'new' => User::query()->where('is_admin', false)->where('is_staff', false)->whereBetween('created_at', [$from, $to])->count(),
            'active' => $now->count(),
            'repeat' => $counts->filter(fn ($n) => $n > 1)->count(),
            'inactive' => $everIds->diff($recent)->count(),
            'aov' => $ordersNow->count() ? intdiv((int) $ordersNow->sum('total_pence'), $ordersNow->count()) : 0,
            'ltv' => $lifetime->count() ? intdiv((int) $lifetime->sum(), $lifetime->count()) : 0,
            'retentionPct' => $prev->count() ? round($prev->intersect($now)->count() * 100 / $prev->count(), 1) : null,
            'repeatPct' => $now->count() ? round($counts->filter(fn ($n) => $n > 1)->count() * 100 / $now->count(), 1) : null,
            // SOW 2.14 detailed: how often players buy, the biggest spenders, how long since others bought, favourite
            // prize categories and what referrals brought in.
            'frequency' => ['1 order' => $counts->filter(fn ($n) => $n === 1)->count(), '2–3 orders' => $counts->filter(fn ($n) => $n >= 2 && $n <= 3)->count(),
                '4–9 orders' => $counts->filter(fn ($n) => $n >= 4 && $n <= 9)->count(), '10 or more' => $counts->filter(fn ($n) => $n >= 10)->count()],
            'ordersPerBuyer' => $now->count() ? round($ordersNow->count() / $now->count(), 1) : null,
            'topPlayers' => $this->topPlayers($from, $to),
            'lapsed' => $this->lapsed(),
            'categories' => $this->categories($from, $to),
            'referralsJoined' => Referral::query()->whereBetween('created_at', [$from, $to])->count(),
            'referralsQualified' => Referral::query()->where('status', 'rewarded')->whereBetween('rewarded_at', [$from, $to])->count(),
        ];
    }

    /** The ten biggest spenders (real money) in the period. */
    private function topPlayers(Carbon $from, Carbon $to): array
    {
        $rows = $this->paid($from, $to)->where('total_pence', '>', 0)->selectRaw('user_id, COUNT(*) n, SUM(card_pence + paid_deposit_pence + paid_winnings_pence) s')
            ->groupBy('user_id')->orderByDesc('s')->limit(10)->get();
        $users = User::query()->whereIn('id', $rows->pluck('user_id'))->get(['id', 'first_name', 'last_name', 'email'])->keyBy('id');

        return $rows->map(fn ($r) => ['id' => (int) $r->user_id, 'name' => trim(($users[$r->user_id]->first_name ?? '').' '.($users[$r->user_id]->last_name ?? '')),
            'email' => $users[$r->user_id]->email ?? '', 'orders' => (int) $r->n, 'spend' => (int) $r->s])->all();
    }

    /** Players who have bought before, by how long since their last order. */
    private function lapsed(): array
    {
        $last = Order::query()->where('order_type', 'tickets')->where('status', 'paid')->where('total_pence', '>', 0)
            ->selectRaw('user_id, MAX(paid_at) l')->groupBy('user_id')->pluck('l');
        $days = $last->map(fn ($l) => Carbon::parse($l)->diffInDays(now()));

        return ['30–59 days' => $days->filter(fn ($d) => $d >= 30 && $d < 60)->count(), '60–89 days' => $days->filter(fn ($d) => $d >= 60 && $d < 90)->count(),
            '90 days or more' => $days->filter(fn ($d) => $d >= 90)->count()];
    }

    /** Prize categories (a competition's tags): revenue, entries and different buyers in the period. */
    private function categories(Carbon $from, Carbon $to): array
    {
        $lines = OrderLine::query()->with(['competition:id,tags,type', 'order:id,user_id'])->whereHas('order', fn ($q) => $q->where('status', 'paid')->whereBetween('paid_at', [$from, $to])->where('total_pence', '>', 0))
            ->get(['id', 'order_id', 'competition_id', 'quantity', 'line_pence']);
        $out = [];
        foreach ($lines as $l) {
            $tags = (array) ($l->competition?->tags ?: [$l->competition?->type === 'instant' ? 'Instant wins' : 'Uncategorised']);
            foreach ($tags as $tag) {
                $out[$tag] ??= ['revenue' => 0, 'entries' => 0, 'buyers' => []];
                $out[$tag]['revenue'] += (int) $l->line_pence;
                $out[$tag]['entries'] += (int) $l->quantity;
                $out[$tag]['buyers'][$l->order?->user_id] = true;
            }
        }
        $out = array_map(fn ($r) => ['revenue' => $r['revenue'], 'entries' => $r['entries'], 'buyers' => count($r['buyers'])], $out);
        uasort($out, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);

        return $out;
    }

    /** Marketing: spend (entered costs), revenue and new customers by channel, return on ad spend, cost per new customer. */
    public function marketing(Carbon $from, Carbon $to): array
    {
        [$fd, $td] = [$from->copy()->timezone('Europe/London')->toDateString(), $to->copy()->timezone('Europe/London')->toDateString()];
        $spend = CostEntry::query()->where('category', 'marketing')->whereDate('date', '>=', $fd)->whereDate('date', '<=', $td)->get()->groupBy(fn ($c) => $c->channel ?: 'other')
            ->map(fn ($g) => (int) $g->sum('amount_pence'));
        $orders = $this->paid($from, $to)->where('total_pence', '>', 0)->get(['user_id', 'channel', 'card_pence', 'paid_deposit_pence', 'paid_winnings_pence', 'paid_at']);
        $revenue = $orders->groupBy(fn ($o) => $o->channel ?: 'direct')->map(fn ($g) => (int) $g->sum(fn ($o) => $o->card_pence + $o->paid_deposit_pence + $o->paid_winnings_pence));
        // A new customer: their first ever paid order falls in the period; credited to that order's channel.
        $firsts = Order::query()->where('order_type', 'tickets')->where('status', 'paid')->where('total_pence', '>', 0)
            ->selectRaw('user_id, MIN(paid_at) first_at')->groupBy('user_id')->havingBetween('first_at', [$from, $to])->pluck('first_at', 'user_id');
        $newBy = $orders->filter(fn ($o) => isset($firsts[$o->user_id]) && $o->paid_at->equalTo(Carbon::parse($firsts[$o->user_id])))
            ->unique('user_id')->groupBy(fn ($o) => $o->channel ?: 'direct')->map->count();
        $channels = collect([...$spend->keys(), ...$revenue->keys(), ...$newBy->keys()])->unique()->values();
        // Amendment 3: checkout conversion (paid / started) and profit by channel, after an equal share of prize cost and fees.
        $started = Order::query()->where('order_type', 'tickets')->whereBetween('created_at', [$from, $to])->selectRaw("COALESCE(channel, 'direct') ch, COUNT(*) n, SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) p")
            ->groupBy('ch')->get()->keyBy('ch');
        $co = $this->company($from, $to);
        $costShare = $co['netRevenue'] > 0 ? ($co['costs']['Instant-win prizes'] + $co['costs']['Draw prizes'] + $co['costs']['Payment fees (estimated)']) / $co['netRevenue'] : 0;
        $rows = $channels->map(fn ($ch) => [
            'conversionPct' => isset($started[$ch]) && $started[$ch]->n > 0 ? round($started[$ch]->p * 100 / $started[$ch]->n, 1) : null,
            'profit' => (int) round(($revenue[$ch] ?? 0) * (1 - $costShare)) - ($spend[$ch] ?? 0),
            'channel' => $ch, 'spend' => $spend[$ch] ?? 0, 'revenue' => $revenue[$ch] ?? 0, 'newCustomers' => $newBy[$ch] ?? 0,
            'roas' => ($spend[$ch] ?? 0) > 0 ? round(($revenue[$ch] ?? 0) / $spend[$ch], 2) : null,
            'cpa' => ($newBy[$ch] ?? 0) > 0 && ($spend[$ch] ?? 0) > 0 ? intdiv($spend[$ch], $newBy[$ch]) : null,
        ])->sortByDesc('revenue')->values();
        $totalSpend = (int) $spend->sum();
        $totalNew = (int) $newBy->sum();

        return ['rows' => $rows->all(), 'spend' => $totalSpend, 'revenue' => (int) $revenue->sum(), 'newCustomers' => $totalNew,
            'roas' => $totalSpend > 0 ? round($revenue->sum() / $totalSpend, 2) : null, 'cpa' => $totalNew && $totalSpend ? intdiv($totalSpend, $totalNew) : null];
    }

    /** Operations: things that need attention now. */
    public function operations(Carbon $from, Carbon $to): array
    {
        $instant = InstantPrize::query()->selectRaw('COALESCE(SUM(quantity), 0) q')->value('q');
        $won = Winner::query()->where('type', 'instant')->where('status', 'active')->count();

        return [
            'failedPayments' => Order::query()->where('status', 'failed')->whereBetween('created_at', [$from, $to])->count(),
            'pendingOrders' => Order::query()->whereIn('status', Order::UNPAID)->count(),
            'needsAttention' => Order::query()->where('needs_attention', true)->count(),
            'prizesToSend' => PrizeClaim::query()->where('status', 'open')->count(),
            'instantAwarded' => $won, 'instantRemaining' => max(0, (int) $instant - $won),
            'openDisputes' => Dispute::query()->whereIn('status', ['open', 'evidence_sent'])->count(),
            'referralsToReview' => Referral::query()->where('status', 'review')->count(),
            'busyIps' => Order::query()->whereNotNull('ip')->where('created_at', '>=', now()->subHour())->selectRaw('ip, COUNT(*) n')->groupBy('ip')
                ->having('n', '>', 20)->pluck('n', 'ip')->all(),
            // Amendment 3: complaints, system errors and urgent tasks.
            'complaints' => ContactMessage::query()->whereNull('handled_at')->where('kind', 'complaint')->count(),
            'unansweredMessages' => ContactMessage::query()->whereNull('handled_at')->count(),
            'systemErrors' => (Schema::hasTable('failed_jobs') ? (int) DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count() : 0)
                + Order::query()->where('needs_attention', true)->where('updated_at', '>=', now()->subDay())->count(),
            'urgent' => $this->urgent(),
        ];
    }

    /**
     * Amendment 3: what needs a person now, each with where to deal with it.
     *
     * @return list<array{label: string, count: int, url: string}>
     */
    public function urgent(): array
    {
        $rows = [
            ['Orders needing attention', Order::query()->where('needs_attention', true)->where('status', 'paid')->count(), '/admin/orders'],
            ['Player protection flags', HarmFlag::query()->whereNull('reviewed_at')->count(), '/admin/player-protection'],
            ['ID checks waiting', IdCheck::query()->where('status', 'pending')->count(), '/admin/id-checks'],
            ['Prizes to send', PrizeClaim::query()->where('status', 'open')->count(), '/admin/prize-claims'],
            ['Disputes due within 3 days', Dispute::query()->whereIn('status', ['open', 'evidence_sent'])->whereNotNull('respond_by')->where('respond_by', '<=', now()->addDays(3))->count(), '/admin/disputes'],
            ['Pricing suggestions to review', PricingRecommendation::query()->where('status', 'pending')->count(), '/admin/pricing-assistant'],
            ['Withdrawals to pay', Withdrawal::query()->where('status', 'requested')->count(), '/admin/withdrawals'],
            ['Unanswered messages', ContactMessage::query()->whereNull('handled_at')->count(), '/admin/contact-messages'],
        ];

        return array_values(array_map(fn ($r) => ['label' => $r[0], 'count' => $r[1], 'url' => $r[2]], array_filter($rows, fn ($r) => $r[1] > 0)));
    }

    /** Instant wins by game: plays, winners, prizes paid and still to win, cost against revenue. */
    public function instantWins(Carbon $from, Carbon $to): array
    {
        return Competition::query()->published()->where('type', 'instant')->get()->groupBy('game')->map(function ($comps, $game) use ($from, $to) {
            $refs = $comps->pluck('verity_ref')->filter()->all();
            $lines = OrderLine::query()->whereIn('competition_id', $comps->pluck('id'))->whereHas('order', fn ($q) => $q->where('status', 'paid')->whereBetween('paid_at', [$from, $to]));
            $wins = Winner::query()->whereHas('competition', fn ($q) => $q->whereIn('ref', $refs))->where('type', 'instant')->where('status', 'active')->whereBetween('created_at', [$from, $to]);
            $pool = (int) InstantPrize::query()->whereHas('competition', fn ($q) => $q->whereIn('ref', $refs))->selectRaw('COALESCE(SUM(quantity * value_pence), 0) s')->value('s');
            $paidAll = (int) Winner::query()->whereHas('competition', fn ($q) => $q->whereIn('ref', $refs))->where('type', 'instant')->where('status', 'active')->sum('prize_value_pence');
            $revenue = (int) (clone $lines)->sum('line_pence');
            $cost = (int) (clone $wins)->sum('prize_value_pence');

            return ['game' => $game ?: '—', 'plays' => (int) (clone $lines)->sum('quantity'), 'winners' => (clone $wins)->count(), 'prizesPaid' => $cost,
                'prizesLeft' => max(0, $pool - $paidAll), 'revenue' => $revenue, 'profit' => $revenue - $cost];
        })->values()->all();
    }

    /** Promotions and bundles: free and bonus entries given, their value at ticket price, promo-code discounts. */
    public function promotions(Carbon $from, Carbon $to): array
    {
        $lines = OrderLine::query()->whereHas('order', fn ($q) => $q->whereIn('status', ['paid', 'refunded'])->whereBetween('paid_at', [$from, $to]));
        $value = fn ($q) => (int) $q->selectRaw('COALESCE(SUM((free_quantity + bonus_quantity) * unit_pence), 0) s')->value('s');
        $vouchers = (int) (clone $lines)->where('line_pence', 0)->selectRaw('COALESCE(SUM(quantity * unit_pence), 0) s')->value('s');
        $revenue = (int) $this->paid($from, $to)->sum('total_pence');
        $promoCost = $value(clone $lines) + $vouchers + (int) $this->paid($from, $to)->sum('discount_pence') + (int) $this->paid($from, $to)->sum('paid_bonus_pence');
        $budgetPct = Setting::int('promo_budget_pct');

        return [
            'bundleFreeTickets' => (int) (clone $lines)->sum('free_quantity'), 'bonusTickets' => (int) (clone $lines)->sum('bonus_quantity'),
            'bundleAndBonusValue' => $value(clone $lines), 'voucherValue' => $vouchers,
            'promoCodeDiscounts' => (int) $this->paid($from, $to)->sum('discount_pence'), 'bonusCreditSpent' => (int) $this->paid($from, $to)->sum('paid_bonus_pence'),
            'promoCost' => $promoCost, 'promoPctOfRevenue' => $revenue ? round($promoCost * 100 / $revenue, 1) : null,
            'budgetPct' => $budgetPct ?: null, 'overBudget' => $budgetPct > 0 && $revenue > 0 && $promoCost * 100 / $revenue > $budgetPct,
        ];
    }

    /** Loyalty, memberships and referrals: what each programme gives out and what it brings in. */
    public function programmes(Carbon $from, Carbon $to): array
    {
        $members = Membership::query()->where('status', 'active')->with('tier')->get();

        return [
            'pointsIssued' => (int) LoyaltyEntry::query()->where('points', '>', 0)->whereIn('kind', ['earn', 'bonus', 'adjust'])->whereBetween('created_at', [$from, $to])->sum('points'),
            'pointsRedeemed' => -(int) LoyaltyEntry::query()->where('kind', 'redeem')->whereBetween('created_at', [$from, $to])->sum('points'),
            'pointsOutstanding' => (int) LoyaltyEntry::query()->sum('points'),
            'loyaltyCreditGiven' => (int) LedgerEntry::query()->where('reference', 'like', 'loyalty:%')->whereBetween('created_at', [$from, $to])->sum('amount_pence'),
            'activeMembers' => $members->count(),
            'mrr' => (int) $members->sum(fn ($m) => $m->tier->price_pence),
            'membershipsStarted' => Membership::query()->whereBetween('started_at', [$from, $to])->count(),
            'membershipsEnded' => Membership::query()->whereIn('status', ['cancelled', 'lapsed'])->whereBetween('ended_at', [$from, $to])->count(),
            'membershipPerksCredit' => (int) LedgerEntry::query()->where('reference', 'like', 'membership:%')->whereBetween('created_at', [$from, $to])->sum('amount_pence'),
            'referralsRewarded' => Referral::query()->where('status', 'rewarded')->whereBetween('rewarded_at', [$from, $to])->count(),
            'referralCredit' => (int) ReferralReward::query()->where('type', 'credit')->where('status', 'given')->whereBetween('created_at', [$from, $to])->sum('amount')
                + (int) LedgerEntry::query()->where('reference', 'like', 'referral:%')->whereNull('order_id')->whereBetween('created_at', [$from, $to])->where('reason', 'Refer a friend')->sum('amount_pence'),
            'referralTickets' => (int) ReferralReward::query()->where('type', 'tickets')->where('status', 'given')->whereBetween('created_at', [$from, $to])->sum('amount'),
        ];
    }

    /** Finance: refunds, chargebacks, wallet balances owed to players, and how settlements match our orders. */
    public function finance(Carbon $from, Carbon $to): array
    {
        $bal = fn (string $bucket) => (int) LedgerEntry::query()->where('bucket', $bucket)->selectRaw("COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount_pence ELSE -amount_pence END), 0) s")->value('s');

        return [
            'refunds' => (int) Order::query()->where('status', 'refunded')->whereRaw('COALESCE(refunded_at, updated_at) BETWEEN ? AND ?', [$from, $to])->sum('card_pence'),
            'chargebacks' => Dispute::query()->where('kind', 'chargeback')->whereBetween('created_at', [$from, $to])->count(),
            'chargebacksLost' => (int) Dispute::query()->where('kind', 'chargeback')->whereIn('status', ['lost', 'accepted'])->whereBetween('closed_at', [$from, $to])->sum('amount_pence'),
            'walletCash' => $bal('deposit'), 'walletWinnings' => $bal('winnings'), 'walletBonus' => $bal('bonus'),
            'cardTaken' => (int) Order::query()->whereIn('status', ['paid', 'refunded'])->whereBetween('paid_at', [$from, $to])->sum('card_pence'),
            // Settlement dates are UK days.
            'settled' => (int) SettlementLine::query()->whereDate('settled_on', '>=', $from->copy()->timezone('Europe/London')->toDateString())
                ->whereDate('settled_on', '<=', $to->copy()->timezone('Europe/London')->toDateString())->sum('amount_pence'),
            'unmatched' => SettlementLine::query()->where('match', '!=', 'matched')->count(),
            'prizesToSend' => PrizeClaim::query()->where('status', 'open')->count(),
        ];
    }

    /** Cohorts: players by the month they joined, and the share who bought in each month after. */
    public function cohorts(int $months = 6): array
    {
        $out = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $start = now('Europe/London')->startOfMonth()->subMonths($i);
            $ids = User::query()->where('is_admin', false)->whereBetween('created_at', [$start->copy()->utc(), $start->copy()->endOfMonth()->utc()])->pluck('id');
            $row = ['cohort' => $start->format('M Y'), 'players' => $ids->count(), 'months' => []];
            for ($m = 0; $m <= $i; $m++) {
                $ms = $start->copy()->addMonths($m);
                $bought = $ids->isEmpty() ? 0 : Order::query()->whereIn('user_id', $ids)->where('order_type', 'tickets')->where('status', 'paid')
                    ->whereBetween('paid_at', [$ms->copy()->utc(), $ms->copy()->endOfMonth()->utc()])->distinct()->count('user_id');
                $row['months'][] = $ids->count() ? round($bought * 100 / $ids->count()) : null;
            }
            $out[] = $row;
        }

        return $out;
    }

    /** Sales trend: hourly (last 48 hours), daily (last 30 days) or weekly (last 12 weeks). @return array<string,int> */
    public function trend(string $by, ?Competition $c = null): array
    {
        [$n, $step, $fmt] = match ($by) {
            'hour' => [48, 'hour', 'D H:00'], 'week' => [12, 'week', 'j M'], default => [30, 'day', 'j M'],
        };
        $start = now('Europe/London')->startOf($step)->sub($step, $n - 1);
        $buckets = [];
        for ($i = 0; $i < $n; $i++) {
            $buckets[$start->copy()->add($step, $i)->format($fmt)] = 0;
        }
        // SOW 2.14 (during): for one competition, what its lines brought in; otherwise every paid ticket order.
        $rows = $c
            ? OrderLine::query()->join('orders', 'orders.id', '=', 'order_lines.order_id')->where('order_lines.competition_id', $c->id)
                ->where('orders.status', 'paid')->where('orders.paid_at', '>=', $start->copy()->utc())->get(['orders.paid_at as paid_at', 'order_lines.line_pence as total_pence'])
            : Order::query()->where('order_type', 'tickets')->where('status', 'paid')->where('paid_at', '>=', $start->copy()->utc())->get(['paid_at', 'total_pence']);
        $rows->each(function ($o) use (&$buckets, $step, $fmt) {
            $k = Carbon::parse($o->paid_at)->timezone('Europe/London')->startOf($step)->format($fmt);
            if (isset($buckets[$k])) {
                $buckets[$k] += (int) $o->total_pence;
            }
        });

        return $buckets;
    }

    /** Order-level rows for exports. */
    public function orderRows(Carbon $from, Carbon $to, bool $people = true): array
    {
        $rows = [['Order', 'Type', 'Status', 'Paid (UK)', $people ? 'Player email' : 'Player', 'Total £', 'Card £', 'Wallet cash £', 'Bonus £', 'Winnings £', 'Discount £', 'Promo code', 'Channel', 'Tickets']];
        Order::query()->with('user:id,email', 'lines')->whereIn('status', ['paid', 'refunded'])->whereBetween('paid_at', [$from, $to])->orderBy('paid_at')->orderBy('id')
            ->chunk(500, function ($orders) use (&$rows, $people) {
                foreach ($orders as $o) {
                    $rows[] = [$o->number, $o->order_type, $o->status, $o->paid_at?->timezone('Europe/London')->format('Y-m-d H:i'),
                        $people ? $o->user?->email : ($o->user_id ? 'Player '.$o->user_id : null), // SOW 2.16: figures only names no one
                        $o->total_pence / 100, $o->card_pence / 100, $o->paid_deposit_pence / 100, $o->paid_bonus_pence / 100, $o->paid_winnings_pence / 100,
                        $o->discount_pence / 100, $o->promo_code, $o->channel, (int) $o->lines->sum('quantity')];
                }
            });

        return $rows;
    }
}
