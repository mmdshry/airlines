<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MatchAirport extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'runway_level' => 'integer',
            'ils_level' => 'integer',
            'passenger_terminal_level' => 'integer',
            'cargo_terminal_level' => 'integer',
            'transit_hub_level' => 'integer',
            'mro_level' => 'integer',
            'used_slots' => 'integer',
            'used_pax_slots' => 'integer',
            'used_cargo_slots' => 'integer',
            'max_slots' => 'integer',
            'pax_slots' => 'integer',
            'cargo_slots' => 'integer',
            'default_landing_fee_per_ton' => 'integer',
            'pax_terminal_fee' => 'integer',
            'cargo_handling_fee' => 'integer',
            'default_revenue_share_pct' => 'float',
            'default_transit_fee_per_pax' => 'integer',
            'total_upgrade_invested' => 'integer',
            'event_pax_multiplier' => 'float',
            'event_cargo_multiplier' => 'float',
            'event_boost_until' => 'datetime',
            'storm_until' => 'datetime',
        ];
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function airport(): BelongsTo
    {
        return $this->belongsTo(Airport::class);
    }

    public function ownerAirline(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'owner_airline_id');
    }

    public function departingFlights(): HasMany
    {
        return $this->hasMany(Flight::class, 'origin_match_airport_id');
    }

    public function arrivingFlights(): HasMany
    {
        return $this->hasMany(Flight::class, 'destination_match_airport_id');
    }

    public function notams(): HasMany
    {
        return $this->hasMany(Notam::class);
    }

    public function atcRequests(): HasMany
    {
        return $this->hasMany(AtcRequest::class, 'target_match_airport_id');
    }

    public function activeNotam(): ?Notam
    {
        return $this->notams()
            ->where('is_active', true)
            ->where('ends_at', '>', now())
            ->latest('id')
            ->first();
    }

    public function isUnderNotam(): bool
    {
        return $this->notams()
            ->where('is_active', true)
            ->where('ends_at', '>', now())
            ->exists();
    }

    public function isNeutral(): bool
    {
        return $this->owner_airline_id === null;
    }

    public function isUnderStorm(): bool
    {
        return $this->storm_until !== null && $this->storm_until->isFuture();
    }

    public function availableSlots(): int
    {
        return max(0, (int) $this->max_slots - (int) $this->used_slots);
    }

    public function availablePaxSlots(): int
    {
        return max(0, (int) $this->pax_slots - (int) $this->used_pax_slots);
    }

    public function availableCargoSlots(): int
    {
        return max(0, (int) $this->cargo_slots - (int) $this->used_cargo_slots);
    }

    public function maxSupportedRunwayLevel(): int
    {
        return min(3, (int) $this->runway_level);
    }

    public function runwayLengthM(): int
    {
        return (int) ($this->airport?->runway_length_m ?? 3800);
    }

    public function hasParallelRunway(): bool
    {
        return (int) $this->runway_level >= 2;
    }

    public function ilsCategory(): string
    {
        $lvl = max(1, min(4, (int) max($this->ils_level, $this->runway_level)));

        return (string) config("game.airport_modules.runway_atc.{$lvl}.ils_category", 'CAT_I');
    }

    public function minVisibilityMeters(): int
    {
        $lvl = max(1, min(4, (int) max($this->ils_level, $this->runway_level)));

        return (int) config("game.airport_modules.runway_atc.{$lvl}.min_visibility_m", 800);
    }

    public function effectiveMroLevel(): int
    {
        return max(1, min(4, (int) max($this->mro_level, $this->transit_hub_level, 1)));
    }

    public function supportsP2fConversion(): bool
    {
        $lvl = $this->effectiveMroLevel();

        return (bool) config("game.airport_modules.mro_hangar.{$lvl}.p2f_enabled", $lvl >= 2);
    }
}
