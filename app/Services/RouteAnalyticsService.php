<?php

namespace App\Services;

use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Models\Airline;
use App\Models\Flight;
use App\Models\GameMatch;

class RouteAnalyticsService
{
    /**
     * Aggregates landed flight profitability, strict 2-mode passenger/cargo load factors,
     * split revenues (Passenger / VIP / Cargo), ROI, and separate Pax & Cargo corridor market shares.
     *
     * @return array{
     *     total_landed_flights: int,
     *     pax_flights_count: int,
     *     cargo_flights_count: int,
     *     avg_pax_load_pct: float,
     *     avg_cargo_load_pct: float,
     *     total_net_profit: int,
     *     total_gross_revenue: int,
     *     total_passenger_revenue: int,
     *     total_vip_revenue: int,
     *     total_cargo_revenue: int,
     *     best_route: ?array,
     *     worst_route: ?array,
     *     routes: array<int, array>
     * }
     */
    public function buildAirlineAnalytics(GameMatch $match, Airline $airline): array
    {
        $myLanded = $match->flights()
            ->with(['originAirport.airport', 'destinationAirport.airport', 'airlineAirplane.airplane'])
            ->where('airline_id', $airline->id)
            ->where('status', FlightStatusEnum::LANDED)
            ->get();

        if ($myLanded->isEmpty()) {
            return [
                'total_landed_flights' => 0,
                'pax_flights_count' => 0,
                'cargo_flights_count' => 0,
                'avg_pax_load_pct' => 0.0,
                'avg_cargo_load_pct' => 0.0,
                'total_net_profit' => 0,
                'total_gross_revenue' => 0,
                'total_passenger_revenue' => 0,
                'total_vip_revenue' => 0,
                'total_cargo_revenue' => 0,
                'best_route' => null,
                'worst_route' => null,
                'routes' => [],
            ];
        }

        // Corridor-wide landed traffic across all airlines in this match for separate Pax & Cargo market shares
        $allLanded = $match->flights()
            ->where('status', FlightStatusEnum::LANDED)
            ->get([
                'origin_match_airport_id',
                'destination_match_airport_id',
                'flight_mode',
                'flight_type',
                'booked_eco',
                'booked_biz',
                'booked_vip',
                'booked_general_cargo_kg',
                'booked_express_cargo_kg',
                'gross_revenue',
            ]);

        $corridorTotals = [];
        foreach ($allLanded as $f) {
            $key = $this->corridorKey($f->origin_match_airport_id, $f->destination_match_airport_id);
            $isCargo = $f->flight_mode === FlightModeEnum::CARGO || ($f->flight_type?->isCargo() ?? false);
            if ($isCargo) {
                $corridorTotals[$key]['cargo'] = ($corridorTotals[$key]['cargo'] ?? 0)
                    + (int) $f->booked_general_cargo_kg
                    + (int) $f->booked_express_cargo_kg;
            } else {
                $corridorTotals[$key]['pax'] = ($corridorTotals[$key]['pax'] ?? 0)
                    + (int) $f->booked_eco
                    + (int) $f->booked_biz
                    + (int) $f->booked_vip;
            }
            $corridorTotals[$key]['gross'] = ($corridorTotals[$key]['gross'] ?? 0) + (int) $f->gross_revenue;
        }

        $grouped = [];
        $sumPaxLoad = 0.0;
        $paxSamples = 0;
        $sumCargoLoad = 0.0;
        $cargoSamples = 0;
        $totalPaxFlights = 0;
        $totalCargoFlights = 0;
        $totalPaxRev = 0;
        $totalVipRev = 0;
        $totalCargoRev = 0;

        /** @var Flight $flight */
        foreach ($myLanded as $flight) {
            $key = $this->corridorKey($flight->origin_match_airport_id, $flight->destination_match_airport_id);
            if (! isset($grouped[$key])) {
                $a = $flight->origin_match_airport_id < $flight->destination_match_airport_id
                    ? $flight->originAirport->airport
                    : $flight->destinationAirport->airport;
                $b = $flight->origin_match_airport_id < $flight->destination_match_airport_id
                    ? $flight->destinationAirport->airport
                    : $flight->originAirport->airport;

                $grouped[$key] = [
                    'corridor_key' => $key,
                    'iata_a' => $a->iata_code,
                    'iata_b' => $b->iata_code,
                    'city_a' => $a->city_fa,
                    'city_b' => $b->city_fa,
                    'flights_count' => 0,
                    'pax_flights_count' => 0,
                    'cargo_flights_count' => 0,
                    'total_pax' => 0,
                    'total_seat_cap' => 0,
                    'total_cargo_kg' => 0,
                    'total_cargo_cap_kg' => 0,
                    'passenger_revenue' => 0,
                    'vip_revenue' => 0,
                    'cargo_revenue' => 0,
                    'total_gross' => 0,
                    'total_costs' => 0,
                    'total_net_profit' => 0,
                ];
            }

            $isCargo = $flight->isCargo();
            $costs = $flight->totalOperatingCosts();

            $flightPaxRev = (int) $flight->passenger_revenue;
            $flightVipRev = (int) $flight->vip_revenue;
            $flightCargoRev = (int) $flight->cargo_revenue;
            // Fallback for any pre-split legacy flight records
            if ($flightPaxRev === 0 && $flightVipRev === 0 && $flightCargoRev === 0 && (int) $flight->gross_revenue > 0) {
                if ($isCargo) {
                    $flightCargoRev = (int) $flight->gross_revenue;
                } elseif ($flight->isVip()) {
                    $flightVipRev = (int) $flight->gross_revenue;
                } else {
                    $flightPaxRev = (int) $flight->gross_revenue;
                }
            }

            $grouped[$key]['flights_count']++;
            $grouped[$key]['passenger_revenue'] += $flightPaxRev;
            $grouped[$key]['vip_revenue'] += $flightVipRev;
            $grouped[$key]['cargo_revenue'] += $flightCargoRev;
            $grouped[$key]['total_gross'] += (int) $flight->gross_revenue;
            $grouped[$key]['total_costs'] += $costs;
            $grouped[$key]['total_net_profit'] += (int) $flight->net_profit;

            $totalPaxRev += $flightPaxRev;
            $totalVipRev += $flightVipRev;
            $totalCargoRev += $flightCargoRev;

            if ($isCargo) {
                $totalCargoFlights++;
                $grouped[$key]['cargo_flights_count']++;
                $cargo = $flight->totalCargoKg();
                $cargoCap = max(0, (int) ($flight->airlineAirplane?->effectiveCargoCapacityKg() ?? 0));
                $grouped[$key]['total_cargo_kg'] += $cargo;
                $grouped[$key]['total_cargo_cap_kg'] += $cargoCap;

                if ($cargoCap > 0) {
                    $sumCargoLoad += min(100.0, ($cargo / $cargoCap) * 100.0);
                    $cargoSamples++;
                }
            } else {
                $totalPaxFlights++;
                $grouped[$key]['pax_flights_count']++;
                $pax = $flight->totalPassengers();
                $seatCap = max(0, (int) ($flight->airlineAirplane?->effectiveTotalSeats() ?? 0));
                $grouped[$key]['total_pax'] += $pax;
                $grouped[$key]['total_seat_cap'] += $seatCap;

                if ($seatCap > 0) {
                    $sumPaxLoad += min(100.0, ($pax / $seatCap) * 100.0);
                    $paxSamples++;
                }
            }
        }

        $routes = [];
        foreach ($grouped as $key => $row) {
            $paxLoad = $row['total_seat_cap'] > 0
                ? round(min(100.0, ($row['total_pax'] / $row['total_seat_cap']) * 100.0), 1)
                : 0.0;
            $cargoLoad = $row['total_cargo_cap_kg'] > 0
                ? round(min(100.0, ($row['total_cargo_kg'] / $row['total_cargo_cap_kg']) * 100.0), 1)
                : 0.0;
            $roi = $row['total_costs'] > 0
                ? round(($row['total_net_profit'] / $row['total_costs']) * 100.0, 1)
                : 0.0;

            $corridorPax = (int) ($corridorTotals[$key]['pax'] ?? 0);
            $corridorCargo = (int) ($corridorTotals[$key]['cargo'] ?? 0);
            $corridorGross = (int) ($corridorTotals[$key]['gross'] ?? 0);

            // Cleanly separated Pax & Cargo market share percentages (fixes 0% bug for pure cargo airlines!)
            $paxMarketShare = $corridorPax > 0
                ? round(($row['total_pax'] / $corridorPax) * 100.0, 1)
                : 0.0;
            $cargoMarketShare = $corridorCargo > 0
                ? round(($row['total_cargo_kg'] / $corridorCargo) * 100.0, 1)
                : 0.0;

            if ($row['cargo_flights_count'] > 0 && $row['pax_flights_count'] === 0) {
                $primaryShare = $cargoMarketShare;
                $routeMode = FlightModeEnum::CARGO->value;
            } elseif ($row['pax_flights_count'] > 0 && $row['cargo_flights_count'] === 0) {
                $primaryShare = $paxMarketShare;
                $routeMode = FlightModeEnum::PASSENGER->value;
            } else {
                $primaryShare = $corridorGross > 0
                    ? round(($row['total_gross'] / $corridorGross) * 100.0, 1)
                    : 100.0;
                $routeMode = 'dual';
            }

            $routes[] = [
                'iata_a' => $row['iata_a'],
                'iata_b' => $row['iata_b'],
                'city_a' => $row['city_a'],
                'city_b' => $row['city_b'],
                'route_mode' => $routeMode,
                'flights_count' => $row['flights_count'],
                'pax_flights_count' => $row['pax_flights_count'],
                'cargo_flights_count' => $row['cargo_flights_count'],
                'total_pax' => $row['total_pax'],
                'total_cargo_kg' => $row['total_cargo_kg'],
                'pax_load_pct' => $paxLoad,
                'cargo_load_pct' => $cargoLoad,
                'passenger_revenue' => $row['passenger_revenue'],
                'vip_revenue' => $row['vip_revenue'],
                'cargo_revenue' => $row['cargo_revenue'],
                'total_gross' => $row['total_gross'],
                'total_costs' => $row['total_costs'],
                'total_net_profit' => $row['total_net_profit'],
                'avg_profit_per_flight' => (int) round($row['total_net_profit'] / max(1, $row['flights_count'])),
                'roi_pct' => $roi,
                'pax_market_share_pct' => $paxMarketShare,
                'cargo_market_share_pct' => $cargoMarketShare,
                'market_share_pct' => $primaryShare,
            ];
        }

        usort($routes, fn (array $a, array $b) => $b['total_net_profit'] <=> $a['total_net_profit']);

        return [
            'total_landed_flights' => $myLanded->count(),
            'pax_flights_count' => $totalPaxFlights,
            'cargo_flights_count' => $totalCargoFlights,
            'avg_pax_load_pct' => $paxSamples > 0 ? round($sumPaxLoad / $paxSamples, 1) : 0.0,
            'avg_cargo_load_pct' => $cargoSamples > 0 ? round($sumCargoLoad / $cargoSamples, 1) : 0.0,
            'total_net_profit' => (int) $myLanded->sum('net_profit'),
            'total_gross_revenue' => (int) $myLanded->sum('gross_revenue'),
            'total_passenger_revenue' => $totalPaxRev,
            'total_vip_revenue' => $totalVipRev,
            'total_cargo_revenue' => $totalCargoRev,
            'best_route' => $routes[0] ?? null,
            'worst_route' => count($routes) > 1 ? $routes[count($routes) - 1] : ($routes[0] ?? null),
            'routes' => $routes,
        ];
    }

    private function corridorKey(int $a, int $b): string
    {
        return $a < $b ? "{$a}-{$b}" : "{$b}-{$a}";
    }
}
