<?php

namespace Tests\Feature;

use App\Exceptions\RefusedException;
use App\Models\Competition;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Sprouthub\Verity\Models\EntryGroup;
use Tests\TestCase;

/**
 * Randomised money checks: hundreds of mixed top ups, wallet and card orders (paid, failed, cancelled, left pending,
 * paid for the wrong amount, paid after closing), repeats, closes and refunds, from a fixed seed so a failure can be
 * replayed. After every step the books must still add up.
 */
class RandomisedMoneyTest extends TestCase
{
    private Orders $orders;

    /** @var User[] */
    private array $players = [];

    /** @var Competition[] */
    private array $comps = [];

    private User $staff;

    /** MONEY_SEEDS=1,2,3 MONEY_STEPS=1000 runs a longer sweep by hand. */
    public static function seeds(): array
    {
        if ($list = getenv('MONEY_SEEDS')) {
            return collect(explode(',', $list))->mapWithKeys(fn ($s) => ["seed {$s}" => [(int) $s]])->all();
        }

        return ['seed 11' => [11], 'seed 2026' => [2026], 'seed 90210' => [90210]];
    }

    #[DataProvider('seeds')]
    public function test_the_books_always_add_up(int $seed): void
    {
        mt_srand($seed);
        $this->orders = app(Orders::class);
        $this->staff = $this->admin();
        for ($i = 0; $i < 4; $i++) {
            $this->players[] = $this->player(['limits_prompted_at' => now()]);
        }
        $this->comps = [
            $this->competition('draw', ['price_pence' => 25, 'max_tickets' => 400]),
            $this->competition('draw', ['price_pence' => 99, 'max_tickets' => 150]),
            $this->competition('instant', ['price_pence' => 50, 'max_tickets' => 300], [['£1 Credit', 100, 40, 'site_credit'], ['£5 Cash', 500, 10, 'cash']]),
        ];

        $steps = (int) (getenv('MONEY_STEPS') ?: 120);
        for ($step = 0; $step < $steps; $step++) {
            $this->randomStep($step);
            $this->assertBooksAddUp("seed {$seed}, step {$step}");
        }
    }

    private function pick(array $from): mixed
    {
        return $from[mt_rand(0, count($from) - 1)];
    }

    private function randomStep(int $step): void
    {
        $u = $this->pick($this->players);
        $roll = mt_rand(1, 100);
        try {
            if ($roll <= 12) {
                $this->topUp($u, mt_rand(1, 40) * 25, $this->pick(['deposit', 'deposit', 'winnings', 'bonus']));
            } elseif ($roll <= 22) {
                $o = $this->orders->deposit($u, mt_rand(5, 40) * 100);
                $this->finishCard($o);
            } elseif ($roll <= 70) {
                $c = $this->pick($this->comps);
                $lines = [['competitionId' => $c->id, 'quantity' => mt_rand(1, 12)]];
                if (mt_rand(0, 3) === 0) {
                    $other = $this->pick($this->comps);
                    if ($other->id !== $c->id) {
                        $lines[] = ['competitionId' => $other->id, 'quantity' => mt_rand(1, 6)];
                    }
                }
                $payWith = mt_rand(0, 2) === 0 ? 'wallet' : 'card';
                $rid = (string) Str::uuid();
                $r = $this->orders->checkout($u, $lines, $payWith, (bool) mt_rand(0, 1), null, $rid);
                // A double tap: the same request again answers with the same order and takes nothing more.
                if (mt_rand(0, 4) === 0) {
                    $again = $this->orders->checkout($u, $lines, $payWith, true, null, $rid);
                    $this->assertSame($r['order']->id, $again['order']->id);
                }
                if ($r['order']->status !== 'paid') {
                    $this->finishCard($r['order']);
                }
            } elseif ($roll <= 82) {
                $pending = Order::query()->whereIn('status', ['created', 'pending_payment'])->inRandomOrder()->first();
                if ($pending) {
                    $this->orders->closeUnpaid($pending, $this->pick(['expired', 'cancelled', 'failed']));
                    // Sometimes the card went through after all.
                    if ($pending->gateway_ref && mt_rand(0, 2) === 0) {
                        $this->gateway()->settle($pending->gateway_ref, 'paid');
                        $this->orders->syncWithGateway($pending->refresh());
                    }
                }
            } elseif ($roll <= 92) {
                $paid = Order::query()->where('status', 'paid')->inRandomOrder()->first();
                if ($paid) {
                    $this->orders->recordRefund($paid, $this->staff, 'Randomised check '.$step, $this->pick(['refund', 'refund', 'chargeback']));
                }
            } else {
                // Repeat a gateway answer for an order already settled: nothing may happen twice.
                $any = Order::query()->whereNotNull('gateway_ref')->inRandomOrder()->first();
                if ($any) {
                    $this->orders->syncWithGateway($any);
                }
            }
        } catch (RefusedException) {
            // Limits, sold out, minimum card amount, a refund of something not refundable: refused before anything moved.
        }
    }

    /** What the card does: paid, paid for the wrong amount, failed, cancelled on the way back, or nothing yet. */
    private function finishCard(Order $o): void
    {
        if (! $o->gateway_ref) {
            return;
        }
        $what = mt_rand(1, 10);
        if ($what <= 5) {
            $this->gateway()->settle($o->gateway_ref, 'paid', mt_rand(0, 4) === 0 ? 'credit' : 'debit');
            $this->orders->syncWithGateway($o);
        } elseif ($what === 6) {
            $this->gateway()->settle($o->gateway_ref, 'paid', 'debit', (int) $o->card_pence + 1);
            $this->orders->syncWithGateway($o);
        } elseif ($what === 7) {
            $this->gateway()->settle($o->gateway_ref, 'failed');
            $this->orders->syncWithGateway($o, 'failed');
        } elseif ($what === 8) {
            $this->orders->syncWithGateway($o, 'cancelled');
        }
        // 9, 10: the player never comes back; the order waits.
    }

    private function assertBooksAddUp(string $at): void
    {
        foreach ($this->players as $u) {
            foreach ($this->wallet()->balances($u) as $bucket => $pence) {
                $this->assertGreaterThanOrEqual(0, $pence, "{$at}: {$bucket} balance below zero for player {$u->id}");
            }
        }

        foreach (Order::query()->with('lines')->get() as $o) {
            $where = "{$at}, order {$o->number} ({$o->status})";
            $held = $this->wallet()->heldByOrder($o);
            $credits = fn (string $like) => (int) LedgerEntry::query()->where('order_id', $o->id)->where('direction', 'credit')
                ->where('reference', 'like', $like)->sum('amount_pence');

            if ($o->order_type === 'deposit') {
                $this->assertSame(0, (int) $o->wallet_pence, "{$where}: a top up never spends the wallet");
                $credited = (int) LedgerEntry::query()->where('order_id', $o->id)->where('direction', 'credit')->where('bucket', 'deposit')->sum('amount_pence');
                if (in_array($o->status, ['paid', 'refunded'], true) && $o->needs_attention) {
                    // Flagged (a credit card, say): credited once or not at all, for a person to sort out.
                    $this->assertContains($credited, [0, (int) $o->total_pence], "{$where}: a flagged top up is never credited twice");
                } elseif (in_array($o->status, ['paid', 'refunded'], true)) {
                    $this->assertSame((int) $o->total_pence, $credited, "{$where}: a paid top up is credited exactly once");
                } else {
                    $this->assertSame(0, $credited, "{$where}: an unpaid top up credits nothing");
                }

                continue;
            }

            $this->assertSame((int) $o->total_pence, (int) $o->card_pence + (int) $o->wallet_pence, "{$where}: total = card + wallet");
            $this->assertSame((int) $o->wallet_pence, (int) $o->paid_deposit_pence + (int) $o->paid_bonus_pence + (int) $o->paid_winnings_pence, "{$where}: wallet part = its buckets");
            $this->assertLessThanOrEqual(intdiv((int) $o->total_pence, 2), (int) $o->paid_bonus_pence, "{$where}: bonus pays at most half");

            $tickets = $o->lines->sum(fn ($l) => count($l->tickets ?? []));
            $wanted = $o->lines->sum('quantity');
            if ($o->status === 'paid' || $o->status === 'refunded') {
                if (! $o->needs_attention) {
                    $this->assertSame($wanted, $tickets, "{$where}: a paid order has all its tickets");
                    $this->assertSame(['deposit' => (int) $o->paid_deposit_pence, 'bonus' => (int) $o->paid_bonus_pence, 'winnings' => (int) $o->paid_winnings_pence],
                        $held, "{$where}: a paid order holds exactly its wallet part");
                }
                $refunded = $credits("order:{$o->id}:refund:%");
                if ($o->status === 'refunded' && $o->refund_kind === 'refund') {
                    $this->assertSame(array_sum($held), $refunded, "{$where}: a refund gives back exactly what the order held");
                } else {
                    $this->assertSame(0, $refunded, "{$where}: nothing paid back without a refund");
                }
            } else {
                $this->assertSame(0, $tickets, "{$where}: an unpaid order has no tickets");
                $this->assertSame(0, EntryGroup::query()->where('host_ref', 'like', "order:{$o->id}:%")->count(), "{$where}: an unpaid order has no Verity entry");
                if (in_array($o->status, ['failed', 'cancelled', 'expired'], true)) {
                    $this->assertSame(0, array_sum($held), "{$where}: a closed order holds nothing from the wallet");
                }
            }
        }

        foreach ($this->comps as $c) {
            // A refunded order's tickets are withdrawn from an open draw (Verity's own withdrawal), and their numbers can
            // be sold again: only paid orders hold their numbers (and only paid orders show in My Tickets).
            $numbers = Order::query()->where('status', 'paid')->with(['lines' => fn ($q) => $q->where('competition_id', $c->id)])->get()
                ->flatMap(fn ($o) => $o->lines->flatMap(fn ($l) => $l->tickets ?? []))->all();
            $this->assertSame(count($numbers), count(array_unique($numbers)), "{$at}: a ticket number is never given twice in {$c->title}");
            $this->assertLessThanOrEqual((int) $c->max_tickets, count($numbers), "{$at}: never more tickets than the cap in {$c->title}");
        }
    }
}
