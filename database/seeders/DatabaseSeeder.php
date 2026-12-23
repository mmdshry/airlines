<?php

namespace Database\Seeders;

use App\Enums\FlightStatusEnum;
use App\Enums\MatchTypeEnum;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\ContractNegotiationService;
use App\Services\FlightOperationsService;
use App\Services\GameTickEngine;
use App\Services\GeoCalculator;
use App\Services\MatchLifecycleService;
use App\Services\TrajectoryBuilderService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Production seeds ONLY real-world catalog data (20 hubs, 77 diversion airports, 136 airplanes)
        $this->call([
            AirportSeeder::class,
            DiversionAirportSeeder::class,
            AirplaneSeeder::class,
        ]);

        if (app()->isProduction()) {
            return;
        }

        $this->call([
            UserSeeder::class,
        ]);

        // Seed 1 live active demo match with real contracts & active flights on Flightradar24 map
        if (GameMatch::count() === 0) {
            $lifecycle = app(MatchLifecycleService::class);
            $contracts = app(ContractNegotiationService::class);
            $flights = app(FlightOperationsService::class);
            $geo = app(GeoCalculator::class);
            $tick = app(GameTickEngine::class);
            $trajectoryBuilder = app(TrajectoryBuilderService::class);

            $mohammad = User::where('email', 'unshields@gmail.com')->first();
            $majid = User::where('email', 'majid@gmail.com')->first();
            $sara = User::where('email', 'sara@gmail.com')->first();

            $ika = Airport::where('iata_code', 'IKA')->first();
            $dxb = Airport::where('iata_code', 'DXB')->first();
            $ist = Airport::where('iata_code', 'IST')->first();
            $fra = Airport::where('iata_code', 'FRA')->first();

            if ($mohammad && $majid && $sara && $ika && $dxb && $ist && $fra) {
                $match = $lifecycle->createMatch(
                    creator: $mohammad,
                    name: 'لیگ بین‌المللی هوانوردی — فصل ۱',
                    type: MatchTypeEnum::PUBLIC_SCHEDULED,
                    durationDays: 4,
                    maxPlayers: 20,
                );

                $iranAir = $lifecycle->joinMatch($match, $mohammad, $ika->id);
                $emirates = $lifecycle->joinMatch($match, $majid, $dxb->id);
                $turkish = $lifecycle->joinMatch($match, $sara, $ist->id);

                $match = $lifecycle->startMatch($match);

                // Create bilateral contract IKA <-> DXB and activate (zero revenue share per real-world aviation fees)
                $dxbMatchAirport = $match->matchAirports()->where('airport_id', $dxb->id)->first();
                $fraMatchAirport = $match->matchAirports()->where('airport_id', $fra->id)->first();

                $c1 = $contracts->proposeContract($iranAir, $dxbMatchAirport, 350_000, 14, 0.0, false, true, 60, 'پیشنهاد همکاری خط تهران-دبی');
                $c1 = $contracts->accept($emirates, $c1);

                // Neutral contract IST -> FRA (auto-approved)
                $c2 = $contracts->proposeContract($turkish, $fraMatchAirport, 350_000, 14, 0.0, false, false, 60);

                // Pending counter-offer negotiation from Turkish to Iran Air so user can test Counter-Offer UI right away!
                $ikaMatchAirport = $match->matchAirports()->where('airport_id', $ika->id)->first();
                $contracts->proposeContract($turkish, $ikaMatchAirport, 400_000, 16, 0.0, false, true, 60, 'پیشنهاد پرواز دوطرفه استانبول-تهران');

                // Start recurring schedules for all 3 demo airlines so planes immediately fly on Flightradar24 radar!
                $irPlane = $iranAir->operatedAirplanes()->with('airplane')->first();
                $ekPlane = $emirates->operatedAirplanes()->with('airplane')->first();
                $tkPlane = $turkish->operatedAirplanes()->with('airplane')->first();

                $ref1 = $geo->referencePrices($geo->distanceKm($ika, $dxb));
                $flights->createRecurringSchedule($iranAir, $c1, $irPlane, $ref1['economy'], $ref1['business'], $ref1['vip'], 0, 0);
                $flights->createRecurringSchedule($emirates, $c1, $ekPlane, $ref1['economy'] * 1.05, $ref1['business'] * 0.98, $ref1['vip'], 0, 0);

                $ref2 = $geo->referencePrices($geo->distanceKm($ist, $fra));
                $flights->createRecurringSchedule($turkish, $c2, $tkPlane, $ref2['economy'], $ref2['business'], $ref2['vip'], 0, 0);

                // Run an initial cycle: complete 1 full flight leg cleanly so Route Analytics has real data!
                $match->flightSchedules()->update(['next_departure_at' => now()->subSeconds(5)]);
                $tick->tickMatch($match, 15);
                foreach ($match->flights()->whereIn('status', [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED, FlightStatusEnum::FLYING])->get() as $initialFlight) {
                    $pastEndSec = $initialFlight->landed_at
                        ? max(120, (int) now()->diffInSeconds($initialFlight->landed_at, false) + 15)
                        : 260;
                    $this->shiftFlightBackCleanly($initialFlight, $pastEndSec, $trajectoryBuilder);
                }
                $tick->tickMatch($match, 15);

                // Now spawn the return leg and shift trajectories cleanly to mid-cruise (35%-45% airborne, ZERO OFFBOARDING desync!)
                $match->flightSchedules()->update(['next_departure_at' => now()->subSeconds(5)]);
                $tick->tickMatch($match, 5);

                $nowMs = (int) now()->getTimestampMs();
                foreach ($match->flights()->where('status', FlightStatusEnum::BOARDING)->get() as $liveFlight) {
                    $traj = is_array($liveFlight->trajectory_json) ? $liveFlight->trajectory_json : [];
                    $airborneMs = isset($traj['airborne_ms'])
                        ? (int) $traj['airborne_ms']
                        : (int) ($liveFlight->airborne_at?->getTimestampMs() ?? ($nowMs + 25_000));
                    $touchdownMs = isset($traj['touchdown_ms'])
                        ? (int) $traj['touchdown_ms']
                        : (int) ($liveFlight->touchdown_at?->getTimestampMs() ?? ($airborneMs + 120_000));

                    $targetCruiseMs = (int) round($airborneMs + max(10_000, ($touchdownMs - $airborneMs) * 0.35));
                    $shiftBackSec = max(5, (int) round(($targetCruiseMs - $nowMs) / 1000.0));

                    $this->shiftFlightBackCleanly($liveFlight, $shiftBackSec, $trajectoryBuilder);
                }

                $tick->tickMatch($match, 1);

                // Also create 1 open public lobby room for players to join/test lobby flow
                $lifecycle->createMatch(
                    creator: $mohammad,
                    name: 'مسابقه سرعتی ۲ روزه خاورمیانه و اروپا',
                    type: MatchTypeEnum::PUBLIC_SCHEDULED,
                    durationDays: 2,
                    maxPlayers: 20,
                    scheduledStartAt: now()->addHours(2),
                );
            }
        }
    }

    /**
     * Shifts a flight's 4D trajectory_json and all DB milestone timestamps backward by $shiftBackSeconds
     * cleanly using TrajectoryBuilderService::shiftTrajectoryForPause() so radar phase & DB timestamps stay 100% synced.
     */
    private function shiftFlightBackCleanly(Flight $flight, int $shiftBackSeconds, TrajectoryBuilderService $trajectoryBuilder): void
    {
        if ($shiftBackSeconds <= 0) {
            return;
        }

        $origTraj = is_array($flight->trajectory_json) ? $flight->trajectory_json : [];
        $shiftedTraj = $trajectoryBuilder->shiftTrajectoryForPause($flight, -$shiftBackSeconds);

        // Defensive fallback if shiftTrajectoryForPause ignores negative shifts
        if (
            ! empty($origTraj['segments'])
            && isset($origTraj['start_ms'], $shiftedTraj['start_ms'])
            && (int) $shiftedTraj['start_ms'] === (int) $origTraj['start_ms']
        ) {
            $deltaMs = -$shiftBackSeconds * 1000;
            foreach (['start_ms', 'taxi_out_at_ms', 'departed_at_ms', 'airborne_ms', 'touchdown_ms', 'arrived_gate_ms', 'end_ms'] as $k) {
                if (isset($shiftedTraj[$k]) && is_numeric($shiftedTraj[$k])) {
                    $shiftedTraj[$k] = (int) $shiftedTraj[$k] + $deltaMs;
                }
            }
            foreach ($shiftedTraj['segments'] as &$seg) {
                if (isset($seg['start_ms'])) {
                    $seg['start_ms'] = (int) $seg['start_ms'] + $deltaMs;
                }
                if (isset($seg['end_ms'])) {
                    $seg['end_ms'] = (int) $seg['end_ms'] + $deltaMs;
                }
            }
            unset($seg);
        }

        $tz = config('app.timezone');
        $hasTraj = ! empty($shiftedTraj['segments']);

        $flight->update([
            'trajectory_json' => $hasTraj ? $shiftedTraj : $flight->trajectory_json,
            'taxi_out_at' => $hasTraj && isset($shiftedTraj['taxi_out_at_ms'])
                ? Carbon::createFromTimestampMs((int) $shiftedTraj['taxi_out_at_ms'], $tz)
                : $flight->taxi_out_at?->copy()->subSeconds($shiftBackSeconds),
            'departed_at' => $hasTraj && isset($shiftedTraj['departed_at_ms'])
                ? Carbon::createFromTimestampMs((int) $shiftedTraj['departed_at_ms'], $tz)
                : $flight->departed_at?->copy()->subSeconds($shiftBackSeconds),
            'airborne_at' => $hasTraj && isset($shiftedTraj['airborne_ms'])
                ? Carbon::createFromTimestampMs((int) $shiftedTraj['airborne_ms'], $tz)
                : $flight->airborne_at?->copy()->subSeconds($shiftBackSeconds),
            'touchdown_at' => $hasTraj && isset($shiftedTraj['touchdown_ms'])
                ? Carbon::createFromTimestampMs((int) $shiftedTraj['touchdown_ms'], $tz)
                : $flight->touchdown_at?->copy()->subSeconds($shiftBackSeconds),
            'arrived_gate_at' => $hasTraj && isset($shiftedTraj['arrived_gate_ms'])
                ? Carbon::createFromTimestampMs((int) $shiftedTraj['arrived_gate_ms'], $tz)
                : $flight->arrived_gate_at?->copy()->subSeconds($shiftBackSeconds),
            'landed_at' => $hasTraj && isset($shiftedTraj['end_ms'])
                ? Carbon::createFromTimestampMs((int) $shiftedTraj['end_ms'], $tz)
                : $flight->landed_at?->copy()->subSeconds($shiftBackSeconds),
        ]);
    }
}
