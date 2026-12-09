<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SOW 2.4 (9 Dec 2026): players can watch each draw live on the website: the stream player's address. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->string('stream_embed_url', 300)->nullable());
    }

    public function down(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->dropColumn('stream_embed_url'));
    }
};
