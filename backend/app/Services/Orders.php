<?php

namespace App\Services;

use App\Exceptions\RefusedException;
use App\Models\AdminAction;
use App\Models\Competition;
use App\Models\Membership;
use App\Models\MembershipTier;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\VaultCase;
use App\Notifications\OrderReceipt;
use App\Payments\PaymentGateway;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Sprouthub\Verity\Engine\VerityException;
use Sprouthub\Verity\Facades\Verity;

/**
 * An order's whole life: checkout, deposits, confirmation after asking the gateway, closing
 * unpaid orders. Card payments are only ever confirmed by asking the gateway about the job
 * reference stored on the order at checkout.
 */
final class Orders
{
    public function __construct(
        private Pricing $pricing,
        private Wallet $wallet,
        private PlayCheck $check,
        private Fulfilment $fulfilment,
        private PaymentGateway $gateway,
    ) {}

    /**
     * @param  array<int, array{competitionId:string, quantity:int}>  $lines
     * @return array{order: Order, next: string, redirectUrl: ?string}
     */
    public function checkout(User $user, array $lines, string $payWith, bool $useWallet, ?string $promoCode, string $requestId): array
    {
        if ($existing = Order::query()->where('user_id', $user->id)->where('request_id', $requestId)->first()) {
            return $this->result($existing);
        }

        // Who may play is checked first, so a blocked player is told why (403), not that the basket has a problem.
        $this->check->assertAllowed($user);
        self::assertLimitsOffered($user);

        try {
            $order = $this->checkoutInTransaction($user, $lines, $payWith, $useWallet, $promoCode, $requestId);
        } catch (UniqueConstraintViolationException $e) {
            // The same request twice at once (a double tap): the other one saved first. Answer with its order;
            // everything this one did was rolled back.
            $existing = Order::query()->where('user_id', $user->id)->where('request_id', $requestId)->first();
            if (! $existing) {
                throw $e;
            }

            return $this->result($existing);
        }
        if ($order->status === 'created') {
            $this->openPaymentPage($order, $user);
        }

        return $this->result($order->refresh());
    }

    private function checkoutInTransaction(User $user, array $lines, string $payWith, bool $useWallet, ?string $promoCode, string $requestId): Order
    {
        return DB::transaction(function () use ($user, $lines, $payWith, $useWallet, $promoCode, $requestId) {
            $this->wallet->lock($user->id);
            // One buyer at a time per competition, so two orders can't both take the last tickets.
            Competition::query()->whereIn('id', collect($lines)->pluck('competitionId')->unique()->sort()->values())->orderBy('id')->lockForUpdate()->get(['id']);
            // And one at a time per promo code, so two players can't both take its last use.
            if ($promoCode !== null && trim($promoCode) !== '') {
                PromoCode::query()->where('code', strtoupper(trim($promoCode)))->lockForUpdate()->value('id');
            }
            $user->refresh();
            $priced = $this->pricing->price($lines, $user, $promoCode);
            $lineProblem = collect($priced['lines'])->firstWhere('problem', '!=', null);
            if ($priced['problems'] || $lineProblem) {
                $message = $priced['problems'][0] ?? $lineProblem['title'].': '.$lineProblem['problem'];
                throw new RefusedException($message, 'basket_problem');
            }
            $total = $priced['totalPence'];
            if ($total < 1) {
                throw new RefusedException('Nothing to pay for.', 'basket_problem');
            }
            $answers = $this->skillAnswers($lines, $priced['competitions']);
            // SOW 2.18: which conversion tool put each competition in the basket.
            $via = [];
            foreach ($lines as $l) {
                if (in_array($l['via'] ?? null, Conversion::VIA, true)) {
                    $via[(string) $l['competitionId']] = $l['via'];
                }
            }
            if ($payWith === 'wallet') {
                if (! $priced['walletCovers']) {
                    throw new RefusedException("Your wallet doesn't cover this order.", 'not_enough_wallet');
                }
                $walletPart = $total;
            } else {
                $walletPart = $useWallet ? min($priced['walletCanPayPence'], $total) : 0;
            }
            $cardPart = $total - $walletPart;
            if ($cardPart > 0 && $cardPart < Settings::minCard()) {
                throw new RefusedException('Card payments start at £'.number_format(Settings::minCard() / 100, 2).'.', 'card_minimum');
            }
            $this->check->assertAllowed($user, $cardPart);

            $order = Order::query()->create([
                'number' => Order::newNumber('CP'), 'user_id' => $user->id, 'order_type' => 'tickets', 'status' => 'created',
                'total_pence' => $total, 'card_pence' => $cardPart, 'promo_code' => $priced['promo']['code'] ?? null,
                'discount_pence' => $priced['promo']['discountPence'] ?? 0, 'request_id' => $requestId,
            ]);
            foreach ($priced['lines'] as $l) {
                $order->lines()->create(['competition_id' => $l['competitionId'], 'quantity' => $l['quantity'], 'unit_pence' => $l['unitPence'], 'line_pence' => $l['linePence'],
                    'bundle_tier_id' => $l['bundleId'], 'bundle_label' => $l['bundleLabel'], 'paid_quantity' => $l['paidQuantity'], 'free_quantity' => $l['freeQuantity'],
                    'bonus_quantity' => $l['bonusQuantity'], 'source' => $l['source'], 'vault_case_id' => $l['vaultCaseId'], 'price_rule_id' => $l['priceRuleId'] ?? null,
                    'skill_answer' => $answers[$l['competitionId']] ?? null, 'via' => $via[$l['competitionId']] ?? null]);
                if ($l['vaultCaseId']) {
                    VaultCase::query()->whereKey($l['vaultCaseId'])->update(['status' => 'ordered', 'order_id' => $order->id]);
                }
            }
            $this->wallet->spendForOrder($order, $walletPart, $total);
            if ($cardPart === 0) {
                $this->markPaid($order, null);
            }

            return $order;
        });
    }

    /**
     * SOW 2.2: every paid entry into a competition with a skill question needs the right answer. Refuses the
     * whole order before anything is taken. Returns competition id => the answer given, to keep on the line.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  Collection<string, Competition>  $competitions
     * @return array<string, int>
     */
    private function skillAnswers(array $lines, $competitions): array
    {
        $given = [];
        foreach ($lines as $l) {
            if (array_key_exists('skillAnswer', $l) && $l['skillAnswer'] !== null) {
                $given[(string) $l['competitionId']] = (int) $l['skillAnswer'];
            }
        }
        foreach ($competitions as $c) {
            if (! $c->hasSkillQuestion()) {
                continue;
            }
            if (! array_key_exists($c->id, $given)) {
                throw new RefusedException("Answer the question for {$c->title} to enter.", 'skill_answer_missing');
            }
            if (! $c->skillAnswerIsRight($given[$c->id])) {
                throw new RefusedException("That answer for {$c->title} isn't right. Please try again.", 'skill_answer_wrong');
            }
        }

        return $given;
    }

    /**
     * Free tickets (a referral voucher): a £0 order paid at once, so the tickets are issued by Verity in
     * the same way as any other order and the player sees them in My Tickets.
     */
    public function issueFree(User $user, Competition $c, int $tickets, string $source): Order
    {
        $order = Order::query()->create([
            'number' => Order::newNumber('CP'), 'user_id' => $user->id, 'order_type' => 'tickets', 'status' => 'created',
            'total_pence' => 0, 'card_pence' => 0, 'request_id' => $source.'-'.bin2hex(random_bytes(8)),
        ]);
        $order->lines()->create(['competition_id' => $c->id, 'quantity' => $tickets, 'unit_pence' => $c->price_pence, 'line_pence' => 0,
            'paid_quantity' => 0, 'free_quantity' => $tickets, 'source' => $source]);
        $this->markPaid($order, null);

        return $order->refresh();
    }

    /**
     * A membership payment (SOW 2.12): $payWith wallet (cash and winnings, never bonus credit), card (the payment
     * page; a first payment is the parent of later renewals) or stored (charged next with chargeRenewal()).
     */
    public function membershipPayment(User $user, Membership $m, MembershipTier $tier, int $pence, string $kind, string $payWith): Order
    {
        self::assertLimitsOffered($user);
        $order = DB::transaction(function () use ($user, $m, $tier, $pence, $kind, $payWith) {
            $this->wallet->lock($user->id);
            $this->check->assertAllowed($user->refresh(), $payWith === 'wallet' ? 0 : $pence, true);
            $order = Order::query()->create([
                'number' => Order::newNumber('CM'), 'user_id' => $user->id, 'order_type' => 'membership', 'status' => 'created',
                'total_pence' => $pence, 'card_pence' => $payWith === 'wallet' ? 0 : $pence,
                'membership_id' => $m->id, 'membership_kind' => $kind, 'membership_tier_id' => $tier->id,
            ]);
            if ($payWith === 'wallet') {
                $this->wallet->spendForOrder($order, $pence, 0, 'membership'); // basket 0: no bonus credit
                $this->markPaid($order, null);
            }

            return $order;
        });
        if ($payWith === 'card') {
            $this->openPaymentPage($order, $user, in_array($kind, ['join', 'resume'], true) ? Memberships::PERIOD_DAYS : null);
        }

        return $order->refresh();
    }

    /**
     * A renewal charged against the membership's first card payment. True when it was paid, false when it wasn't,
     * null when Cashflows gave no answer (a timeout or an error at their end): then it may have been taken, so the
     * order is flagged for a person to check and nothing charges it again on its own.
     */
    public function chargeRenewal(Membership $m, Order $order): ?bool
    {
        $answer = $m->gateway_parent_ref ? $this->gateway->chargeRecurring($m->gateway_parent_ref, $order, Memberships::PERIOD_DAYS) : null;
        if ($answer === null && $m->gateway_parent_ref) {
            $this->fulfilment->flag($order, 'Card charge sent to Cashflows with no answer back. Check Cashflows for this order number: if it was taken, '
                .'give the membership its month by hand; if not, the player can pay from their account. It is not charged again automatically.');

            return null;
        }
        if ($answer && $answer->status === 'paid' && $answer->jobReference
            && ($why = $answer->matches($answer->jobReference, $order->number, $order->card_pence)) === null) {
            DB::transaction(function () use ($order, $answer) {
                $o = Order::query()->lockForUpdate()->findOrFail($order->id);
                $o->forceFill(['gateway_ref' => $answer->jobReference])->save();
                $this->markPaid($o, $answer->cardType, $answer->cardToken);
            });

            return true;
        }
        if (isset($why) && $why) {
            // Cashflows says it took a payment that doesn't match: never confirmed, never failed (the player would be
            // asked to pay again). A person checks it.
            Log::error('Recurring answer does not match the order; not confirmed', ['order' => $order->number, 'why' => $why]);
            DB::transaction(fn () => $this->fulfilment->flag(Order::query()->lockForUpdate()->findOrFail($order->id),
                "Cashflows says paid, but {$why}. Not confirmed: check Cashflows before doing anything."));

            return null;
        }
        $this->closeUnpaid($order, 'failed');

        return false;
    }

    /**
     * Voluntary Code 1.4 (amendment 11): a player is offered a monthly spend limit at sign-up or after their first
     * entry, before any further entry. Until they set one (£0 allowed) or choose to carry on without, the next paid
     * entry or top-up is refused with "limits_prompt". Free postal entries are never held up by this.
     */
    public static function assertLimitsOffered(User $user): void
    {
        if ($user->limits_prompted_at !== null) {
            return;
        }
        if (Order::query()->where('user_id', $user->id)->where('status', 'paid')->where('total_pence', '>', 0)->exists()) {
            throw new RefusedException('Before your next entry, choose a monthly spending limit (you can set £0), or carry on without one.', 'limits_prompt', 409);
        }
    }

    /** A wallet top up by card. */
    public function deposit(User $user, int $amountPence): Order
    {
        self::assertLimitsOffered($user);
        if ($amountPence < Settings::minDeposit()) {
            throw new RefusedException('The minimum top up is £'.number_format(Settings::minDeposit() / 100, 2).'.', 'deposit_minimum', 422, ['amountPence' => ['Below the minimum top up.']]);
        }
        if ($amountPence > Settings::maxTopUp()) {
            throw new RefusedException('The most you can top up at once is £'.number_format(Settings::maxTopUp() / 100, 2).'.', 'deposit_maximum', 422, ['amountPence' => ['Above the maximum top up.']]);
        }
        $order = DB::transaction(function () use ($user, $amountPence) {
            $this->wallet->lock($user->id);
            $this->check->assertAllowed($user->refresh(), $amountPence);

            return Order::query()->create([
                'number' => Order::newNumber('CD'), 'user_id' => $user->id, 'order_type' => 'deposit', 'status' => 'created',
                'total_pence' => $amountPence, 'card_pence' => $amountPence,
            ]);
        });
        $this->openPaymentPage($order, $user);

        return $order->refresh();
    }

    /**
     * Ask the gateway about the order's stored job and act on the answer. $leftAs is how the
     * player came back ("failed" / "cancelled"); it closes the order only once the gateway has
     * said it is not paid.
     */
    public function syncWithGateway(Order $order, ?string $leftAs = null): Order
    {
        if ($order->status === 'paid' || $order->status === 'refunded' || ! $order->gateway_ref) {
            return $order;
        }
        $answer = $this->gateway->lookup($order->gateway_ref);
        if ($answer === null) {
            return $order; // the gateway didn't answer: change nothing, the page keeps asking
        }
        if ($answer->status === 'paid') {
            if ($why = $answer->matches($order->gateway_ref, $order->number, $order->card_pence)) {
                // Money may have been taken: never confirmed, and never closed as if nothing was (the sweep leaves
                // flagged orders alone). A person checks Cashflows.
                Log::error('Gateway answer does not match the order; not confirmed', ['order' => $order->number, 'why' => $why]);
                if (! $order->needs_attention) {
                    DB::transaction(fn () => $this->fulfilment->flag(Order::query()->lockForUpdate()->findOrFail($order->id),
                        "Cashflows says paid, but {$why}. Not confirmed: check Cashflows before doing anything."));
                }

                return $order->refresh();
            }
            DB::transaction(fn () => $this->markPaid(Order::query()->lockForUpdate()->findOrFail($order->id), $answer->cardType, $answer->cardToken));

            return $order->refresh();
        }
        $close = match ($answer->status) {
            'failed', 'cancelled', 'expired' => $answer->status,
            default => in_array($leftAs, ['failed', 'cancelled'], true) ? $leftAs : null,
        };
        if ($close) {
            $this->closeUnpaid($order, $close);
        }

        return $order->refresh();
    }

    /**
     * SOW 2.15, 2.16: a paid order refunded by the Client ("refund", the card part paid back in Cashflows by a person)
     * or lost to a chargeback ("chargeback"). The order becomes refunded, which reverses its referral and loyalty
     * rewards. A refund gives the wallet part back to the balances it came from; a top-up, either way, takes its money
     * back out of the wallet, as much as is left, and flags what was already spent. Its tickets are withdrawn from any
     * draw still open through Verity (anything else is flagged). Once only.
     */
    public function recordRefund(Order $order, User $admin, string $reason, string $kind = 'refund'): Order
    {
        if (! in_array($kind, ['refund', 'chargeback'], true)) {
            throw new \InvalidArgumentException("Unknown refund kind {$kind}.");
        }

        return DB::transaction(function () use ($order, $admin, $reason, $kind) {
            $o = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($o->status !== 'paid') {
                throw new RefusedException('Only a paid order can be refunded.', 'not_refundable');
            }
            $this->wallet->lock($o->user_id);
            $o->forceFill(['status' => 'refunded', 'refunded_at' => now(), 'refund_kind' => $kind])->save();
            if ($o->isDeposit()) {
                $take = min((int) $o->total_pence, $this->wallet->balances($o->user_id)['deposit']);
                if ($take > 0) {
                    $this->wallet->adminDebit($o->user_id, 'deposit', $take, ($kind === 'chargeback' ? 'Chargeback' : 'Refund').' · '.$o->number, "order:{$o->id}:refund-takeback");
                }
                if ($take < (int) $o->total_pence) {
                    $this->fulfilment->flag($o, '£'.number_format(((int) $o->total_pence - $take) / 100, 2).' of this top-up had already been spent, so it couldn’t be taken back from the wallet.');
                }
            } else {
                // Its tickets come out of any draw still open (Verity's own withdrawal, recorded in its audit log), so a
                // refunded ticket can't win. A closed draw, or an instant win already played, keeps them: a person decides.
                $kept = [];
                foreach ($o->lines()->with('competition')->whereNotNull('entry_group_ref')->get() as $line) {
                    try {
                        Verity::withdrawEntries($line->entry_group_ref, ($kind === 'chargeback' ? 'Chargeback' : 'Refund').' '.$o->number.': '.$reason);
                    } catch (VerityException $e) {
                        $kept[] = ($line->competition?->title ?? 'A competition').' ('.$e->getMessage().')';
                    }
                }
                if ($kept) {
                    $this->fulfilment->flag($o, 'Refunded, but its tickets stay in: '.implode('; ', $kept));
                }
            }
            if (! $o->isDeposit() && $kind === 'refund') {
                $expiry = now()->addDays(Settings::bonusExpiryDays());
                // What the order really holds from the wallet (from the ledger), not what it first took: a wallet part
                // given back at closing and never taken again must not be paid back twice.
                foreach ($this->wallet->heldByOrder($o) as $bucket => $amount) {
                    if ($amount > 0) {
                        $this->wallet->credit($o->user_id, $bucket, (int) $amount, 'Refund · '.$o->number, "order:{$o->id}:refund:{$bucket}", $o->id,
                            $bucket === 'bonus' ? $expiry : null);
                    }
                }
            }
            AdminAction::record($admin, $kind === 'chargeback' ? 'order.chargeback_lost' : 'order.refunded', $o->number, $reason,
                ['card_pence' => (int) $o->card_pence, 'wallet_pence' => (int) $o->wallet_pence, 'type' => $o->order_type]);

            return $o;
        });
    }

    /** Close an unpaid order and give back its wallet part. Leaves paid and refunded orders alone. */
    public function closeUnpaid(Order $order, string $status): bool
    {
        if (! in_array($status, Order::CLOSED, true)) {
            throw new \InvalidArgumentException("{$status} is not a closed status.");
        }

        return DB::transaction(function () use ($order, $status) {
            $o = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! in_array($o->status, Order::UNPAID, true)) {
                return false;
            }
            $o->forceFill(['status' => $status, 'closed_at' => now()])->save();
            $this->wallet->releaseOrder($o);

            return true;
        });
    }

    /** Mark paid and fulfil. Inside a transaction, with the order locked. A late payment on a closed order still counts. */
    private function markPaid(Order $order, ?string $cardType, ?string $cardToken = null): void
    {
        if ($order->status === 'paid') {
            return;
        }
        $wasClosed = in_array($order->status, Order::CLOSED, true);
        if ($wasClosed && $order->wallet_pence > 0) {
            // The wallet part was given back when it closed: take it again, or flag it.
            try {
                $this->wallet->lock($order->user_id);
                $this->wallet->spendForOrder($order, $order->wallet_pence, $order->total_pence, 'late-spend');
            } catch (RefusedException) {
                $this->fulfilment->flag($order, 'Card paid after the order had closed, and the wallet no longer covers its wallet part.');
            }
        }
        $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'card_type' => $cardType,
            'card_hash' => $cardToken ? hash_hmac('sha256', $cardToken, (string) config('app.key')) : null])->save();
        // Voluntary Code 1.3: a credit card where none was allowed (the payment page should have refused it), or one that
        // takes the month past the cap (two checkouts opened together each passed the check before either was paid;
        // this order is already counted as paid). Nothing is issued or credited; a person refunds the card and gives
        // back any wallet part.
        if ($cardType === 'credit' && $order->card_pence > 0
            && (! $order->credit_allowed || CardRules::creditUsedThisMonth($order->user_id) > CardRules::monthlyCapPence())) {
            $this->fulfilment->flag($order, 'Paid by credit card where the Voluntary Code doesn’t allow one (instant wins, top-ups, memberships or over the monthly credit limit). Nothing issued: refund the card payment and any wallet part.');

            return;
        }
        if ($order->promo_code) {
            PromoCode::query()->where('code', $order->promo_code)->increment('uses');
        }
        if ($order->order_type === 'membership') {
            app(Memberships::class)->orderPaid($order);
        } elseif ($order->isDeposit()) {
            $this->wallet->credit($order->user_id, 'deposit', $order->total_pence, 'Top up · Card', 'order:'.$order->id.':deposit', $order->id);
        } else {
            $this->fulfilment->fulfil($order);
            VaultCase::query()->where('order_id', $order->id)->update(['status' => 'paid']);
            app(Referrals::class)->orderPaid($order);
            app(Loyalty::class)->orderPaid($order);
            app(Conversion::class)->orderPaid($order);
            if ($order->total_pence > 0) {
                DB::afterCommit(fn () => app(MarketingSync::class)->purchase($order));
            }
        }
        if ($wasClosed) {
            $this->fulfilment->flag($order, 'Paid after the order had closed.');
        }
        // A card payment opened before the player self-excluded, took a break or was put on hold, and finished after.
        $block = $order->card_pence > 0 ? $this->check->block($order->user()->first()) : null;
        if (in_array($block, ['self_excluded', 'cool_off', 'on_hold', 'closed'], true)) {
            $this->fulfilment->flag($order, 'Paid after the player '.['self_excluded' => 'self-excluded', 'cool_off' => 'started a break',
                'on_hold' => 'was put on hold', 'closed' => 'closed their account'][$block].': consider refunding it.');
        }
        // The receipt goes once the payment is saved; a mail problem never undoes a payment.
        DB::afterCommit(function () use ($order) {
            try {
                $order->user->notify(new OrderReceipt($order->fresh()));
            } catch (\Throwable $e) {
                Log::warning('Order receipt not sent', ['order' => $order->number]);
            }
        });
    }

    private function openPaymentPage(Order $order, User $user, ?int $recurringDays = null): void
    {
        $site = rtrim((string) config('app.frontend_url'), '/');
        $success = match ($order->order_type) {
            'deposit' => "{$site}/account/wallet?deposit={$order->number}",
            'membership' => "{$site}/account/membership?paid={$order->number}",
            default => "{$site}/order/{$order->number}",
        };
        // Voluntary Code 1.3: decided before the payment page opens, and kept on the order.
        $order->forceFill(['credit_allowed' => CardRules::creditAllowed($order)])->save();
        try {
            $job = $this->gateway->createPaymentJob($order, $user->email, [
                'success' => $success,
                'failed' => "{$site}/payment/failed?order={$order->number}",
                'cancelled' => "{$site}/payment/cancelled?order={$order->number}",
            ], $recurringDays, ! $order->credit_allowed);
        } catch (\Throwable $e) {
            Log::warning('Payment page not opened', ['order' => $order->number]);
            $order->forceFill(['status' => 'pending_payment'])->save();
            $this->closeUnpaid($order, 'failed');
            throw new RefusedException("We couldn't open the payment page. Nothing has been taken — please try again.", 'gateway_unavailable', 503);
        }
        $order->forceFill(['status' => 'pending_payment', 'gateway_ref' => $job['reference'], 'gateway_url' => $job['redirectUrl']])->save();
    }

    /** @return array{order: Order, next: string, redirectUrl: ?string} */
    private function result(Order $order): array
    {
        $next = match (true) {
            $order->status === 'paid' && $order->needs_attention => 'attention',
            $order->status === 'paid' => 'play',
            $order->status === 'pending_payment' && $order->gateway_url !== null => 'redirect',
            default => 'attention',
        };
        if (in_array($order->status, Order::CLOSED, true)) {
            throw new RefusedException('This order was closed. Please start again.', 'order_closed', 409);
        }

        return ['order' => $order, 'next' => $next, 'redirectUrl' => $next === 'redirect' ? $order->gateway_url : null];
    }
}
