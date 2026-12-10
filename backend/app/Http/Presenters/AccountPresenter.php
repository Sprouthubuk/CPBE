<?php

namespace App\Http\Presenters;

use App\Models\Competition;
use App\Models\IdCheck;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\PostalEntry;
use App\Models\User;
use App\Services\CompetitionState;
use App\Services\PlayCheck;
use App\Services\Wallet;
use App\Tracking\MetaEvents;
use Sprouthub\Verity\Models\Entry;
use Sprouthub\Verity\Models\EntryGroup;
use Sprouthub\Verity\Models\Winner;

/** Me, WalletTransaction, TicketGroup, OrderView, Limits. */
final class AccountPresenter
{
    /** Tickets listed per order line in My Tickets; the rest are paged. */
    public const TICKET_PREVIEW = 40;

    public const TICKET_PAGE = 500;

    public function __construct(private Wallet $wallet, private PlayCheck $check, private CompetitionState $state) {}

    public function me(User $u): array
    {
        $b = $this->wallet->balances($u);
        // Counted in the database: /api/me runs on every page a signed-in player opens.
        $active = OrderLine::query()->whereNotNull('tickets')
            ->whereHas('order', fn ($q) => $q->where('user_id', $u->id)->where('status', 'paid'))
            ->whereHas('competition', fn ($q) => $q->where('closes_at', '>', now())->whereNull('ended_at'))
            ->get(['competition_id', 'quantity']);

        return [
            'id' => (string) $u->id,
            'firstName' => $u->first_name,
            'lastName' => $u->last_name,
            'email' => $u->email,
            'emailVerified' => $u->hasVerifiedEmail(),
            'phone' => $u->phone,
            'dobVerified' => $u->date_of_birth !== null,
            ...$this->idCheck($u),
            'address' => ['line1' => $u->address_line1, 'line2' => $u->address_line2, 'city' => $u->city, 'postcode' => $u->postcode],
            'marketing' => ['email' => (bool) $u->marketing_email, 'sms' => (bool) $u->marketing_sms, 'winNotifications' => (bool) $u->win_notifications],
            'memberSince' => $u->created_at?->toIso8601ZuluString(),
            'wallet' => [
                'depositPence' => $b['deposit'], 'bonusPence' => $b['bonus'], 'winningsPence' => $b['winnings'],
                'totalPence' => array_sum($b), 'withdrawablePence' => $b['winnings'],
            ],
            'gamesWaiting' => $this->gamesWaiting($u),
            'stats' => [
                'activeTickets' => (int) $active->sum('quantity'),
                'activeCompetitions' => $active->pluck('competition_id')->unique()->count(),
                'instantWins' => Winner::query()->where('owner_ref', $u->ownerRef())->where('type', 'instant')->count(),
                'totalWonPence' => (int) LedgerEntry::query()->where('user_id', $u->id)->where('bucket', 'winnings')->where('direction', 'credit')->where('reference', 'like', 'verity-winner:%')->sum('amount_pence'),
                'spentThisWeekPence' => $this->check->paidInSince($u, now()->subDays(7)),
            ],
            'playBlock' => $this->check->block($u),
            // Voluntary Code 1.4: offer a monthly spend limit before the next paid entry (checkout refuses with limits_prompt).
            'limitsPrompt' => $u->limits_prompted_at === null && Order::query()->where('user_id', $u->id)->where('status', 'paid')->where('total_pence', '>', 0)->exists(),
        ];
    }

    public function transactions(User $u, int $limit = 50): array
    {
        return LedgerEntry::query()->where('user_id', $u->id)->orderByDesc('id')->limit($limit)->get()
            ->map(fn (LedgerEntry $e) => [
                'id' => (string) $e->id, 'at' => $e->created_at->toIso8601ZuluString(), 'description' => $e->reason,
                'amountPence' => (int) $e->amount_pence, 'direction' => $e->direction === 'credit' ? 'in' : 'out', 'bucket' => $e->bucket,
            ])->all();
    }

    public function gamesWaiting(User $u): int
    {
        return (int) OrderLine::query()->whereNull('revealed_at')->whereNotNull('tickets')
            ->whereHas('order', fn ($q) => $q->where('user_id', $u->id)->where('status', 'paid'))
            ->whereHas('competition', fn ($q) => $q->where('type', 'instant'))->sum('quantity');
    }

    /**
     * @return list<array<string, mixed>> TicketGroup[]: one per order line that was issued tickets, and one per free postal
     *                                    entry (its result is known at once: there is no game to play), newest first.
     */
    public function ticketGroups(User $u, string $tab, int $limit): array
    {
        $lines = OrderLine::query()->whereNotNull('tickets')->with(['competition.prizes', 'order'])
            ->whereHas('order', fn ($q) => $q->where('user_id', $u->id)->where('status', 'paid'))
            ->orderByDesc('id')->limit(1000)->get();
        $postal = PostalEntry::query()->with('competition')->where('user_id', $u->id)->where('status', 'entered')
            ->whereNotNull('entry_group_ref')->orderByDesc('id')->limit(1000)->get();
        $all = $lines->map(fn (OrderLine $l) => [$l->order->paid_at ?? $l->order->created_at, fn () => $this->group($l, $u)])
            ->concat($postal->map(fn (PostalEntry $p) => [$p->created_at, fn () => $this->postalGroup($p, $u)]))
            ->sortByDesc(fn ($x) => $x[0]?->getTimestamp() ?? 0)->values();
        $out = [];
        foreach ($all as [, $make]) {
            $g = $make();
            if ($g === null) {
                continue;
            }
            $keep = match ($tab) {
                'to-play' => $g['toPlay'] > 0,
                'won' => $g['wonPence'] > 0 || $g['status'] === 'won',
                'past' => in_array($g['competition']['status'], ['closed', 'drawn', 'ended'], true) && $g['toPlay'] === 0,
                default => in_array($g['competition']['status'], ['live', 'sold_out', 'scheduled'], true) || $g['toPlay'] > 0,
            };
            if ($keep) {
                $out[] = $g;
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    public function group(OrderLine $line, User $u): array
    {
        return $this->groupFor($line->competition, $line->tickets ?? [], $line->revealed_at !== null, $line->order->number, false, $u);
    }

    /** A free postal entry's tickets, from Verity. Already played (instant wins are decided and paid when it's entered). */
    private function postalGroup(PostalEntry $p, User $u): ?array
    {
        $group = EntryGroup::query()->where('reference', $p->entry_group_ref)->first();
        if (! $group || ! $p->competition) {
            return null;
        }
        $numbers = Entry::query()->where('entry_group_id', $group->id)->orderBy('number')->pluck('number')->map(fn ($n) => (int) $n)->all();

        return $numbers ? $this->groupFor($p->competition, $numbers, true, null, true, $u) : null;
    }

    private function groupFor(Competition $c, array $all, bool $watched, ?string $orderNumber, bool $byPost, User $u): array
    {
        $wins = $watched ? $this->winsByTicket($c, $all) : [];
        // A preview, not every ticket (an order can hold thousands): the first ones plus every winner.
        // The full list is paged: GET /api/me/tickets/{order}/{competition}.
        $preview = array_slice($all, 0, self::TICKET_PREVIEW);
        foreach (array_keys($wins) as $n) {
            if (! in_array($n, $preview, true)) {
                $preview[] = $n;
            }
        }
        $tickets = array_map(fn ($n) => $this->ticket($c, $n, $wins, $watched), $preview);
        $toPlay = $c->isInstant() && ! $watched ? count($all) : 0;
        $wonPence = array_sum(array_column($wins, 'value'));
        $status = $this->state->status($c);
        $drawWin = $c->hasDraw() && in_array($status, ['drawn', 'ended'], true)
            && Winner::query()->where('owner_ref', $u->ownerRef())->where('type', 'main')->where('status', 'active')
                ->whereHas('competition', fn ($q) => $q->where('ref', $c->verity_ref))->exists();

        return [
            'competition' => [
                'id' => $c->id, 'slug' => $c->slug, 'title' => $c->title, 'type' => $c->type, ...$c->pictureFields(),
                'drawAt' => $c->hasDraw() ? $c->closes_at->toIso8601ZuluString() : null, 'closesAt' => $c->closes_at->toIso8601ZuluString(), 'status' => $status,
            ],
            'orderNumber' => $orderNumber,
            'byPost' => $byPost,
            'tickets' => $tickets,
            'ticketCount' => count($all),
            'toPlay' => $toPlay,
            'wonPence' => $wonPence,
            'status' => match (true) {
                $toPlay > 0 => 'to_play',
                $drawWin || $wonPence > 0 => 'won',
                $c->hasDraw() && in_array($status, ['drawn', 'ended'], true) => 'drawn',
                $c->hasDraw() => 'in_draw',
                default => 'no_win',
            },
        ];
    }

    private function ticket(Competition $c, int $n, array $wins, bool $watched): array
    {
        return ['number' => $n, 'won' => isset($wins[$n]), 'played' => $c->isInstant() && $watched, 'prizeName' => $wins[$n]['name'] ?? null];
    }

    /** One page of an order line's tickets, in number order (TicketPage). */
    public function ticketPage(OrderLine $line, int $page): array
    {
        $c = $line->competition;
        $all = $line->tickets ?? [];
        $page = max(1, $page);
        $slice = array_slice($all, ($page - 1) * self::TICKET_PAGE, self::TICKET_PAGE);
        $watched = $line->revealed_at !== null;
        $wins = $watched ? $this->winsByTicket($c, $slice) : [];

        return [
            'competition' => ['id' => $c->id, 'slug' => $c->slug, 'title' => $c->title, 'type' => $c->type],
            'orderNumber' => $line->order->number,
            'data' => array_map(fn ($n) => $this->ticket($c, $n, $wins, $watched), $slice),
            'total' => count($all),
            'page' => $page,
            'perPage' => self::TICKET_PAGE,
            'hasMore' => $page * self::TICKET_PAGE < count($all),
        ];
    }

    /** Instant wins on these ticket numbers: [number => [name, value]]. */
    public function winsByTicket(Competition $c, array $numbers): array
    {
        $v = $this->state->verity($c);
        if (! $v || ! $c->isInstant() || ! $numbers) {
            return [];
        }
        $out = [];
        $rows = Winner::query()->where('verity_winners.competition_id', $v->id)->where('type', 'instant')
            ->join('verity_entries', 'verity_entries.id', '=', 'verity_winners.entry_id')
            ->whereIn('verity_entries.number', $numbers)->get(['verity_entries.number', 'verity_winners.prize_name', 'verity_winners.prize_value_pence', 'verity_winners.prize_key']);
        foreach ($rows as $r) {
            $out[(int) $r->number] = ['name' => $r->prize_name, 'value' => (int) $r->prize_value_pence, 'key' => $r->prize_key];
        }

        return $out;
    }

    public function order(Order $o): array
    {
        $lines = $o->lines()->with('competition')->get();

        return [
            'number' => $o->number,
            'status' => $o->status,
            // The player sees "we're sorting your order" only when tickets they paid for are missing. Other flags
            // (paid late, after a break started, a refund shortfall) are notes for staff, not something to alarm them with.
            'needsAttention' => (bool) $o->needs_attention && $o->status === 'paid' && $o->order_type === 'tickets'
                && $lines->contains(fn (OrderLine $l) => $l->quantity > 0 && $l->entry_group_ref === null),
            'totalPence' => $o->total_pence,
            'cardPence' => $o->card_pence,
            'walletPence' => $o->wallet_pence,
            // What Meta is told this order was worth: real money only, never bonus credit.
            'trackValuePence' => MetaEvents::realMoneyPence($o),
            'paidAt' => $o->paid_at?->toIso8601ZuluString(),
            'lines' => $lines->map(fn (OrderLine $l) => [
                'competitionId' => $l->competition_id, 'slug' => $l->competition->slug, 'title' => $l->competition->title,
                ...$l->competition->pictureFields(), 'type' => $l->competition->type, 'quantity' => $l->quantity,
                'paidQuantity' => (int) ($l->paid_quantity ?? $l->quantity), 'freeQuantity' => (int) $l->free_quantity, 'bundleLabel' => $l->bundle_label,
                'tickets' => $l->tickets ?? [], 'drawAt' => $l->competition->hasDraw() ? $l->competition->closes_at->toIso8601ZuluString() : null,
            ])->all(),
            'toPlay' => $o->status === 'paid' ? (int) $lines->filter(fn ($l) => $l->competition->isInstant() && $l->tickets && ! $l->revealed_at)->sum('quantity') : 0,
        ];
    }

    public function limits(User $u): array
    {
        $l = $u->limits;
        $weeklyPending = $l && ($l->pending_remove || $l->pending_weekly_deposit_pence !== null);
        $pending = $l && $l->pending_applies_at ? array_filter([
            'weeklyDepositPence' => $weeklyPending ? ($l->pending_remove ? null : $l->pending_weekly_deposit_pence) : false,
            'dailyDepositPence' => array_key_exists('daily', $l->pending_limits ?? []) ? $l->pending_limits['daily'] : false,
            'monthlyDepositPence' => array_key_exists('monthly', $l->pending_limits ?? []) ? $l->pending_limits['monthly'] : false,
        ], fn ($v) => $v !== false) + ['appliesAt' => $l->pending_applies_at->toIso8601ZuluString()] : null;

        return [
            'dailyDepositPence' => $l?->daily_deposit_pence,
            'weeklyDepositPence' => $l?->weekly_deposit_pence,
            'monthlyDepositPence' => $l?->monthly_deposit_pence,
            'pending' => $pending,
            'coolOffUntil' => $u->cool_off_until?->isFuture() ? $u->cool_off_until->toIso8601ZuluString() : null,
            'selfExcludedUntil' => $u->self_excluded_until?->isFuture() ? $u->self_excluded_until->toIso8601ZuluString() : null,
            'reminders' => ['sessionMinutes' => $l?->session_minutes, 'weeklySummary' => (bool) ($l?->weekly_summary)],
        ];
    }

    /** Where the player's ID check stands: verified, pending (we're looking), rejected (send again) or needed. */
    private function idCheck(User $u): array
    {
        if ($u->id_verified_at) {
            return ['idCheck' => 'verified', 'idCheckNote' => null];
        }
        $last = IdCheck::query()->where('user_id', $u->id)->latest()->first();

        return match ($last?->status) {
            'pending' => ['idCheck' => 'pending', 'idCheckNote' => null],
            'rejected' => ['idCheck' => 'rejected', 'idCheckNote' => $last->note],
            default => ['idCheck' => 'needed', 'idCheckNote' => null],
        };
    }
}
