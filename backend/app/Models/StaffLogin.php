<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** SOW 2.16: one staff login or logout, with the time. Never changed or deleted. */
class StaffLogin extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('The login log is never changed.'));
        static::deleting(fn () => throw new \LogicException('The login log is never changed.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
