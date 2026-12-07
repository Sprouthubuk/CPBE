<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SOW 2.19: the AI pricing assistant's recommendations, each approved or rejected by the Client before anything changes. */
return new class extends Migration
{
    public function up(): void
    {
        // Before 7 Dec 2026 competition_id was a number, which MySQL refused after creating the table: a server that
        // tried that version holds a half-made, empty table with no migration record. Start again from nothing.
        Schema::dropIfExists('pricing_recommendations');
        Schema::create('pricing_recommendations', function (Blueprint $t) {
            $t->id();
            $t->foreignUlid('competition_id')->constrained()->cascadeOnDelete();
            $t->string('source', 12);              // scheduled | asked
            $t->string('status', 12)->index();     // pending | approved | rejected | superseded | no_change | failed
            $t->string('action', 20)->nullable();  // keep | change_price | add_bonus | change_bundles
            $t->unsignedInteger('price_pence')->nullable();
            $t->unsignedSmallInteger('bonus_buy')->nullable();
            $t->unsignedSmallInteger('bonus_get')->nullable();
            $t->json('bundle_tier_ids')->nullable();
            $t->string('offer_label', 60)->nullable();
            $t->text('reason')->nullable();
            $t->text('expected_effect')->nullable();
            $t->integer('expected_profit_change_pence')->nullable();
            $t->json('figures');                   // exactly what was sent: competition-level figures only
            $t->string('model', 60)->nullable();
            $t->string('error', 200)->nullable();
            $t->foreignId('asked_by')->nullable()->constrained('users');
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 500)->nullable();
            $t->foreignId('price_rule_id')->nullable()->constrained('competition_price_rules')->nullOnDelete();
            $t->timestamps();
            $t->index(['competition_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing_recommendations');
    }
};
