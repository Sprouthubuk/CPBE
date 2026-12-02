<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** SOW 2.19: one recommendation from the AI pricing assistant. Nothing changes until the Client approves it. */
class PricingRecommendation extends Model
{
    public const ACTIONS = [
        'keep' => 'Keep as it is',
        'change_price' => 'Change the ticket price',
        'add_bonus' => 'Add bonus tickets (buy X get Y free)',
        'change_bundles' => 'Change which bundles are on offer',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['figures' => 'array', 'bundle_tier_ids' => 'array', 'decided_at' => 'datetime'];
    }

    public function competition(): BelongsTo
    {
        return $this->belongsTo(Competition::class);
    }

    private static function pounds(int $p): string
    {
        return '£'.number_format($p / 100, 2);
    }

    /** One line saying what it suggests. */
    public function summary(): string
    {
        return match ($this->action) {
            'change_price' => 'Price '.self::pounds((int) ($this->figures['pricePence'] ?? 0)).' → '.self::pounds((int) $this->price_pence),
            'add_bonus' => "Buy {$this->bonus_buy} get {$this->bonus_get} free",
            'change_bundles' => 'Offer bundles: '.implode(', ', array_map(fn ($b) => $b['label'] ?? '#'.$b['id'],
                array_values(array_filter($this->figures['bundles'] ?? [], fn ($b) => in_array($b['id'], $this->bundle_tier_ids ?? [], true))))),
            'keep' => 'No change',
            default => '—',
        };
    }
}

