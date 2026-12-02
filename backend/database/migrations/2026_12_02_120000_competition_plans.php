<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SOW 2.14: the profit planner's plan saved on a competition, so live and finished results can be read against it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->json('plan')->nullable()->after('prize_cost_pence'));
    }

    public function down(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->dropColumn('plan'));
    }
};
