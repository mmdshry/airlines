<?php

namespace App\Models;

use App\Enums\FlightModeEnum;
use App\Enums\FlightSubModeEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FlightSchedule extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'flight_mode' => FlightModeEnum::class,
            'service_tier' => FlightSubModeEnum::class,
            'eco_price' => 'float',
            'biz_price' => 'float',
            'vip_price' => 'float',
            'general_cargo_rate_per_kg' => 'float',
            'express_cargo_rate_per_kg' => 'float',
            'fuel_reserve_pct' => 'integer',
            'is_active' => 'boolean',
            'next_departure_at' => 'datetime',
        ];
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function airline(): BelongsTo
    {
        return $this->belongsTo(Airline::class);
    }

    public function routeContract(): BelongsTo
    {
        return $this->belongsTo(RouteContract::class);
    }

    public function airlineAirplane(): BelongsTo
    {
        return $this->belongsTo(AirlineAirplane::class);
    }

    public function outboundOrigin(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'outbound_origin_id');
    }

    public function outboundDestination(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'outbound_destination_id');
    }

    public function flights(): HasMany
    {
        return $this->hasMany(Flight::class);
    }

    public function isCargo(): bool
    {
        return $this->flight_mode === FlightModeEnum::CARGO;
    }

    public function isPassenger(): bool
    {
        return $this->flight_mode !== FlightModeEnum::CARGO;
    }

    public function isVip(): bool
    {
        return $this->service_tier === FlightSubModeEnum::VIP;
    }
}
