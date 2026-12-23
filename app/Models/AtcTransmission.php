<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AtcTransmission extends Model
{
    use HasFactory;

    protected $guarded = [];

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

    public function matchAirport(): BelongsTo
    {
        return $this->belongsTo(MatchAirport::class);
    }

    public function atcRequest(): BelongsTo
    {
        return $this->belongsTo(AtcRequest::class);
    }
}
