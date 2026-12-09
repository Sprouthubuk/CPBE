<?php

namespace Tests\Feature;

use App\Filament\Pages\BusinessReports;
use App\Filament\Pages\ProfitPlanner as PlannerPage;
use App\Filament\Resources\ReportsAdmin\Pages\ListCostEntries;
use App\Models\AdminAction;
use App\Models\Competition;
use App\Models\CostEntry;
use App\Models\MembershipTier;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders;
use App\Services\ProfitPlanner;
use App\Services\Reports;
use App\Services\Wallet;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** SOW 2.14 (final, 1 Dec 2026): plans, before/during/after analysis, targets, entries by type, customers, PDFs. */
class FinalSowReportsTest extends TestCase
{
    private function sale(User $u, Competition $c, int $tickets): Order
    {
        $this->topUp($u, $tickets * $c->price_pence);
        $this->app['auth']->forgetGuards();
        $r = $this->actingAs($u, 'sanctum')->postJson('/api/checkout', ['lines' => [['competitionId' => $c->id, 'quantity' => $tickets]], 'payWith' => 'wallet', 'useWallet' => true, 'requestId' => (string) Str::uuid()])->assertCreated();
        $this->app['auth']->forgetGuards();

        return Order::query()->where('number', $r->json('order.number'))->firstOrFail();
    }

    private function adminIn(string $role = 'admin'): User
    {
        Filament::setCurrentPanel('admin');
        $this->app['auth']->forgetGuards();
        $a = User::factory()->admin()->create(['admin_role' => $role]);
        $a->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $this->actingAs($a->refresh());

        return $a;
    }

    public function test_the_planner_gives_the_price_and_tickets_for_a_target_margin_or_profit(): void
    {
        $r = ProfitPlanner::model(['prizeCost' => 100000, 'ticketPrice' => 100, 'maxTickets' => 2000, 'freeSharePct' => 0, 'promoSharePct' => 0, 'marketing' => 0,
            'feeBp' => 0, 'feeFixed' => 0, 'expectedSellPct' => 50, 'targetMarginPct' => 25, 'targetProfit' => 50000]);
        // 1,000 tickets expected: £1,000 revenue against a £1,000 prize, so no profit at £1.
        $this->assertSame([1000, 100000, 0], [$r['expected']['sold'], $r['expected']['revenue'], $r['expected']['profit']]);
        $this->assertSame(125, $r['priceFor'][20], '£1.25 gives £250 profit on £1,250: 20%');
        $this->assertSame(134, $r['priceFor'][25]);
        $this->assertSame(1500, $r['forTargetProfit']['tickets']);
        $this->assertSame(150, $r['forTargetProfit']['price']);
    }

    public function test_a_saved_plan_is_tracked_live_and_in_the_finished_review_against_earlier_competitions(): void
    {
        $earlier = $this->competition('draw', ['price_pence' => 100, 'max_tickets' => 100, 'max_per_person' => 100, 'prize_cost_pence' => 2000, 'closes_at' => now()->addMinutes(30)]);
        $this->sale($this->player(), $earlier, 50);
        $c = $this->competition('draw', ['price_pence' => 100, 'max_tickets' => 1000, 'max_per_person' => 1000, 'prize_cost_pence' => 20000, 'closes_at' => now()->addDays(2)]);
        $admin = $this->adminIn('manager');
        Livewire::test(PlannerPage::class)->set('load', (string) $c->id)->set('options.0.expectedSellPct', '50')->set('options.0.feePct', '0')->set('options.0.feeFixed', '0')
            ->set('options.0.marketing', '0')->set('options.0.freeSharePct', '0')->set('options.0.promoSharePct', '0')->call('savePlan', 0)->assertNotified();
        $plan = $c->refresh()->plan;
        $this->assertSame([500, 50000, 30000], [$plan['expectedSold'], $plan['expectedRevenue'], $plan['expectedProfit']]);
        $this->assertTrue(AdminAction::query()->where('action', 'competition.plan_saved')->exists());

        $this->sale($this->player(), $c, 100);
        $this->travel(1)->days();
        $row = app(Reports::class)->competitionRow($c->refresh());
        $this->assertNotNull($row['plan']['pacePct']);
        $this->assertSame(30, $row['target']['marginPct']);
        $this->assertTrue($row['target']['reachable']);

        CostEntry::query()->create(['date' => now()->toDateString(), 'category' => 'marketing', 'basis' => 'actual', 'amount_pence' => 1000, 'competition_id' => $c->id]);
        $this->travel(2)->days();
        [$from, $to] = app(Reports::class)->range('all');
        $fin = app(Reports::class)->finished($from, $to)->keyBy('id');
        $this->assertSame([10000, 20000, 1000], [$fin[$c->id]['revenue'], $fin[$c->id]['prizes'], $fin[$c->id]['otherCosts']]);
        $this->assertSame(-10000, $fin[$c->id]['grossProfit']);
        $this->assertSame($fin[$c->id]['profit'] - 30000, $fin[$c->id]['vsPlan']);
        $this->assertNotNull($fin[$c->id]['avgEarlierMarginPct'], 'compared with the earlier draw');
        $this->assertNull($fin[$earlier->id]['avgEarlierMarginPct']);
        $p = app(Reports::class)->performers($from, $to);
        $this->assertSame($earlier->id, $p['best'][0]['id']);
    }

    public function test_company_entries_by_type_gross_profit_and_customer_detail(): void
    {
        $c = $this->competition('draw', ['price_pence' => 100, 'max_tickets' => 1000, 'max_per_person' => 1000, 'prize_cost_pence' => 100, 'tags' => ['Cash']]);
        $i = $this->competition('instant', ['price_pence' => 100, 'max_per_person' => 1000]);
        $u = $this->player();
        $this->sale($u, $c, 4);
        $this->sale($u, $i, 2);
        $this->sale($this->player(), $c, 1);
        [$from, $to, $pf, $pt] = app(Reports::class)->range('month');
        $co = app(Reports::class)->company($from, $to);
        $this->assertSame(2, $co['entryDetail']['In instant-win competitions (within all of the above)']);
        $this->assertSame(0, $co['entryDetail']['Paid with site credit (within Paid)']);
        $this->assertArrayHasKey('grossProfit', $co);
        $cu = app(Reports::class)->customers($from, $to, $pf, $pt);
        $this->assertSame(['1 order' => 1, '2–3 orders' => 1, '4–9 orders' => 0, '10 or more' => 0], $cu['frequency']);
        $this->assertSame($u->id, $cu['topPlayers'][0]['id']);
        $this->assertSame(['revenue' => 500, 'entries' => 5, 'buyers' => 2], $cu['categories']['Cash']);
        $this->assertArrayHasKey('90 days or more', $cu['lapsed']);
    }

    public function test_every_tab_renders_and_reports_download_as_real_pdfs(): void
    {
        $c = $this->competition('draw', ['price_pence' => 100, 'max_tickets' => 1000, 'max_per_person' => 1000]);
        $this->sale($this->player(), $c, 3);
        $this->adminIn('finance');
        foreach (['overview', 'competitions', 'finished', 'customers', 'marketing', 'operations', 'detail'] as $tab) {
            Livewire::test(BusinessReports::class)->set('tab', $tab)->set('period', 'all')->assertOk();
        }
        foreach (['/admin/reports/export/finished.pdf?period=all', '/admin/reports/export/orders.pdf?period=month', '/admin/reports/print?period=month&pdf=1'] as $url) {
            $res = $this->get($url)->assertOk();
            $this->assertSame('application/pdf', $res->headers->get('Content-Type'), $url);
            $this->assertStringStartsWith('%PDF', $res->getContent());
        }
        $this->get('/admin/reports/export/finished.xlsx?period=all')->assertOk();
    }

    /** SOW 2.14 (9 Dec 2026): graphs as well as figures, before (planner), during (competitions) and after (finished). */
    public function test_the_dashboards_and_competition_analysis_show_graphs_as_well_as_figures(): void
    {
        $live = $this->competition('draw', ['title' => 'Live Graph Draw', 'price_pence' => 100, 'max_tickets' => 1000, 'max_per_person' => 1000, 'prize_cost_pence' => 5000, 'closes_at' => now()->addDays(3)]);
        $done = $this->competition('draw', ['title' => 'Finished Graph Draw', 'price_pence' => 100, 'max_tickets' => 100, 'max_per_person' => 100, 'prize_cost_pence' => 2000, 'closes_at' => now()->addMinutes(30)]);
        $this->sale($this->player(), $live, 7);
        $this->sale($this->player(), $done, 40);
        $this->travel(1)->hours();
        $this->adminIn('manager');

        $charts = fn ($html) => substr_count($html, '<svg');
        $overview = Livewire::test(BusinessReports::class)->set('period', 'all')->html();
        foreach (['chart-trend', 'chart-company', 'chart-costs'] as $id) {
            $this->assertStringContainsString('data-testid="'.$id.'"', $overview, $id);
        }
        $this->assertStringContainsString('Sales · ', $overview, 'each bar names its own figure');
        $this->assertStringContainsString('£47', $overview);

        $comp = Livewire::test(BusinessReports::class)->set('tab', 'competitions')->html();
        foreach (['chart-sell-through', 'chart-profit', 'chart-scenarios'] as $id) {
            $this->assertStringContainsString('data-testid="'.$id.'"', $comp, $id);
        }
        $this->assertStringContainsString('Sold now · Live Graph Draw: 0.7%', $comp);

        $fin = Livewire::test(BusinessReports::class)->set('tab', 'finished')->set('period', 'all')->html();
        $this->assertStringContainsString('data-testid="chart-finished"', $fin);
        $this->assertStringContainsString('Revenue · Finished Graph Draw: £40', $fin);

        $cust = Livewire::test(BusinessReports::class)->set('tab', 'customers')->html();
        $this->assertStringContainsString('data-testid="chart-frequency"', $cust);

        $plan = Livewire::test(PlannerPage::class)->set('load', (string) $live->id)->html();
        $this->assertStringContainsString('data-testid="chart-planner"', $plan);
        $this->assertGreaterThan(0, $charts($plan));

        $print = $this->get('/admin/reports/print?period=all')->assertOk()->getContent();
        $this->assertGreaterThanOrEqual(3, $charts($print));
        $pdf = $this->get('/admin/reports/print?period=all&pdf=1')->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        if ($dir = getenv('CHART_PREVIEWS')) {
            file_put_contents($dir.'/report.pdf', $pdf->getContent());
            foreach (['overview' => $overview, 'competitions' => $comp, 'finished' => $fin, 'planner' => $plan] as $name => $html) {
                file_put_contents($dir.'/'.$name.'.html', '<body style="font-family:sans-serif;--primary-500:#16a34a;max-width:900px">'.$html);
            }
        }
    }

    /** SOW 2.14 (during): hourly, daily and weekly sales for one competition, as a graph, and live progress against its plan. */
    public function test_the_sales_trend_can_be_shown_for_one_competition_with_its_plan_on_the_graphs(): void
    {
        $a = $this->competition('draw', ['title' => 'Trend A', 'price_pence' => 100, 'max_tickets' => 1000, 'max_per_person' => 1000]);
        $b = $this->competition('draw', ['title' => 'Trend B', 'price_pence' => 200, 'max_tickets' => 1000, 'max_per_person' => 1000]);
        $this->sale($this->player(), $a, 3);
        $this->sale($this->player(), $b, 5);
        $r = app(Reports::class);
        $this->assertSame(300 + 1000, array_sum($r->trend('day')));
        foreach (['hour', 'day', 'week'] as $by) {
            $this->assertSame(300, array_sum($r->trend($by, $a)), $by);
            $this->assertSame(1000, array_sum($r->trend($by, $b)), $by);
        }

        $b->forceFill(['plan' => ['expectedSold' => 800, 'expectedProfit' => 50000]])->save();
        $this->adminIn('manager');
        $html = Livewire::test(BusinessReports::class)->set('trendFor', (string) $a->id)->html();
        $this->assertStringContainsString('Sales · ', $html);
        $this->assertStringContainsString('Trend A', $html);
        Livewire::test(BusinessReports::class)->set('trendFor', '999999')->assertSet('trendFor', null);
        $comp = Livewire::test(BusinessReports::class)->set('tab', 'competitions')->html();
        $this->assertStringContainsString('Plan by now · Trend B', $comp);
        if ($dir = getenv('CHART_PREVIEWS')) {
            file_put_contents($dir.'/plan.html', '<body style="font-family:sans-serif;--primary-500:#16a34a;max-width:900px">'.$comp);
            file_put_contents($dir.'/trend-one.html', '<body style="font-family:sans-serif;--primary-500:#16a34a;max-width:900px">'.$html);
        }
        $this->assertStringContainsString('Planned profit · Trend B: £500', $comp);
    }

    /** Overnight review: a refunded membership payment stayed in membership revenue; it now comes off as a refund. */
    public function test_a_refunded_membership_payment_comes_off_the_revenue(): void
    {
        $tier = MembershipTier::query()->create(['name' => 'Silver', 'price_pence' => 999, 'active' => true]);
        $u = $this->player();
        $this->topUp($u, 999);
        $this->actingAs($u)->postJson('/api/me/membership', ['tierId' => $tier->id, 'payWith' => 'wallet'])->assertCreated();
        $this->app['auth']->forgetGuards();
        $order = Order::query()->where('order_type', 'membership')->firstOrFail();
        $r = app(Reports::class);
        $before = $r->company(...array_slice($r->range('month'), 0, 2));
        $this->assertSame(999, $before['membershipRevenue']);
        app(Orders::class)->recordRefund($order, $this->admin(), 'Joined by mistake');
        $after = $r->company(...array_slice($r->range('month'), 0, 2));
        $this->assertSame($before['netRevenue'] - 999, $after['netRevenue']);
        $this->assertSame($before['refunds'] + 999, $after['refunds']);
        $this->assertSame(999, app(Wallet::class)->balances($u)['deposit'], 'the wallet payment went back');
    }

    public function test_every_report_page_says_when_it_was_last_updated(): void
    {
        $this->adminIn('admin');
        foreach (['/admin/reconciliation', '/admin/bundle-report', '/admin/player-protection', '/admin/business', '/admin/pricing-assistant'] as $p) {
            $this->get($p)->assertOk()->assertSee(['Last updated', 'updated'][(int) ($p === '/admin/business')]);
        }
    }

    public function test_changing_or_removing_a_cost_by_hand_is_logged(): void
    {
        $this->actingAs($admin = $this->admin());
        $cost = CostEntry::query()->create(['date' => now()->toDateString(), 'category' => 'prizes', 'basis' => 'actual', 'amount_pence' => 5000]);
        $cost->update(['amount_pence' => 4000]);
        Livewire::test(ListCostEntries::class)->callTableAction('delete', $cost);

        $logged = AdminAction::query()->where('admin_id', $admin->id)->where('subject', (string) $cost->id)->orderBy('id')->pluck('action')->all();
        $this->assertSame(['cost.added', 'cost.changed', 'cost.removed'], $logged);
        $changed = AdminAction::query()->where('action', 'cost.changed')->first();
        $this->assertSame(['amount_pence' => [5000, 4000]], $changed->detail['changes']);

        // Spend brought in automatically (no one signed in) isn't an admin action.
        auth()->logout();
        CostEntry::query()->create(['date' => now()->toDateString(), 'category' => 'marketing', 'amount_pence' => 100, 'channel' => 'meta']);
        $this->assertSame(3, AdminAction::query()->where('action', 'like', 'cost.%')->count());
    }
}
