<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RouteDemandPool extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'distance_km' => 'integer',
            'economy_pax' => 'integer',
            'business_pax' => 'integer',
            'vip_pax' => 'integer',
            'general_cargo_kg' => 'integer',
            'express_cargo_kg' => 'integer',
            'last_regenerated_game_min' => 'integer',
        ];
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function originAirport(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'origin_match_airport_id');
    }

    public function destinationAirport(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'destination_match_airport_id');
    }
}
