<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** SOW 2.21: a contact or complaint from the website form, with its reference, status, notes and response. */
class ContactMessage extends Model
{
    public const KINDS = ['contact' => 'Contact', 'complaint' => 'Complaint'];

    public const STATUSES = ['new' => 'New', 'in_progress' => 'In progress', 'resolved' => 'Resolved', 'closed' => 'Closed'];

    protected $table = 'contact_messages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['handled_at' => 'datetime', 'responded_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (ContactMessage $m) {
            $m->reference ??= self::newReference($m->kind === 'complaint' ? 'C' : 'M');
        });
        // "Handled" (used by the dashboard and alerts) follows the status: resolved or closed.
        static::saving(function (ContactMessage $m) {
            if ($m->isDirty('status')) {
                $done = in_array($m->status, ['resolved', 'closed'], true);
                $m->handled_at = $done ? ($m->handled_at ?? now()) : null;
                $m->closed_at = $m->status === 'closed' ? ($m->closed_at ?? now()) : null;
            }
        });
    }

    /** M or C, then 7 letters and digits that can't be mistaken for each other (no 0/O, 1/I/L). */
    public static function newReference(string $prefix): string
    {
        do {
            $ref = $prefix.collect(range(1, 7))->map(fn () => Str::of('23456789ABCDEFGHJKMNPQRSTUVWXYZ')->charAt(random_int(0, 30)))->implode('');
        } while (self::query()->where('reference', $ref)->exists());

        return $ref;
    }

    public function notes(): HasMany
    {
        return $this->hasMany(ContactMessageNote::class)->orderBy('id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }
}
