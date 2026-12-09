<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SOW 2.21 (9 Dec 2026): each contact and complaint has a reference number, a status, notes, the Client's response
 * and the dates and times. Notes are append-only, like the admin log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_messages', function (Blueprint $t) {
            $t->string('reference', 12)->nullable()->unique();
            $t->string('kind', 10)->default('contact'); // contact | complaint
            $t->string('status', 12)->default('new'); // new | in_progress | resolved | closed
            $t->string('order_number', 40)->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->text('response')->nullable();
            $t->timestamp('responded_at')->nullable();
            $t->foreignId('responded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('closed_at')->nullable();
            $t->index(['status', 'kind']);
        });
        // Messages from before this change: a reference each, and "resolved" if they were marked handled.
        foreach (DB::table('contact_messages')->select('id', 'handled_at', 'topic')->orderBy('id')->get() as $m) {
            DB::table('contact_messages')->where('id', $m->id)->update([
                'reference' => 'M'.str_pad((string) $m->id, 6, '0', STR_PAD_LEFT),
                'kind' => stripos((string) $m->topic, 'complain') !== false ? 'complaint' : 'contact',
                'status' => $m->handled_at ? 'resolved' : 'new',
            ]);
        }

        Schema::create('contact_message_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('contact_message_id')->constrained()->cascadeOnDelete();
            $t->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $t->text('note');
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_message_notes');
        Schema::table('contact_messages', function (Blueprint $t) {
            $t->dropConstrainedForeignId('user_id');
            $t->dropConstrainedForeignId('responded_by');
            $t->dropIndex(['status', 'kind']);
            $t->dropUnique(['reference']);
            $t->dropColumn(['reference', 'kind', 'status', 'order_number', 'response', 'responded_at', 'closed_at']);
        });
    }
};
