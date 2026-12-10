<?php

namespace App\Console\Commands;

use App\Models\LedgerEntry;
use App\Models\SpendLimit;
use App\Services\Loyalty;
use App\Services\Referrals;
use App\Services\VaultCases;
use App\Services\Wallet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Apply limit raises whose 24 hours are up, write off expired bonus credit and vouchers, give birthday points and expire old points. */
class DailyHousekeeping extends Command
{
    protected $signature = 'players:housekeeping';

    protected $description = 'Apply waiting limit changes and expire bonus credit';

    public function handle(Wallet $wallet): int
    {
        $applied = 0;
        $due = SpendLimit::query()->whereNotNull('pending_applies_at')->where('pending_applies_at', '<=', now())->pluck('user_id');
        foreach ($due as $userId) {
            // Read again with the row locked (the player's own limit changes lock it too): a lower limit set at the same
            // moment either waits for this or is seen here, and is never overwritten by the raise that was waiting.
            DB::transaction(function () use ($userId, &$applied) {
                $l = SpendLimit::query()->whereKey($userId)->lockForUpdate()->first();
                if (! $l || ! $l->pending_applies_at || $l->pending_applies_at->isFuture()) {
                    return;
                }
                $weeklyWaiting = $l->pending_remove || $l->pending_weekly_deposit_pence !== null;
                $fill = ['pending_weekly_deposit_pence' => null, 'pending_remove' => false, 'pending_applies_at' => null, 'pending_limits' => null];
                if ($weeklyWaiting) {
                    $fill['weekly_deposit_pence'] = $l->pending_remove ? null : $l->pending_weekly_deposit_pence;
                }
                foreach ($l->pending_limits ?? [] as $period => $pence) {
                    $fill["{$period}_deposit_pence"] = $pence;
                }
                $l->forceFill($fill)->save();
                $applied++;
            });
        }
        $expired = 0;
        LedgerEntry::query()->where('bucket', 'bonus')->where('direction', 'credit')->where('expires_at', '<=', now())
            ->distinct()->pluck('user_id')->each(function ($id) use ($wallet, &$expired) {
                $expired += $wallet->expireBonus($id);
            });
        $vouchers = app(Referrals::class)->expireVouchers();
        app(VaultCases::class)->expire();
        $loyalty = app(Loyalty::class);
        $birthdays = $loyalty->birthdays();
        $pointsExpired = $loyalty->expire();
        $this->info("limits applied {$applied}, bonus expired {$expired}p, vouchers expired {$vouchers}, birthday bonuses {$birthdays}, points expiries {$pointsExpired}");

        return self::SUCCESS;
    }
}
