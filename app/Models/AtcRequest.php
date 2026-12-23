<?php

namespace App\Models;

use App\Enums\AtcRequestStatusEnum;
use App\Enums\AtcRequestTypeEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AtcRequest extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'request_type' => AtcRequestTypeEnum::class,
            'status' => AtcRequestStatusEnum::class,
            'priority' => 'integer',
            'payload_json' => 'array',
            'response_json' => 'array',
            'requested_at' => 'datetime',
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function flight(): BelongsTo
    {
        return $this->belongsTo(Flight::class);
    }

    public function airline(): BelongsTo
    {
        return $this->belongsTo(Airline::class);
    }

    public function targetMatchAirport(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class, 'target_match_airport_id');
    }

    public function targetDiversionAirport(): BelongsTo
    {
        return $this->belongsTo(DiversionAirport::class, 'target_diversion_airport_id');
    }

    public function responderAirline(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'responder_airline_id');
    }

    public function transmissions(): HasMany
    {
        return $this->hasMany(AtcTransmission::class);
    }

    public function isPending(): bool
    {
        return $this->status === AtcRequestStatusEnum::PENDING;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isEmergency(): bool
    {
        return $this->request_type?->isEmergency() ?? false;
    }

    public function remainingSeconds(): int
    {
        if (! $this->isPending() || ! $this->expires_at) {
            return 0;
        }

        return max(0, (int) now()->diffInSeconds($this->expires_at, false));
    }
}
