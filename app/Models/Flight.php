<?php

namespace App\Models;

use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Enums\FlightSubModeEnum;
use App\Enums\FlightTypeEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Flight extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => FlightStatusEnum::class,
            'flight_type' => FlightTypeEnum::class,
            'flight_mode' => FlightModeEnum::class,
            'service_tier' => FlightSubModeEnum::class,
            'emergency_type' => EmergencyTypeEnum::class,
            'distance_km' => 'integer',
            'direct_distance_km' => 'integer',
            'detour_distance_km' => 'integer',
            'duration_game_minutes' => 'integer',
            'detour_minutes' => 'integer',
            'waypoints_json' => 'array',
            'trajectory_json' => 'array',
            'route_version' => 'integer',
            'flown_history_json' => 'array',
            'avoided_countries_json' => 'array',
            'holding_fix_json' => 'array',
            'eco_price' => 'float',
            'biz_price' => 'float',
            'vip_price' => 'float',
            'general_cargo_rate' => 'float',
            'express_cargo_rate' => 'float',
            'booked_eco' => 'integer',
            'booked_biz' => 'integer',
            'booked_vip' => 'integer',
            'booked_general_cargo_kg' => 'integer',
            'booked_express_cargo_kg' => 'integer',
            'transit_pax' => 'integer',
            'transit_cargo_kg' => 'integer',
            'gross_revenue' => 'integer',
            'passenger_revenue' => 'integer',
            'vip_revenue' => 'integer',
            'cargo_revenue' => 'integer',
            'fuel_cost' => 'integer',
            'detour_fuel_cost' => 'integer',
            'return_fuel_cost' => 'integer',
            'return_refund_cost' => 'integer',
            'landing_fee_cost' => 'integer',
            'pax_terminal_fee_cost' => 'integer',
            'cargo_handling_fee_cost' => 'integer',
            'overflight_nav_fee_cost' => 'integer',
            'catering_handling_cost' => 'integer',
            'gate_parking_fee_cost' => 'integer',
            'service_fee_cost' => 'integer',
            'transit_fee_cost' => 'integer',
            'crew_cost' => 'integer',
            'maintenance_reserve_cost' => 'integer',
            'insurance_cost' => 'integer',
            'emergency_diversion_cost' => 'integer',
            'net_profit' => 'integer',
            'is_revenue_settled' => 'boolean',
            'departed_at' => 'datetime',
            'taxi_out_at' => 'datetime',
            'airborne_at' => 'datetime',
            'landed_at' => 'datetime',
            'touchdown_at' => 'datetime',
            'arrived_gate_at' => 'datetime',
            'return_started_at' => 'datetime',
            'emergency_started_at' => 'datetime',
            'emergency_deadline_at' => 'datetime',
            'holding_until' => 'datetime',
            'return_origin_lat' => 'float',
            'return_origin_lng' => 'float',
            'assigned_cruise_alt_ft' => 'integer',
            'cleared_cruise_alt_ft' => 'integer',
            'tcas_altitude_offset_ft' => 'integer',
            'tcas_target_alt_ft' => 'integer',
            'tcas_alert_until' => 'datetime',
            'fuel_loaded_kg' => 'integer',
            'fuel_reserve_pct' => 'integer',
            'fuel_burn_rate_kg_per_km' => 'float',
            'fuel_extra_burned_kg' => 'integer',
            'gate_index' => 'integer',
            'wind_component_kts' => 'integer',
            'live_vs_fpm' => 'integer',
            'live_gs_kts' => 'integer',
            'live_ias_kts' => 'integer',
            'live_mach' => 'float',
            'speed_mode' => 'string',
            'has_priority_approach' => 'boolean',
            'atc_cooldowns_json' => 'array',
            'crash_lat' => 'float',
            'crash_lng' => 'float',
            'crashed_at' => 'datetime',
            'delay_minutes' => 'integer',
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

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(FlightSchedule::class, 'flight_schedule_id');
    }

    public function freightOrder(): BelongsTo
    {
        return $this->belongsTo(FreightOrder::class);
    }

    public function airlineAirplane(): BelongsTo
    {
        return $this->belongsTo(AirlineAirplane::class);
    }

    public function originAirport(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'origin_match_airport_id');
    }

    public function destinationAirport(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'destination_match_airport_id');
    }

    public function divertedFromAirport(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'diverted_from_match_airport_id');
    }

    public function divertedToMatchAirport(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'diverted_to_match_airport_id');
    }

    public function divertedToDiversionAirport(): BelongsTo
    {
        return $this->belongsTo(DiversionAirport::class, 'diverted_to_diversion_airport_id');
    }

    public function atcTransmissions(): HasMany
    {
        return $this->hasMany(AtcTransmission::class)->orderBy('id');
    }

    public function atcRequests(): HasMany
    {
        return $this->hasMany(AtcRequest::class)->orderByDesc('id');
    }

    public function totalPassengers(): int
    {
        return $this->booked_eco + $this->booked_biz + $this->booked_vip;
    }

    public function totalCargoKg(): int
    {
        return $this->booked_general_cargo_kg + $this->booked_express_cargo_kg;
    }

    public function isCargo(): bool
    {
        return $this->flight_mode === FlightModeEnum::CARGO
            || ($this->flight_type?->isCargo() ?? false);
    }

    public function isPassenger(): bool
    {
        return ! $this->isCargo();
    }

    public function isVip(): bool
    {
        return $this->service_tier === FlightSubModeEnum::VIP
            || ($this->flight_type?->isVip() ?? false);
    }

    public function hasActiveEmergency(): bool
    {
        return $this->emergency_type !== null
            && ($this->status?->isActiveAirborne() ?? false);
    }

    public function isDiverting(): bool
    {
        return $this->status === FlightStatusEnum::DIVERTING;
    }

    public function isHolding(): bool
    {
        return $this->status === FlightStatusEnum::HOLDING
            || ($this->holding_until !== null && $this->holding_until->isFuture());
    }

    public function activeSpeedMode(): string
    {
        $mode = strtolower(trim((string) ($this->speed_mode ?? 'normal')));

        return in_array($mode, ['econ', 'normal', 'high_speed'], true)
            ? $mode
            : 'normal';
    }

    public function hasPriorityApproach(): bool
    {
        return (bool) $this->has_priority_approach;
    }

    public function cooldownRemainingSeconds(string $key, ?CarbonInterface $now = null): int
    {
        $cooldowns = is_array($this->atc_cooldowns_json) ? $this->atc_cooldowns_json : [];
        $until = $cooldowns[$key] ?? null;

        if ($until === null || $until === '') {
            return 0;
        }

        $nowRef = $now ?? now();
        $nowTs = $nowRef->getTimestamp();

        if (is_numeric($until)) {
            $num = (float) $until;
            if ($num > 10_000_000_000) {
                return max(0, (int) ceil(($num - $nowRef->getTimestampMs()) / 1000.0));
            }

            return max(0, (int) ceil($num) - $nowTs);
        }

        try {
            $parsed = Carbon::parse((string) $until);

            return max(0, $parsed->getTimestamp() - $nowTs);
        } catch (\Throwable) {
            return 0;
        }
    }

    public function totalOperatingCosts(): int
    {
        return (int) (
            $this->fuel_cost
            + $this->detour_fuel_cost
            + $this->return_fuel_cost
            + $this->landing_fee_cost
            + $this->pax_terminal_fee_cost
            + $this->cargo_handling_fee_cost
            + $this->overflight_nav_fee_cost
            + $this->catering_handling_cost
            + $this->gate_parking_fee_cost
            + $this->service_fee_cost
            + $this->transit_fee_cost
            + $this->crew_cost
            + $this->maintenance_reserve_cost
            + $this->insurance_cost
            + $this->emergency_diversion_cost
            + $this->return_refund_cost
        );
    }
}
