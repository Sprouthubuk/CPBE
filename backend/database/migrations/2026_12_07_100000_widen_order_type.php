<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * orders.order_type was 8 characters (tickets | deposit) before memberships added "membership" (10). SQLite ignores
 * the length, so the tests passed; MySQL refuses the row, so no membership could be paid for on the live server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->string('order_type', 20)->change(); // tickets | deposit | membership
        });
    }

    public function down(): void
    {
        // Left at 20: shortening it again would cut "membership" orders.
    }
};
