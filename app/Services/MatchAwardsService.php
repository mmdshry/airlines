<?php

namespace App\Services;

use App\Enums\FlightModeEnum;
use App\Enums\FlightStatusEnum;
use App\Models\Airline;
use App\Models\Flight;
use App\Models\GameMatch;
use Illuminate\Support\Collection;

class MatchAwardsService
{
    public function __construct(
        private readonly FinanceLedgerService $finance,
    ) {}

    /**
     * Builds the celebratory Endgame Podium rankings, ELO deltas, and 4 strategic awards for a finished match.
     * Strict 2-mode: cargo_baron counts ONLY dedicated FlightModeEnum::CARGO flights.
     *
     * @return array{
     *     standings: Collection<int, Airline>,
     *     podium: Collection<int, Airline>,
     *     awards: array<int, array{key: string, title_fa: string, icon: string, airline: ?Airline, metric_fa: string}>
     * }
     */
    public function buildMatchSummary(GameMatch $match): array
    {
        $standings = $match->airlines()
            ->with(['user', 'homeAirport.airport', 'alliance', 'ownedAirplanes.airplane'])
            ->withCount('operatedAirplanes')
            ->orderBy('rank_cached')
            ->get();

        $landedByAirline = $match->flights()
            ->where('status', FlightStatusEnum::LANDED)
            ->get([
                'airline_id',
                'flight_mode',
                'flight_type',
                'booked_general_cargo_kg',
                'booked_express_cargo_kg',
                'transit_pax',
                'booked_eco',
                'booked_biz',
                'booked_vip',
            ])
            ->groupBy('airline_id');

        $fleetKing = null;
        $maxFleetVal = -1;
        $cargoBaron = null;
        $maxCargoKg = -1;
        $hubMaster = null;
        $maxHubScore = -1;
        $topRep = null;
        $maxRep = -1.0;

        foreach ($standings as $airline) {
            $eq = $this->finance->calculateAssetEquity($airline);
            if ($eq['fleet_value'] > $maxFleetVal) {
                $maxFleetVal = $eq['fleet_value'];
                $fleetKing = $airline;
            }

            $flights = $landedByAirline->get($airline->id, collect());
            // Strict 2-mode: Cargo Baron counts ONLY dedicated CARGO flights
            $cargoKg = (int) $flights
                ->filter(fn (Flight $f) => $f->flight_mode === FlightModeEnum::CARGO || ($f->flight_type?->isCargo() ?? false))
                ->sum(fn (Flight $f) => (int) $f->booked_general_cargo_kg + (int) $f->booked_express_cargo_kg);

            if ($cargoKg > $maxCargoKg) {
                $maxCargoKg = $cargoKg;
                $cargoBaron = $airline;
            }

            $ha = $airline->homeAirport;
            $hubLevelSum = $ha
                ? ($ha->runway_level + $ha->passenger_terminal_level + $ha->cargo_terminal_level + $ha->effectiveMroLevel())
                : 4;
            $transitPax = (int) $flights->sum('transit_pax');
            $hubScore = ($hubLevelSum * 1000) + $transitPax;
            if ($hubScore > $maxHubScore) {
                $maxHubScore = $hubScore;
                $hubMaster = $airline;
            }

            if ((float) $airline->reputation > $maxRep) {
                $maxRep = (float) $airline->reputation;
                $topRep = $airline;
            }
        }

        $awards = [
            [
                'key' => 'fleet_king',
                'title_fa' => 'پادشاه ناوگان',
                'icon' => 'plane',
                'airline' => $fleetKing,
                'metric_fa' => 'ارزش ناوگان $'.number_format(max(0, $maxFleetVal)),
            ],
            [
                'key' => 'cargo_baron',
                'title_fa' => 'سلطان لجستیک و بار (Cargo)',
                'icon' => 'box',
                'airline' => $cargoBaron,
                'metric_fa' => number_format(max(0, $maxCargoKg)).' کیلوگرم بار خالص',
            ],
            [
                'key' => 'hub_master',
                'title_fa' => 'استاد زیرساخت و هاب',
                'icon' => 'globe',
                'airline' => $hubMaster,
                'metric_fa' => $hubMaster?->homeAirport
                    ? 'مجموع سطوح هاب '.($hubMaster->homeAirport->runway_level + $hubMaster->homeAirport->passenger_terminal_level + $hubMaster->homeAirport->cargo_terminal_level + $hubMaster->homeAirport->effectiveMroLevel()).'/16'
                    : 'هاب سطح ۴',
            ],
            [
                'key' => 'top_reputation',
                'title_fa' => 'خوش‌نام‌ترین ایرلاین',
                'icon' => 'trophy',
                'airline' => $topRep,
                'metric_fa' => 'اعتبار '.round(max(0, $maxRep)).'%',
            ],
        ];

        return [
            'standings' => $standings,
            'podium' => $standings->take(3),
            'awards' => $awards,
        ];
    }
}
