<?php

namespace App\Services;

use App\Models\AdminAction;
use App\Models\Competition;
use App\Models\CompetitionPriceRule;
use App\Models\PricingRecommendation;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * SOW 2.19: the AI pricing assistant. It sends one competition's own figures (sales speed, forecast, prices, costs,
 * bundles and offers: never anything about a player) to Claude and stores what it recommends, with the reason and
 * the expected effect on profit. Nothing changes until someone approves it in the admin; approving adds a price rule
 * at the top of the competition's rules, so prices still change only through App\Services\PriceRules.
 */
final class PricingAssistant
{
    /** The most a recommendation may claim to add or take off profit (£10m): anything bigger is nonsense. */
    public const MAX_PROFIT_GUESS_PENCE = 1_000_000_000;

    /** The only keys that ever leave the platform. A test checks the request holds nothing else. */
    public const FIGURE_KEYS = ['competitionId', 'title', 'type', 'status', 'pricePence', 'publishedPricePence', 'currentOffer', 'maxTickets',
        'sold', 'left', 'soldPct', 'hoursOpen', 'hoursLeft', 'sold24h', 'perHour', 'revenuePence', 'effectivePerTicketPence',
        'prizeCostPence', 'breakEvenTickets', 'forecastSold', 'forecastRevenuePence', 'forecastProfitPence',
        'profitAtSellThroughPence', 'bundles', 'bundlesOnOfferNow', 'activeRules', 'cashAlternativePence', 'targetMarginPct'];

    public function __construct(private Reports $reports, private PriceRules $rules) {}

    public static function configured(): bool
    {
        return (string) config('services.anthropic.key') !== '';
    }

    /** Competition-level figures only. */
    public function figures(Competition $c): array
    {
        $c->loadMissing(['prizes', 'bundleTiers', 'priceRules']);
        $row = $this->reports->competitionRow($c);
        $now = $this->rules->now($c);
        $openedAt = $c->opens_at ?? $c->published_at;
        $f = [
            'competitionId' => $c->id, 'title' => $c->title, 'type' => $c->type, 'status' => $row['status'],
            'pricePence' => $now['unitPence'], 'publishedPricePence' => (int) $c->price_pence,
            'currentOffer' => $now['label'] ? ['name' => $now['label'], 'bonus' => $now['bonus']] : null,
            'maxTickets' => (int) $c->max_tickets, 'sold' => $row['sold'], 'left' => $row['left'], 'soldPct' => $row['soldPct'],
            'hoursOpen' => $openedAt ? round(max(0, $openedAt->diffInSeconds(now(), false)) / 3600, 1) : 0,
            'hoursLeft' => round(max(0, now()->diffInSeconds($c->closes_at, false)) / 3600, 1),
            'sold24h' => (int) round($row['perHour'] * 24), 'perHour' => $row['perHour'],
            'revenuePence' => $row['revenue'], 'effectivePerTicketPence' => $row['effectivePerTicket'],
            'prizeCostPence' => $row['prizeCost'], 'breakEvenTickets' => $row['breakEvenTickets'],
            'forecastSold' => $row['forecastSold'], 'forecastRevenuePence' => $row['forecastRevenue'], 'forecastProfitPence' => $row['forecastProfit'],
            'profitAtSellThroughPence' => $row['scenarios'],
            'bundles' => ! $c->offersBundles() ? [] : $c->bundleTiers->map(fn ($b) => ['id' => $b->id, 'label' => $b->pivot->override_label ?: $b->label, 'buy' => (int) $b->paid_qty, 'free' => (int) $b->free_qty])->values()->all(),
            'bundlesOnOfferNow' => $now['bundleTierIds'],
            'activeRules' => $c->priceRules->where('is_active', true)->map(fn ($r) => array_filter(['name' => $r->name, 'trigger' => $r->trigger, 'value' => $r->trigger_value,
                'pricePence' => $r->price_pence, 'bonus' => $r->bonus_buy ? "{$r->bonus_buy}+{$r->bonus_get}" : null], fn ($v) => $v !== null))->values()->all(),
            'cashAlternativePence' => $c->cash_alternative_pence,
            'targetMarginPct' => Setting::int('pricing_target_margin_pct'),
        ];

        return array_intersect_key($f, array_flip(self::FIGURE_KEYS));
    }

    /** Ask for a recommendation. Returns the stored row (status pending, no_change or failed). */
    public function recommend(Competition $c, string $source = 'asked', ?User $by = null): PricingRecommendation
    {
        $figures = $this->figures($c);
        $model = (string) config('services.anthropic.model');
        $rec = new PricingRecommendation(['competition_id' => $c->id, 'source' => $source, 'figures' => $figures, 'model' => $model, 'asked_by' => $by?->id]);
        if (! self::configured()) {
            return tap($rec->fill(['status' => 'failed', 'error' => 'The assistant has no API key yet (ANTHROPIC_API_KEY).']))->save();
        }
        try {
            $res = Http::timeout(60)->withHeaders([
                'x-api-key' => (string) config('services.anthropic.key'),
                'anthropic-version' => '2023-06-01',
            ])->post(rtrim((string) config('services.anthropic.url'), '/').'/v1/messages', [
                'model' => $model,
                'max_tokens' => 1024,
                'system' => self::SYSTEM,
                'tools' => [self::tool($figures)],
                'tool_choice' => ['type' => 'tool', 'name' => 'recommend'],
                'messages' => [['role' => 'user', 'content' => "Figures for one UK prize competition (money in whole pence, times in hours):\n".json_encode($figures, JSON_UNESCAPED_SLASHES)]],
            ]);
        } catch (\Throwable) {
            return tap($rec->fill(['status' => 'failed', 'error' => 'Could not reach the AI service.']))->save();
        }
        if (! $res->successful()) {
            // Never store the provider's message: it can echo the request.
            return tap($rec->fill(['status' => 'failed', 'error' => 'The AI service answered '.$res->status().'.']))->save();
        }
        $input = collect($res->json('content', []))->firstWhere('type', 'tool_use')['input'] ?? null;
        $clean = is_array($input) ? $this->validate($c, $figures, $input) : null;
        if ($clean === null) {
            return tap($rec->fill(['status' => 'failed', 'error' => 'The AI answer could not be used.']))->save();
        }

        return DB::transaction(function () use ($rec, $clean, $c) {
            $status = $clean['action'] === 'keep' ? 'no_change' : 'pending';
            if ($status === 'pending') {
                PricingRecommendation::query()->where('competition_id', $c->id)->where('status', 'pending')->update(['status' => 'superseded']);
            }
            $rec->fill($clean + ['status' => $status])->save();

            return $rec;
        });
    }

    /** Make sure an answer is something the platform can actually do for this competition. */
    private function validate(Competition $c, array $figures, array $in): ?array
    {
        $action = $in['action'] ?? null;
        if (! array_key_exists((string) $action, PricingRecommendation::ACTIONS)) {
            return null;
        }
        $out = ['action' => $action, 'reason' => mb_substr(trim((string) ($in['reason'] ?? '')), 0, 2000),
            'expected_effect' => mb_substr(trim((string) ($in['expected_effect'] ?? '')), 0, 1000),
            'expected_profit_change_pence' => isset($in['expected_profit_change_pence']) && is_numeric($in['expected_profit_change_pence'])
                ? (int) max(-self::MAX_PROFIT_GUESS_PENCE, min(self::MAX_PROFIT_GUESS_PENCE, (float) $in['expected_profit_change_pence'])) : null,
            'offer_label' => mb_substr(trim((string) ($in['offer_label'] ?? '')), 0, 40) ?: null];
        if ($out['reason'] === '') {
            return null;
        }
        $base = (int) $c->price_pence;
        switch ($action) {
            case 'change_price':
                $p = (int) ($in['price_pence'] ?? 0);
                // Within half and double the published price, and actually different from now.
                if ($p < max(1, intdiv($base, 2)) || $p > $base * 2 || $p === $figures['pricePence']) {
                    return null;
                }
                $out['price_pence'] = $p;
                break;
            case 'add_bonus':
                $b = (int) ($in['bonus_buy'] ?? 0);
                $g = (int) ($in['bonus_get'] ?? 0);
                if ($b < 1 || $g < 1 || $b > 100 || $g > $b) {
                    return null;
                }
                [$out['bonus_buy'], $out['bonus_get']] = [$b, $g];
                break;
            case 'change_bundles':
                $ids = array_values(array_unique(array_map('intval', (array) ($in['bundle_tier_ids'] ?? []))));
                $valid = array_column($figures['bundles'], 'id');
                // Bundles sell on live draws with bundles switched on only (Competition::offersBundles).
                if (! $c->offersBundles() || $ids === [] || array_diff($ids, $valid) !== []) {
                    return null;
                }
                $out['bundle_tier_ids'] = $ids;
                break;
        }

        return $out;
    }

    /** Approve: the change goes live as a price rule at the top of the competition's rules, logged. */
    public function approve(PricingRecommendation $rec, User $admin, ?string $label = null, ?string $note = null): CompetitionPriceRule
    {
        return DB::transaction(function () use ($rec, $admin, $label, $note) {
            $rec = PricingRecommendation::query()->lockForUpdate()->findOrFail($rec->id);
            if ($rec->status !== 'pending') {
                throw new \DomainException('This recommendation has already been dealt with.');
            }
            $c = $rec->competition;
            if ($c->ended_at !== null || ($c->closes_at !== null && $c->closes_at->isPast())) {
                throw new \DomainException('This competition has closed, so its price can no longer change.');
            }
            // First matching rule wins, so the approved one goes first. "sort" can't be negative (unsigned on MySQL),
            // so the others move down one place instead.
            $c->priceRules()->increment('sort');
            $rule = $c->priceRules()->create([
                'name' => mb_substr(trim((string) ($label ?: $rec->offer_label ?: 'Special Offer')), 0, 60),
                'is_active' => true, 'sort' => 0, 'trigger' => 'always',
                'price_pence' => $rec->action === 'change_price' ? $rec->price_pence : null,
                'bonus_buy' => $rec->action === 'add_bonus' ? $rec->bonus_buy : null,
                'bonus_get' => $rec->action === 'add_bonus' ? $rec->bonus_get : null,
                'bundle_tier_ids' => $rec->action === 'change_bundles' ? $rec->bundle_tier_ids : null,
            ]);
            $rec->forceFill(['status' => 'approved', 'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => $note, 'price_rule_id' => $rule->id])->save();
            AdminAction::record($admin, 'pricing.recommendation_approved', (string) $c->id, $note, ['recommendation' => $rec->id, 'rule' => $rule->id, 'change' => $rec->summary()]);

            return $rule;
        });
    }

    public function reject(PricingRecommendation $rec, User $admin, ?string $note = null): void
    {
        DB::transaction(function () use ($rec, $admin, $note) {
            $rec = PricingRecommendation::query()->lockForUpdate()->findOrFail($rec->id);
            if ($rec->status !== 'pending') {
                throw new \DomainException('This recommendation has already been dealt with.');
            }
            $rec->forceFill(['status' => 'rejected', 'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => $note])->save();
            AdminAction::record($admin, 'pricing.recommendation_rejected', (string) $rec->competition_id, $note, ['recommendation' => $rec->id]);
        });
    }

    /** Scheduled checks: each live competition at most once per the set interval. Returns how many were asked. */
    public function checkLive(): int
    {
        if (! self::configured() || ! Setting::bool('pricing_assistant_scheduled')) {
            return 0;
        }
        $every = max(1, Setting::int('pricing_assistant_every_hours'));
        $state = app(CompetitionState::class);
        $n = 0;
        foreach (Competition::query()->published()->whereNull('ended_at')->where('closes_at', '>', now())->get() as $c) {
            if ($state->status($c) !== 'live') {
                continue;
            }
            $last = PricingRecommendation::query()->where('competition_id', $c->id)->where('source', 'scheduled')->latest('id')->value('created_at');
            if ($last && $last->gt(now()->subHours($every)->addMinutes(5))) {
                continue;
            }
            $this->recommend($c, 'scheduled');
            $n++;
        }

        return $n;
    }

    private const SYSTEM = <<<'TXT'
You are the pricing assistant for a UK prize competition operator. You see one competition's own figures and recommend
at most one change to its ticket price, bonus tickets ("buy X get Y free") or which bundles are on offer, to improve
expected profit while keeping it fair and attractive to players. Prefer "keep" when the competition is on track.
Rules: never recommend a price below half or above double the published price; bonus tickets are only "buy X get Y
free" with Y no more than X; bundles can only be chosen from the ones listed. Never suggest cancelling, extending or
reducing a competition, or changing the prize, maximum tickets or closing time: those are fixed. Explain the reason in
plain English using the figures, and estimate the effect on final profit in whole pence (negative if it may cost
money). The operator approves every change, so be honest about uncertainty.
TXT;

    private static function tool(array $figures): array
    {
        return ['name' => 'recommend', 'description' => 'Give one pricing recommendation for this competition.',
            'input_schema' => ['type' => 'object', 'required' => ['action', 'reason', 'expected_effect'], 'properties' => [
                'action' => ['type' => 'string', 'enum' => array_keys(PricingRecommendation::ACTIONS)],
                'price_pence' => ['type' => 'integer', 'description' => 'New ticket price, for change_price.'],
                'bonus_buy' => ['type' => 'integer', 'description' => 'Tickets bought, for add_bonus.'],
                'bonus_get' => ['type' => 'integer', 'description' => 'Free tickets given, for add_bonus.'],
                'bundle_tier_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Bundle ids to offer, for change_bundles.'],
                'offer_label' => ['type' => 'string', 'description' => 'A short, honest offer name players will see, e.g. "Weekend Offer".'],
                'reason' => ['type' => 'string'],
                'expected_effect' => ['type' => 'string'],
                'expected_profit_change_pence' => ['type' => 'integer'],
            ]]];
    }
}
