<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Sanction extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'penalty_paid' => 'integer',
            'lift_fee_paid' => 'integer',
            'cost_breakdown' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'lifted_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function imposer(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'imposer_airline_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'target_airline_id');
    }
}
