<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminAction extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['detail' => 'array'];
    }

    public static function record(User $admin, string $action, ?string $subject, ?string $reason, array $detail = []): void
    {
        // The columns hold 120 and 300 characters: a longer note (a dispute's can be 1,000) keeps its start, never fails.
        static::query()->create(['admin_id' => $admin->id, 'action' => mb_substr($action, 0, 60), 'subject' => $subject === null ? null : mb_substr($subject, 0, 120),
            'reason' => $reason === null ? null : mb_substr($reason, 0, 300), 'detail' => $detail]);
    }

    protected $table = 'admin_actions';

    protected $guarded = ['id'];
}
