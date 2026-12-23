<?php

namespace App\Models;

use App\Enums\AirplaneCategoryEnum;
use App\Enums\AirplaneEraEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightSubModeEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Airplane extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'category' => AirplaneCategoryEnum::class,
            'era' => AirplaneEraEnum::class,
            'range_km' => 'integer',
            'speed_kmh' => 'integer',
            'cruise_altitude_ft' => 'integer',
            'base_seats' => 'integer',
            'max_exit_seats' => 'integer',
            'belly_cargo_kg' => 'integer',
            'cargo_capacity_kg' => 'integer',
            'oew_tons' => 'float',
            'mtow_tons' => 'integer',
            'mlw_tons' => 'float',
            'max_payload_kg' => 'integer',
            'max_fuel_kg' => 'integer',
            'fuel_burn_kg_per_km' => 'float',
            'min_runway_level' => 'integer',
            'takeoff_runway_m' => 'integer',
            'landing_runway_m' => 'integer',
            'v_rotate_kts' => 'integer',
            'v_ref_kts' => 'integer',
            'climb_fpm' => 'integer',
            'descent_fpm' => 'integer',
            'cruise_mach' => 'float',
            'max_bank_deg' => 'integer',
            'crew_pilots' => 'integer',
            'crew_cabin' => 'integer',
            'crew_cost_per_hour' => 'integer',
            'check_a_interval_fh' => 'integer',
            'check_c_interval_fh' => 'integer',
            'comfort_rating' => 'integer',
            'purchase_price' => 'integer',
            'maintenance_cost_per_hour' => 'integer',
            'turnaround_minutes' => 'integer',
            'is_used_market_only' => 'boolean',
            'is_p2f_convertible' => 'boolean',
            'p2f_cargo_capacity_kg' => 'integer',
            'p2f_conversion_cost' => 'integer',
            'p2f_conversion_game_hours' => 'integer',
        ];
    }

    public function airlineAirplanes(): HasMany
    {
        return $this->hasMany(AirlineAirplane::class);
    }

    public function getImageUrlAttribute(): string
    {
        return $this->image ? asset($this->image) : asset('img/airplanes/boeing-737-700.jpg');
    }

    public function isCargoOnly(): bool
    {
        return $this->category === AirplaneCategoryEnum::CARGO;
    }

    public function isPrivateJet(): bool
    {
        return $this->category === AirplaneCategoryEnum::PRIVATE;
    }

    /**
     * Strict 2-Mode Separation: zero belly cargo on all passenger/VIP/private/supersonic aircraft.
     */
    public function effectiveCargoKg(): int
    {
        return $this->isCargoOnly() ? (int) $this->cargo_capacity_kg : 0;
    }

    public function defaultFlightMode(): FlightModeEnum
    {
        return $this->isCargoOnly() ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER;
    }

    public function defaultSubMode(): FlightSubModeEnum
    {
        return $this->category?->defaultSubMode() ?? FlightSubModeEnum::REGULAR;
    }

    public function isP2fConvertible(): bool
    {
        return (bool) $this->is_p2f_convertible
            && ! $this->isCargoOnly()
            && (int) $this->p2f_cargo_capacity_kg > 0;
    }

    /**
     * Real-world payload-range structural limit:
     * min(max_payload_kg, (MTOW - OEW) * 1000 - fuel_kg)
     */
    public function maxPayloadAtFuelKg(int $fuelKg): int
    {
        $mtowMinusOewKg = (int) round(max(0.0, (float) $this->mtow_tons - (float) $this->oew_tons) * 1000.0);
        $fuelLimited = max(0, $mtowMinusOewKg - max(0, $fuelKg));

        return min((int) $this->max_payload_kg, $fuelLimited);
    }

    public function densityAltitudeFactor(int $elevationFt): float
    {
        return 1.0 + (max(0, $elevationFt) / 1000.0) * 0.07;
    }

    public function requiredTakeoffRunwayM(int $elevationFt = 0, float $surfaceMultiplier = 1.0): int
    {
        return (int) ceil((int) $this->takeoff_runway_m * $this->densityAltitudeFactor($elevationFt) * max(1.0, $surfaceMultiplier));
    }

    public function requiredLandingRunwayM(int $elevationFt = 0, float $surfaceMultiplier = 1.0, float $faultMultiplier = 1.0): int
    {
        return (int) ceil(
            (int) $this->landing_runway_m
            * $this->densityAltitudeFactor($elevationFt)
            * max(1.0, $surfaceMultiplier)
            * max(1.0, $faultMultiplier)
        );
    }
}
