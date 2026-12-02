<?php

namespace App\Console\Commands;

use App\Models\Competition;
use App\Models\Setting;
use App\Services\ProfitPlanner;
use App\Support\Csv;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SOW 3.2: load the first 30 days of competitions from the launch plan as drafts. Nothing is published: each one is
 * checked, given its images and (instant wins) its prize table, and published by the Client from the admin. Each
 * draft gets the plan's figures as its saved plan, so the dashboard can track it once it's live.
 *
 * Columns (UK times, money in pounds): title, type (draw|instant), category, price, max_tickets, max_per_person,
 * opens_at, closes_at, prize, prize_value, prize_cost, cash_alternative, game (instant), expected_sell_pct, description,
 * prize_table (instant wins: a prize CSV beside this file, as in "Import prizes"). Instead of opens_at/closes_at a file
 * can give opens_day, closes_day (1 = launch day) and closes_time, with --start set to the launch date.
 */
class LaunchPlan extends Command
{
    protected $signature = 'platform:launch-plan {file : CSV of the launch competitions} {--start= : Launch day (YYYY-MM-DD) for files using day numbers} {--dry-run : Check the file only}';

    protected $description = 'Load the launch competitions as unpublished drafts (SOW 3.2)';

    public function handle(): int
    {
        $path = (string) $this->argument('file');
        if (! is_file($path)) {
            $this->error("No file at {$path}.");

            return self::FAILURE;
        }
        $rows = Csv::rows((string) file_get_contents($path), 200);
        $problems = [];
        $made = $skipped = 0;
        $pounds = fn ($v) => $v === '' || $v === null ? null : (int) round(((float) str_replace(['£', ','], '', (string) $v)) * 100);
        $time = fn ($v) => \App\Services\Postal::ukTime((string) $v);
        $start = $this->option('start') ? \App\Services\Postal::ukTime((string) $this->option('start')) : null;
        if ($this->option('start') && ! $start) {
            $this->error('--start must be a date, e.g. 2027-01-11.');

            return self::FAILURE;
        }
        $dir = dirname($path);
        // Day numbers count from the launch date in UK time ("21:00" on day 2 is 21:00 the day after launch).
        $onDay = function ($day, ?string $at = null) use ($start) {
            if (! $start || ! is_numeric($day) || (int) $day < 1) {
                return null;
            }
            $d = $start->copy()->timezone('Europe/London')->startOfDay()->addDays((int) $day - 1);
            if ($at && preg_match('/^(\d{1,2}):(\d{2})$/', trim($at), $m)) {
                $d->setTime((int) $m[1], (int) $m[2]);
            }

            return $d->utc();
        };

        $create = function (bool $write) use ($rows, $pounds, $time, $onDay, $start, $dir, &$problems, &$made, &$skipped) {
            $slugs = [];
            foreach ($rows as $i => $r) {
                $line = $i + 2;
                $title = trim($r['title'] ?? '');
                $type = trim($r['type'] ?? '');
                $byDay = trim($r['closes_day'] ?? '') !== '';
                $closes = $byDay ? $onDay($r['closes_day'], $r['closes_time'] ?? '21:00') : $time($r['closes_at'] ?? '');
                $opens = $byDay ? (trim($r['opens_day'] ?? '') !== '' ? $onDay($r['opens_day']) : null)
                    : (trim($r['opens_at'] ?? '') !== '' ? $time($r['opens_at']) : null);
                // The launch day itself opens at launch, not midnight.
                if ($opens && $start && $opens->lte($start)) {
                    $opens = null;
                }
                $prizes = null;
                $prizeProblem = null;
                if (($file = trim($r['prize_table'] ?? '')) !== '') {
                    $full = str_starts_with($file, '/') ? $file : $dir.'/'.$file;
                    try {
                        $prizes = is_file($full) ? \App\Support\PrizeTable::parse((string) file_get_contents($full)) : null;
                        $prizeProblem = $prizes === null ? "prize table {$file} not found" : null;
                    } catch (\InvalidArgumentException $e) {
                        $prizeProblem = "prize table {$file}: ".$e->getMessage();
                    }
                }
                $price = $pounds($r['price'] ?? '');
                $slug = Str::slug(str_replace(['£', '&'], ['', 'and'], $title));
                $sameAs = $slug !== '' ? ($slugs[$slug] ?? null) : null;
                $slugs[$slug] ??= $line;
                $max = (int) ($r['max_tickets'] ?? 0);
                $game = trim($r['game'] ?? '') ?: null;
                $why = array_filter([
                    $title === '' ? 'no title' : null,
                    $title !== '' && $slug === '' ? 'the title needs letters or numbers' : null,
                    $sameAs ? "same address as row {$sameAs}" : null,
                    ! in_array($type, ['draw', 'instant'], true) ? 'type must be draw or instant' : null,
                    ! $closes ? ($byDay ? 'closes_day needs --start (and a number from 1)' : 'closes_at is not a date') : null,
                    $prizeProblem,
                    $prizes !== null && $type !== 'instant' ? 'a prize table is for instant wins only' : null,
                    ! $byDay && trim($r['opens_at'] ?? '') !== '' && ! $opens ? 'opens_at is not a date' : null,
                    $closes && $closes->isPast() ? 'closes in the past' : null,
                    $closes && $opens && $opens->gte($closes) ? 'opens after it closes' : null,
                    ! $price || $price < 1 ? 'no price' : null,
                    $max < 1 ? 'no max_tickets' : null,
                    $type === 'instant' && ! in_array($game, \App\Support\GameIds::games(), true) ? 'instant wins need a game: '.implode(', ', \App\Support\GameIds::games()) : null,
                ]);
                if ($why) {
                    $problems[] = "Row {$line} ({$title}): ".implode('; ', $why);

                    continue;
                }
                if (Competition::query()->where('slug', $slug)->exists()) {
                    $skipped++;
                    $write && $this->line("Row {$line}: \"{$title}\" is already there, left as it is.");

                    continue;
                }
                $prizeCost = $pounds($r['prize_cost'] ?? '') ?? $pounds($r['prize_value'] ?? '') ?? 0;
                $in = ['prizeCost' => $prizeCost, 'ticketPrice' => $price, 'maxTickets' => $max, 'freeSharePct' => 0, 'promoSharePct' => 0,
                    'marketing' => 0, 'feeBp' => Setting::int('payment_fee_bp') ?: 200, 'feeFixed' => Setting::int('payment_fee_fixed_pence') ?: 20,
                    'cashAltValue' => $pounds($r['cash_alternative'] ?? '') ?? 0, 'expectedSellPct' => (int) ($r['expected_sell_pct'] ?? 80) ?: 80,
                    'targetMarginPct' => Setting::int('pricing_target_margin_pct') ?: 30];
                $model = ProfitPlanner::model($in);
                $made++;
                if (! $write) {
                    continue;
                }
                $c = Competition::query()->create([
                    'slug' => $slug, 'title' => $title, 'type' => $type, 'game' => $type === 'instant' ? $game : null,
                    'price_pence' => $price, 'max_tickets' => $max, 'max_per_person' => ($m = (int) ($r['max_per_person'] ?? 0)) > 0 ? min($m, $max) : $max, // empty = no limit, as in the admin
                    'opens_at' => $opens, 'closes_at' => $closes, 'tags' => array_values(array_filter([trim($r['category'] ?? '')])),
                    'description' => trim($r['description'] ?? '') ?: null,
                    // A draw's prize, or an instant win's end prize (its instant prizes come from the prize table).
                    'end_prize_name' => $type === 'draw' ? (trim($r['prize'] ?? '') ?: $title) : (trim($r['prize'] ?? '') ?: null),
                    'end_prize_value_pence' => $type === 'draw' || trim($r['prize'] ?? '') !== '' ? $pounds($r['prize_value'] ?? '') : null,
                    'prize_cost_pence' => $pounds($r['prize_cost'] ?? ''), 'cash_alternative_pence' => $pounds($r['cash_alternative'] ?? ''),
                    'plan' => ['option' => 'Launch plan', 'inputs' => $in, 'expectedSellPct' => $model['expected']['pct'], 'expectedSold' => $model['expected']['sold'],
                        'expectedRevenue' => $model['expected']['revenue'], 'expectedProfit' => $model['expected']['profit'], 'savedAt' => now()->toIso8601ZuluString(), 'savedBy' => null],
                ]);
                if ($prizes) {
                    \App\Support\PrizeTable::replace($c, $prizes);
                }
                $this->line(sprintf('Row %d: draft "%s" (%s, %s, closes %s), expected profit at %d%%: £%s', $line, $c->title, $type, '£'.number_format($price / 100, 2),
                    $closes->timezone('Europe/London')->format('D j M H:i'), $model['expected']['pct'], number_format($model['expected']['profit'] / 100, 2)));
            }
        };
        // First a check of every row; nothing is written unless the whole file is right.
        $create(false);
        foreach ($problems as $p) {
            $this->error($p);
        }
        if ($problems) {
            $this->error('Nothing was loaded. Fix the rows above and run it again.');

            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            $this->info("The file is fine: {$made} drafts would be made, {$skipped} already there. Nothing was loaded.");

            return self::SUCCESS;
        }
        [$made, $skipped] = [0, 0];
        DB::transaction(fn () => $create(true));
        $this->info("{$made} drafts made, {$skipped} already there. Nothing is published: check each in Admin → Competitions, add its images, then publish.");

        return self::SUCCESS;
    }
}
