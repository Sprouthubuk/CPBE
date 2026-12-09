<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Overnight review: "evidence_sent" is 13 characters and disputes.status held 12, so on MySQL (strict) a dispute
 * could never be marked Evidence Sent. SQLite (the tests) doesn't check lengths, which is how it slipped through.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disputes', fn (Blueprint $t) => $t->string('status', 20)->default('open')->change());
    }

    public function down(): void
    {
        Schema::table('disputes', fn (Blueprint $t) => $t->string('status', 12)->default('open')->change());
    }
};
