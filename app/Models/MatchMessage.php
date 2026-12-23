<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MatchMessage extends Model
{
    use HasFactory;

    protected $guarded = [];

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'sender_airline_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'recipient_airline_id');
    }
}
