<?php

namespace Tests\Feature;

use App\Filament\Resources\PrizeClaims\Pages\ListPrizeClaims;
use App\Models\AdminAction;
use App\Models\PrizeClaim;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

/** SOW 2.8 and 2.9: a prize goes out only once the winner's ID is approved, and a win can be voided (an under-18 winner). */
class PrizeClaimsTest extends TestCase
{
    private function claim(User $winner): PrizeClaim
    {
        $c = $this->competition('draw');

        return PrizeClaim::query()->create(['verity_winner_id' => random_int(1, 1_000_000), 'user_id' => $winner->id, 'competition_id' => $c->id,
            'prize_name' => 'Watch', 'value_pence' => 50000, 'kind' => 'draw', 'status' => 'open']);
    }

    public function test_a_prize_is_sent_only_after_the_winners_id_is_approved(): void
    {
        $this->actingAs($this->admin());
        $winner = $this->player();
        $claim = $this->claim($winner);

        Livewire::test(ListPrizeClaims::class)->assertTableActionHidden('fulfil', $claim);
        $this->assertSame('open', $claim->refresh()->status);

        $winner->forceFill(['id_verified_at' => now()])->save();
        Livewire::test(ListPrizeClaims::class)->callTableAction('fulfil', $claim, data: ['note' => 'Couriered'])->assertHasNoTableActionErrors();
        $this->assertSame('fulfilled', $claim->refresh()->status);
    }

    public function test_a_win_can_be_voided_with_a_reason_and_it_is_logged(): void
    {
        $this->actingAs($this->admin());
        $claim = $this->claim($this->player());

        Livewire::test(ListPrizeClaims::class)->callTableAction('void', $claim, data: ['reason' => 'ID shows the winner is under 18 (Terms 3.1)'])->assertHasNoTableActionErrors();
        $this->assertSame('void', $claim->refresh()->status);
        $this->assertTrue(AdminAction::query()->where('action', 'prize.voided')->where('reason', 'ID shows the winner is under 18 (Terms 3.1)')->exists());
        Livewire::test(ListPrizeClaims::class)->assertTableActionHidden('fulfil', $claim)->assertTableActionHidden('void', $claim);
    }
}
