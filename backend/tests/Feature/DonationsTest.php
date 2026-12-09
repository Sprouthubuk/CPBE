<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Donations;
use App\Services\ProfitPlanner;
use App\Services\Reports;
use Illuminate\Support\Str;
use Tests\TestCase;

/** SOW 2.20 (9 Dec 2026): donations per competition, each part shown or hidden, and recorded in the reports. */
class DonationsTest extends TestCase
{
    private function donating(array $attrs = [])
    {
        return $this->competition('draw', $attrs + [
            'max_tickets' => 1000, 'max_per_person' => 1000, 'price_pence' => 100,
            'donation_cause' => 'The Children’s Hospital', 'donation_fixed_pence' => 5000, 'donation_per_ticket_pence' => 10,
            'donation_milestones' => [['tickets' => 500, 'pence' => 20000], ['tickets' => 50, 'pence' => 2500]],
            'donation_target_pence' => 50000, 'show_donation' => true,
        ]);
    }

    private function buy($u, $c, int $quantity)
    {
        return $this->actingAs($u)->postJson('/api/checkout', ['lines' => [['competitionId' => $c->id, 'quantity' => $quantity]],
            'payWith' => 'wallet', 'useWallet' => true, 'requestId' => (string) Str::uuid()]);
    }

    public function test_the_amount_is_the_fixed_part_plus_each_ticket_plus_each_milestone_reached(): void
    {
        $c = $this->donating();
        $this->assertSame(5000, Donations::amountFor($c, 0));
        $this->assertSame(5000 + 490, Donations::amountFor($c, 49));
        $this->assertSame(5000 + 500 + 2500, Donations::amountFor($c, 50), 'the 50-ticket milestone is reached');
        $this->assertSame(5000 + 5000 + 2500 + 20000, Donations::amountFor($c, 500));
        $this->assertSame(0, Donations::amountFor($this->competition('draw'), 500), 'no donation set up');
        $this->assertSame(0, Donations::amountFor($this->donating(['donation_cause' => ' ']), 500), 'no cause, no donation');
    }

    public function test_the_competition_page_shows_only_the_parts_switched_on(): void
    {
        $u = $this->player();
        $this->topUp($u, 20000);
        $c = $this->donating();
        $this->buy($u, $c, 60)->assertCreated();
        $this->app['auth']->forgetGuards();
        $get = fn () => $this->getJson('/api/competitions/'.$c->slug)->assertOk()->json('donation');

        $d = $get();
        $this->assertSame(['The Children’s Hospital', 5000 + 600 + 2500, 50000, 16, 10], [$d['cause'], $d['amountPence'], $d['targetPence'], $d['percent'], $d['perTicketPence']]);
        $this->assertSame([['tickets' => 50, 'pence' => 2500], ['tickets' => 500, 'pence' => 20000]], $d['milestones']);
        $this->assertSame(['tickets' => 500, 'pence' => 20000], $d['nextMilestone']);

        $c->update(['show_donation_target' => false, 'show_donation_progress' => false, 'show_donation_milestones' => false]);
        $d = $get();
        $this->assertSame([null, null, null, null], [$d['targetPence'], $d['percent'], $d['milestones'], $d['nextMilestone']]);
        $this->assertSame(8100, $d['amountPence']);

        $c->update(['show_donation' => false]);
        $this->assertNull($get(), 'switched off: nothing about it is sent');
    }

    public function test_reports_record_the_donation_as_a_cost(): void
    {
        $u = $this->player();
        $this->topUp($u, 20000);
        $c = $this->donating(['prize_cost_pence' => 10000]);
        $this->buy($u, $c, 100)->assertCreated();

        $row = app(Reports::class)->competitionRow($c->refresh());
        $this->assertSame(5000 + 1000 + 2500, $row['donation']);
        $this->assertSame($row['revenue'] - 8500, $row['profitSoFar']);
        $this->assertSame($row['forecastRevenue'] - 10000 - $row['forecastDonation'], $row['forecastProfit']);

        $this->travelTo($c->closes_at->addHour());
        $company = app(Reports::class)->company(...app(Reports::class)->range('month'));
        $this->assertSame(8500, $company['costs']['Donations']);
    }

    /** Triple check (9 Dec): the after review, break-even, target and the planner all count the donation too. */
    public function test_the_finished_review_break_even_target_and_planner_all_count_the_donation(): void
    {
        $u = $this->player();
        $this->topUp($u, 20000);
        // £1 tickets, £100 prize, £50 fixed + 10p a ticket + £25 at 50 sold + £200 at 500 sold.
        $c = $this->donating(['prize_cost_pence' => 10000]);
        $this->buy($u, $c, 100)->assertCreated();

        $row = app(Reports::class)->competitionRow($c->refresh());
        // Break-even: 100p a ticket against £100 prize + £50 + 10p each (+£25 from 50): n*90 >= 17500 -> 195 tickets.
        $this->assertSame(195, $row['breakEvenTickets']);
        $this->assertLessThanOrEqual(195 * 100, 10000 + Donations::amountFor($c, 195));
        $this->assertGreaterThan(194 * 100, 10000 + Donations::amountFor($c, 194));

        $target = Reports::toTarget($c, 100, 10000, 1000, 10000);
        $keep = 1 - $target['marginPct'] / 100 - max(0, Setting::int('payment_fee_bp')) / 10000;
        $this->assertNotNull($target['tickets']);
        $this->assertGreaterThanOrEqual(10000 + Donations::amountFor($c, $target['tickets']), (int) floor($target['tickets'] * 100 * $keep) + 1,
            'the tickets for the target margin cover the donation at that many tickets');

        $this->travelTo($c->closes_at->addHour());
        $fin = app(Reports::class)->finished(...array_slice(app(Reports::class)->range('month'), 0, 2))->firstWhere('id', $c->id);
        $this->assertSame(8500, $fin['donation']);
        $this->assertSame($fin['revenue'] - $fin['prizes'] - $fin['fees'] - $fin['otherCosts'] - 8500, $fin['profit']);

        // Before: the planner takes a fixed amount, an amount per ticket and the milestones, and counts them as costs.
        $plan = ProfitPlanner::model(['prizeCost' => 10000, 'ticketPrice' => 100, 'maxTickets' => 1000, 'freeSharePct' => 0, 'promoSharePct' => 0,
            'marketing' => 0, 'feeBp' => 0, 'feeFixed' => 0, 'donationFixed' => 5000, 'donationPerTicket' => 10, 'donationMilestones' => [['tickets' => 500, 'pence' => 20000]]]);
        $at50 = collect($plan['levels'])->firstWhere('pct', 50);
        $this->assertSame(5000 + 5000 + 20000, $at50['donation']);
        $this->assertSame(50000 - 10000 - 30000, $at50['profit']);
    }
}
