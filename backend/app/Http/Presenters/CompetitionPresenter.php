<?php

namespace App\Http\Presenters;

use App\Models\Competition;
use App\Models\Membership;
use App\Models\MembershipTier;
use App\Models\Setting;
use App\Models\User;
use App\Services\Bundles;
use App\Services\CompetitionState;
use App\Services\Donations;
use App\Services\Fulfilment;
use App\Services\PriceRules;
use App\Services\Pricing;
use Sprouthub\Verity\Models\InstantPrize;
use Sprouthub\Verity\Models\Winner;

/** CompetitionSummary / CompetitionDetail (frontend/src/lib/types.ts). Winning ticket numbers are listed, paged, by PublicController::winningNumbers. */
final class CompetitionPresenter
{
    public const GAME_LABELS = [
        'claw_machine' => 'Claw Machine', 'slots' => 'Slots', 'scratch_card' => 'Scratch Card', 'coin_drop' => 'Coin Drop',
        'balloon_pop' => 'Balloon Pop', 'gems' => 'Gems', 'hook_a_duck' => 'Hook a Duck', 'spin_wheel' => 'Spin the Wheel',
        'bingo_card' => 'Bingo Card', 'whack_a_mole' => 'Whack-a-Mole', 'pinata' => 'Piñata', 'classic' => 'Scratch Card',
    ];

    public function __construct(private CompetitionState $state, private Bundles $bundles, private PriceRules $rules) {}

    public function summary(Competition $c): array
    {
        $top = $c->isInstant() ? (int) $c->prizes->max('value_pence') : (int) $c->end_prize_value_pence;
        if ($c->isInstant() && $c->end_prize_value_pence) {
            $top = max($top, (int) $c->end_prize_value_pence);
        }
        $v = $this->state->verity($c);
        $rule = $this->rules->now($c);

        return [
            'id' => $c->id,
            'slug' => $c->slug,
            'title' => $c->title,
            'type' => $c->type,
            'status' => $this->state->status($c),
            'game' => $c->isInstant() ? $c->game : null,
            'gameLabel' => $c->isInstant() ? (self::GAME_LABELS[$c->game] ?? null) : null,
            'skin' => $c->skin ?? 'classic',
            ...$c->pictureFields(),
            // Amendment 5: the price now, with the offer that set it (the published price stays in basePricePence).
            'pricePence' => $rule['unitPence'],
            'basePricePence' => (int) $c->price_pence,
            'offer' => $rule['label'] !== null ? ['label' => $rule['label'], 'until' => $rule['until'], 'bonus' => $rule['bonus']] : null,
            // Amendment 4: paid entry for members of these tiers only (the free postal route stays open).
            'membersOnly' => $c->members_only_tier_ids ? MembershipTier::query()->whereIn('id', $c->members_only_tier_ids)->orderBy('sort')->pluck('name')->all() : null,
            'topPrizePence' => $top ?: null,
            'subtitle' => $c->subtitle ?? ($c->isInstant() ? number_format((int) $c->prizes->sum('quantity')).' instant wins' : null),
            // Shown unless the Client hides them for this competition (SOW 2.2); hidden means not sent at all, so
            // they're private to anyone reading the API too. What's left gives both away, so it goes if either is hidden.
            'soldPercent' => $c->show_sold_percent === false ? null : $this->state->soldPercent($c),
            'maxTickets' => $c->show_ticket_limit === false ? null : (int) $c->max_tickets,
            'ticketsLeft' => $c->show_sold_percent === false || $c->show_ticket_limit === false ? null : $this->state->left($c),
            'prizeCount' => $c->isInstant() ? (int) $c->prizes->sum('quantity') : null,
            'endPrize' => $c->isInstant() && $c->end_prize_name ? ['name' => $c->end_prize_name, 'valuePence' => (int) $c->end_prize_value_pence, 'count' => $c->endPrizeCount()] : null,
            'opensAt' => $c->opens_at?->toIso8601ZuluString(),
            'closesAt' => $c->closes_at?->toIso8601ZuluString(),
            'drawAt' => $c->hasDraw() ? ($v?->drawn_at ?? $c->closes_at)?->toIso8601ZuluString() : null,
            'featured' => (bool) $c->featured,
            'tags' => array_values($c->tags ?? []),
            // The featured ("Our Pick") bundle on sale now, for cards and the basket's suggestions.
            'featuredBundle' => $c->offersBundles() ? (collect($this->bundles->forPlayers($c))->firstWhere('ourPick', true)) : null,
        ];
    }

    private function memberPrice(Competition $c, ?User $user): ?int
    {
        if (! $user) {
            return null;
        }
        $m = Membership::query()->with('tier')->where('user_id', $user->id)->whereIn('status', Membership::CURRENT)->latest('id')->first();
        $pct = $m && $m->perksOn() ? (int) $m->tier->ticket_discount_pct : 0;
        $unit = $this->rules->now($c)['unitPence'];

        return $pct > 0 ? Pricing::memberPrice($unit, $pct) : null;
    }

    public function detail(Competition $c, ?User $user): array
    {
        return $this->state->forPlayer($user, fn () => $this->detailNow($c, $user));
    }

    private function detailNow(Competition $c, ?User $user): array
    {
        $v = $this->state->verity($c);
        $prizes = [];
        if ($c->isInstant()) {
            $won = $v ? Winner::query()->where('competition_id', $v->id)->where('type', 'instant')
                ->selectRaw('prize_key, COUNT(*) AS n')->groupBy('prize_key')->pluck('n', 'prize_key') : collect();
            $keys = $v ? InstantPrize::query()->where('competition_id', $v->id)->orderBy('sort')->get(['key', 'name', 'value_pence', 'quantity', 'meta']) : collect();
            $rows = $keys->isNotEmpty()
                ? $keys->map(fn ($p) => ['name' => $p->name, 'valuePence' => (int) $p->value_pence, 'type' => $p->meta['type'] ?? 'site_credit', 'quantity' => (int) $p->quantity, 'won' => (int) ($won[$p->key] ?? 0)])
                : $c->prizes->map(fn ($p) => ['name' => $p->name, 'valuePence' => (int) $p->value_pence, 'type' => $p->type, 'quantity' => (int) $p->quantity, 'won' => 0]);
            $prizes = $rows->sortByDesc('valuePence')->values()->all();
        }

        return $this->summary($c) + [
            // Amendment 8: plain answers to how to watch and how the winner is announced.
            'howToWatch' => $c->hasDraw() ? ($c->watch_info ?: (string) Setting::get('draw_watch_default')) : null,
            // SOW 2.4: the live stream link and, once drawn, the winners straight away with the draw record.
            'streamUrl' => $c->hasDraw() ? self::safeUrl($c->stream_url ?: (string) Setting::get('draw_stream_default')) : null,
            // SOW 2.4 (9 Dec 2026): the stream player for the page itself. Only these players, and the page loads it
            // only when the visitor presses play (nothing third-party before a choice).
            'streamEmbedUrl' => $c->hasDraw() ? self::embeddable($c->stream_embed_url ?: (string) Setting::get('draw_stream_embed_default')) : null,
            'drawResult' => $this->drawResult($c, $v),
            // SOW 2.20: the donation, with only the parts the Client shows (null when off).
            'donation' => app(Donations::class)->forPlayers($c),
            'hasSkillQuestion' => $c->hasSkillQuestion(),
            // Amendment 4: the signed-in member's discounted ticket price, or null.
            'memberPricePence' => $this->memberPrice($c, $user),
            'winnerAnnounced' => $c->announce_info ?: (string) Setting::get('winner_announce_default'),
            'description' => (string) $c->description,
            'howToPlay' => $c->how_to_play,
            'heldByMe' => $user ? $this->state->held($c, $user->ownerRef()) : 0,
            'cashAlternativePence' => $c->cash_alternative_pence,
            'prizes' => $prizes,
            'endPrize' => $c->end_prize_name ? ['name' => $c->end_prize_name, 'valuePence' => (int) $c->end_prize_value_pence, 'count' => $c->endPrizeCount()] : null,
            'verityRef' => $v?->ref,
            'commitment' => $v?->commitment,
            'verifyUrl' => $v ? '/verify/'.$v->ref : null,
            'presets' => $c->presetList(),
            'popularPreset' => $c->popularPreset(),
            'minTickets' => (int) ($c->min_tickets ?: 1),
            // Bundles on sale now (live draws). Prices and tickets per bundle only, nothing about the pool.
            'bundles' => $this->bundles->forPlayers($c),
        ];
    }

    /** Only https links to the stream. */
    /** Stream players the page may show (the CSP in frontend/src/middleware.ts allows the same ones). */
    public const STREAM_PLAYERS = [
        'player.restream.io' => '#^/#',
        'www.youtube-nocookie.com' => '#^/embed/#',
        'www.youtube.com' => '#^/embed/#',
        'www.facebook.com' => '#^/plugins/video\.php#',
    ];

    public static function embeddable(?string $u): ?string
    {
        $u = self::safeUrl($u);
        $host = $u ? strtolower((string) parse_url($u, PHP_URL_HOST)) : null;
        if (! $host || ! isset(self::STREAM_PLAYERS[$host]) || parse_url($u, PHP_URL_PORT) || parse_url($u, PHP_URL_USER)) {
            return null;
        }

        return preg_match(self::STREAM_PLAYERS[$host], (string) parse_url($u, PHP_URL_PATH)) ? $u : null;
    }

    private static function safeUrl(?string $u): ?string
    {
        return $u && str_starts_with($u, 'https://') && filter_var($u, FILTER_VALIDATE_URL) ? $u : null;
    }

    /** The end prize winners as soon as the draw is made (public name, prize, ticket), or null before. */
    private function drawResult(Competition $c, $v): ?array
    {
        if (! $v) {
            return null;
        }
        $rows = Winner::query()->where('competition_id', $v->id)->where('type', 'main')->where('status', 'active')->with('entry')->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $ids = $rows->mapWithKeys(fn ($w) => [$w->owner_ref => Fulfilment::userIdFromOwner((string) $w->owner_ref)])->filter();
        $users = User::query()->whereIn('id', $ids->values())->whereNull('closed_at')->get(['id', 'first_name', 'last_name', 'name_hidden'])->keyBy('id');

        return [
            'drawnAt' => $rows->first()->created_at->toIso8601ZuluString(),
            'verifyUrl' => '/verify/'.$v->ref,
            'recordUrl' => '/verity/competitions/'.$v->ref.'/verification',
            'winners' => $rows->map(fn ($w) => [
                'name' => ($id = $ids->get($w->owner_ref)) ? ($users->get($id)?->publicName() ?? 'Postal entrant') : 'Postal entrant',
                'prizeName' => $w->prize_name, 'ticketNumber' => $w->entry ? (int) $w->entry->number : null,
            ])->values()->all(),
        ];
    }
}
