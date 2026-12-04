<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SOW 2.4: each competition page links to the live stream of its draw. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->string('stream_url', 300)->nullable()->after('watch_info'));
    }

    public function down(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->dropColumn('stream_url'));
    }
};
