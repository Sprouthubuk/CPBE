<?php

namespace Tests\Feature;

use App\Models\Competition;
use Tests\TestCase;

/** SOW 3.2: the first 30 days of competitions are loaded as drafts from the launch plan, never published. */
class LaunchPlanTest extends TestCase
{
    private function file(string $rows): string
    {
        $p = tempnam(sys_get_temp_dir(), 'lp').'.csv';
        file_put_contents($p, "title,type,category,price,max_tickets,max_per_person,opens_at,closes_at,prize,prize_value,prize_cost,cash_alternative,game,expected_sell_pct,description\n".$rows);

        return $p;
    }

    public function test_the_launch_plan_loads_drafts_with_their_plan_and_never_publishes(): void
    {
        $d = now('Europe/London')->addDays(5)->format('d/m/Y');
        $f = $this->file("£500 Tax-Free Cash,draw,Cash,0.49,2000,,,{$d} 21:00,£500 cash,500,500,,,70,Win £500.\n"
            ."Scratch & Win,instant,Instant Wins,0.99,5000,500,,{$d} 22:00,,,,,scratch_card,80,\n");
        $this->artisan('platform:launch-plan', ['file' => $f, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Competition::query()->count());

        $this->artisan('platform:launch-plan', ['file' => $f])->assertSuccessful();
        $cash = Competition::query()->where('slug', '500-tax-free-cash')->sole();
        $this->assertNull($cash->verity_ref, 'never published');
        $this->assertSame([49, 2000, 2000, ['Cash'], 50000, 1400], [$cash->price_pence, $cash->max_tickets, $cash->max_per_person, $cash->tags, $cash->prize_cost_pence, $cash->plan['expectedSold']]);
        $this->assertSame('21:00', $cash->closes_at->timezone('Europe/London')->format('H:i'));
        $this->assertSame('scratch_card', Competition::query()->where('type', 'instant')->sole()->game);

        $this->artisan('platform:launch-plan', ['file' => $f])->assertSuccessful();
        $this->assertSame(2, Competition::query()->count(), 'running it again changes nothing');
    }

    public function test_a_file_with_any_bad_row_loads_nothing(): void
    {
        $d = now('Europe/London')->addDays(5)->format('d/m/Y');
        $f = $this->file("Good One,draw,,1.00,100,,,{$d},,,,,,,\nBad One,instant,,1.00,100,,,{$d},,,,,,,\n");
        $this->artisan('platform:launch-plan', ['file' => $f])->assertFailed()->expectsOutputToContain('Row 3 (Bad One): instant wins need a game');
        $this->assertSame(0, Competition::query()->count());
    }

    public function test_rows_closing_in_the_past_or_repeating_a_title_load_nothing(): void
    {
        $past = now('Europe/London')->subDay()->format('d/m/Y');
        $d = now('Europe/London')->addDays(5)->format('d/m/Y');
        $f = $this->file("Old Cash,draw,Cash,1,100,,,{$past} 21:00,Cash,50,50,,,80,\n"
            ."New Cash,draw,Cash,1,100,,,{$d} 21:00,Cash,50,50,,,80,\n"
            ."New Cash!,draw,Cash,1,100,,,{$d} 21:00,Cash,50,50,,,80,\n"
            ."£££,draw,Cash,1,100,,,{$d} 21:00,Cash,50,50,,,80,\n");
        $this->artisan('platform:launch-plan', ['file' => $f])->assertFailed()
            ->expectsOutputToContain('Row 2 (Old Cash): closes in the past')
            ->expectsOutputToContain('Row 4 (New Cash!): same address as row 3')
            ->expectsOutputToContain('Row 5 (£££): the title needs letters or numbers');
        $this->assertSame(0, Competition::query()->count());
    }

    public function test_the_shipped_launch_plan_loads_by_day_number_with_its_instant_prize_tables(): void
    {
        $file = resource_path('launch/launch-plan.csv');
        $this->artisan('platform:launch-plan', ['file' => $file])->assertFailed(); // day numbers need --start
        $this->artisan('platform:launch-plan', ['file' => $file, '--start' => '2027-01-11'])->assertSuccessful();
        $this->assertSame(22, Competition::query()->whereNull('verity_ref')->count());
        $first = Competition::query()->where('slug', '500-launch-night-cash')->sole();
        $this->assertSame('Tue 12 Jan 2027 21:00', $first->closes_at->timezone('Europe/London')->format('D j M Y H:i'));
        $this->assertNull($first->opens_at, 'launch-day competitions open when published');
        $scratch = Competition::query()->where('type', 'instant')->where('game', 'scratch_card')->sole();
        $this->assertSame(200000, (int) $scratch->prizes->sum(fn ($p) => $p->value_pence * $p->quantity), '£2,000 of instant prizes');
        $this->assertSame(10000, $scratch->end_prize_value_pence);
        $this->assertSame(4, Competition::query()->where('type', 'instant')->count(), 'instant wins never the majority (Code 1.10)');
    }
}
