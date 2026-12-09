<?php

namespace App\Services;

use App\Models\AdminAction;
use App\Models\Competition;
use App\Models\Setting;
use App\Models\User;
use App\Support\GameIds;
use Illuminate\Support\Facades\DB;
use Sprouthub\Verity\Facades\Verity;

/**
 * Publishing a competition hands its terms to Verity, which fixes them (price, tickets, closing time,
 * the instant-win table) and commits to the seed. After that the host record's terms are locked too.
 */
final class Publishing
{
    public const MAX_END_PRIZES = 50;

    /** @return array{0: int, 1: int} instant wins running, all competitions running (published and not yet closed). */
    public static function running(): array
    {
        $open = Competition::query()->published()->where('closes_at', '>', now());

        return [(clone $open)->where('type', 'instant')->count(), $open->count()];
    }

    /** @return list<string> what stops this competition being published */
    public function problems(Competition $c): array
    {
        $p = [];
        if ($c->verity_ref) {
            $p[] = 'It is already published.';
        }
        if (! $c->closes_at || $c->closes_at->lte(now()->addMinutes(10))) {
            $p[] = 'The closing time must be at least 10 minutes away.';
        }
        if ($c->opens_at && $c->closes_at && $c->opens_at->gte($c->closes_at)) {
            $p[] = 'It must open before it closes.';
        }
        if ($c->price_pence < 1 || $c->max_tickets < 1 || $c->max_per_person < 1 || $c->max_per_person > $c->max_tickets) {
            $p[] = 'Price, tickets and tickets per person must be set, with tickets per person no more than the tickets.';
        }
        if (! $c->image) {
            $p[] = 'Add a picture.';
        }
        if ($c->skill_enabled && ! $c->hasSkillQuestion()) {
            $p[] = 'Add the skill question every paid entry must answer.';
        }
        if ($c->isInstant()) {
            $prizes = $c->prizes()->get();
            if ($prizes->isEmpty()) {
                $p[] = 'An instant-win competition needs its prizes.';
            }
            if ($prizes->sum('quantity') > $c->max_tickets) {
                $p[] = 'There are more prizes than tickets.';
            }
            if ($prizes->contains(fn ($x) => $x->quantity < 1 || $x->value_pence < 0 || ! in_array($x->type, ['cash', 'site_credit', 'physical'], true))) {
                $p[] = 'Every prize needs a quantity and a type.';
            }
            if (! in_array($c->game, GameIds::games(), true)) {
                $p[] = 'Choose a reveal game.';
            }
            // Voluntary Code 1.10: instant wins must never be the majority of the competitions running.
            [$instant, $all] = self::running();
            if (Setting::bool('code_instant_majority_guard') && ($instant + 1) * 2 > $all + 1) {
                $p[] = 'Instant wins can’t be more than half of the competitions running (Voluntary Code 1.10): there are '.$instant.' instant wins and '.($all - $instant).' draws open. Publish a draw first.';
            }
        } elseif (! $c->end_prize_name) {
            $p[] = 'A draw needs its prize.';
        }
        if (! in_array($c->skin ?? 'classic', GameIds::skins(), true)) {
            $p[] = 'Choose a game look.';
        }
        if ($c->end_prize_name) {
            $n = (int) ($c->end_prize_count ?? 1);
            if ($n < 1 || $n > self::MAX_END_PRIZES) {
                $p[] = 'The number of end prizes must be between 1 and '.self::MAX_END_PRIZES.'.';
            } elseif ($n > $c->max_tickets) {
                $p[] = 'There are more end prizes than tickets.';
            }
            if (! array_key_exists($c->end_prize_type ?? 'physical', Competition::END_PRIZE_TYPES)) {
                $p[] = 'Choose how the end prize is paid.';
            }
        }
        if ((int) ($c->min_tickets ?: 1) < 1 || (int) $c->min_tickets > $c->max_per_person) {
            $p[] = 'The minimum tickets per order must be at least 1 and no more than the tickets per person.';
        }

        return $p;
    }

    public function publish(Competition $c, User $admin): Competition
    {
        if ($problems = $this->problems($c)) {
            throw new \DomainException(implode(' ', $problems));
        }

        return DB::transaction(function () use ($c, $admin) {
            // N places of the same prize, first place first (Verity draws N different tickets).
            $endPrizes = array_fill(0, $c->endPrizeCount(), ['name' => $c->end_prize_name, 'value_pence' => (int) $c->end_prize_value_pence, 'meta' => ['type' => $c->end_prize_type ?? 'physical']]);
            $instant = $c->isInstant()
                ? $c->prizes()->get()->map(fn ($p) => ['name' => $p->name, 'quantity' => (int) $p->quantity, 'value_pence' => (int) $p->value_pence, 'meta' => ['type' => $p->type]])->all()
                : [];
            $terms = [
                'title' => $c->title,
                'ticket_price_pence' => $c->price_pence,
                'max_tickets' => $c->max_tickets,
                'max_per_person' => $c->max_per_person,
                'closes_at' => $c->closes_at,
                'ticket_allocation' => 'random',
                'meta' => ['host_id' => $c->id, 'image' => $c->image],
            ];
            // Members with early access (SOW 2.12) can enter before the public opening time, so Verity goes
            // live that much sooner; everyone else still sees it as scheduled until opens_at (CompetitionState).
            $liveAt = $c->opens_at?->copy()->subHours(Memberships::maxEarlyAccessHours());
            if ($liveAt && $liveAt->isFuture()) {
                $terms['publish_at'] = $liveAt;
            }
            $v = Verity::publish($terms, $endPrizes, $instant);
            $c->forceFill(['verity_ref' => $v->ref, 'published_at' => now()])->saveQuietly();
            AdminAction::record($admin, 'competition.published', $c->id, null, ['verity_ref' => $v->ref]);
            Webhooks::fire('competition.published', WebhookEvents::competition($c));

            return $c->refresh();
        });
    }

    /**
     * Open a published competition whose opening time is still to come, now. Verity supports this for a
     * scheduled draft (goLive): its seed, prize table and terms were fixed at publish and don't change;
     * nothing can have been sold before it opens. Logged with the admin's reason.
     */
    public function openNow(Competition $c, User $admin, string $reason): Competition
    {
        if (! $c->verity_ref) {
            throw new \DomainException('Publish it first: an unpublished competition opens when it is published.');
        }
        if (! $c->opens_at || ! $c->opens_at->isFuture()) {
            throw new \DomainException('It is already open.');
        }

        return DB::transaction(function () use ($c, $admin, $reason) {
            $v = Verity::competition($c->verity_ref);
            $was = $c->opens_at->toIso8601ZuluString();
            if ($v->status === 'draft') {
                Verity::goLive($v); // refuses anything not a draft, or past its closing time
            }
            $c->forceFill(['opens_at' => null])->saveQuietly(); // open like the others; the old time is in the admin log
            AdminAction::record($admin, 'competition.opened_early', $c->id, $reason, ['verity_ref' => $c->verity_ref, 'was_opening' => $was]);

            return $c->refresh();
        });
    }
}
