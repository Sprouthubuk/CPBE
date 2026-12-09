<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SOW 2.16: refunds recorded in the admin. When an order was refunded, and how: a refund the Client gave
 * ("refund") or a chargeback it lost ("chargeback"). Refunds before this keep their last update as the date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->timestamp('refunded_at')->nullable();
            $t->string('refund_kind', 12)->nullable(); // refund | chargeback
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['refunded_at', 'refund_kind']));
    }
};
