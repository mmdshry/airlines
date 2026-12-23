<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DiversionAirport extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'elevation_ft' => 'integer',
            'runway_heading_deg' => 'float',
            'runway_length_m' => 'integer',
            'runway_width_m' => 'integer',
            'threshold_start_json' => 'array',
            'threshold_end_json' => 'array',
            'is_etops_critical' => 'boolean',
        ];
    }

    public function atcRequests(): HasMany
    {
        return $this->hasMany(AtcRequest::class, 'target_diversion_airport_id');
    }

    public function divertedFlights(): HasMany
    {
        return $this->hasMany(Flight::class, 'diverted_to_diversion_airport_id');
    }

    public function groundedAirplanes(): HasMany
    {
        return $this->hasMany(AirlineAirplane::class, 'current_diversion_airport_id');
    }

    public function ilsRank(): int
    {
        return match ($this->ils_category) {
            'CAT_IIIc' => 5,
            'CAT_IIIb' => 4,
            'CAT_IIIa' => 3,
            'CAT_II' => 2,
            default => 1,
        };
    }

    public function supportsIlsCategory(string $required): bool
    {
        $reqRank = match ($required) {
            'CAT_IIIc' => 5,
            'CAT_IIIb' => 4,
            'CAT_IIIa' => 3,
            'CAT_II' => 2,
            default => 1,
        };

        return $this->ilsRank() >= $reqRank;
    }

    public function minVisibilityMeters(): int
    {
        return match ($this->ils_category) {
            'CAT_IIIc' => 0,
            'CAT_IIIb' => 75,
            'CAT_IIIa' => 200,
            'CAT_II' => 350,
            default => 800,
        };
    }

    public function hemisphere(): string
    {
        return $this->latitude < 0 ? 'south' : 'north';
    }
}
