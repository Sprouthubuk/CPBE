<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SOW 2.16 (9 Dec 2026): the Client sets what each staff member can see and do, and there is a log of each staff
 * login and logout with the time. admin_permissions overrides the role's areas when set; staff_logins is append-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->json('admin_permissions')->nullable());

        Schema::create('staff_logins', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('event', 8); // login | logout
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_logins');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('admin_permissions'));
    }
};
