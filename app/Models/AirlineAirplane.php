<?php

namespace App\Models;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\CabinLayoutEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightSubModeEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AirlineAirplane extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'cabin_layout' => CabinLayoutEnum::class,
            'flight_mode' => FlightModeEnum::class,
            'service_tier' => FlightSubModeEnum::class,
            'status' => AirlineAirplaneStatusEnum::class,
            'eco_seats' => 'integer',
            'biz_seats' => 'integer',
            'vip_seats' => 'integer',
            'cargo_capacity_kg' => 'integer',
            'condition' => 'float',
            'total_flight_hours' => 'float',
            'total_flight_cycles' => 'integer',
            'fh_since_check_a' => 'float',
            'fh_since_check_c' => 'float',
            'auto_maintenance_threshold' => 'integer',
            'purchase_value' => 'integer',
            'sale_price' => 'integer',
            'is_starter' => 'boolean',
            'maintenance_ends_at' => 'datetime',
            'p2f_converted_at' => 'datetime',
            'p2f_completes_at' => 'datetime',
        ];
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function ownerAirline(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'owner_airline_id');
    }

    public function operatorAirline(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'operator_airline_id');
    }

    public function airplane(): BelongsTo
    {
        return $this->belongsTo(Airplane::class);
    }

    public function currentAirport(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'current_match_airport_id');
    }

    public function currentDiversionAirport(): BelongsTo
    {
        return $this->belongsTo(DiversionAirport::class, 'current_diversion_airport_id');
    }

    public function activeSchedule(): HasOne
    {
        return $this->hasOne(FlightSchedule::class)->where('is_active', true);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(FlightSchedule::class);
    }

    public function flights(): HasMany
    {
        return $this->hasMany(Flight::class);
    }

    public function activeLease(): HasOne
    {
        return $this->hasOne(AircraftLease::class)->where('status', 'active');
    }

    public function isP2fConverted(): bool
    {
        return $this->p2f_converted_at !== null;
    }

    public function isP2fConverting(): bool
    {
        return $this->status === AirlineAirplaneStatusEnum::P2F_CONVERTING;
    }

    public function isGroundedAtDiversion(): bool
    {
        return $this->current_diversion_airport_id !== null
            || $this->status === AirlineAirplaneStatusEnum::DIVERTED_GROUNDED;
    }

    /**
     * Strict 2-Mode Resolution:
     * CARGO if native cargo category OR formally P2F-converted OR explicitly stored as CARGO;
     * otherwise PASSENGER.
     */
    public function effectiveFlightMode(): FlightModeEnum
    {
        if (
            $this->isP2fConverted()
            || $this->flight_mode === FlightModeEnum::CARGO
            || ($this->airplane?->isCargoOnly() ?? false)
        ) {
            return FlightModeEnum::CARGO;
        }

        return FlightModeEnum::PASSENGER;
    }

    public function effectiveSubMode(): FlightSubModeEnum
    {
        if ($this->effectiveFlightMode() === FlightModeEnum::CARGO) {
            return FlightSubModeEnum::CARGO;
        }

        if (
            ($this->airplane?->isPrivateJet() ?? false)
            || ($this->cabin_layout?->isVipOnly() ?? false)
            || $this->service_tier === FlightSubModeEnum::VIP
        ) {
            return FlightSubModeEnum::VIP;
        }

        return FlightSubModeEnum::REGULAR;
    }

    public function totalSeats(): int
    {
        return $this->eco_seats + $this->biz_seats + $this->vip_seats;
    }

    public function effectiveTotalSeats(): int
    {
        return $this->effectiveFlightMode() === FlightModeEnum::CARGO ? 0 : $this->totalSeats();
    }

    public function effectiveCargoCapacityKg(): int
    {
        return $this->effectiveFlightMode() === FlightModeEnum::CARGO ? (int) $this->cargo_capacity_kg : 0;
    }

    public function canCarryPassengers(): bool
    {
        return $this->effectiveFlightMode() === FlightModeEnum::PASSENGER && $this->totalSeats() > 0;
    }

    public function canCarryCargo(): bool
    {
        return $this->effectiveFlightMode() === FlightModeEnum::CARGO && (int) $this->cargo_capacity_kg > 0;
    }

    public function canFlyVipCharter(): bool
    {
        return $this->effectiveSubMode() === FlightSubModeEnum::VIP && (int) $this->vip_seats > 0;
    }

    public function needsCheckA(): bool
    {
        $interval = (int) ($this->airplane?->check_a_interval_fh ?? config('game.maintenance.check_a_interval_fh_default', 500));

        return $this->fh_since_check_a >= $interval;
    }

    public function needsCheckC(): bool
    {
        $interval = (int) ($this->airplane?->check_c_interval_fh ?? config('game.maintenance.check_c_interval_fh_default', 6000));

        return $this->fh_since_check_c >= $interval;
    }

    public function depreciatedValue(): int
    {
        $base = $this->airplane?->purchase_price ?? $this->purchase_value;
        $isUsedClassic = (bool) ($this->airplane?->is_used_market_only ?? false);

        if ($isUsedClassic) {
            $deltaFh = max(0.0, (float) $this->total_flight_hours - 3_200.0);
            $ageFactor = exp(-0.00018 * $deltaFh);
            $conditionFactor = max(0.05, min(1.0, ((float) $this->condition) / 82.0));
        } else {
            $ageFactor = exp(-0.00018 * max(0.0, (float) $this->total_flight_hours));
            $conditionFactor = max(0.05, min(1.0, ((float) $this->condition) / 100.0));
        }

        return (int) round($base * (0.35 + (0.65 * $conditionFactor * $ageFactor)));
    }
}
