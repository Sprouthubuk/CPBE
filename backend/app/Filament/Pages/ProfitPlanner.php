<?php

namespace App\Filament\Pages;

use App\Models\AdminAction;
use App\Models\Competition;
use App\Models\Setting;
use App\Services\Donations;
use App\Services\ProfitPlanner as Planner;
use App\Support\Roles;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/** The competition profit planner (SOW 2.14): up to three options side by side, in pounds. */
class ProfitPlanner extends Page
{
    public static function canAccess(): bool
    {
        return Roles::allows('reports') || Roles::allows('competitions');
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static ?string $title = 'Profit Planner';

    protected static ?int $navigationSort = 2;

    protected static string|\UnitEnum|null $navigationGroup = 'Reports';

    protected string $view = 'filament.pages.profit-planner';

    /** @var list<array<string, mixed>> inputs in pounds and percent, as typed */
    public array $options = [];

    public ?string $load = null;

    /** The competition a plan is saved to. */
    public ?string $planFor = null;

    /**
     * SOW 2.14: save an option as the plan for a competition, so the Business Dashboard can show live performance
     * against it and the finished review can compare the result. Saving again replaces it, logged each time.
     */
    public function savePlan(int $i): void
    {
        $c = $this->planFor ? Competition::query()->find($this->planFor) : null;
        if (! $c || ! isset($this->options[$i])) {
            Notification::make()->warning()->title('Choose the competition to save the plan to first.')->send();

            return;
        }
        $in = self::toModel($this->options[$i]);
        $r = Planner::model($in);
        $c->forceFill(['plan' => ['option' => (string) ($this->options[$i]['name'] ?? 'Option'), 'inputs' => $in, 'expectedSellPct' => $r['expected']['pct'],
            'expectedSold' => $r['expected']['sold'], 'expectedRevenue' => $r['expected']['revenue'], 'expectedProfit' => $r['expected']['profit'],
            'savedAt' => now()->toIso8601ZuluString(), 'savedBy' => auth()->id()]])->save();
        AdminAction::record(auth()->user(), 'competition.plan_saved', (string) $c->id, null, ['option' => $this->options[$i]['name'] ?? null, 'expectedProfit' => $r['expected']['profit']]);
        Notification::make()->success()->title('Saved as the plan for '.$c->title)->send();
    }

    public function mount(): void
    {
        $base = self::toForm(['targetMarginPct' => Setting::int('pricing_target_margin_pct') ?: 30] + Planner::DEFAULTS + ['feeBp' => Setting::int('payment_fee_bp') ?: 200, 'feeFixed' => Setting::int('payment_fee_fixed_pence') ?: 20]);
        $this->options = [['name' => 'Option A'] + $base, ['name' => 'Option B', 'ticketPrice' => '1.49', 'maxTickets' => 1500] + $base];
    }

    public function addOption(): void
    {
        if (count($this->options) < 3) {
            $this->options[] = ['name' => 'Option '.chr(65 + count($this->options))] + end($this->options);
        }
    }

    public function removeOption(int $i): void
    {
        if (count($this->options) > 1) {
            array_splice($this->options, $i, 1);
        }
    }

    /** What-if: start from an existing competition's real numbers. */
    public function updatedLoad(?string $id): void
    {
        $c = $id ? Competition::query()->with('prizes')->find($id) : null;
        if (! $c) {
            return;
        }
        $prize = $c->isInstant() ? (int) $c->prizes->sum(fn ($p) => $p->value_pence * $p->quantity) : (int) ($c->prize_cost_pence ?? $c->end_prize_value_pence ?? 0);
        $this->options[0] = array_merge($this->options[0], ['name' => $c->title, 'prizeCost' => number_format($prize / 100, 2, '.', ''),
            'ticketPrice' => number_format($c->price_pence / 100, 2, '.', ''), 'maxTickets' => $c->max_tickets]
            // SOW 2.20: the competition's donation, so the what-if counts it like the reports do.
            + (Donations::isSetUp($c) ? ['donationFixed' => number_format($c->donation_fixed_pence / 100, 2, '.', ''),
                'donationPerTicket' => number_format($c->donation_per_ticket_pence / 100, 2, '.', ''), 'donationMilestones' => Donations::milestones($c)]
                : ['donationFixed' => '0.00', 'donationPerTicket' => '0.00', 'donationMilestones' => []]));
        // A saved plan comes back with all its inputs, so the what-if starts from the plan.
        if (is_array($c->plan['inputs'] ?? null)) {
            $this->options[0] = array_merge($this->options[0], self::toForm($c->plan['inputs'] + Planner::DEFAULTS));
        }
        $this->planFor = (string) $c->id;
    }

    /** @return list<array<string, mixed>> */
    public function results(): array
    {
        return array_map(fn ($o) => ['name' => $o['name'] ?? 'Option'] + Planner::model(self::toModel($o)), $this->options);
    }

    public function competitions(): array
    {
        return Competition::query()->orderByDesc('created_at')->limit(100)->pluck('title', 'id')->all();
    }

    private static function toForm(array $m): array
    {
        return ['prizeCost' => number_format($m['prizeCost'] / 100, 2, '.', ''), 'ticketPrice' => number_format($m['ticketPrice'] / 100, 2, '.', ''),
            'maxTickets' => $m['maxTickets'], 'freeSharePct' => $m['freeSharePct'], 'promoSharePct' => $m['promoSharePct'], 'discountPct' => $m['discountPct'],
            'marketing' => number_format($m['marketing'] / 100, 2, '.', ''), 'vatPct' => $m['vatPct'], 'feePct' => number_format($m['feeBp'] / 100, 2, '.', ''),
            'feeFixed' => number_format($m['feeFixed'] / 100, 2, '.', ''), 'avgOrder' => number_format($m['avgOrder'] / 100, 2, '.', ''),
            'guaranteedPrizes' => number_format($m['guaranteedPrizes'] / 100, 2, '.', ''), 'cashAltValue' => number_format($m['cashAltValue'] / 100, 2, '.', ''),
            'cashAltSharePct' => $m['cashAltSharePct'], 'expectedSellPct' => $m['expectedSellPct'], 'targetMarginPct' => $m['targetMarginPct'],
            'targetProfit' => number_format($m['targetProfit'] / 100, 2, '.', ''),
            'donationFixed' => number_format(($m['donationFixed'] ?? 0) / 100, 2, '.', ''), 'donationPerTicket' => number_format(($m['donationPerTicket'] ?? 0) / 100, 2, '.', ''),
            'donationMilestones' => array_values((array) ($m['donationMilestones'] ?? []))];
    }

    private static function toModel(array $f): array
    {
        // What's typed is clamped to sensible ranges, so a stray "1e30" or a negative never breaks the sums (the
        // planner multiplies these together in whole pence).
        $num = fn ($v) => is_numeric($n = str_replace(['£', ',', '%', ' '], '', (string) $v)) && is_finite((float) $n) ? (float) $n : 0.0;
        $p = fn ($v, int $maxPounds = 1_000_000) => (int) round(max(0, min($maxPounds, $num($v))) * 100); // pounds → pence
        $n = fn ($v, int $max = 10_000_000) => (int) max(0, min($max, round($num($v))));
        $pct = fn ($v, int $default = 0) => $n($v ?? $default, 100);

        return ['prizeCost' => $p($f['prizeCost'] ?? 0), 'ticketPrice' => $p($f['ticketPrice'] ?? 0, 10_000), 'maxTickets' => $n($f['maxTickets'] ?? 0),
            'freeSharePct' => $pct($f['freeSharePct'] ?? 0), 'promoSharePct' => $pct($f['promoSharePct'] ?? 0), 'discountPct' => $pct($f['discountPct'] ?? 0),
            'marketing' => $p($f['marketing'] ?? 0), 'vatPct' => $pct($f['vatPct'] ?? 0), 'feeBp' => (int) round(max(0, min(100, $num($f['feePct'] ?? 0))) * 100),
            'feeFixed' => $p($f['feeFixed'] ?? 0), 'avgOrder' => $p($f['avgOrder'] ?? 0),
            'guaranteedPrizes' => $p($f['guaranteedPrizes'] ?? 0), 'cashAltValue' => $p($f['cashAltValue'] ?? 0), 'cashAltSharePct' => $pct($f['cashAltSharePct'] ?? 0),
            'expectedSellPct' => $pct($f['expectedSellPct'] ?? 80), 'targetMarginPct' => $pct($f['targetMarginPct'] ?? 30), 'targetProfit' => $p($f['targetProfit'] ?? 0),
            'donationFixed' => $p($f['donationFixed'] ?? 0), 'donationPerTicket' => $p($f['donationPerTicket'] ?? 0),
            'donationMilestones' => array_values(array_filter((array) ($f['donationMilestones'] ?? []), 'is_array'))];
    }
}
