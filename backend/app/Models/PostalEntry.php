<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PostalEntry extends Model
{
    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }

    public function competition(): BelongsTo
    {
        return $this->belongsTo(Competition::class);
    }

    protected $table = 'postal_entries';

    protected $guarded = ['id'];
}
