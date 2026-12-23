<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Airport extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'elevation_ft' => 'integer',
            'runway_length_m' => 'integer',
            'demand_weight' => 'float',
        ];
    }

    public function matchAirports(): HasMany
    {
        return $this->hasMany(MatchAirport::class);
    }

    public function isSouthernHemisphere(): bool
    {
        return $this->hemisphere === 'south' || $this->latitude < 0;
    }

    public function isNorthernHemisphere(): bool
    {
        return ! $this->isSouthernHemisphere();
    }
}
