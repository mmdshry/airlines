<?php

namespace App\Models;

use App\Enums\FlightModeEnum;
use App\Enums\FlightSubModeEnum;
use App\Enums\FreightOrderStatusEnum;
use App\Enums\FreightOrderTypeEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FreightOrder extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'order_type' => FreightOrderTypeEnum::class,
            'flight_mode' => FlightModeEnum::class,
            'service_tier' => FlightSubModeEnum::class,
            'status' => FreightOrderStatusEnum::class,
            'distance_km' => 'integer',
            'weight_kg' => 'integer',
            'vip_pax_count' => 'integer',
            'base_reward' => 'integer',
            'failure_penalty' => 'integer',
            'deadline_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (FreightOrder $order): void {
            if ($order->order_type !== null) {
                $order->flight_mode = $order->order_type->flightMode();
                $order->service_tier = $order->order_type->subMode();
            }
        });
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

    public function claimedByAirline(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'claimed_by_airline_id');
    }

    public function assignedFlight(): BelongsTo
    {
        return $this->belongsTo(Flight::class, 'assigned_flight_id');
    }

    public function isCargo(): bool
    {
        return $this->order_type !== null
            ? $this->order_type->isCargo()
            : ($this->flight_mode === FlightModeEnum::CARGO);
    }

    public function isVipCharter(): bool
    {
        return $this->order_type !== null
            ? $this->order_type->isVipPassenger()
            : ($this->service_tier === FlightSubModeEnum::VIP);
    }
}
