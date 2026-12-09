<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Carbon;

/** Typed access to the settings the money rules depend on. */
final class Settings
{
    public static function salesOpen(): bool
    {
        return Setting::bool('sales_open');
    }

    public static function minDeposit(): int
    {
        return max(100, Setting::int('min_deposit_pence'));
    }

    public static function minCard(): int
    {
        return max(100, Setting::int('min_card_pence'));
    }

    public static function minWithdrawal(): int
    {
        return max(100, Setting::int('min_withdrawal_pence'));
    }

    public static function maxTopUp(): int
    {
        return max(self::minDeposit(), Setting::int('max_top_up_pence'));
    }

    public static function bonusExpiryDays(): int
    {
        return max(1, Setting::int('bonus_expiry_days'));
    }

    public static function vaultCaseOn(): bool
    {
        return Setting::bool('feature_vault_case');
    }

    public static function referralsOn(): bool
    {
        return Setting::bool('feature_referrals');
    }

    /** A whole-number setting kept within [$min, $max]. */
    public static function bounded(string $key, int $min, int $max): int
    {
        return max($min, min($max, Setting::int($key)));
    }

    /** @return list<int> the Vault Case budget chips in pence, within the slider's range */
    public static function vaultCaseChips(): array
    {
        [$lo, $hi] = [self::bounded('vault_case_min_pence', 100, 100000), self::bounded('vault_case_max_pence', 100, 100000)];

        return array_values(array_filter(array_map('intval', explode(',', (string) Setting::get('vault_case_chips'))), fn ($p) => $p >= $lo && $p <= $hi));
    }

    /** SOW 2.1 (9 Dec 2026): the seasonal looks the admin can switch on, with their colours and default banner. */
    public const SEASONS = [
        'christmas' => ['label' => 'Christmas', 'colour' => '#D7322B', 'banner' => 'Christmas Competitions Are Live'],
        'black_friday' => ['label' => 'Black Friday', 'colour' => '#F5C542', 'banner' => 'Black Friday Offers Are On'],
        'custom' => ['label' => 'Custom (your own colour, banner and picture)', 'colour' => '#2FD36B', 'banner' => ''],
    ];

    /**
     * The seasonal look now, or null: off, unknown, or past the date it was set to end. The colour is a safe hex, the
     * link a path on this site, the picture an upload on the public disk.
     */
    public static function season(): ?array
    {
        $theme = (string) Setting::get('season_theme');
        if (! isset(self::SEASONS[$theme])) {
            return null;
        }
        $ends = Setting::get('season_ends_at');
        if ($ends && rescue(fn () => Carbon::parse($ends)->isPast(), false, false)) {
            return null;
        }
        $preset = self::SEASONS[$theme];
        $colour = (string) Setting::get('season_colour');
        $text = trim((string) Setting::get('season_banner_text')) ?: $preset['banner'];
        $link = (string) Setting::get('season_banner_link');
        $image = (string) Setting::get('season_image');

        return [
            'theme' => $theme,
            'colour' => preg_match('/^#[0-9A-Fa-f]{6}$/', $colour) ? strtoupper($colour) : $preset['colour'],
            'bannerText' => $text !== '' ? mb_substr($text, 0, 120) : null,
            'bannerLink' => preg_match('#^/(?!/)[A-Za-z0-9/_?=&.-]*$#', $link) ? $link : null,
            'image' => preg_match('#^seasonal/[A-Za-z0-9._-]+\.(jpe?g|png|webp)$#i', $image) ? '/storage/'.$image : null,
        ];
    }
}
