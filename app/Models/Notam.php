<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Notam extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'duration_minutes' => 'integer',
            'cost_paid' => 'integer',
            'cancel_fee_paid' => 'integer',
            'cost_breakdown' => 'array',
            'affected_flights_count' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cooldown_ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function issuerAirline(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'issuer_airline_id');
    }

    public function matchAirport(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'match_airport_id');
    }

    public function isCurrentlyActive(): bool
    {
        return $this->is_active && $this->ends_at !== null && $this->ends_at->isFuture();
    }
}
