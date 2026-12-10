<?php

namespace Tests\Feature;

use App\Services\Orders;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class JobsTest extends TestCase
{
    public function test_the_sweep_confirms_paid_expires_abandoned_and_catches_late_payments(): void
    {
        $u = $this->player();
        $this->topUp($u, 200);
        $c = $this->competition('draw');
        $orders = app(Orders::class);
        $buy = fn () => $orders->checkout($u->refresh(), [['competitionId' => $c->id, 'quantity' => 8]], 'card', false, null, (string) Str::uuid())['order'];
        $paid = $buy();
        $abandoned = $buy();
        $this->gateway()->settle($paid->gateway_ref, 'paid');

        Carbon::setTestNow(now()->addMinutes(61));
        $this->artisan('orders:sweep')->assertSuccessful();
        $this->assertSame('paid', $paid->refresh()->status);
        $this->assertSame('expired', $abandoned->refresh()->status);

        $this->gateway()->settle($abandoned->gateway_ref, 'paid');
        Carbon::setTestNow(now()->addMinutes(5));
        $this->artisan('orders:sweep')->assertSuccessful();
        $this->assertSame('paid', $abandoned->refresh()->status);
        $this->assertTrue($abandoned->needs_attention);
    }

    public function test_limit_raises_apply_after_24_hours_and_expired_bonus_goes(): void
    {
        $u = $this->player();
        $u->limits()->create(['weekly_deposit_pence' => 1000, 'pending_weekly_deposit_pence' => 5000, 'pending_applies_at' => now()->addDay()]);
        $this->wallet()->credit($u, 'bonus', 700, 'Welcome bonus', 'b-1', null, now()->addDays(2));
        $this->artisan('players:housekeeping')->assertSuccessful();
        $this->assertSame(1000, $u->limits()->first()->weekly_deposit_pence);

        Carbon::setTestNow(now()->addDays(3));
        $this->artisan('players:housekeeping')->assertSuccessful();
        $this->assertSame(5000, $u->limits()->first()->weekly_deposit_pence);
        $this->assertSame(0, $this->wallet()->balances($u)['bonus']);
    }

    public function test_the_schedule_includes_verity_and_our_jobs(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('verity:process-due')->expectsOutputToContain('orders:sweep')->expectsOutputToContain('players:housekeeping');
    }

    /**
     * Deep scan: our jobs used withoutOverlapping() with Laravel's default 24-hour lock. A job stopped part-way (a
     * restart or deploy) kept its lock, so the payment sweep or the end-prize rules didn't run again for a day. Each
     * lock now lasts only a little longer than the job's own interval.
     */
    public function test_a_job_stopped_part_way_never_blocks_its_next_runs_for_long(): void
    {
        $ours = collect(app(Schedule::class)->events())->filter(fn ($e) => $e->withoutOverlapping);
        $this->assertNotEmpty($ours);
        foreach ($ours as $e) {
            $interval = match (true) {
                $e->expression === '* * * * *' => 1,
                str_starts_with($e->expression, '*/5 ') => 5,
                str_starts_with($e->expression, '*/15 ') => 15,
                (bool) preg_match('/^\d+ \* \* \* \*$/', $e->expression) => 60,
                default => 1440,
            };
            $this->assertLessThanOrEqual(max(10, $interval * 2), $e->expiresAt, "{$e->command} ({$e->expression}) holds its lock for {$e->expiresAt} minutes");
        }
    }
}
