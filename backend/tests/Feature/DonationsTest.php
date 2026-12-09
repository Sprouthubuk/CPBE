<?php

namespace Tests\Feature;

use App\Services\Donations;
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
}
