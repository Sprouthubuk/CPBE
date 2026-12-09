<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A cost the platform can't see by itself (SOW 2.14), marked actual, estimated or forecast. */
class CostEntry extends Model
{
    public const CATEGORIES = ['prizes' => 'Prizes', 'marketing' => 'Marketing / ad spend', 'payment_fees' => 'Payment fees', 'operating' => 'Running costs', 'other' => 'Other'];

    public const BASES = ['actual' => 'Actual (verified)', 'estimated' => 'Estimated', 'forecast' => 'Forecast'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    /**
     * Costs change the profit figures, so every change made by a person is in the admin log (Admin → Audit).
     * Spend brought in automatically from Meta and Google (no one signed in) isn't.
     */
    protected static function booted(): void
    {
        $log = function (string $action, CostEntry $c, array $detail = []) {
            $who = auth()->user();
            if ($who instanceof User) {
                AdminAction::record($who, $action, (string) $c->id, null, $detail + ['amount_pence' => (int) $c->amount_pence, 'category' => $c->category]);
            }
        };
        static::created(fn (CostEntry $c) => $log('cost.added', $c));
        static::updated(function (CostEntry $c) use ($log) {
            $changes = [];
            foreach (array_keys($c->getChanges()) as $key) {
                if ($key !== 'updated_at') {
                    $changes[$key] = [$c->getOriginal($key) instanceof \DateTimeInterface ? $c->getOriginal($key)->format('Y-m-d') : $c->getOriginal($key), $c->getAttribute($key) instanceof \DateTimeInterface ? $c->getAttribute($key)->format('Y-m-d') : $c->getAttribute($key)];
                }
            }
            if ($changes) {
                $log('cost.changed', $c, ['changes' => $changes]);
            }
        });
        static::deleted(fn (CostEntry $c) => $log('cost.removed', $c));
    }
}
