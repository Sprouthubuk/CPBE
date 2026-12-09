<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SOW 2.2 (9 Dec 2026): for each competition the Client can show or hide the percentage sold and the ticket limit. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competitions', function (Blueprint $t) {
            $t->boolean('show_sold_percent')->default(true);
            $t->boolean('show_ticket_limit')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->dropColumn(['show_sold_percent', 'show_ticket_limit']));
    }
};
