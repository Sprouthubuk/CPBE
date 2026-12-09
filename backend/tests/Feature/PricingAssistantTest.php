<?php

namespace Tests\Feature;

use App\Filament\Resources\PricingRecommendations\Pages\ListPricingRecommendations;
use App\Models\AdminAction;
use App\Models\BundleTier;
use App\Models\PricingRecommendation;
use App\Models\Setting;
use App\Models\User;
use App\Services\PriceRules;
use App\Services\PricingAssistant;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** SOW 2.19: the AI pricing assistant. Competition figures only; nothing changes without approval. */
class PricingAssistantTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.key' => 'test-key', 'services.anthropic.model' => 'claude-haiku-5-5', 'services.anthropic.url' => 'https://api.anthropic.test']);
    }

    private function answer(array $input, int $status = 200): void
    {
        Http::fake(['api.anthropic.test/*' => Http::response(['content' => [['type' => 'tool_use', 'name' => 'recommend', 'input' => $input]]], $status)]);
    }

    public function test_it_sends_only_competition_figures_and_stores_a_pending_recommendation(): void
    {
        $c = $this->competition('draw', ['price_pence' => 200, 'max_tickets' => 1000, 'max_per_person' => 1000]);
        $u = $this->player(['email' => 'secret.player@example.com', 'first_name' => 'Zebedee']);
        $this->topUp($u, 1000);
        $this->answer(['action' => 'change_price', 'price_pence' => 150, 'reason' => 'Selling slowly with 3 days left.', 'expected_effect' => 'About 200 more tickets.', 'expected_profit_change_pence' => 12000, 'offer_label' => 'Weekend Offer']);

        $rec = app(PricingAssistant::class)->recommend($c, 'asked');

        $this->assertSame(['pending', 150, 'Weekend Offer', 12000], [$rec->status, $rec->price_pence, $rec->offer_label, $rec->expected_profit_change_pence]);
        Http::assertSent(function (HttpRequest $r) {
            $body = $r->body();
            $figures = json_decode(substr($r['messages'][0]['content'], strpos($r['messages'][0]['content'], "\n") + 1), true);

            return $r->hasHeader('x-api-key', 'test-key') && $r['model'] === 'claude-haiku-5-5'
                && ! str_contains($body, 'secret.player') && ! str_contains($body, 'Zebedee')
                && array_diff(array_keys($figures), PricingAssistant::FIGURE_KEYS) === [];
        });
        $this->assertSame(200, app(PriceRules::class)->now($c->refresh())['unitPence'], 'nothing changes before approval');
    }

    public function test_approving_makes_it_live_as_a_logged_price_rule_and_rejecting_changes_nothing(): void
    {
        $c = $this->competition('draw', ['price_pence' => 200]);
        $c->priceRules()->create(['name' => 'Early Bird', 'trigger' => 'always', 'price_pence' => 180, 'sort' => 0, 'is_active' => true]);
        $this->answer(['action' => 'change_price', 'price_pence' => 150, 'reason' => 'Slow.', 'expected_effect' => 'More sales.']);
        $rec = app(PricingAssistant::class)->recommend($c);
        $admin = $this->admin();
        $this->actingAs($admin);

        $rule = app(PricingAssistant::class)->approve($rec, $admin, 'Flash Sale', 'Agreed');
        $now = app(PriceRules::class)->now($c->refresh()->load('priceRules'));
        $this->assertSame([150, 'Flash Sale', $rule->id], [$now['unitPence'], $now['label'], $now['ruleId']], 'it goes above the existing rules');
        // The sort column can't hold a negative number on MySQL (the live database): the others move down instead.
        $this->assertSame(['Flash Sale' => 0, 'Early Bird' => 1], $c->priceRules()->orderBy('sort')->pluck('sort', 'name')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('approved', $rec->refresh()->status);
        $this->assertTrue(AdminAction::query()->where('action', 'pricing.recommendation_approved')->exists());
        $this->expectException(\DomainException::class);
        app(PricingAssistant::class)->approve($rec, $admin);
    }

    public function test_answers_the_platform_cannot_do_are_refused_and_failures_are_recorded_without_the_providers_message(): void
    {
        $c = $this->competition('draw', ['price_pence' => 200]);
        $a = app(PricingAssistant::class);
        $bad = [
            ['action' => 'change_price', 'price_pence' => 50, 'reason' => 'x', 'expected_effect' => 'y'],   // under half
            ['action' => 'change_price', 'price_pence' => 900, 'reason' => 'x', 'expected_effect' => 'y'],  // over double
            ['action' => 'add_bonus', 'bonus_buy' => 1, 'bonus_get' => 5, 'reason' => 'x', 'expected_effect' => 'y'],
            ['action' => 'change_bundles', 'bundle_tier_ids' => [999], 'reason' => 'x', 'expected_effect' => 'y'],
            ['action' => 'cancel_competition', 'reason' => 'x', 'expected_effect' => 'y'],
        ];
        $seq = Http::sequence();
        foreach ($bad as $b) {
            $seq->push(['content' => [['type' => 'tool_use', 'name' => 'recommend', 'input' => $b]]]);
        }
        $seq->push(['error' => ['message' => 'leaky provider detail']], 500)
            ->push(['content' => [['type' => 'tool_use', 'name' => 'recommend', 'input' => ['action' => 'keep', 'reason' => 'On track.', 'expected_effect' => 'None.']]]]);
        Http::fake(['api.anthropic.test/*' => $seq]);
        foreach ($bad as $b) {
            $this->assertSame('failed', $a->recommend($c)->status, json_encode($b));
        }
        $this->assertSame('The AI service answered 500.', $a->recommend($c)->error);
        $this->assertSame('no_change', $a->recommend($c)->status);

        config(['services.anthropic.key' => '']);
        $this->assertStringContainsString('API key', $a->recommend($c)->error);
    }

    public function test_bundle_changes_are_refused_where_bundles_are_not_sold_and_profit_guesses_are_kept_sane(): void
    {
        $tier = BundleTier::query()->create(['name' => 'Small', 'paid_qty' => 5, 'free_qty' => 1, 'is_active' => true, 'sort_order' => 1]);
        $off = $this->competition('draw', ['price_pence' => 200, 'bundles_enabled' => false]);
        $off->bundleTiers()->attach($tier->id);
        Http::fake(['api.anthropic.test/*' => Http::sequence()
            ->push(['content' => [['type' => 'tool_use', 'name' => 'recommend', 'input' => ['action' => 'change_bundles', 'bundle_tier_ids' => [$tier->id], 'reason' => 'x', 'expected_effect' => 'y']]]])
            ->push(['content' => [['type' => 'tool_use', 'name' => 'recommend', 'input' => ['action' => 'change_price', 'price_pence' => 150, 'reason' => 'x', 'expected_effect' => 'y', 'expected_profit_change_pence' => '99999999999999999999']]]])]);
        $this->assertSame('failed', app(PricingAssistant::class)->recommend($off)->status, 'bundles are switched off for this competition');

        $c = $this->competition('draw', ['price_pence' => 200]);
        $this->assertSame(PricingAssistant::MAX_PROFIT_GUESS_PENCE, app(PricingAssistant::class)->recommend($c)->expected_profit_change_pence);
    }

    public function test_a_suggestion_for_a_competition_that_has_closed_cannot_be_approved(): void
    {
        $c = $this->competition('draw', ['price_pence' => 200]);
        $this->answer(['action' => 'change_price', 'price_pence' => 150, 'reason' => 'Slow.', 'expected_effect' => 'More sales.']);
        $rec = app(PricingAssistant::class)->recommend($c);
        $this->travelTo($c->closes_at->addMinute());

        try {
            app(PricingAssistant::class)->approve($rec, $this->admin());
            $this->fail('approved after closing');
        } catch (\DomainException) {
        }
        $this->assertSame(0, $c->priceRules()->count());
        $this->assertSame('pending', $rec->refresh()->status);
    }

    public function test_scheduled_checks_run_hourly_at_most_for_live_competitions_and_a_new_suggestion_replaces_the_old(): void
    {
        $live = $this->competition('draw');
        $this->answer(['action' => 'add_bonus', 'bonus_buy' => 10, 'bonus_get' => 1, 'reason' => 'Slow.', 'expected_effect' => 'More.']);
        $this->artisan('platform:pricing-assistant')->assertSuccessful();
        $this->assertSame(1, PricingRecommendation::query()->where('source', 'scheduled')->count());
        $this->artisan('platform:pricing-assistant');
        $this->assertSame(1, PricingRecommendation::query()->count(), 'not again within the hour');
        $this->travel(61)->minutes();
        $this->artisan('platform:pricing-assistant');
        $this->assertSame(['superseded', 'pending'], PricingRecommendation::query()->orderBy('id')->pluck('status')->all());

        Setting::put('pricing_assistant_scheduled', '0');
        $this->travel(2)->hours();
        $this->artisan('platform:pricing-assistant');
        $this->assertSame(2, PricingRecommendation::query()->count());
    }

    public function test_the_admin_can_ask_approve_and_reject(): void
    {
        $c = $this->competition('draw', ['price_pence' => 200]);
        Filament::setCurrentPanel('admin');
        $manager = User::factory()->admin()->create(['admin_role' => 'manager']);
        $this->actingAs($manager);
        Http::fake(['api.anthropic.test/*' => Http::sequence()
            ->push(['content' => [['type' => 'tool_use', 'name' => 'recommend', 'input' => ['action' => 'change_price', 'price_pence' => 175, 'reason' => 'Slow.', 'expected_effect' => 'More.']]]])
            ->push(['content' => [['type' => 'tool_use', 'name' => 'recommend', 'input' => ['action' => 'change_price', 'price_pence' => 190, 'reason' => 'Slow.', 'expected_effect' => 'More.']]]])]);
        Livewire::test(ListPricingRecommendations::class)->callAction('ask', ['competition_id' => $c->id])->assertHasNoActionErrors();
        $rec = PricingRecommendation::query()->sole();
        Livewire::test(ListPricingRecommendations::class)->callTableAction('approve', $rec, ['label' => 'Midweek Offer']);
        $this->assertSame('approved', $rec->refresh()->status);
        $this->assertSame('Midweek Offer', $c->priceRules()->sole()->name);

        $second = app(PricingAssistant::class)->recommend($c->refresh());
        Livewire::test(ListPricingRecommendations::class)->callTableAction('reject', $second, ['note' => 'Not now']);
        $this->assertSame(['rejected', 'Not now'], [$second->refresh()->status, $second->decision_note]);
    }
}
