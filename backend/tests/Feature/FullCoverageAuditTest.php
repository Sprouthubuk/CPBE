<?php

namespace Tests\Feature;

use App\Exceptions\RefusedException;
use App\Filament\Pages\ProfitPlanner as PlannerPage;
use App\Filament\Resources\Competitions\Pages\EditCompetition;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\AdminAction;
use App\Models\Membership;
use App\Models\MembershipTier;
use App\Models\Setting;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Memberships;
use App\Services\Orders;
use App\Services\Postal;
use App\Services\Reports;
use App\Services\Webhooks;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Regression tests for the full-coverage audit of 10 December 2026 (one per finding). */
class FullCoverageAuditTest extends TestCase
{
    private function signInAdmin()
    {
        $a = $this->admin();
        $this->actingAs($a);
        Filament::setCurrentPanel('admin');

        return $a;
    }

    public function test_a_published_competition_can_still_be_edited_after_it_closes(): void
    {
        $this->signInAdmin();
        Storage::fake('public');
        Storage::disk('public')->put('competitions/x.webp', 'img');
        $c = $this->competition('draw', ['image' => 'competitions/x.webp']);
        Carbon::setTestNow($c->closes_at->copy()->addDay());

        Livewire::test(EditCompetition::class, ['record' => $c->id])->fillForm(['description' => 'Updated after the draw'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('Updated after the draw', $c->refresh()->description);
    }

    public function test_a_draft_still_needs_a_closing_time_in_the_future(): void
    {
        $this->signInAdmin();
        Storage::fake('public');
        Storage::disk('public')->put('competitions/x.webp', 'img');
        $c = $this->competition('draw', ['image' => 'competitions/x.webp'], [], false);

        Livewire::test(EditCompetition::class, ['record' => $c->id])->fillForm(['closes_at' => now()->subDay()])
            ->call('save')->assertHasFormErrors(['closes_at']);
    }

    public function test_editing_a_player_asks_why_and_logs_which_details_changed(): void
    {
        $admin = $this->signInAdmin();
        $p = $this->player(['first_name' => 'Sam', 'city' => 'Leeds']);

        Livewire::test(EditUser::class, ['record' => $p->getKey()])->fillForm(['first_name' => 'Samuel', 'change_reason' => ''])
            ->call('save')->assertHasFormErrors(['change_reason' => 'required']);
        $this->assertSame('Sam', $p->refresh()->first_name);

        Livewire::test(EditUser::class, ['record' => $p->getKey()])->fillForm(['first_name' => 'Samuel', 'city' => 'York', 'change_reason' => 'Player asked by email'])
            ->call('save')->assertHasNoFormErrors();
        $log = AdminAction::query()->where('action', 'player.changed')->sole();
        $this->assertSame($admin->id, $log->admin_id);
        $this->assertSame('Player asked by email', $log->reason);
        $this->assertSame(['first_name', 'city'], $log->detail['fields']);
        $this->assertStringNotContainsString('York', json_encode($log->detail), 'the log names the fields, never the personal details themselves');
    }

    /** The length MySQL gives a string column (SQLite ignores lengths, so the tests check against the migration's). */
    private function columnLength(string $table, string $column): int
    {
        foreach (Schema::getColumns($table) as $c) {
            if ($c['name'] === $column && preg_match('/\((\d+)\)/', (string) $c['type'], $m)) {
                return (int) $m[1];
            }
        }

        return ['memberships.end_reason' => 120, 'users.on_hold_reason' => 200]["{$table}.{$column}"];
    }

    public function test_a_long_reason_never_breaks_ending_a_membership(): void
    {
        $admin = $this->admin();
        $tier = MembershipTier::query()->create(['name' => 'Gold', 'price_pence' => 999, 'active' => true, 'eligibility' => 'anyone']);
        $m = Membership::query()->create(['user_id' => $this->player()->id, 'membership_tier_id' => $tier->id, 'status' => 'active',
            'started_at' => now(), 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);

        app(Memberships::class)->end($admin, $m, str_repeat('Asked by phone. ', 18)); // 288 characters: the form allows 300
        $this->assertSame('cancelled', $m->refresh()->status);
        $this->assertLessThanOrEqual($this->columnLength('memberships', 'end_reason'), mb_strlen($m->end_reason));
        $this->assertStringStartsWith('admin: Asked by phone.', $m->end_reason);
    }

    public function test_a_long_hold_reason_never_breaks_putting_a_player_on_hold(): void
    {
        $this->signInAdmin();
        $u = $this->player();
        Livewire::test(ListUsers::class)->callTableAction('hold', $u, ['reason' => str_repeat('Chargeback on card. ', 14)])->assertHasNoTableActionErrors();
        $u->refresh();
        $this->assertNotNull($u->on_hold_at);
        $this->assertLessThanOrEqual($this->columnLength('users', 'on_hold_reason'), mb_strlen($u->on_hold_reason));
    }

    public function test_a_postal_entry_shows_in_my_tickets_with_its_instant_result(): void
    {
        $u = $this->player();
        // Every ticket wins, so the postal ticket's result is known.
        $c = $this->competition('instant', ['max_tickets' => 5, 'max_per_person' => 5], [['£1 Credit', 100, 5, 'site_credit']]);
        $this->assertSame('entered', app(Postal::class)->log($c, $u->email, now(), $this->admin())->status);

        $groups = $this->actingAs($u)->getJson('/api/me/tickets?tab=active')->assertOk()->json('data');
        $this->assertCount(1, $groups);
        $g = $groups[0];
        $this->assertSame($c->id, $g['competition']['id']);
        $this->assertNull($g['orderNumber']);
        $this->assertTrue($g['byPost']);
        $this->assertSame(1, $g['ticketCount']);
        $this->assertSame(0, $g['toPlay'], 'a postal entry has no game to play: its result is already known');
        $this->assertSame(100, $g['wonPence']);
        $this->assertSame('won', $g['status']);
        $this->assertTrue($g['tickets'][0]['won']);
        $this->assertSame('£1 Credit', $g['tickets'][0]['prizeName']);

        $this->assertCount(1, $this->getJson('/api/me/tickets?tab=won')->json('data'));
    }

    public function test_a_webhook_run_stops_starting_deliveries_well_inside_its_lock(): void
    {
        Setting::put('feature_platform_api', '1');
        $hook = WebhookEndpoint::query()->create(['name' => 'Slow', 'url' => 'https://slow.example.com/hook', 'events' => ['order.paid']]);
        foreach (range(1, 5) as $i) {
            WebhookDelivery::query()->create(['webhook_endpoint_id' => $hook->id, 'event' => 'order.paid', 'payload' => ['n' => $i], 'next_attempt_at' => now()]);
        }
        // Each answer takes 50 seconds: the run must stop starting new ones before its 10 minute lock runs out.
        Http::fake(function () {
            Carbon::setTestNow(now()->addSeconds(50));

            return Http::response('', 200);
        });
        [$sent] = app(Webhooks::class)->send();
        $this->assertSame(3, $sent, 'deliveries started in the first two minutes only');
        $this->assertSame(2, WebhookDelivery::query()->whereNull('delivered_at')->count(), 'the rest wait for the next run');
    }

    public function test_the_orders_export_lists_every_order_once_when_many_share_a_second(): void
    {
        $u = $this->player();
        $at = now()->subDay()->startOfMinute();
        // Shuffled ids, all paid in the same second: paging by paid_at alone can skip or repeat rows between pages.
        $rows = collect(range(1, 1203))->shuffle()->map(fn ($i) => ['id' => (string) Str::ulid(), 'number' => 'CP-T'.str_pad((string) $i, 6, '0', STR_PAD_LEFT),
            'user_id' => $u->id, 'order_type' => 'tickets', 'status' => 'paid', 'total_pence' => 100, 'card_pence' => 100, 'paid_at' => $at,
            'created_at' => $at, 'updated_at' => $at]);
        foreach ($rows->chunk(400) as $chunk) {
            DB::table('orders')->insert($chunk->values()->all());
        }

        $numbers = array_column(array_slice(app(Reports::class)->orderRows($at->copy()->subMinute(), $at->copy()->addMinute()), 1), 0);
        $this->assertCount(1203, $numbers);
        $this->assertCount(1203, array_unique($numbers));
    }

    public function test_a_limit_lowered_while_housekeeping_runs_is_never_overwritten_by_the_waiting_raise(): void
    {
        $u = $this->player();
        $this->actingAs($u)->postJson('/api/me/limits', ['weeklyDepositPence' => 1000])->assertOk();
        $this->actingAs($u)->postJson('/api/me/limits', ['weeklyDepositPence' => 5000])->assertOk(); // waits 24 hours
        Carbon::setTestNow(now()->addHours(25));

        // The player lowers the limit just after housekeeping has found the waiting raise (two things at once). The row
        // lock makes the real thing wait its turn; here the change lands between the search and the locked read.
        $lowered = false;
        DB::listen(function ($q) use (&$lowered, $u) {
            if (! $lowered && str_contains($q->sql, 'spend_limits') && str_contains($q->sql, 'pending_applies_at') && ! str_contains($q->sql, 'for update')) {
                $lowered = true;
                DB::table('spend_limits')->where('user_id', $u->id)
                    ->update(['weekly_deposit_pence' => 500, 'pending_weekly_deposit_pence' => null, 'pending_remove' => false, 'pending_applies_at' => null]);
            }
        });
        $this->artisan('players:housekeeping')->assertSuccessful();

        $this->assertSame(500, (int) DB::table('spend_limits')->where('user_id', $u->id)->value('weekly_deposit_pence'), 'the lower limit the player set stands');
    }

    public function test_the_profit_planner_survives_absurd_numbers(): void
    {
        $this->signInAdmin();
        $page = Livewire::test(PlannerPage::class);
        foreach (['ticketPrice' => '99999999999999999', 'maxTickets' => '1e30', 'prizeCost' => '-5000', 'expectedSellPct' => '900', 'feePct' => '1e40', 'vatPct' => 'abc'] as $k => $v) {
            $page->set("options.0.{$k}", $v)->assertOk();
        }
        $this->assertStringContainsString('Option A', $page->html());
    }

    public function test_a_card_join_in_progress_holds_the_last_place_in_a_full_tier(): void
    {
        $tier = MembershipTier::query()->create(['name' => 'Founders', 'price_pence' => 999, 'active' => true, 'eligibility' => 'anyone', 'max_members' => 1]);
        $first = app(Memberships::class)->join($this->player(), $tier, 'card'); // on the payment page
        try {
            app(Memberships::class)->join($this->player(), $tier, 'card');
            $this->fail('a second player took the place the first is paying for');
        } catch (RefusedException $e) {
            $this->assertSame('membership_ineligible', $e->reason);
        }

        // The first payment goes through: still one member.
        $this->gateway()->settle($first->gateway_ref, 'paid');
        app(Orders::class)->syncWithGateway($first);
        $this->assertSame(1, Membership::query()->where('membership_tier_id', $tier->id)->where('status', 'active')->count());
    }
}
