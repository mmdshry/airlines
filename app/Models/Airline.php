<?php

namespace App\Models;

use App\Enums\AiDifficultyEnum;
use App\Enums\AiPersonaEnum;
use Bavix\Wallet\Interfaces\Wallet;
use Bavix\Wallet\Traits\HasWallet;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Airline extends Model implements Wallet
{
    use HasFactory, HasWallet;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_ai' => 'boolean',
            'ai_difficulty' => AiDifficultyEnum::class,
            'ai_persona' => AiPersonaEnum::class,
            'ai_memory' => 'array',
            'reputation' => 'float',
            'diplomatic_score' => 'float',
            'loan_balance' => 'integer',
            'net_worth_cached' => 'integer',
            'rank_cached' => 'integer',
            'elo_before' => 'integer',
            'elo_after' => 'integer',
            'elo_delta' => 'integer',
            'is_bankrupt_grace' => 'boolean',
            'grace_ends_at' => 'datetime',
            'last_chat_read_at' => 'datetime',
        ];
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function alliance(): BelongsTo
    {
        return $this->belongsTo(Alliance::class);
    }

    public function homeAirport(): HasOne
    {
        return $this->hasOne(MatchAirport::class, 'owner_airline_id');
    }

    public function ownedAirplanes(): HasMany
    {
        return $this->hasMany(AirlineAirplane::class, 'owner_airline_id');
    }

    public function operatedAirplanes(): HasMany
    {
        return $this->hasMany(AirlineAirplane::class, 'operator_airline_id');
    }

    public function flightSchedules(): HasMany
    {
        return $this->hasMany(FlightSchedule::class);
    }

    public function flights(): HasMany
    {
        return $this->hasMany(Flight::class);
    }

    public function proposedContracts(): HasMany
    {
        return $this->hasMany(RouteContract::class, 'proposer_airline_id');
    }

    public function receivedContracts(): HasMany
    {
        return $this->hasMany(RouteContract::class, 'target_airline_id');
    }

    public function getLogoUrlAttribute(): string
    {
        return $this->logo ? asset($this->logo) : asset('img/airlines/Logo_IranAir2022.png');
    }

    public function aiBadgeLabel(): ?string
    {
        if (! $this->is_ai) {
            return null;
        }
        $persona = $this->ai_persona?->labelFa() ?? 'هوش مصنوعی';
        $diff = $this->ai_difficulty?->labelFa() ?? 'حرفه‌ای';

        return "AI • {$persona} • {$diff}";
    }
}
