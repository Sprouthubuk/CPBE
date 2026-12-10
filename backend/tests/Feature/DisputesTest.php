<?php

namespace Tests\Feature;

use App\Exceptions\RefusedException;
use App\Filament\Resources\Disputes\Pages\ListDisputes;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\AdminAction;
use App\Models\Dispute;
use App\Models\LoyaltyProgramme;
use App\Models\Order;
use App\Models\User;
use App\Services\Disputes;
use App\Services\Loyalty;
use App\Services\Orders;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Sprouthub\Verity\Models\Entry;
use Tests\TestCase;

/** SOW 2.15: log chargebacks and disputes against orders, with a printable evidence pack. */
class DisputesTest extends TestCase
{
    private function adminIn(string $role = 'admin'): User
    {
        $a = User::factory()->admin()->create();
        $a->forceFill(['admin_role' => $role])->save();
        $a->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $this->actingAs($a->refresh());

        return $a;
    }

    /** A card order placed through the API (so its IP is recorded) and paid on the fake payment page. */
    private function cardOrder(): Order
    {
        $c = $this->competition('draw', ['price_pence' => 100, 'max_tickets' => 1000, 'max_per_person' => 1000,
            'skill_question' => 'What is 2 + 3?', 'skill_options' => ['4', '5'], 'skill_answer' => 1]);
        $u = $this->player();
        $r = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->actingAs($u)->postJson('/api/checkout', [
            'lines' => [['competitionId' => $c->id, 'quantity' => 5, 'skillAnswer' => 1]], 'payWith' => 'card', 'requestId' => (string) Str::uuid()])->assertCreated();
        $o = Order::query()->where('number', $r->json('order.number'))->firstOrFail();
        $this->gateway()->settle($o->gateway_ref, 'paid');
        $this->actingAs($u)->postJson("/api/orders/{$o->number}/return", [])->assertOk();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        return $o->refresh();
    }

    public function test_an_order_records_the_ip_it_came_from(): void
    {
        $this->assertSame('203.0.113.9', $this->cardOrder()->ip);
    }

    public function test_a_dispute_is_logged_and_its_evidence_pack_has_everything(): void
    {
        $o = $this->cardOrder();
        $admin = $this->adminIn('finance');
        Livewire::test(ListOrders::class)->callTableAction('dispute', $o, data: [
            'kind' => 'chargeback', 'reference' => 'CB-123', 'amount_pence' => '5.00', 'reason' => 'Fraudulent: card not present', 'respond_by' => now()->addDays(7)->toDateString(),
        ])->assertHasNoTableActionErrors();
        $d = Dispute::query()->firstOrFail();
        $this->assertSame(500, $d->amount_pence);
        $this->get('/admin/disputes')->assertOk()->assertSee('CB-123');
        $page = $this->get('/admin/evidence/'.$o->number)->assertOk();
        foreach ([$o->user->email, '203.0.113.9', 'What is 2 + 3? → 5', 'Signed up', 'Weekly deposit limit', 'Fraudulent: card not present'] as $s) {
            $page->assertSee($s, false);
        }
    }

    public function test_only_finance_and_admins_see_evidence(): void
    {
        $o = $this->cardOrder();
        $this->adminIn('support');
        $this->get('/admin/evidence/'.$o->number)->assertForbidden();
        $this->get('/admin/disputes')->assertForbidden();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->get('/admin/evidence/'.$o->number)->assertForbidden();
    }

    public function test_a_lost_chargeback_refunds_the_order_and_reverses_its_points(): void
    {
        $p = LoyaltyProgramme::query()->create(['name' => 'Club', 'active' => true, 'points_per_pound' => 10]);
        $o = $this->cardOrder();
        $this->assertSame(50, app(Loyalty::class)->balance($o->user_id, $p->id));
        $this->adminIn();
        Livewire::test(ListOrders::class)->callTableAction('dispute', $o, data: ['kind' => 'chargeback', 'amount_pence' => '5.00', 'reason' => 'Not recognised'])
            ->assertHasNoTableActionErrors();
        $d = Dispute::query()->firstOrFail();
        Livewire::test(ListDisputes::class)->callTableAction('status', $d, data: ['status' => 'lost', 'notes' => 'Bank sided with cardholder'])->assertHasNoTableActionErrors();
        $this->assertSame('refunded', $o->refresh()->status);
        $this->assertNotNull($d->refresh()->closed_at);
        $this->assertSame(0, app(Loyalty::class)->balance($o->user_id, $p->id));
    }

    /**
     * SOW 2.16: "refunds (recorded in the admin, and processed through the payment provider)". There was no way to
     * record one. Now: finance records it with a reason; the order is refunded (rewards reverse), the wallet part goes
     * back to the balances it came from, and it is logged. The card part is refunded in Cashflows by a person.
     */
    public function test_finance_records_a_refund_and_the_wallet_part_goes_back(): void
    {
        $p = LoyaltyProgramme::query()->create(['name' => 'Club', 'active' => true, 'points_per_pound' => 10]);
        $c = $this->competition('draw', ['price_pence' => 100, 'max_tickets' => 1000, 'max_per_person' => 1000]);
        $u = $this->player();
        $this->topUp($u, 300);
        $r = $this->actingAs($u)->postJson('/api/checkout', ['lines' => [['competitionId' => $c->id, 'quantity' => 5]], 'payWith' => 'card',
            'useWallet' => true, 'requestId' => (string) Str::uuid()])->assertCreated();
        $o = Order::query()->where('number', $r->json('order.number'))->firstOrFail();
        $this->gateway()->settle($o->gateway_ref, 'paid');
        $this->actingAs($u)->postJson("/api/orders/{$o->number}/return", [])->assertOk();
        $this->assertSame([300, 200, 0], [(int) $o->refresh()->wallet_pence, (int) $o->card_pence, $this->wallet()->total($u)]);
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $this->adminIn('support');
        Livewire::test(ListOrders::class)->assertTableActionHidden('refund', $o);
        $admin = $this->adminIn('finance');
        Livewire::test(ListOrders::class)->callTableAction('refund', $o, data: ['reason' => 'Bought by mistake'])->assertHasNoTableActionErrors();
        $o->refresh();
        $this->assertSame('refunded', $o->status);
        $this->assertNotNull($o->refunded_at);
        $this->assertSame('refund', $o->refund_kind);
        $this->assertSame(300, $this->wallet()->total($u), 'the wallet part is back');
        $this->assertSame(0, app(Loyalty::class)->balance($u->id, $p->id), 'points reversed');
        $group = $o->lines()->value('entry_group_ref');
        $this->assertSame(0, Entry::query()->whereHas('group', fn ($q) => $q->where('reference', $group))->count(), 'its tickets left the open draw');
        $this->assertFalse((bool) $o->needs_attention);
        $this->assertTrue(AdminAction::query()->where('action', 'order.refunded')->where('admin_id', $admin->id)->exists());
        // Once only.
        Livewire::test(ListOrders::class)->assertTableActionHidden('refund', $o);
        $this->expectException(RefusedException::class);
        app(Orders::class)->recordRefund($o, $admin, 'again');
    }

    /**
     * A card that paid after its order closed, when the wallet part (given back at closing) had been spent since: the
     * wallet part was never taken again. Refunding it must give back only what the order still holds from the wallet.
     */
    public function test_a_refund_gives_back_only_the_wallet_money_the_order_still_holds(): void
    {
        $c = $this->competition('draw', ['price_pence' => 100, 'max_tickets' => 1000, 'max_per_person' => 1000]);
        $u = $this->player();
        $this->topUp($u, 300);
        $o = app(Orders::class)->checkout($u, [['competitionId' => $c->id, 'quantity' => 5]], 'card', true, null, (string) Str::uuid())['order'];
        app(Orders::class)->closeUnpaid($o, 'expired');
        $this->assertSame(300, $this->wallet()->total($u), 'given back at closing');
        $this->wallet()->adminDebit($u->id, 'deposit', 300, 'spent elsewhere', 'test:spent');
        $this->gateway()->settle($o->gateway_ref, 'paid');
        $o = app(Orders::class)->syncWithGateway($o->refresh());
        $this->assertSame('paid', $o->status);
        $this->assertTrue($o->needs_attention);

        app(Orders::class)->recordRefund($o, $this->admin(), 'Paid late');
        $this->assertSame(0, $this->wallet()->total($u), 'nothing was taken from the wallet for this order, so nothing goes back');
    }

    /** A top-up refunded or lost to a chargeback takes its money back out of the wallet (what's left of it), flagged if short. */
    public function test_a_refunded_top_up_takes_the_money_back_out_of_the_wallet(): void
    {
        $u = $this->player();
        $r = $this->actingAs($u)->postJson('/api/me/deposits', ['amountPence' => 2000])->assertCreated();
        $o = Order::query()->where('number', $r->json('orderNumber'))->firstOrFail();
        $this->gateway()->settle($o->gateway_ref, 'paid');
        $this->actingAs($u)->postJson("/api/orders/{$o->number}/return", [])->assertOk();
        $this->assertSame(2000, $this->wallet()->balances($u)['deposit']);
        // They spend £15 of it.
        $c = $this->competition('draw', ['price_pence' => 100, 'max_tickets' => 1000, 'max_per_person' => 1000]);
        $this->actingAs($u)->postJson('/api/checkout', ['lines' => [['competitionId' => $c->id, 'quantity' => 15]], 'payWith' => 'wallet',
            'useWallet' => true, 'requestId' => (string) Str::uuid()])->assertCreated();
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $admin = $this->adminIn('finance');
        Livewire::test(ListOrders::class)->callTableAction('dispute', $o->refresh(), data: ['kind' => 'chargeback', 'amount_pence' => '20.00', 'reason' => 'Fraud'])
            ->assertHasNoTableActionErrors();
        Livewire::test(ListDisputes::class)->callTableAction('status', Dispute::query()->firstOrFail(), data: ['status' => 'lost', 'notes' => 'Lost'])->assertHasNoTableActionErrors();
        $o->refresh();
        $this->assertSame(['refunded', 'chargeback'], [$o->status, $o->refund_kind]);
        $this->assertSame(0, $this->wallet()->balances($u)['deposit'], 'what was left is taken back');
        $this->assertTrue((bool) $o->needs_attention, 'the £15 already spent is flagged');
        $this->assertStringContainsString('£15.00', (string) $o->attention_reason);
    }

    /**
     * Overnight review: dispute notes can be 1,000 characters, but the admin log's reason holds 300. On MySQL (strict)
     * saving a long note failed outright. Every admin log line now keeps the first 300 characters.
     */
    public function test_a_long_dispute_note_is_saved_and_logged(): void
    {
        $o = $this->cardOrder();
        $admin = $this->adminIn();
        $d = app(Disputes::class)->log($admin, $o, ['reason' => 'Not recognised']);
        $note = str_repeat('The bank sent a long explanation. ', 28); // ~950 characters
        app(Disputes::class)->settle($admin, $d, 'evidence_sent', $note);
        $this->assertStringStartsWith('The bank sent', (string) $d->refresh()->notes);
        $logged = (string) AdminAction::query()->where('action', 'dispute.evidence_sent')->value('reason');
        $this->assertSame(300, mb_strlen($logged));
    }
}
