<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Presenters\CompetitionPresenter;
use App\Models\Competition;
use App\Models\ContactMessage;
use App\Models\LoyaltyProgramme;
use App\Models\MembershipTier;
use App\Models\Page;
use App\Models\Setting;
use App\Models\User;
use App\Models\WinnerMedia;
use App\Services\Bundles;
use App\Services\CompetitionState;
use App\Services\Fulfilment;
use App\Services\PriceRules;
use App\Services\Settings;
use App\Services\Support;
use App\Services\VaultCasePacker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Sprouthub\Verity\Models\Entry;
use Sprouthub\Verity\Models\Winner;

class PublicController extends Controller
{
    /**
     * One CompetitionState per request (it caches Verity rows while answering). Kept on the request, not
     * on the controller, because Laravel reuses controller instances between requests in one process.
     */
    private function state(): CompetitionState
    {
        $attrs = request()->attributes;
        if (! $attrs->has('gg.state')) {
            $attrs->set('gg.state', app(CompetitionState::class));
        }

        return $attrs->get('gg.state');
    }

    private function present(): CompetitionPresenter
    {
        $rules = new PriceRules($this->state());

        return new CompetitionPresenter($this->state(), new Bundles($this->state(), $rules), $rules);
    }

    public function site(): JsonResponse
    {
        return response()->json([
            'salesOpen' => Settings::salesOpen(),
            'minDepositPence' => Settings::minDeposit(),
            'minCardPence' => Settings::minCard(),
            'minWithdrawalPence' => Settings::minWithdrawal(),
            'maxTopUpPence' => Settings::maxTopUp(),
            'featuredSlug' => Setting::get('featured_slug') ?: Competition::query()->published()->where('featured', true)->where('closes_at', '>', now())->orderBy('closes_at')->value('slug'),
            'socials' => ['instagram' => Setting::get('instagram_url'), 'facebook' => Setting::get('facebook_url'), 'whatsapp' => Setting::get('whatsapp_url'), 'tiktok' => Setting::get('tiktok_url')],
            'supportEmail' => Setting::get('support_email'),
            'metaPixelId' => preg_match('/^\d{10,20}$/', (string) Setting::get('meta_pixel_id')) ? Setting::get('meta_pixel_id') : null,
            // Switched-off features are null, so nothing of them shows anywhere.
            'vaultCase' => Settings::vaultCaseOn() ? [
                'available' => Cache::remember('vault-case:available', 30, fn () => count(app(VaultCasePacker::class)->eligible('surprise')) >= 2),
                'chipsPence' => Settings::vaultCaseChips(),
                'minPence' => Settings::bounded('vault_case_min_pence', 100, 100000),
                'maxPence' => max(Settings::bounded('vault_case_min_pence', 100, 100000), Settings::bounded('vault_case_max_pence', 100, 100000)),
                'bonusPct' => Settings::bounded('vault_case_bonus_pct', 0, 100),
            ] : null,
            // Loyalty (SOW 2.11): true while any programme is switched on.
            'loyalty' => LoyaltyProgramme::query()->active()->exists(),
            // SOW 2.16: the announcement bar. Links stay on this site (a path), never elsewhere.
            // SOW 2.1: the seasonal look the admin has switched on (null when off).
            'season' => Settings::season(),
            'announcement' => trim((string) Setting::get('announcement_text')) !== '' ? ['text' => mb_substr(trim((string) Setting::get('announcement_text')), 0, 120),
                'link' => preg_match('#^/(?!/)[A-Za-z0-9/_?=&.-]*$#', (string) Setting::get('announcement_link')) ? Setting::get('announcement_link') : null] : null,
            // SOW 3.3: Google tags set in Settings; the site loads them only after cookie consent.
            'google' => self::google(),
            // SOW 2.17: the language switcher (Weglot), when its key is set.
            'translation' => preg_match('/^wg_[A-Za-z0-9]{10,64}$/', (string) Setting::get('weglot_api_key')) ? ['weglotKey' => Setting::get('weglot_api_key')] : null,
            // Memberships (SOW 2.12): true while any tier is open to join.
            'memberships' => MembershipTier::query()->where('active', true)->exists(),
            'referrals' => Settings::referralsOn() ? [
                'rewardType' => Setting::get('referral_reward_type') === 'credit' ? 'credit' : 'tickets',
                'rewardTickets' => Settings::bounded('referral_reward_tickets', 1, 1000),
                'rewardCreditPence' => Settings::bounded('referral_reward_credit_pence', 1, 100000),
                'minPurchasePence' => Settings::bounded('referral_min_purchase_pence', 0, 100000),
            ] : null,
        ]);
    }

    /** @return array{gtmId: ?string, ga4Id: ?string, adsId: ?string, adsPurchaseLabel: ?string}|null */
    private static function google(): ?array
    {
        $v = fn (string $k, string $re) => preg_match($re, (string) Setting::get($k)) ? (string) Setting::get($k) : null;
        $g = ['gtmId' => $v('google_gtm_id', '/^GTM-[A-Z0-9]{4,12}$/'), 'ga4Id' => $v('google_ga4_id', '/^G-[A-Z0-9]{4,20}$/'),
            'adsId' => $v('google_ads_id', '/^AW-\d{6,15}$/'), 'adsPurchaseLabel' => $v('google_ads_purchase_label', '/^[A-Za-z0-9_-]{4,40}$/')];

        return $g['gtmId'] || $g['ga4Id'] || $g['adsId'] ? $g : null;
    }

    public function competitions(Request $r): JsonResponse
    {
        $list = Competition::query()->published()->with(['prizes', 'bundleTiers', 'priceRules'])->where('closes_at', '>', now()->subDays(1))
            ->when(in_array($r->query('type'), ['instant', 'draw'], true), fn ($q) => $q->where('type', $r->query('type')))
            ->orderByDesc('featured')->orderBy('closes_at')->limit(200)->get()
            ->filter(fn (Competition $c) => in_array($this->state()->status($c), ['live', 'sold_out'], true))
            ->map(fn (Competition $c) => $this->present()->summary($c))->values();

        return response()->json(['data' => $list]);
    }

    public function competition(Request $r, string $slug): JsonResponse
    {
        $c = Competition::query()->published()->with(['prizes', 'bundleTiers', 'priceRules'])->where('slug', $slug)->firstOrFail();

        return response()->json($this->present()->detail($c, $r->user()));
    }

    public function instantWinners(Request $r): JsonResponse
    {
        $limit = max(1, min(50, (int) $r->query('limit', 20)));
        $page = max(1, (int) $r->query('page', 1));
        $q = Winner::query()->where('type', 'instant')->where('status', 'active')->with('competition:id,ref,title')->orderByDesc('id')
            ->whereHas('entry', $this->seenOnly('verity_entries.entry_group_id'));
        $hosts = Competition::query()->published()->get(['id', 'verity_ref', 'title', 'game'])->keyBy('verity_ref');
        if ($game = $r->query('game')) {
            $refs = $hosts->where('game', $game)->keys();
            $q->whereHas('competition', fn ($w) => $w->whereIn('ref', $refs));
        }
        $total = (clone $q)->count();
        $rows = $q->skip(($page - 1) * $limit)->take($limit)->get();

        return response()->json(['total' => $total, 'data' => $rows->map(function (Winner $w) use ($hosts) {
            $h = $hosts->get($w->competition->ref);

            return [
                'id' => (string) $w->id, 'name' => $this->publicName($w->owner_ref), 'prizeName' => $w->prize_name, 'valuePence' => (int) $w->prize_value_pence,
                'game' => $h?->game, 'gameLabel' => CompetitionPresenter::GAME_LABELS[$h?->game] ?? null,
                'competitionTitle' => $h?->title ?? $w->competition->title, 'at' => $w->created_at->toIso8601ZuluString(),
            ];
        })->values()]);
    }

    public function drawWinners(): JsonResponse
    {
        $hosts = Competition::query()->published()->get(['id', 'verity_ref', 'title'])->keyBy('verity_ref');
        $rows = Winner::query()->where('type', 'main')->where('status', 'active')->with(['competition', 'entry'])->orderByDesc('id')->limit(100)->get();
        $media = WinnerMedia::forWinners($rows->pluck('id')->all());

        return response()->json(['data' => $rows->map(fn (Winner $w) => [
            'id' => (string) $w->id, 'name' => $this->publicName($w->owner_ref), 'prizeName' => $w->prize_name,
            'competitionTitle' => $hosts->get($w->competition->ref)?->title ?? $w->competition->title,
            'ticketNumber' => $w->entry ? (int) $w->entry->number : null, 'at' => $w->created_at->toIso8601ZuluString(),
            'videoUrl' => $media->get($w->id)?->safeVideoUrl(), 'photoUrl' => $media->get($w->id)?->photoUrl(), 'verifyUrl' => '/verify/'.$w->competition->ref,
        ])->values()]);
    }

    /**
     * Every published competition's entry list, open from the moment it goes on sale: competitions still
     * selling first (closing soonest), then finished ones (most recent first). Not-yet-open ones are left out.
     */
    public function entryLists(): JsonResponse
    {
        $all = Competition::query()->published()->with('prizes')->where('closes_at', '>', now()->subDays(90))->get()
            ->filter(fn (Competition $c) => $this->state()->verity($c) !== null && $this->state()->status($c) !== 'scheduled');
        [$open, $done] = $all->partition(fn (Competition $c) => in_array($this->state()->status($c), ['live', 'sold_out'], true));
        $list = $open->sortBy('closes_at')->concat($done->sortByDesc('closes_at'))->take(100)
            ->map(fn (Competition $c) => $this->present()->summary($c))->values();

        return response()->json(['data' => $list]);
    }

    /** One competition's confirmed tickets, live while it is on sale. Instant-win tickets show the prize they won. */
    public function entryList(Request $r, string $slug): JsonResponse
    {
        $c = Competition::query()->published()->with('prizes')->where('slug', $slug)->firstOrFail();
        $v = $this->state()->verity($c);
        abort_unless($v !== null, 404);
        $per = 100;
        $page = max(1, min(10000, (int) $r->query('page', 1)));
        $q = Entry::query()->where('verity_entries.competition_id', $v->id)
            ->join('verity_entry_groups', 'verity_entry_groups.id', '=', 'verity_entries.entry_group_id')
            ->leftJoin('verity_instant_tickets', 'verity_instant_tickets.id', '=', 'verity_entries.instant_ticket_id')
            ->leftJoin('verity_instant_prizes', 'verity_instant_prizes.id', '=', 'verity_instant_tickets.instant_prize_id')
            ->whereNull('verity_entry_groups.withdrawn_at')->orderBy('verity_entries.number');
        if (ctype_digit((string) $r->query('q'))) {
            $q->where('verity_entries.number', (int) $r->query('q'));
        }
        $rows = $q->skip(($page - 1) * $per)->take($per + 1)
            ->get(['verity_entries.number', 'verity_entries.source', 'verity_entries.entry_group_id', 'verity_entry_groups.owner_ref', 'verity_instant_prizes.name as prize_name']);
        $names = $this->names($rows->take($per)->pluck('owner_ref'));
        $unseen = $this->unseenGroups($rows->take($per)->whereNotNull('prize_name')->pluck('entry_group_id'));

        return response()->json([
            'competition' => $this->present()->summary($c),
            'data' => $rows->take($per)->map(fn ($e) => [
                'ticket' => (int) $e->number, 'name' => $this->mask($names[$e->owner_ref] ?? 'Postal entrant'),
                'source' => in_array($e->source, ['postal', 'free'], true) ? $e->source : 'paid',
                'prizeName' => isset($unseen[(int) $e->entry_group_id]) ? null : $e->prize_name,
            ])->values(),
            // No total: players see % sold only, never a count of tickets.
            'hasMore' => $rows->count() > $per,
        ]);
    }

    /**
     * Every instant prize's winning ticket number, public from publish (owner's decision, 18 Nov 2026). Safe
     * because Verity hands out random unsold numbers at payment, never in order (it refuses sequential
     * numbering with instant wins), so knowing a number never helps anyone get it. A prize is won once
     * its ticket is sold. The seed that made the list is still revealed only when the competition ends.
     */
    public function winningNumbers(Request $r, string $slug): JsonResponse
    {
        $c = Competition::query()->published()->with('prizes')->where('slug', $slug)->firstOrFail();
        $v = $this->state()->verity($c);
        abort_unless($c->isInstant() && $v !== null, 404);
        $per = 100;
        $page = max(1, min(10000, (int) $r->query('page', 1)));
        $sold = fn ($j) => $j->on('verity_entries.competition_id', '=', 'verity_instant_tickets.competition_id')
            ->on('verity_entries.number', '=', 'verity_instant_tickets.ticket_number');
        $base = DB::table('verity_instant_tickets')->where('verity_instant_tickets.competition_id', $v->id)
            ->join('verity_instant_prizes', 'verity_instant_prizes.id', '=', 'verity_instant_tickets.instant_prize_id')
            ->leftJoin('verity_entries', $sold)
            ->leftJoin('verity_entry_groups', fn ($j) => $j->on('verity_entry_groups.id', '=', 'verity_entries.entry_group_id')->whereNull('verity_entry_groups.withdrawn_at'));
        $total = (clone $base)->count();
        $won = (clone $base)->whereNotNull('verity_entry_groups.id')->count();
        $q = clone $base;
        match ($r->query('show')) {
            'won' => $q->whereNotNull('verity_entry_groups.id'),
            'left' => $q->whereNull('verity_entry_groups.id'),
            default => null,
        };
        if (ctype_digit((string) $r->query('q'))) {
            $q->where('verity_instant_tickets.ticket_number', (int) $r->query('q'));
        }
        if (is_string($r->query('prize')) && $r->query('prize') !== '') {
            $q->where('verity_instant_prizes.name', mb_substr($r->query('prize'), 0, 191));
        }
        $matching = (clone $q)->count();
        $rows = $q->orderByDesc('verity_instant_prizes.value_pence')->orderBy('verity_instant_tickets.ticket_number')
            ->skip(($page - 1) * $per)->take($per + 1)
            ->get(['verity_instant_tickets.ticket_number', 'verity_instant_prizes.name', 'verity_instant_prizes.value_pence', 'verity_instant_prizes.meta',
                'verity_entry_groups.id as group_id', 'verity_entry_groups.owner_ref', 'verity_entry_groups.created_at as won_at']);
        $names = $this->names($rows->take($per)->pluck('owner_ref')->filter());
        $unseen = $this->unseenGroups($rows->take($per)->pluck('group_id'));

        return response()->json([
            'competition' => $this->present()->summary($c),
            'data' => $rows->take($per)->map(fn ($t) => [
                'ticket' => (int) $t->ticket_number, 'prizeName' => $t->name, 'valuePence' => (int) $t->value_pence,
                'type' => json_decode((string) $t->meta, true)['type'] ?? 'site_credit',
                'won' => $t->group_id !== null,
                'winnerName' => $t->group_id !== null && ! isset($unseen[(int) $t->group_id]) ? ($names[$t->owner_ref] ?? 'Postal entrant') : null,
                'wonAt' => $t->won_at ? Carbon::parse($t->won_at)->toIso8601ZuluString() : null,
            ])->values(),
            'total' => $total,
            'won' => $won,
            'matching' => $matching,
            'hasMore' => $rows->count() > $per,
        ]);
    }

    public function page(string $slug): JsonResponse
    {
        $p = Page::query()->findOrFail($slug);
        preg_match_all('/<h2[^>]*id="([^"]+)"[^>]*>(.*?)<\/h2>/s', $p->html, $m, PREG_SET_ORDER);

        return response()->json([
            'title' => $p->title, 'updatedAt' => $p->updated_at?->toIso8601ZuluString(), 'version' => $p->version, 'html' => $p->html,
            'headings' => array_map(fn ($h) => ['id' => $h[1], 'text' => html_entity_decode(strip_tags($h[2]))], $m),
        ]);
    }

    /** An order number as typed, in capitals when it is one of ours ("cp-3a9f…" → "CP-3A9F…"). */
    private static function orderNumber(?string $typed): ?string
    {
        $t = trim((string) $typed);

        return $t === '' ? null : (preg_match(ContactMessage::ORDER_NUMBER, strtoupper($t)) ? strtoupper($t) : $t);
    }

    /** SOW 2.21: a contact or complaint. Logged with a reference number, confirmed by email, handled in the admin. */
    public function contact(Request $r): JsonResponse
    {
        // The form's hidden "website" field is only ever filled in by bots: answer as if sent, save nothing.
        if (trim((string) $r->input('website')) !== '') {
            return response()->json(['reference' => null], 201);
        }
        $d = $r->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'kind' => ['sometimes', 'in:contact,complaint'],
            'topic' => ['required', 'string', 'max:60'],
            'orderNumber' => ['nullable', 'string', 'max:40'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
        ]);
        $msg = ContactMessage::query()->create([
            'name' => $d['name'], 'email' => $d['email'], 'kind' => $d['kind'] ?? 'contact', 'topic' => $d['topic'],
            'order_number' => self::orderNumber($d['orderNumber'] ?? null), 'message' => $d['message'],
            'user_id' => $r->user()?->id, 'ip' => $r->ip(),
        ]);
        app(Support::class)->received($msg);
        if ($to = config('app.contact_inbox')) {
            // Plain text, to our own inbox only; the visitor's words are never sent back to them.
            try {
                Mail::raw(ucfirst($msg->kind)." {$msg->reference}\nFrom: {$d['name']} <{$d['email']}>\nTopic: {$d['topic']}"
                    .($msg->order_number ? "\nOrder: {$msg->order_number}" : '')."\n\n{$d['message']}",
                    fn ($m) => $m->to($to)->subject(($msg->kind === 'complaint' ? 'Complaint ' : 'Website message ').$msg->reference)->replyTo($d['email']));
            } catch (\Throwable $e) {
                Log::warning('Contact message saved but not emailed', ['reference' => $msg->reference]); // it is in the admin
            }
        }

        return response()->json(['reference' => $msg->reference], 201);
    }

    /**
     * A win stays private until its player has watched the reveal game, or for an hour if they haven't:
     * a win the player hasn't seen yet isn't named in the winners feed, the winning numbers or the entry
     * list, so the website never spoils their game. Postal entries have no reveal and show at once.
     * Adds "and the entry group in $groupIdColumn is not an unseen paid win" to a query.
     */
    private function seenOnly(string $groupIdColumn): \Closure
    {
        return fn ($q) => $q->whereNotExists(fn ($s) => $s->selectRaw('1')->from('order_lines')
            ->join('verity_entry_groups as seen_g', 'seen_g.reference', '=', 'order_lines.entry_group_ref')
            ->whereColumn('seen_g.id', $groupIdColumn)->whereNull('order_lines.revealed_at')
            ->where('seen_g.created_at', '>', now()->subHour()));
    }

    /** Group ids among $ids that are paid wins their player hasn't seen yet (see seenOnly). @return array<int, true> */
    private function unseenGroups(Collection $ids): array
    {
        $ids = $ids->filter()->unique()->values();

        return $ids->isEmpty() ? [] : DB::table('order_lines')->join('verity_entry_groups', 'verity_entry_groups.reference', '=', 'order_lines.entry_group_ref')
            ->whereIn('verity_entry_groups.id', $ids)->whereNull('order_lines.revealed_at')->where('verity_entry_groups.created_at', '>', now()->subHour())
            ->pluck('verity_entry_groups.id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    /** "Liam O." for an account; "Postal entrant" otherwise. */
    private function publicName(string $ownerRef): string
    {
        return $this->names(collect([$ownerRef]))[$ownerRef] ?? 'Postal entrant';
    }

    /**
     * Public names for many owner refs in one query: "Liam O." for an open account. Postal entrants and
     * closed accounts are left out (callers show "Postal entrant").
     *
     * @return array<string, string>
     */
    private function names(Collection $ownerRefs): array
    {
        $ids = $ownerRefs->unique()->mapWithKeys(fn ($ref) => [$ref => Fulfilment::userIdFromOwner((string) $ref)])->filter();
        $users = $ids->isEmpty() ? collect() : User::query()->whereIn('id', $ids->values())->whereNull('closed_at')->get(['id', 'first_name', 'last_name', 'name_hidden'])->keyBy('id');

        return $ids->map(fn ($id) => $users->get($id)?->publicName())->filter()->all();
    }

    /** "L*** O." in entry lists. */
    private function mask(string $name): string
    {
        return in_array($name, ['Postal entrant', 'Anonymous'], true) ? $name : preg_replace('/^(\p{L})\p{L}*/u', '$1***', $name);
    }
}
