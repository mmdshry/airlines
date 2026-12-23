<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MatchWeatherState extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'hub_metars_json' => 'array',
            'diversion_metars_json' => 'array',
            'enroute_storms_json' => 'array',
            'jetstream_json' => 'array',
            'last_updated_at' => 'datetime',
        ];
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function metarFor(string $iata): ?array
    {
        $code = strtoupper($iata);
        $hub = $this->hub_metars_json ?? [];
        if (isset($hub[$code]) && is_array($hub[$code])) {
            return $hub[$code];
        }

        $div = $this->diversion_metars_json ?? [];
        if (isset($div[$code]) && is_array($div[$code])) {
            return $div[$code];
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function activeStorms(): array
    {
        $storms = $this->enroute_storms_json ?? [];
        $nowTs = now()->timestamp;

        return array_values(array_filter($storms, static function (mixed $storm) use ($nowTs): bool {
            if (! is_array($storm)) {
                return false;
            }
            $endsAt = isset($storm['ends_at']) ? strtotime((string) $storm['ends_at']) : null;

            return $endsAt === null || $endsAt > $nowTs;
        }));
    }
}
