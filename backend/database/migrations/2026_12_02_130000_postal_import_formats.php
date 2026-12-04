<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SOW 2.7 / Terms 5.10: the postal entry provider's own file layout, set up once, so its files import as they come. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('postal_import_formats', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('delimiter', 4)->default(',');
            $t->string('reference_column', 80)->nullable();
            $t->string('email_column', 80)->nullable();
            $t->string('received_column', 80);
            $t->string('received_time_column', 80)->nullable();
            $t->string('id_column', 80)->nullable();
            $t->string('date_format', 40)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('postal_import_formats');
    }
};
