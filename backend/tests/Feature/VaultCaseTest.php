<?php

namespace Tests\Feature;

use App\Exceptions\RefusedException;
use App\Models\BundleTier;
use App\Models\Competition;
use App\Models\Order;
use App\Models\Setting;
use App\Models\VaultCase;
use App\Services\CompetitionState;
use App\Services\VaultCasePacker;
use App\Services\VaultCases;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The Vault Case: packed and priced on the server, never over budget, holds its tickets for a while. */
class VaultCaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('feature_vault_case', '1');
    }

    private function tierIds(array $pairs): array
    {
        return collect($pairs)->mapWithKeys(fn ($p, $i) => [BundleTier::query()->where('paid_qty', $p[0])->where('free_qty', $p[1])->value('id') => ['is_featured' => $i === 1]])->all();
    }

    /** A live draw with bundles (5+5, 10+15, 20+40) and a prize value. */
    private function draw(int $price, int $value, array $attrs = []): Competition
    {
        $c = $this->competition('draw', $attrs + ['max_tickets' => 2000, 'max_per_person' => 2000, 'price_pence' => $price,
            'end_prize_value_pence' => $value, 'bundles_enabled' => true, 'max_bundle_share_pct' => 10]);
        $c->bundleTiers()->sync($this->tierIds([[5, 5], [10, 15], [20, 40]]));

        return $c->refresh();
    }

    private function packer(): VaultCasePacker
    {
        return app(VaultCasePacker::class);
    }

    public function test_the_packer_never_goes_over_budget_and_leaves_less_than_one_ticket_unused(): void
    {
        $draws = [$this->draw(59, 28999), $this->draw(79, 29999), $this->draw(99, 11900)];
        $cheapest = 59;
        foreach (['surprise', 'big', 'most'] as $mode) {
            foreach ([500, 1000, 2000, 3700, 5000, 10000] as $budget) {
                foreach (range(1, 8) as $seed) {
                    $box = $this->packer()->pack($budget, $mode, null, $seed);
                    $this->assertLessThanOrEqual($budget, $box['totalPence'], "{$mode} £{$budget} seed {$seed}");
                    // Within one single ticket of the cheapest draw in the box.
                    $this->assertLessThan(min(array_map(fn ($l) => $l['competition']->price_pence, $box['lines'])), $box['unusedPence'], "{$mode} £{$budget} seed {$seed}: too much left unused");
                    $this->assertSame($box['totalPence'], array_sum(array_column($box['lines'], 'linePence')));
                    $this->assertGreaterThanOrEqual(1, count($box['lines']));
                    $this->assertLessThanOrEqual($budget < 1000 ? 2 : 4, count($box['lines']));
                    foreach ($box['lines'] as $l) {
                        // The competition page's prices: bundle paid × price, singles × price. Bonus is 10% rounded down.
                        $this->assertSame($l['paid'] * $l['competition']->price_pence, $l['linePence']);
                        $this->assertSame(intdiv(($l['paid'] + $l['free']) * 10, 100), $l['bonus']);
                    }
                }
            }
        }
        $this->assertCount(3, $draws);
    }

    public function test_draws_over_95_percent_sold_closing_soon_switched_off_or_instant_are_never_used(): void
    {
        $u = $this->player();
        $this->topUp($u, 100000);
        $full = $this->draw(10, 10000, ['max_tickets' => 100, 'max_per_person' => 100, 'max_bundle_share_pct' => 100]);
        $this->actingAs($u)->postJson('/api/checkout', ['lines' => [['competitionId' => $full->id, 'quantity' => 96]], 'payWith' => 'wallet', 'useWallet' => true, 'requestId' => 'r-full'])->assertCreated();
        $soon = $this->draw(10, 10000, ['closes_at' => now()->addMinutes(50)]);
        $off = $this->draw(10, 10000, ['vault_case_enabled' => false]);
        $instant = $this->competition('instant');
        $ok = [$this->draw(59, 1000)->id, $this->draw(79, 1000)->id];
        $used = collect($this->packer()->eligible('surprise'))->map(fn ($d) => $d['c']->id)->all();
        $this->assertEqualsCanonicalizing($ok, $used);
        $this->assertNotContains($full->id, $used);
        $this->assertNotContains($soon->id, $used);
        $this->assertNotContains($off->id, $used);
        $this->assertNotContains($instant->id, $used);
    }

    public function test_bundles_follow_the_share_limit_and_bonus_never_passes_what_is_left(): void
    {
        // 300 tickets, 10% share = 30: Buy 20 Get 40 (60) is never used.
        $c = $this->draw(10, 10000, ['max_tickets' => 300, 'max_per_person' => 300]);
        foreach (range(1, 10) as $seed) {
            foreach ($this->packer()->pack(10000, 'most', null, $seed)['lines'] as $l) {
                $this->assertNotSame(20, $l['bundle']['paid'] ?? null);
                $this->assertLessThanOrEqual(300, $l['paid'] + $l['free'] + $l['bonus']);
            }
        }
        $this->assertSame($c->id, $this->packer()->pack(1000, 'surprise', null, 1)['lines'][0]['competition']->id);
    }

    public function test_each_mode_shifts_the_spread_the_expected_way(): void
    {
        $cheapBig = $this->draw(10, 1000);    // cheap tickets, small prize
        $dearSmall = $this->draw(99, 50000);  // dear tickets, big prize
        $other = $this->draw(50, 5000);
        $count = function (string $mode) use ($cheapBig, $dearSmall) {
            $n = ['cheap' => 0, 'dear' => 0];
            foreach (range(1, 150) as $seed) {
                foreach ($this->packer()->pack(500, $mode, null, $seed)['lines'] as $l) {
                    $n['cheap'] += $l['competition']->id === $cheapBig->id ? 1 : 0;
                    $n['dear'] += $l['competition']->id === $dearSmall->id ? 1 : 0;
                }
            }

            return $n;
        };
        $surprise = $count('surprise');
        $big = $count('big');
        $most = $count('most');
        $this->assertGreaterThan($surprise['dear'], $big['dear'], 'Big prizes favours the biggest prize');
        $this->assertGreaterThan($surprise['cheap'], $most['cheap'], 'Most tickets favours the cheapest tickets');
        $this->assertNotNull($other);
    }

    public function test_a_box_holds_its_tickets_until_shaken_again_or_timed_out(): void
    {
        $a = $this->draw(10, 10000);
        $b = $this->draw(10, 10000);
        $state = app(CompetitionState::class);
        $box = app(VaultCases::class)->build(1000, 'surprise', null, null, 7);
        $held = fn () => $state->boxHolds($a) + $state->boxHolds($b);
        $this->assertSame($box->tickets, $held());
        $second = app(VaultCases::class)->build(1000, 'surprise', null, $box->id, 8);
        $this->assertSame('released', $box->refresh()->status);
        $this->assertSame($second->tickets, $held(), 'only the new box holds tickets');
        Carbon::setTestNow(now()->addMinutes(11));
        $this->assertSame(0, $held(), 'the hold ends after 10 minutes');
        app(VaultCases::class)->expire();
        $this->assertSame('expired', $second->refresh()->status);
    }

    public function test_build_add_and_pay_issues_the_bonus_tickets_through_verity(): void
    {
        $this->draw(10, 10000);
        $this->draw(20, 20000);
        $box = $this->postJson('/api/vault-case', ['budgetPence' => 1000, 'mode' => 'most', 'totalPence' => 1, 'lines' => []])->assertCreated()->json();
        $this->assertLessThanOrEqual(1000, $box['totalPence']);
        $this->assertSame($box['budgetPence'] - $box['totalPence'], $box['unusedPence']);
        $this->assertGreaterThan(0, $box['bonusTickets']);
        $this->postJson('/api/vault-case/'.$box['id'].'/added')->assertOk();

        $u = $this->player();
        $this->topUp($u, 5000);
        $priced = $this->actingAs($u)->postJson('/api/basket/price', ['lines' => $box['basketLines']]);
        $this->assertSame(200, $priced->status(), $priced->getContent());
        $priced = $priced->json();
        $this->assertSame($box['totalPence'], $priced['totalPence'], json_encode([$box['lines'], $box['basketLines'], $priced['lines']]));
        $this->assertSame($box['tickets'], $priced['ticketCount']);
        $this->actingAs($u)->postJson('/api/checkout', ['lines' => $box['basketLines'], 'payWith' => 'wallet', 'useWallet' => true, 'requestId' => (string) Str::uuid()])->assertCreated();
        $order = Order::query()->latest()->firstOrFail();
        $this->assertSame('paid', $order->status);
        $this->assertSame($box['tickets'], (int) $order->lines()->sum('quantity'));
        $this->assertSame($box['bonusTickets'], (int) $order->lines()->sum('bonus_quantity'));
        $this->assertSame($box['tickets'], collect($order->lines()->get())->sum(fn ($l) => count($l->tickets)), 'every ticket, bonus included, issued by Verity');
        $this->assertSame('paid', VaultCase::query()->find($box['id'])->status);
        // A paid box gives no bonus a second time.
        $again = $this->actingAs($u)->postJson('/api/basket/price', ['lines' => $box['basketLines']])->json();
        $this->assertSame(0, collect($again['lines'])->sum('bonusQuantity'));
    }

    public function test_a_basket_that_no_longer_matches_the_box_gets_no_bonus(): void
    {
        $c = $this->draw(10, 10000);
        $this->draw(20, 20000);
        $box = $this->postJson('/api/vault-case', ['budgetPence' => 500, 'mode' => 'surprise'])->json();
        $line = collect($box['basketLines'])->first();
        $tampered = [['competitionId' => $line['competitionId'], 'quantity' => 1, 'boxId' => $box['id']]]; // fewer singles / no bundle
        $p = $this->postJson('/api/basket/price', ['lines' => $tampered])->json();
        $this->assertSame(0, collect($p['lines'])->sum('bonusQuantity'));
        $fake = $this->postJson('/api/basket/price', ['lines' => [['competitionId' => $c->id, 'quantity' => 50, 'boxId' => str_repeat('a', 32)]]])->json();
        $this->assertSame(0, collect($fake['lines'])->sum('bonusQuantity'));
    }

    public function test_budget_limits_mode_and_switch(): void
    {
        $this->draw(10, 10000);
        $this->draw(20, 10000);
        $this->postJson('/api/vault-case', ['budgetPence' => 400, 'mode' => 'surprise'])->assertStatus(422)->assertJsonPath('code', 'vault_case_budget');
        $this->postJson('/api/vault-case', ['budgetPence' => 10100, 'mode' => 'surprise'])->assertStatus(422);
        $this->postJson('/api/vault-case', ['budgetPence' => 550, 'mode' => 'surprise'])->assertStatus(422); // whole pounds
        $this->postJson('/api/vault-case', ['budgetPence' => 500, 'mode' => 'cheap'])->assertStatus(422);
        $this->getJson('/api/site')->assertJsonPath('vaultCase.available', true)->assertJsonPath('vaultCase.chipsPence', [500, 1000, 2000, 5000]);

        Setting::put('feature_vault_case', '0');
        Cache::flush();
        $this->postJson('/api/vault-case', ['budgetPence' => 500, 'mode' => 'surprise'])->assertNotFound();
        $this->getJson('/api/site')->assertJsonPath('vaultCase', null)->assertJsonPath('referrals', null);
    }

    public function test_the_section_is_unavailable_with_fewer_than_two_draws_and_a_budget_below_any_ticket_packs_nothing(): void
    {
        $this->draw(10, 10000);
        $this->getJson('/api/site')->assertJsonPath('vaultCase.available', false);
        Setting::put('vault_case_min_pence', '100');
        $this->draw(2000, 10000, ['max_tickets' => 10, 'max_per_person' => 10]);
        Cache::flush();
        $box = $this->packer()->pack(100, 'big', null, 3);
        $this->assertLessThanOrEqual(100, $box['totalPence']);
    }

    public function test_no_vault_case_response_gives_away_a_ticket_count(): void
    {
        $this->draw(10, 10000, ['max_tickets' => 3947, 'max_per_person' => 3947]);
        $this->draw(20, 10000, ['max_tickets' => 3989, 'max_per_person' => 3989]);
        $body = $this->postJson('/api/vault-case', ['budgetPence' => 2000, 'mode' => 'surprise'])->assertCreated()->getContent();
        $box = json_decode($body, true);
        $added = $this->postJson('/api/vault-case/'.$box['id'].'/added')->getContent();
        $site = $this->getJson('/api/site')->getContent();
        foreach ([$body, $added, $site] as $json) {
            foreach (['ticketsLeft', 'maxTickets', 'max_tickets', 'tickets_sold', 'tickets_remaining', 'room', 'sold"'] as $key) {
                $this->assertStringNotContainsString($key, $json);
            }
            // As a number of its own (ids and box codes are letters and digits, so a bare substring could match by chance).
            $this->assertDoesNotMatchRegularExpression('/(?<![0-9a-z])(3947|3989)(?![0-9a-z])/i', $json);
        }
    }

    public function test_two_players_racing_for_a_nearly_sold_out_draw_never_oversell(): void
    {
        $tight = $this->draw(10, 10000, ['max_tickets' => 40, 'max_per_person' => 40, 'max_bundle_share_pct' => 100]);
        $this->draw(10, 10000);
        $boxes = app(VaultCases::class);
        $held = 0;
        foreach (range(1, 6) as $seed) {
            try {
                $b = $boxes->build(1000, 'surprise', null, null, $seed);
                $held += ($b->lineFor($tight->id)['paid'] ?? 0) + ($b->lineFor($tight->id)['free'] ?? 0) + ($b->lineFor($tight->id)['bonus'] ?? 0);
            } catch (RefusedException) {
            }
        }
        $this->assertLessThanOrEqual(40, $held, 'boxes never hold more than the draw has');
    }

    public function test_a_box_uses_the_price_and_tickets_on_sale_the_competitions_rules_give_now(): void
    {
        // Full-coverage audit: the box priced at the base price while the competition page charged the rule's price.
        $a = $this->draw(100, 50000);
        $a->priceRules()->create(['name' => 'Final Hours', 'trigger' => 'always', 'price_pence' => 120]);
        $b = $this->draw(100, 40000);
        $b->priceRules()->create(['name' => 'First Release', 'trigger' => 'always', 'release_pct' => 1]); // 20 of 2,000 on sale
        foreach (range(1, 6) as $seed) {
            $box = $this->packer()->pack(5000, 'surprise', null, $seed);
            $this->assertLessThanOrEqual(5000, $box['totalPence']);
            foreach ($box['lines'] as $l) {
                if ($l['competition']->id === $a->id) {
                    $this->assertSame($l['paid'] * 120, $l['linePence'], "seed {$seed}");
                }
                if ($l['competition']->id === $b->id) {
                    $this->assertLessThanOrEqual(20, $l['paid'] + $l['free'], "seed {$seed}: only the tickets on sale");
                }
            }
        }
    }
}
