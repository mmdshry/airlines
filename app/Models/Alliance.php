<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Alliance extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'codeshare_discount_pct' => 'float',
        ];
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function leader(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'leader_airline_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(AllianceMember::class);
    }

    public function airlines(): HasMany
    {
        return $this->hasMany(Airline::class);
    }
}
