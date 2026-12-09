<?php

namespace Tests\Feature;

use App\Filament\Pages\BusinessReports;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\AdminAction;
use App\Models\StaffLogin;
use App\Models\User;
use App\Services\PlayCheck;
use App\Support\Roles;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Livewire\Livewire;
use Tests\TestCase;

/** SOW 2.14 / 2.16: separate admin and staff roles, each seeing only its own areas. */
class AdminRolesTest extends TestCase
{
    private function member(string $role): User
    {
        $u = User::factory()->admin()->create();
        $u->forceFill(['admin_role' => $role])->save();
        $u->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());

        return $u->refresh();
    }

    public function test_each_role_sees_only_its_areas(): void
    {
        $support = $this->member('support');
        $this->actingAs($support)->get('/admin')->assertOk();
        foreach (['orders', 'users', 'id-checks', 'prize-claims', 'postal-entries', 'contact-messages'] as $p) {
            $this->get('/admin/'.$p)->assertOk();
        }
        foreach (['site-settings', 'competitions', 'promo-codes', 'withdrawals'] as $p) {
            $this->get('/admin/'.$p)->assertForbidden();
        }

        $finance = $this->member('finance');
        $this->actingAs($finance)->get('/admin/withdrawals')->assertOk();
        $this->get('/admin/orders')->assertOk();
        $this->get('/admin/competitions')->assertForbidden();
        $this->get('/admin/users')->assertForbidden();

        $marketing = $this->member('marketing');
        $this->actingAs($marketing)->get('/admin/promo-codes')->assertOk();
        $this->get('/admin/orders')->assertForbidden();

        $manager = $this->member('manager');
        $this->actingAs($manager)->get('/admin/competitions')->assertOk();
        $this->get('/admin/site-settings')->assertForbidden();
    }

    public function test_an_admin_without_a_stored_role_is_a_full_admin(): void
    {
        $a = User::factory()->admin()->create();
        $this->assertSame('admin', Roles::of($a));
        $this->assertTrue(Roles::can($a, 'settings'));
        $this->assertNull(Roles::of($this->player()));
        $this->assertFalse(Roles::can($this->player(), 'orders'));
    }

    public function test_only_an_admin_can_give_someone_a_role_and_it_is_logged(): void
    {
        $admin = $this->member('admin');
        $p = $this->player();
        $this->actingAs($admin);
        Livewire::test(ListUsers::class)->callTableAction('role', $p, data: ['role' => 'support', 'reason' => 'New support hire'])->assertHasNoTableActionErrors();
        $p->refresh();
        $this->assertTrue($p->is_admin);
        $this->assertSame('support', $p->admin_role);
        $this->assertSame('staff', app(PlayCheck::class)->block($p));
        $this->assertTrue(AdminAction::query()->where('action', 'player.role')->where('subject', (string) $p->id)->exists());

        // Taking the role away leaves them unable to reach the admin.
        Livewire::test(ListUsers::class)->callTableAction('role', $p, data: ['role' => 'none', 'reason' => 'Left'])->assertHasNoTableActionErrors();
        $this->assertFalse($p->refresh()->is_admin);
        $this->assertNull($p->admin_role);

        $manager = $this->member('manager');
        $this->actingAs($manager);
        Livewire::test(ListUsers::class)->assertTableActionHidden('role', $p);
    }

    public function test_the_client_can_set_exactly_what_each_staff_member_sees_including_figures_only(): void
    {
        // SOW 2.16 (9 Dec 2026): permissions per person. Here: reports, with no player details.
        $admin = $this->member('admin');
        $p = $this->player(['first_name' => 'Kim', 'last_name' => 'Figures']);
        $this->actingAs($admin);
        Livewire::test(ListUsers::class)->callTableAction('role', $p, data: ['role' => 'finance', 'custom' => true, 'areas' => ['reports'], 'reason' => 'Accountant'])
            ->assertHasNoTableActionErrors();
        $this->assertSame(['reports'], $p->refresh()->admin_permissions);
        $p->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());

        $this->flushSession(); // the admin's session (and its password check) doesn't carry over to this person
        $this->app['auth']->forgetGuards();
        $this->actingAs($p->refresh())->get('/admin/business')->assertOk();
        foreach (['orders', 'users', 'withdrawals', 'competitions'] as $page) {
            $this->get('/admin/'.$page)->assertForbidden();
        }

        $buyer = $this->player(['first_name' => 'Big', 'last_name' => 'Spender', 'email' => 'big.spender@example.com']);
        $this->topUp($buyer, 5000);
        $c = $this->competition('draw', ['price_pence' => 100, 'max_tickets' => 100, 'max_per_person' => 100]);
        $this->actingAs($buyer, 'sanctum')->postJson('/api/checkout', ['lines' => [['competitionId' => $c->id, 'quantity' => 5]], 'payWith' => 'wallet', 'useWallet' => true, 'requestId' => 'r-1'])->assertCreated();
        $this->app['auth']->forgetGuards();

        // Figures only: the report names no one.
        $this->actingAs($p->refresh());
        Livewire::test(BusinessReports::class)->set('tab', 'customers')->assertSee('Player 1')->assertDontSee('big.spender@example.com')->assertDontSee('Spender');

        // With players ticked too, they see who it is; back to the role's usual set when "custom" is off.
        $this->actingAs($admin);
        Livewire::test(ListUsers::class)->callTableAction('role', $p, data: ['role' => 'finance', 'custom' => true, 'areas' => ['reports', 'players'], 'reason' => 'Also customers']);
        $this->actingAs($p->refresh());
        Livewire::test(BusinessReports::class)->set('tab', 'customers')->assertSee('Big Spender');
        $this->actingAs($admin);
        Livewire::test(ListUsers::class)->callTableAction('role', $p, data: ['role' => 'finance', 'custom' => false, 'reason' => 'Normal finance']);
        $this->assertNull($p->refresh()->admin_permissions);
        $this->assertTrue(Roles::can($p, 'withdrawals'));
    }

    public function test_each_staff_login_and_logout_is_logged_with_the_time_and_players_are_not(): void
    {
        $staff = $this->member('support');
        $player = User::factory()->create(['email' => 'pl@example.com', 'password' => 'pass-word-1', 'email_verified_at' => now()]);
        $this->travelTo(now()->setTime(9, 15));
        event(new Login('web', $staff, false));
        $this->travelTo(now()->setTime(17, 2));
        event(new Logout('web', $staff));
        $this->postJson('/api/auth/login', ['email' => 'pl@example.com', 'password' => 'pass-word-1'])->assertOk();

        $log = StaffLogin::query()->orderBy('id')->get();
        $this->assertSame([[$staff->id, 'login', '09:15'], [$staff->id, 'logout', '17:02']],
            $log->map(fn ($l) => [$l->user_id, $l->event, $l->created_at->format('H:i')])->all());

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->member('admin'))->get('/admin/staff-logins')->assertOk()->assertSee($staff->email);
        $this->actingAs($this->member('manager'))->get('/admin/staff-logins')->assertForbidden();
    }

    public function test_the_make_admin_command_takes_a_role(): void
    {
        User::factory()->create(['email' => 'cs@example.com']);
        $this->artisan('platform:make-admin', ['email' => 'cs@example.com', '--role' => 'support'])->assertSuccessful();
        $this->assertSame('support', User::query()->where('email', 'cs@example.com')->value('admin_role'));
        $this->artisan('platform:make-admin', ['email' => 'cs@example.com', '--role' => 'boss'])->assertFailed();
    }
}
