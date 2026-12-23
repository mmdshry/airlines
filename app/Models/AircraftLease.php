<?php

namespace App\Models;

use App\Enums\LeaseStatusEnum;
use App\Enums\LeaseTypeEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AircraftLease extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'lease_type' => LeaseTypeEnum::class,
            'status' => LeaseStatusEnum::class,
            'deposit_amount' => 'integer',
            'hourly_rate' => 'integer',
            'duration_game_days' => 'integer',
            'starts_at_game_min' => 'integer',
            'ends_at_game_min' => 'integer',
            'last_billed_game_min' => 'integer',
        ];
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function lessorAirline(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'lessor_airline_id');
    }

    public function lesseeAirline(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'lessee_airline_id');
    }

    public function airlineAirplane(): BelongsTo
    {
        return $this->belongsTo(AirlineAirplane::class);
    }
}
