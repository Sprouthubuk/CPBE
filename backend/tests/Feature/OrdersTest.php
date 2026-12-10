<?php

namespace Tests\Feature;

use App\Exceptions\RefusedException;
use App\Models\LedgerEntry;
use App\Models\Membership;
use App\Models\Order;
use App\Models\PrizeClaim;
use App\Models\Setting;
use App\Notifications\OrderReceipt;
use App\Payments\GatewayAnswer;
use App\Payments\PaymentGateway;
use App\Services\Fulfilment;
use App\Services\Orders;
use App\Services\PlayCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Sprouthub\Verity\Facades\Verity;
use Sprouthub\Verity\Models\EntryGroup;
use Tests\TestCase;

class OrdersTest extends TestCase
{
    private function orders(): Orders
    {
        return app(Orders::class);
    }

    private function buy($user, $competition, int $qty, string $payWith = 'wallet', bool $useWallet = true, ?string $rid = null): array
    {
        return $this->orders()->checkout($user, [['competitionId' => $competition->id, 'quantity' => $qty]], $payWith, $useWallet, null, $rid ?? (string) Str::uuid());
    }

    public function test_a_wallet_order_is_paid_and_its_tickets_issued_by_verity_at_once(): void
    {
        $u = $this->player();
        $this->topUp($u, 1000);
        $c = $this->competition('draw');
        $r = $this->buy($u, $c, 10);

        $this->assertSame('play', $r['next']);
        $order = $r['order'];
        $this->assertSame('paid', $order->status);
        $this->assertSame(250, $order->wallet_pence);
        $this->assertSame(0, $order->card_pence);
        $line = $order->lines()->first();
        $this->assertCount(10, $line->tickets);
        $this->assertSame(10, EntryGroup::query()->where('host_ref', 'order:'.$order->id.':'.$line->id)->value('quantity'));
        $this->assertSame(750, $this->wallet()->total($u));
    }

    public function test_instant_prizes_are_won_and_credited_when_the_ticket_is_sold(): void
    {
        $u = $this->player();
        $this->topUp($u, 1000);
        // Every ticket wins: 100 tickets, 100 prizes of 50p.
        $c = $this->competition('instant', ['max_tickets' => 100, 'max_per_person' => 100], [['50p Credit', 50, 100, 'site_credit']]);
        $r = $this->buy($u, $c, 4);

        $this->assertSame('paid', $r['order']->status);
        $b = $this->wallet()->balances($u);
        $this->assertSame(200, $b['winnings']);
        $this->assertSame(900, $b['deposit']);
        // Repeating the play pays nothing twice.
        app(Fulfilment::class)->playAll($r['order']->lines()->value('entry_group_ref'));
        $this->assertSame(200, $this->wallet()->balances($u)['winnings']);
    }

    public function test_a_physical_instant_prize_becomes_a_claim_not_money(): void
    {
        $u = $this->player();
        $this->topUp($u, 1000);
        $c = $this->competition('instant', ['max_tickets' => 10, 'max_per_person' => 10], [['Air Fryer', 8000, 10, 'physical']]);
        $this->buy($u, $c, 2);
        $this->assertSame(0, $this->wallet()->balances($u)['winnings']);
        $this->assertSame(2, PrizeClaim::query()->where('user_id', $u->id)->where('kind', 'instant')->count());
    }

    public function test_a_card_order_waits_for_the_gateway_then_confirms_only_on_a_matching_answer(): void
    {
        $u = $this->player();
        $this->topUp($u, 100);
        $c = $this->competition('draw');
        $r = $this->buy($u, $c, 20, 'card', true); // £5: £1 wallet + £4 card

        $this->assertSame('redirect', $r['next']);
        $order = $r['order'];
        $this->assertSame('pending_payment', $order->status);
        $this->assertSame(400, $order->card_pence);
        $this->assertSame(100, $order->wallet_pence);
        $this->assertStringContainsString('/fake-pay/', $r['redirectUrl']);
        $this->assertSame(0, $this->wallet()->total($u), 'the wallet part is taken at checkout');

        // Still pending at the gateway: nothing changes, even if the player says they left.
        $this->assertSame('pending_payment', $this->orders()->syncWithGateway($order)->status);

        $this->gateway()->settle($order->gateway_ref, 'paid');
        $order = $this->orders()->syncWithGateway($order);
        $this->assertSame('paid', $order->status);
        $this->assertSame('debit', $order->card_type);
        $this->assertCount(20, $order->lines()->first()->tickets);
    }

    public function test_an_answer_for_a_different_amount_never_confirms(): void
    {
        $u = $this->player();
        $c = $this->competition('draw');
        $order = $this->buy($u, $c, 20, 'card', false)['order'];
        $this->gateway()->settle($order->gateway_ref, 'paid', 'debit', 100);
        $this->assertSame('pending_payment', $this->orders()->syncWithGateway($order)->status);
        $this->assertNull($order->refresh()->paid_at);
        $this->assertSame(0, EntryGroup::query()->count());
    }

    public function test_a_payment_taken_for_a_different_amount_is_flagged_and_never_closed_by_the_sweep(): void
    {
        $u = $this->player();
        $this->topUp($u, 100);
        $c = $this->competition('draw');
        $order = $this->buy($u, $c, 20, 'card', true)['order'];
        $this->gateway()->settle($order->gateway_ref, 'paid', 'debit', 100);
        $order = $this->orders()->syncWithGateway($order);
        $this->assertTrue($order->needs_attention, 'Cashflows took money it does not match: a person checks it');
        $this->assertStringContainsString('Cashflows says paid', $order->attention_reason);

        // Long past the hold: the sweep must not close it and hand the wallet part back as if nothing was taken.
        Carbon::setTestNow(now()->addHour());
        $this->artisan('orders:sweep')->assertSuccessful();
        $order->refresh();
        $this->assertSame('pending_payment', $order->status);
        $this->assertSame(0, $this->wallet()->total($u));
        Carbon::setTestNow();
    }

    public function test_a_renewal_paid_for_a_different_amount_is_flagged_not_failed(): void
    {
        $u = $this->player();
        $c = $this->competition('draw');
        $order = $this->buy($u, $c, 20, 'card', false)['order'];
        $answer = new GatewayAnswer('FAKE-R1', $order->number, 1, 'GBP', 'paid', 'debit');
        $gateway = new class($answer) implements PaymentGateway
        {
            public function __construct(private GatewayAnswer $a) {}

            public function createPaymentJob(Order $order, string $email, array $returnUrls, ?int $recurringDays = null, bool $debitOnly = false): array
            {
                return [];
            }

            public function chargeRecurring(string $parentReference, Order $order, int $recurringDays): ?GatewayAnswer
            {
                return $this->a;
            }

            public function lookup(string $jobReference): ?GatewayAnswer
            {
                return null;
            }
        };
        $this->app->instance(PaymentGateway::class, $gateway);
        $m = (new Membership)->forceFill(['gateway_parent_ref' => 'FAKE-PARENT']);
        $this->assertNull(app(Orders::class)->chargeRenewal($m, $order));
        $order->refresh();
        $this->assertTrue($order->needs_attention);
        $this->assertNotContains($order->status, Order::CLOSED);
    }

    public function test_a_failed_card_payment_closes_the_order_and_gives_the_wallet_part_back(): void
    {
        $u = $this->player();
        $this->topUp($u, 100, 'winnings');
        $c = $this->competition('draw');
        $order = $this->buy($u, $c, 20, 'card', true)['order'];
        $this->gateway()->settle($order->gateway_ref, 'failed');
        $order = $this->orders()->syncWithGateway($order, 'failed');
        $this->assertSame('failed', $order->status);
        $this->assertSame(['deposit' => 0, 'bonus' => 0, 'winnings' => 100], $this->wallet()->balances($u));
    }

    public function test_coming_back_cancelled_closes_only_once_the_gateway_agrees_it_is_not_paid(): void
    {
        $u = $this->player();
        $c = $this->competition('draw');
        $order = $this->buy($u, $c, 20, 'card', false)['order'];
        // Gateway still says pending, player came back via "cancelled": closed as cancelled.
        $this->assertSame('cancelled', $this->orders()->syncWithGateway($order, 'cancelled')->status);
    }

    public function test_a_late_payment_on_a_closed_order_is_still_confirmed_and_flagged(): void
    {
        $u = $this->player();
        $this->topUp($u, 100);
        $c = $this->competition('draw');
        $order = $this->buy($u, $c, 20, 'card', true)['order'];
        $this->orders()->closeUnpaid($order, 'expired');
        $this->assertSame(100, $this->wallet()->total($u));

        $this->gateway()->settle($order->gateway_ref, 'paid');
        $order = $this->orders()->syncWithGateway($order->refresh());
        $this->assertSame('paid', $order->status);
        $this->assertTrue($order->needs_attention);
        $this->assertSame(0, $this->wallet()->total($u), 'the wallet part is taken again');
        $this->assertCount(20, $order->lines()->first()->tickets);
    }

    public function test_a_paid_order_verity_refuses_is_flagged_never_refunded(): void
    {
        $u = $this->player();
        $other = $this->player();
        $this->topUp($other, 100);
        $c = $this->competition('draw', ['closes_at' => now()->addMinutes(30)]);
        $this->buy($other, $c, 1);
        $pending = $this->buy($u, $c, 20, 'card', false)['order'];
        // The card payment only lands after the competition has closed and been frozen.
        Carbon::setTestNow(now()->addMinutes(31));
        Verity::close($c->verity_ref);
        $this->gateway()->settle($pending->gateway_ref, 'paid');
        $order = $this->orders()->syncWithGateway($pending);

        $this->assertSame('paid', $order->status);
        $this->assertTrue($order->needs_attention);
        $this->assertNull($order->lines()->first()->tickets);
        $this->assertSame(0, $this->wallet()->total($u), 'no automatic refund');
        $this->assertSame('attention', $this->buy($u, $c, 1, 'wallet', true, $pending->request_id)['next']);
    }

    public function test_the_same_request_id_returns_the_same_order(): void
    {
        $u = $this->player();
        $this->topUp($u, 1000);
        $c = $this->competition('draw');
        $a = $this->buy($u, $c, 4, rid: 'same-request');
        $b = $this->buy($u, $c, 4, rid: 'same-request');
        $this->assertSame($a['order']->id, $b['order']->id);
        $this->assertSame(900, $this->wallet()->total($u));
        $this->assertSame(1, Order::query()->count());
    }

    /**
     * Bug (overnight review): a double tap sends the same request twice at once. Both passed the "already made?"
     * check before either was saved, so the second hit the unique index and the player saw a server error. Now
     * the second, waiting on the wallet lock, finds the first and answers with it.
     */
    public function test_the_same_request_arriving_twice_at_once_answers_with_one_order(): void
    {
        $u = $this->player();
        $this->topUp($u, 1000);
        $c = $this->competition('draw');
        $other = null;
        // Stand-in for the other request: it saves its order just after this one checked, before this one saves.
        $done = false;
        // Stand-in for the other request: it saves its order just after this one has looked for it and found none.
        DB::listen(function ($q) use (&$other, &$done, $u) {
            if (! $done && str_contains($q->sql, 'request_id') && str_starts_with(strtolower($q->sql), 'select') && in_array('double-tap', $q->bindings, true)) {
                $done = true;
                $other = Order::query()->forceCreate(['number' => Order::newNumber('CP'), 'user_id' => $u->id, 'order_type' => 'tickets',
                    'status' => 'pending_payment', 'total_pence' => 100, 'card_pence' => 100, 'request_id' => 'double-tap', 'gateway_url' => 'https://pay.example/x']);
            }
        });
        $r = $this->buy($u, $c, 4, rid: 'double-tap');
        $this->assertSame($other->id, $r['order']->id);
        $this->assertSame(1, Order::query()->where('request_id', 'double-tap')->count());
        $this->assertSame(1000, $this->wallet()->total($u), 'nothing taken for the duplicate');
    }

    /**
     * Overnight review: a card payment opened before the player self-excluded (or took a break) and finished after
     * it. The money is taken by then, so the order is confirmed, but a person is told to look at it (Code 1.6).
     */
    public function test_a_card_payment_finished_after_self_exclusion_is_flagged_for_a_person(): void
    {
        $u = $this->player();
        $c = $this->competition('draw', ['price_pence' => 100]);
        $o = $this->buy($u, $c, 5, 'card', false)['order'];
        $this->actingAs($u)->postJson('/api/me/self-exclude', ['months' => 6])->assertOk();
        $this->gateway()->settle($o->gateway_ref, 'paid');
        $o = $this->orders()->syncWithGateway($o->refresh());
        $this->assertSame('paid', $o->status);
        $this->assertTrue((bool) $o->needs_attention);
        $this->assertStringContainsString('self-excluded', (string) $o->attention_reason);
        // That note is for staff: the player's order page only says "we're sorting it" when tickets are really missing.
        $this->assertFalse($this->actingAs($u)->getJson('/api/orders/'.$o->number)->assertOk()->json('needsAttention'));
        $o->lines()->update(['entry_group_ref' => null, 'tickets' => null]);
        $this->assertTrue($this->actingAs($u)->getJson('/api/orders/'.$o->number)->assertOk()->json('needsAttention'));
    }

    /**
     * Overnight review: the ledger's reason holds 120 characters, and an instant win's line is "Instant win · " plus the
     * prize name (up to 120). On MySQL a long prize name failed the whole payment. Reasons now keep their start.
     */
    public function test_a_long_prize_name_never_fails_a_payment(): void
    {
        $long = str_repeat('Brand New Premium Gaming Bundle With Extras ', 3); // 132 characters
        $entry = $this->wallet()->credit($this->player(), 'winnings', 500, 'Instant win · '.mb_substr($long, 0, 120), 'test:long-reason');
        $this->assertSame(120, mb_strlen($entry->reason));
        $this->assertStringStartsWith('Instant win · Brand New', $entry->reason);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function refusals(): iterable
    {
        yield 'under 18' => [['date_of_birth' => now()->subYears(17)->toDateString()], 'under_18'];
        yield 'no date of birth' => [['date_of_birth' => null], 'no_date_of_birth'];
        yield 'unverified email' => [['email_verified_at' => null], 'email_unverified'];
        yield 'self-excluded' => [['self_excluded_until' => now()->addMonth()], 'self_excluded'];
        yield 'on a break' => [['cool_off_until' => now()->addDay()], 'cool_off'];
        yield 'staff' => [['is_staff' => true], 'staff'];
        yield 'admin' => [['is_admin' => true], 'staff'];
        yield 'on hold' => [['on_hold_at' => now()], 'on_hold'];
        yield 'closed account' => [['closed_at' => now()], 'closed'];
    }

    #[DataProvider('refusals')]
    public function test_the_play_check_refuses_before_anything_is_taken(array $attrs, string $reason): void
    {
        $u = $this->player();
        $u->forceFill($attrs)->save();
        $this->topUp($u, 1000);
        $c = $this->competition('draw');
        try {
            $this->buy($u->refresh(), $c, 4);
            $this->fail('Checkout was allowed');
        } catch (RefusedException $e) {
            $this->assertSame(PlayCheck::MESSAGES[$reason], $e->getMessage());
            $this->assertSame($reason, $e->reason);
        }
        $this->assertSame(1000, $this->wallet()->total($u));
        $this->assertSame(0, Order::query()->count());
        $this->assertSame($reason, app(PlayCheck::class)->block($u->refresh()));
    }

    public function test_sales_switch_off_refuses_every_order(): void
    {
        Setting::put('sales_open', '0');
        $u = $this->player();
        $this->topUp($u, 1000);
        $c = $this->competition('draw');
        $this->expectExceptionMessage('Entries open soon.');
        $this->buy($u, $c, 4);
    }

    public function test_card_payments_under_the_minimum_are_refused(): void
    {
        $u = $this->player();
        $this->topUp($u, 450);
        $c = $this->competition('draw');
        $this->expectExceptionMessage('Card payments start at £1.00.');
        $this->buy($u, $c, 20, 'card', true); // £5 - £4.50 wallet = 50p card
    }

    public function test_a_weekly_deposit_limit_counts_card_payments_in_progress(): void
    {
        $u = $this->player();
        $u->limits()->create(['weekly_deposit_pence' => 1000]);
        $c = $this->competition('draw');
        $this->buy($u, $c, 24, 'card', false); // £6 pending
        $this->expectExceptionMessage('weekly deposit limit');
        $this->buy($u->refresh(), $c, 20, 'card', false); // £5 more would be £11
    }

    public function test_the_codes_monthly_credit_card_limit_replaces_the_old_no_limit_rule(): void
    {
        // Amendment 11 (the Voluntary Code) replaces the base build's "no £250 cap" rule: the second £200
        // on a credit card in a month is sent to a debit-only payment page, and a credit card used anyway is flagged.
        $u = $this->player();
        $c = $this->competition('draw', ['price_pence' => 1000, 'max_per_person' => 100]);
        foreach ([[20, false], [20, true]] as [$qty, $flagged]) {
            $o = $this->buy($u->refresh(), $c, $qty, 'card', false)['order']; // £200 each
            $this->gateway()->settle($o->gateway_ref, 'paid', 'credit');
            $this->orders()->syncWithGateway($o);
            $this->assertSame('paid', $o->refresh()->status);
            $this->assertSame($flagged, (bool) $o->needs_attention);
        }
    }

    public function test_a_deposit_credits_the_deposit_balance_only_after_the_gateway_says_paid(): void
    {
        $u = $this->player();
        $o = $this->orders()->deposit($u, 2000);
        $this->assertSame(0, $this->wallet()->total($u));
        $this->gateway()->settle($o->gateway_ref, 'paid');
        $this->orders()->syncWithGateway($o);
        $this->orders()->syncWithGateway($o->refresh());
        $this->assertSame(['deposit' => 2000, 'bonus' => 0, 'winnings' => 0], $this->wallet()->balances($u));
    }

    public function test_deposits_below_the_minimum_are_refused(): void
    {
        $this->expectExceptionMessage('The minimum top up is £5.00.');
        $this->orders()->deposit($this->player(), 499);
    }

    public function test_a_top_up_never_adds_a_welcome_bonus(): void
    {
        // The double-your-deposit bonus was removed for the new site: a top up pays in exactly what was paid.
        Setting::put('signup_bonus_enabled', '1'); // an old setting left behind changes nothing
        $u = $this->player();
        $o = $this->orders()->deposit($u, 2000);
        $this->gateway()->settle($o->gateway_ref, 'paid');
        $this->orders()->syncWithGateway($o);
        $this->assertSame(['deposit' => 2000, 'bonus' => 0, 'winnings' => 0], $this->wallet()->balances($u));
        $this->assertSame(0, LedgerEntry::query()->where('reason', 'Welcome bonus')->count());
    }

    public function test_card_payments_in_progress_hold_their_tickets(): void
    {
        $a = $this->player();
        $b = $this->player();
        $this->topUp($b, 1000);
        $c = $this->competition('draw', ['max_tickets' => 10, 'max_per_person' => 10]);
        $this->buy($a, $c, 8, 'card', false); // £2 by card, not paid yet
        $this->expectExceptionMessage('Not that many tickets are left');
        $this->buy($b, $c, 3);
    }

    public function test_a_players_own_pending_payment_counts_towards_their_limit(): void
    {
        $u = $this->player();
        $c = $this->competition('draw', ['max_per_person' => 10]);
        $this->buy($u, $c, 8, 'card', false);
        $this->expectExceptionMessage('Not that many tickets are left');
        $this->buy($u->refresh(), $c, 4, 'card', false);
    }

    public function test_a_paid_order_gets_one_receipt_email(): void
    {
        Notification::fake();
        $u = $this->player();
        $this->topUp($u, 1000);
        $c = $this->competition('draw');
        $o = $this->buy($u, $c, 4)['order'];
        Notification::assertSentToTimes($u, OrderReceipt::class, 1);
        $mail = (new OrderReceipt($o))->toMail($u);
        $this->assertStringContainsString($o->number, $mail->subject);
        $this->assertStringContainsString('>#', (string) $mail->render(), 'the ticket numbers are in the email');
        // Asking the gateway again doesn't send another.
        app(Orders::class)->syncWithGateway($o);
        Notification::assertSentToTimes($u, OrderReceipt::class, 1);
    }
}
