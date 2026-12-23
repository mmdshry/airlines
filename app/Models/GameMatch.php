<?php

namespace App\Models;

use App\Enums\MatchStatusEnum;
use App\Enums\MatchTypeEnum;
use App\Enums\SeasonEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class GameMatch extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'type' => MatchTypeEnum::class,
            'status' => MatchStatusEnum::class,
            'current_season' => SeasonEnum::class,
            'duration_days' => 'integer',
            'duration_minutes' => 'integer',
            'time_scale' => 'integer',
            'speed_multiplier' => 'float',
            'is_paused' => 'boolean',
            'paused_at' => 'datetime',
            'max_players' => 'integer',
            'starting_cash' => 'integer',
            'game_clock_minutes' => 'integer',
            'global_fuel_index' => 'float',
            'ai_config' => 'array',
            'scheduled_start_at' => 'datetime',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'last_tick_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'winner_airline_id');
    }

    public function airlines(): HasMany
    {
        return $this->hasMany(Airline::class);
    }

    public function airlineAirplanes(): HasMany
    {
        return $this->hasMany(AirlineAirplane::class);
    }

    public function matchAirports(): HasMany
    {
        return $this->hasMany(MatchAirport::class);
    }

    public function routeContracts(): HasMany
    {
        return $this->hasMany(RouteContract::class);
    }

    public function demandPools(): HasMany
    {
        return $this->hasMany(RouteDemandPool::class);
    }

    public function flightSchedules(): HasMany
    {
        return $this->hasMany(FlightSchedule::class);
    }

    public function flights(): HasMany
    {
        return $this->hasMany(Flight::class);
    }

    public function freightOrders(): HasMany
    {
        return $this->hasMany(FreightOrder::class);
    }

    public function leases(): HasMany
    {
        return $this->hasMany(AircraftLease::class);
    }

    public function alliances(): HasMany
    {
        return $this->hasMany(Alliance::class);
    }

    public function sanctions(): HasMany
    {
        return $this->hasMany(Sanction::class);
    }

    public function notams(): HasMany
    {
        return $this->hasMany(Notam::class);
    }

    public function atcTransmissions(): HasMany
    {
        return $this->hasMany(AtcTransmission::class);
    }

    public function atcRequests(): HasMany
    {
        return $this->hasMany(AtcRequest::class);
    }

    public function weatherState(): HasOne
    {
        return $this->hasOne(MatchWeatherState::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(MatchEvent::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MatchMessage::class);
    }

    public function isSingleplayer(): bool
    {
        return $this->type === MatchTypeEnum::SINGLEPLAYER;
    }

    /**
     * Effective game-seconds per real-second:
     * time_scale (default 60) * speed_multiplier (0.0167 => ~1x real-time, 1.0 => 60x, 4.0 => 240x).
     */
    public function effectiveTimeScale(): float
    {
        $base = max(1.0, (float) ($this->time_scale ?: 60));
        $mult = max(0.0167, (float) ($this->speed_multiplier ?: 1.0));

        return round($base * $mult, 4);
    }

    public function effectiveSpeedLabel(): string
    {
        $x = (int) round($this->effectiveTimeScale());

        return $x <= 1 ? '1x (واقعی)' : "{$x}x";
    }

    public function totalRealDurationMinutes(): int
    {
        return $this->duration_minutes
            ? max(1, (int) $this->duration_minutes)
            : max(1, (int) $this->duration_days) * 1440;
    }

    public function remainingRealSeconds(): int
    {
        if (! $this->ends_at) {
            return 0;
        }
        $ref = ($this->is_paused && $this->paused_at) ? $this->paused_at : now();

        return max(0, (int) $ref->diffInSeconds($this->ends_at, false));
    }

    public function gameDay(): int
    {
        return (int) floor($this->game_clock_minutes / 1440) + 1;
    }

    public function gameHourOfDay(): int
    {
        return (int) floor(($this->game_clock_minutes % 1440) / 60);
    }

    public function formattedGameClock(): string
    {
        $day = $this->gameDay();
        $hour = str_pad((string) $this->gameHourOfDay(), 2, '0', STR_PAD_LEFT);
        $min = str_pad((string) ($this->game_clock_minutes % 60), 2, '0', STR_PAD_LEFT);

        return "روز {$day} — {$hour}:{$min}";
    }
}
