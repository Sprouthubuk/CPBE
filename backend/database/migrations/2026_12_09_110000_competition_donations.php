<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SOW 2.20 (9 Dec 2026): where the Client chooses to donate, each competition can show the donation, a target, the
 * percentage reached and amounts linked to tickets sold ("if X tickets are sold, X is donated"), each shown or hidden.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competitions', function (Blueprint $t) {
            $t->string('donation_cause', 120)->nullable();
            $t->unsignedInteger('donation_fixed_pence')->default(0);
            $t->unsignedInteger('donation_per_ticket_pence')->default(0);
            $t->json('donation_milestones')->nullable(); // [{tickets, pence}]: paid once that many tickets are sold
            $t->unsignedInteger('donation_target_pence')->nullable();
            $t->boolean('show_donation')->default(false);
            $t->boolean('show_donation_target')->default(true);
            $t->boolean('show_donation_progress')->default(true);
            $t->boolean('show_donation_milestones')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->dropColumn(['donation_cause', 'donation_fixed_pence', 'donation_per_ticket_pence',
            'donation_milestones', 'donation_target_pence', 'show_donation', 'show_donation_target', 'show_donation_progress', 'show_donation_milestones']));
    }
};
