<?php

namespace App\Services;

use App\Models\Airline;
use App\Models\AirlineAirplane;
use App\Models\Airplane;
use App\Models\Airport;
use App\Models\MatchAirport;

class GeoCalculator
{
    public const EARTH_RADIUS_KM = 6371.0;

    public const KTS_TO_KMH = 1.852;

    public const KM_TO_NM = 0.5399568;

    public function distanceKm(Airport|MatchAirport $a, Airport|MatchAirport $b): int
    {
        $ap1 = $a instanceof MatchAirport ? $a->airport : $a;
        $ap2 = $b instanceof MatchAirport ? $b->airport : $b;

        return max(100, (int) ceil($this->haversineKm(
            (float) $ap1->latitude,
            (float) $ap1->longitude,
            (float) $ap2->latitude,
            (float) $ap2->longitude
        )));
    }

    public function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $dLat = $phi2 - $phi1;
        $dLon = deg2rad($lng2 - $lng1);

        $h = sin($dLat / 2.0) ** 2
            + cos($phi1) * cos($phi2) * (sin($dLon / 2.0) ** 2);

        $c = 2.0 * atan2(sqrt($h), sqrt(max(0.0, 1.0 - $h)));

        return self::EARTH_RADIUS_KM * $c;
    }

    public function bearingDegrees(Airport $from, Airport $to): float
    {
        return $this->bearingFromCoords(
            (float) $from->latitude,
            (float) $from->longitude,
            (float) $to->latitude,
            (float) $to->longitude
        );
    }

    public function bearingFromCoords(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $dLon = deg2rad($lng2 - $lng1);

        $y = sin($dLon) * cos($phi2);
        $x = cos($phi1) * sin($phi2) - sin($phi1) * cos($phi2) * cos($dLon);
        $bearing = rad2deg(atan2($y, $x));

        return fmod($bearing + 360.0, 360.0);
    }

    /**
     * Backward-compatible wrapper around wind-aware estimateFlightDurationGameMinutes.
     */
    public function durationGameMinutes(int $distanceKm, ?Airplane $airplane = null, float $windComponentKts = 0.0): int
    {
        return $this->estimateFlightDurationGameMinutes(
            (float) $distanceKm,
            (float) ($airplane?->speed_kmh ?? 820),
            $windComponentKts,
            $airplane
        );
    }

    /**
     * Wind-aware flight duration in game minutes.
     * Adds realistic taxi/climb/descent overhead scaled by aircraft class.
     */
    public function estimateFlightDurationGameMinutes(
        float $distanceKm,
        float $speedKmh,
        float $windComponentKts = 0.0,
        ?Airplane $plane = null,
    ): int {
        $dist = max(10.0, $distanceKm);
        $tasKmh = max(180.0, $speedKmh > 0.0 ? $speedKmh : (float) ($plane?->speed_kmh ?? 820));
        $windKmh = $windComponentKts * self::KTS_TO_KMH;
        $gsKmh = max($tasKmh * 0.55, $tasKmh + $windKmh);

        $cruiseMinutes = ($dist / $gsKmh) * 60.0;

        // Realistic climb/descent/SID/STAR + ground taxi overhead (minutes)
        $overhead = 18.0;
        if ($plane !== null) {
            $icon = (string) ($plane->icon_class ?? 'narrowbody');
            $overhead = match ($icon) {
                'prop' => 12.0,
                'regional', 'private_jet' => 15.0,
                'widebody', 'heavy_quad', 'cargo' => 22.0,
                'supersonic' => 24.0,
                default => 18.0,
            };
        }

        return max(18, (int) ceil($cruiseMinutes + $overhead));
    }

    /**
     * Benchmark fair reference prices across all 5 passenger & cargo segments.
     * Uses real-world airfreight rates (general & express cargo per kg).
     *
     * @return array{
     *     economy: float,
     *     business: float,
     *     vip: float,
     *     general_cargo: float,
     *     express_cargo: float,
     *     general_cargo_rate_per_kg: float,
     *     express_cargo_rate_per_kg: float
     * }
     */
    public function referencePrices(float|int $distanceKm): array
    {
        $d = max(50.0, (float) $distanceKm);
        $generalCargo = round(0.55 + (0.00028 * $d), 2);
        $expressCargo = round(1.35 + (0.00062 * $d), 2);

        return [
            'economy' => round(45.0 + (0.095 * $d), 2),
            'business' => round(140.0 + (0.280 * $d), 2),
            'vip' => round(380.0 + (0.650 * $d), 2),
            'general_cargo' => $generalCargo,
            'express_cargo' => $expressCargo,
            'general_cargo_rate_per_kg' => $generalCargo,
            'express_cargo_rate_per_kg' => $expressCargo,
        ];
    }

    /**
     * Realistic trip fuel burn in kg without the legacy 1.2 kg/km floor bug.
     * Accounts for real aircraft fuel_burn_kg_per_km (including light turboprops like Cessna 208 at 0.52 kg/km),
     * upper-air headwind/tailwind air-distance factor, and payload weight factor.
     */
    public function estimateFuelBurnKg(
        Airplane $plane,
        float $distanceKm,
        float $windComponentKts = 0.0,
        int $payloadKg = 0,
    ): int {
        $dist = max(1.0, $distanceKm);
        $burnPerKm = max(0.18, (float) $plane->fuel_burn_kg_per_km);

        $tasKmh = max(180.0, (float) ($plane->speed_kmh ?: 820));
        $gsKmh = max($tasKmh * 0.55, $tasKmh + ($windComponentKts * self::KTS_TO_KMH));
        $windFactor = max(0.68, min(1.55, $tasKmh / $gsKmh));

        // Payload weight effect (~92% burn when empty ferry up to ~106% burn at max payload)
        $weightFactor = 1.0;
        $maxPayload = (int) ($plane->max_payload_kg ?? 0);
        if ($payloadKg > 0 && $maxPayload > 0) {
            $loadRatio = max(0.0, min(1.0, $payloadKg / $maxPayload));
            $weightFactor = 0.92 + (0.14 * $loadRatio);
        }

        return max(25, (int) ceil($dist * $burnPerKm * $windFactor * $weightFactor));
    }

    /**
     * ICAO Annex 6 fuel requirement breakdown:
     * Trip + 5% Contingency + Alternate + Final Reserve (30 min jet / 45 min prop) + Taxi.
     *
     * @return array{
     *     trip_kg: int,
     *     contingency_kg: int,
     *     alternate_kg: int,
     *     final_reserve_kg: int,
     *     taxi_kg: int,
     *     total_required_kg: int
     * }
     */
    public function estimateIcaoFuelRequirementKg(
        Airplane $plane,
        float $distanceKm,
        float $alternateDistKm = 350.0,
        float $windComponentKts = 0.0,
        int $payloadKg = 0,
    ): array {
        $tripKg = $this->estimateFuelBurnKg($plane, $distanceKm, $windComponentKts, $payloadKg);

        $burnPerKm = max(0.18, (float) $plane->fuel_burn_kg_per_km);
        $tasKmh = max(180.0, (float) ($plane->speed_kmh ?: 820));
        $cruiseKgPerMin = ($tasKmh / 60.0) * $burnPerKm;
        $holdingRatio = (float) config('game.fuel.holding_burn_ratio', 0.68);
        $holdingKgPerMin = max(0.5, $cruiseKgPerMin * $holdingRatio);

        // Contingency: 5% of trip fuel (minimum 5 minutes holding burn per ICAO)
        $contingencyPct = (float) config('game.fuel.contingency_pct', 5.0);
        $contingencyKg = (int) ceil(max($tripKg * ($contingencyPct / 100.0), $holdingKgPerMin * 5.0));

        // Alternate fuel (if alternate distance specified)
        $alternateKg = $alternateDistKm > 0.0
            ? $this->estimateFuelBurnKg($plane, $alternateDistKm, min(0.0, $windComponentKts * 0.5), $payloadKg)
            : 0;

        // Final reserve: 30 min jet, 45 min prop
        $isProp = ($plane->icon_class === 'prop') || ($tasKmh < 560.0);
        $finalReserveMinutes = $isProp
            ? (int) config('game.fuel.final_reserve_minutes_prop', 45)
            : (int) config('game.fuel.final_reserve_minutes_jet', 30);
        $finalReserveKg = (int) ceil($holdingKgPerMin * $finalReserveMinutes);

        // Taxi fuel (~12 min at 18% cruise burn rate)
        $taxiKg = max(15, (int) ceil($cruiseKgPerMin * 12.0 * 0.18));

        $totalRequired = $tripKg + $contingencyKg + $alternateKg + $finalReserveKg + $taxiKg;

        return [
            'trip_kg' => $tripKg,
            'contingency_kg' => $contingencyKg,
            'alternate_kg' => $alternateKg,
            'final_reserve_kg' => $finalReserveKg,
            'taxi_kg' => $taxiKg,
            'total_required_kg' => $totalRequired,
        ];
    }

    /**
     * Eurocontrol / ICAO Overflight Air Navigation Charge formula:
     * sqrt(MTOW_tons / 50) * (distance_km / 100) * unit_rate
     */
    public function calculateOverflightNavFee(float $mtowTons, float $distanceKm): int
    {
        $weightFactor = sqrt(max(1.0, $mtowTons) / 50.0);
        $distanceFactor = max(0.0, $distanceKm) / 100.0;
        $unitRate = (float) config('game.airport_fees.overflight_nav_unit_rate', 65.0);

        return max(0, (int) round($weightFactor * $distanceFactor * $unitRate));
    }

    public function estimateFuelCost(
        float|int $distanceKm,
        Airplane $airplane,
        float $fuelIndex = 1.0,
        float $windComponentKts = 0.0,
        int $payloadKg = 0,
    ): int {
        $baseFuelPerKg = (float) config('game.finance.base_fuel_price_per_kg', 0.85);
        $kg = $this->estimateFuelBurnKg($airplane, (float) $distanceKm, $windComponentKts, $payloadKg);

        return (int) round($kg * $baseFuelPerKg * $fuelIndex);
    }

    public function generateCallsign(Airline $airline, Airplane $airplane): string
    {
        $prefix = strtoupper(preg_replace('/[^A-Z0-9]/', '', $airline->iata_code) ?: 'AL');
        $typeChar = match ($airplane->category->value) {
            'cargo' => 'F',
            'private' => 'P',
            'supersonic' => 'S',
            default => 'A',
        };

        $seq = AirlineAirplane::where('game_match_id', $airline->game_match_id)->count() + 1;
        do {
            $candidate = sprintf('%s-%s%03d', $prefix, $typeChar, $seq);
            $exists = AirlineAirplane::where('game_match_id', $airline->game_match_id)
                ->where('callsign', $candidate)
                ->exists();
            $seq++;
        } while ($exists);

        return $candidate;
    }

    public function generateFlightNumber(Airline $airline): string
    {
        $code = strtoupper($airline->iata_code ?: 'AL');

        return $code.random_int(100, 9999);
    }
}
