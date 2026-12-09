<?php

namespace App\Services;

use App\Models\Competition;

/**
 * SOW 2.20: what a competition donates, worked out only here. A fixed amount, plus an amount for every ticket sold,
 * plus each sales milestone reached ("if 5,000 tickets are sold, £500 is donated"). Tickets sold means every
 * confirmed entry, paid or free, as the competition page counts them. The Client makes the donation itself.
 */
class Donations
{
    public function __construct(private CompetitionState $state) {}

    public static function isSetUp(Competition $c): bool
    {
        return trim((string) $c->donation_cause) !== ''
            && ((int) $c->donation_fixed_pence > 0 || (int) $c->donation_per_ticket_pence > 0 || self::milestones($c) !== []);
    }

    /** @return list<array{tickets:int, pence:int}> sorted by tickets */
    public static function milestones(Competition $c): array
    {
        $m = collect((array) ($c->donation_milestones ?? []))
            ->map(fn ($r) => ['tickets' => (int) ($r['tickets'] ?? 0), 'pence' => (int) ($r['pence'] ?? 0)])
            ->filter(fn ($r) => $r['tickets'] > 0 && $r['pence'] > 0)->sortBy('tickets')->values()->all();

        return $m;
    }

    /** The amount for a given number of tickets sold (now, or a forecast). */
    public static function amountFor(Competition $c, int $sold): int
    {
        if (! self::isSetUp($c)) {
            return 0;
        }
        $reached = array_sum(array_map(fn ($r) => $sold >= $r['tickets'] ? $r['pence'] : 0, self::milestones($c)));

        return (int) $c->donation_fixed_pence + (int) $c->donation_per_ticket_pence * max(0, $sold) + $reached;
    }

    /**
     * The fewest tickets for which what they bring in covers the other costs and the donation at that many tickets:
     * n × $perTicket ≥ $otherCosts + amountFor(n). Null if no number does (the donation per ticket is as much as a
     * ticket brings in). Worked out per milestone band, so it's exact and quick.
     */
    public static function ticketsToCover(Competition $c, int $otherCosts, float $perTicket): ?int
    {
        $on = self::isSetUp($c);
        $fixed = $on ? (int) $c->donation_fixed_pence : 0;
        $net = $perTicket - ($on ? (int) $c->donation_per_ticket_pence : 0);
        if ($net <= 0) {
            return null;
        }
        $bands = $on ? self::milestones($c) : [];
        $reached = 0;
        $from = 0;
        foreach ([...$bands, null] as $next) {
            $n = max($from, (int) ceil(($otherCosts + $fixed + $reached) / $net - 1e-9));
            if ($next === null || $n < $next['tickets']) {
                return $n;
            }
            $from = $next['tickets'];
            $reached += $next['pence'];
        }

        return null;
    }

    public function amountNow(Competition $c): int
    {
        return self::amountFor($c, $this->state->sold($c));
    }

    /** What the competition page shows: only the parts the Client switched on. Null when there's nothing to show. */
    public function forPlayers(Competition $c): ?array
    {
        if (! $c->show_donation || ! self::isSetUp($c)) {
            return null;
        }
        $sold = $this->state->sold($c);
        $amount = self::amountFor($c, $sold);
        $target = (int) $c->donation_target_pence > 0 ? (int) $c->donation_target_pence : null;
        $next = collect(self::milestones($c))->first(fn ($r) => $r['tickets'] > $sold);

        return [
            'cause' => $c->donation_cause,
            'amountPence' => $amount,
            'targetPence' => $c->show_donation_target ? $target : null,
            'percent' => $c->show_donation_progress && $target ? min(100, intdiv($amount * 100, $target)) : null,
            'perTicketPence' => (int) $c->donation_per_ticket_pence > 0 ? (int) $c->donation_per_ticket_pence : null,
            'milestones' => $c->show_donation_milestones ? self::milestones($c) : null,
            'nextMilestone' => $c->show_donation_milestones && $next ? $next : null,
        ];
    }
}
