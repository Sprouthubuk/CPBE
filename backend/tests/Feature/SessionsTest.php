<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

/** A changed or reset password signs out every other session holding the old one (Sanctum's session check). */
class SessionsTest extends TestCase
{
    public function test_a_session_from_before_a_password_change_is_signed_out(): void
    {
        $u = User::factory()->create(['email' => 'p@example.test', 'password' => 'old-password-1', 'email_verified_at' => now()]);
        $this->postJson('/api/auth/login', ['email' => 'p@example.test', 'password' => 'old-password-1'])->assertOk();
        $this->getJson('/api/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me')->assertOk();
        $this->app['auth']->forgetGuards();

        // Elsewhere (another device, or a reset link) the password changes.
        $u->forceFill(['password' => 'new-password-2'])->save();
        $this->app['auth']->forgetGuards(); // a fresh request, as in real life (tests keep the signed-in user in memory)

        $this->getJson('/api/me')->assertUnauthorized();
    }
}
