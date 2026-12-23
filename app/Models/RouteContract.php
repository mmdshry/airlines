<?php

namespace App\Models;

use App\Enums\FlightModeEnum;
use App\Enums\RouteContractStatusEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RouteContract extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => RouteContractStatusEnum::class,
            'negotiation_round' => 'integer',
            'contract_price' => 'integer',
            'landing_fee_per_ton' => 'integer',
            'revenue_share_pct' => 'float',
            'pax_fee_discount_pct' => 'float',
            'cargo_fee_discount_pct' => 'float',
            'landing_fee_discount_pct' => 'float',
            'is_exclusive' => 'boolean',
            'is_reciprocal' => 'boolean',
            'passenger_rights' => 'boolean',
            'cargo_rights' => 'boolean',
            'allocated_slots' => 'integer',
            'duration_game_days' => 'integer',
            'offer_expires_at' => 'datetime',
            'starts_at_game_min' => 'integer',
            'ends_at_game_min' => 'integer',
        ];
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function proposerAirline(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'proposer_airline_id');
    }

    public function targetAirline(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'target_airline_id');
    }

    public function lastActorAirline(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'last_actor_airline_id');
    }

    public function originAirport(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'origin_match_airport_id');
    }

    public function destinationAirport(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'destination_match_airport_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(FlightSchedule::class);
    }

    public function isPendingDecisionBy(Airline $airline): bool
    {
        if (! in_array($this->status, [RouteContractStatusEnum::PENDING, RouteContractStatusEnum::COUNTERED], true)) {
            return false;
        }

        if ($this->last_actor_airline_id === $airline->id) {
            return false;
        }

        return $this->proposer_airline_id === $airline->id || $this->target_airline_id === $airline->id;
    }

    public function canAirlineFly(Airline $airline): bool
    {
        if ($this->status !== RouteContractStatusEnum::ACTIVE) {
            return false;
        }

        if ($this->proposer_airline_id === $airline->id) {
            return true;
        }

        return $this->is_reciprocal && $this->target_airline_id === $airline->id;
    }

    public function allowsPassenger(): bool
    {
        return (bool) $this->passenger_rights;
    }

    public function allowsCargo(): bool
    {
        return (bool) $this->cargo_rights;
    }

    public function allowsFlightMode(FlightModeEnum $mode): bool
    {
        return $mode === FlightModeEnum::CARGO ? $this->allowsCargo() : $this->allowsPassenger();
    }
}
