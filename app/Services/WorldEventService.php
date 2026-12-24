<?php

namespace App\Services;

use App\Enums\FlightModeEnum;
use App\Enums\FlightSubModeEnum;
use App\Enums\FreightOrderStatusEnum;
use App\Enums\FreightOrderTypeEnum;
use App\Enums\MatchEventTypeEnum;
use App\Enums\RouteContractStatusEnum;
use App\Enums\SeasonEnum;
use App\Models\FreightOrder;
use App\Models\GameMatch;
use App\Models\MatchEvent;

class WorldEventService
{
    public function __construct(
        private readonly GeoCalculator $geo,
        private readonly WeatherAndWindService $weather,
    ) {}

    public function processDynamicWorld(GameMatch $match, int $previousClockMinutes): void
    {
        $this->updateSeasonIfNeeded($match);
        $this->driftGlobalFuelIndex($match, $previousClockMinutes);
        $this->maybeTriggerWorldEvent($match, $previousClockMinutes);
        $this->maintainFreightCharterBoard($match);
    }

    /**
     * Hemisphere-aware seasonal transitions (Northern vs Southern hemisphere inverted seasons for SYD / GRU).
     */
    private function updateSeasonIfNeeded(GameMatch $match): void
    {
        if ($match->duration_minutes && $match->starts_at && $match->ends_at) {
            $totalRealSec = max(60, (int) $match->starts_at->diffInSeconds($match->ends_at, false));
            $elapsedRealSec = max(0, (int) $match->starts_at->diffInSeconds(now(), false));
            $progress = min(0.999, $elapsedRealSec / $totalRealSec);
            $seasonIdx = min(3, (int) floor($progress * 4));
        } else {
            $totalGameMinutes = max(1440, $match->duration_days * 60 * 1440);
            $quarter = max(1, (int) floor($totalGameMinutes / 4));
            $seasonIdx = min(3, (int) floor($match->game_clock_minutes / $quarter));
        }

        $seasons = [SeasonEnum::SPRING, SeasonEnum::SUMMER, SeasonEnum::AUTUMN, SeasonEnum::WINTER];
        $targetSeason = $seasons[$seasonIdx];

        if ($match->current_season !== $targetSeason) {
            $southernSeason = $seasons[($seasonIdx + 2) % 4];
            $match->update(['current_season' => $targetSeason]);
            MatchEvent::create([
                'game_match_id' => $match->id,
                'type' => MatchEventTypeEnum::SEASON_CHANGE,
                'severity' => 'info',
                'title_fa' => "آغاز فصل {$targetSeason->labelFa()} (نیم‌کره جنوبی: {$southernSeason->labelFa()})",
                'description_fa' => "تقویم جهانی وارد {$targetSeason->labelFa()} در نیم‌کره شمالی و {$southernSeason->labelFa()} در نیم‌کره جنوبی (سیدنی و سائوپائولو) شد؛ الگوی تقاضا و جت‌استریم تغییر کرد.",
            ]);
        }
    }

    private function driftGlobalFuelIndex(GameMatch $match, int $previousClockMinutes): void
    {
        // Step fuel price gently every 3 game hours
        if ((int) floor($match->game_clock_minutes / 180) <= (int) floor($previousClockMinutes / 180)) {
            return;
        }

        $current = (float) $match->global_fuel_index;
        $meanRevert = (1.02 - $current) * 0.18;
        $noise = (random_int(-12, 12)) / 100.0;
        $min = (float) config('game.finance.fuel_index_min', 0.70);
        $max = (float) config('game.finance.fuel_index_max', 1.80);
        $next = round(max($min, min($max, $current + $meanRevert + $noise)), 3);

        $match->update(['global_fuel_index' => $next]);

        if (abs($next - $current) >= 0.11) {
            $dir = $next > $current ? 'جهش' : 'کاهش';
            MatchEvent::create([
                'game_match_id' => $match->id,
                'type' => MatchEventTypeEnum::FUEL_SHOCK,
                'severity' => $next > 1.35 ? 'warning' : 'info',
                'title_fa' => "{$dir} قیمت جهانی سوخت جت (Jet-A1)",
                'description_fa' => sprintf('شاخص جهانی سوخت به %.2fx رسید (%s برای هواپیماهای کم‌مصرف).', $next, $next > 1.25 ? 'مزیت کلیدی' : 'فرصت ناوگان کلاسیک'),
            ]);
        }
    }

    private function maybeTriggerWorldEvent(GameMatch $match, int $previousClockMinutes): void
    {
        // Evaluate random macro event once every 8 game hours
        if ((int) floor($match->game_clock_minutes / 480) <= (int) floor($previousClockMinutes / 480)) {
            return;
        }

        $airports = $match->matchAirports()->with('airport')->get();
        if ($airports->isEmpty()) {
            return;
        }

        $target = $airports->random();
        $roll = random_int(1, 100);
        $timeScale = max(1.0, $match->effectiveTimeScale());
        $boostRealSecs = max(180, (int) round((18 * 3600) / $timeScale));
        $stormRealSecs = max(60, (int) round((3 * 3600) / $timeScale));

        if ($roll <= 40) {
            $target->update([
                'event_pax_multiplier' => 1.75,
                'event_cargo_multiplier' => 1.15,
                'event_boost_until' => now()->addSeconds($boostRealSecs),
            ]);
            MatchEvent::create([
                'game_match_id' => $match->id,
                'match_airport_id' => $target->id,
                'type' => MatchEventTypeEnum::TOURISM_EXPO,
                'severity' => 'success',
                'title_fa' => "نمایشگاه بین‌المللی و رویداد ورزشی در {$target->airport->city_fa}!",
                'description_fa' => "تقاضای مسافر به مقصد {$target->airport->city_fa} ({$target->airport->iata_code}) تا ۱۸ ساعت بازی آینده ۷۵٪ جهش یافت.",
            ]);
        } elseif ($roll <= 75) {
            $target->update([
                'event_pax_multiplier' => 1.05,
                'event_cargo_multiplier' => 1.90,
                'event_boost_until' => now()->addSeconds($boostRealSecs),
            ]);
            MatchEvent::create([
                'game_match_id' => $match->id,
                'match_airport_id' => $target->id,
                'type' => MatchEventTypeEnum::CARGO_SURGE,
                'severity' => 'info',
                'title_fa' => "موج صادرات و سفارش بار در {$target->airport->city_fa}",
                'description_fa' => "حجم بار صادراتی و فوری از/به {$target->airport->city_fa} ({$target->airport->iata_code}) تا ۱۸ ساعت بازی ۹۰٪ افزایش یافت.",
            ]);
        } else {
            // Airport storm synced immediately with WeatherAndWindService METAR state!
            $target->update(['storm_until' => now()->addSeconds($stormRealSecs)]);

            try {
                $this->weather->ensureAndTickWeather($match, 0.0);
            } catch (\Throwable) {
            }

            MatchEvent::create([
                'game_match_id' => $match->id,
                'match_airport_id' => $target->id,
                'type' => MatchEventTypeEnum::AIRPORT_STORM,
                'severity' => 'warning',
                'title_fa' => "طوفان جوی فعال در {$target->airport->city_fa} ({$target->airport->iata_code})",
                'description_fa' => "فرودگاه {$target->airport->iata_code} به مدت ۳ ساعت بازی درگیر طوفان تندری و کاهش دید (TSRA) است؛ پروازهای جدید موقتاً متوقف و تقرب‌ها نیازمند ILS پیشرفته هستند.",
            ]);
        }
    }

    /**
     * Maintains strictly separated Cargo Charter & VIP Private Charter boards with real-world pricing
     * and explicit flight_mode & service_tier columns on every order.
     */
    public function maintainFreightCharterBoard(GameMatch $match): void
    {
        FreightOrder::where('game_match_id', $match->id)
            ->where('status', FreightOrderStatusEnum::OPEN)
            ->where('deadline_at', '<=', now())
            ->update(['status' => FreightOrderStatusEnum::EXPIRED]);

        $openOrders = FreightOrder::where('game_match_id', $match->id)
            ->where('status', FreightOrderStatusEnum::OPEN)
            ->get(['id', 'order_type', 'flight_mode']);

        $openCargoCount = $openOrders->filter(fn (FreightOrder $o) => $o->isCargo())->count();
        $openVipCount = $openOrders->filter(fn (FreightOrder $o) => $o->isVipCharter())->count();

        $targetCargo = 8;
        $targetVip = 4;
        $needCargo = max(0, $targetCargo - $openCargoCount);
        $needVip = max(0, $targetVip - $openVipCount);
        $totalToCreate = $needCargo + $needVip;

        if ($totalToCreate <= 0) {
            return;
        }

        $notamClosedIds = $match->notams()
            ->where('is_active', true)
            ->where('ends_at', '>', now())
            ->pluck('match_airport_id')
            ->all();

        $airports = $match->matchAirports()
            ->with('airport')
            ->when(! empty($notamClosedIds), fn ($q) => $q->whereNotIn('id', $notamClosedIds))
            ->get()
            ->keyBy('id');

        if ($airports->count() < 2) {
            return;
        }

        // 60% smart hybrid generation along active corridors / owned hubs
        $activeCorridors = [];
        $activeContracts = $match->routeContracts()
            ->where('status', RouteContractStatusEnum::ACTIVE)
            ->get(['origin_match_airport_id', 'destination_match_airport_id']);

        foreach ($activeContracts as $c) {
            if ($airports->has($c->origin_match_airport_id) && $airports->has($c->destination_match_airport_id)) {
                $activeCorridors[] = [$c->origin_match_airport_id, $c->destination_match_airport_id];
                $activeCorridors[] = [$c->destination_match_airport_id, $c->origin_match_airport_id];
            }
        }

        $ownedHubIds = $airports->filter(fn ($ma) => $ma->owner_airline_id !== null)->keys()->values()->all();
        if (empty($activeCorridors) && count($ownedHubIds) >= 2) {
            foreach ($ownedHubIds as $aId) {
                foreach ($ownedHubIds as $bId) {
                    if ($aId !== $bId) {
                        $activeCorridors[] = [$aId, $bId];
                    }
                }
            }
        }

        $expressTitles = [
            'محموله دارویی و واکسن زنجیره سرد (Express Cargo)',
            'تراشه‌های نیمه‌هادی و تجهیزات پزشکی فوری',
            'محموله قطعات حیاتی خط تولید (AOG Express)',
            'مواد غذایی تازه و صادراتی ویژه با کنترل دما',
        ];
        $bulkTitles = [
            'محموله صنعتی ماشین‌آلات و تجهیزات نیروگاهی',
            'بار تجاری قطعات خودرو و تجهیزات صنعتی',
            'کالاهای تجارت الکترونیک و بسته‌های پستی تناژی',
            'محموله پوشاک و مواد اولیه صادراتی سنگین',
        ];
        $vipTitles = [
            'پرواز چارتری جت خصوصی هیئت دیپلماتیک و سرمایه‌گذاران',
            'اعزام ویژه مدیران ارشد اجلاس بین‌المللی (VIP Jet)',
            'چارتِر خصوصی تیم ورزشی و شخصیت‌های برجسته',
        ];

        $airportValues = $airports->values();
        $timeScale = max(1.0, $match->effectiveTimeScale());

        $queue = array_merge(
            array_fill(0, $needCargo, 'cargo'),
            array_fill(0, $needVip, 'vip')
        );

        $maxCargoCharterKm = 8_800;
        $cargoActiveCorridors = array_values(array_filter(
            $activeCorridors,
            function (array $pair) use ($airports, $maxCargoCharterKm): bool {
                $a = $airports->get($pair[0]);
                $b = $airports->get($pair[1]);

                return $a && $b && $this->geo->distanceKm($a->airport, $b->airport) <= $maxCargoCharterKm;
            }
        ));

        foreach ($queue as $kind) {
            $orig = null;
            $dest = null;
            $dist = 0;

            if ($kind === 'cargo') {
                $useActiveCorridor = ! empty($cargoActiveCorridors) && random_int(1, 100) <= 60;
                if ($useActiveCorridor) {
                    [$origId, $destId] = $cargoActiveCorridors[array_rand($cargoActiveCorridors)];
                    $orig = $airports->get($origId);
                    $dest = $airports->get($destId);
                    if ($orig && $dest) {
                        $dist = $this->geo->distanceKm($orig->airport, $dest->airport);
                    }
                }

                if (! $orig || ! $dest || $orig->id === $dest->id || $dist > $maxCargoCharterKm) {
                    $orig = null;
                    $dest = null;
                    for ($attempt = 0; $attempt < 16; $attempt++) {
                        $pair = $airportValues->random(2)->values();
                        $candDist = $this->geo->distanceKm($pair[0]->airport, $pair[1]->airport);
                        if ($candDist <= $maxCargoCharterKm) {
                            $orig = $pair[0];
                            $dest = $pair[1];
                            $dist = $candDist;
                            break;
                        }
                    }
                }
            } else {
                $useActiveCorridor = ! empty($activeCorridors) && random_int(1, 100) <= 60;
                if ($useActiveCorridor) {
                    [$origId, $destId] = $activeCorridors[array_rand($activeCorridors)];
                    $orig = $airports->get($origId);
                    $dest = $airports->get($destId);
                } else {
                    $pair = $airportValues->random(2)->values();
                    $orig = $pair[0];
                    $dest = $pair[1];
                }
                if ($orig && $dest && $orig->id !== $dest->id) {
                    $dist = $this->geo->distanceKm($orig->airport, $dest->airport);
                }
            }

            if (! $orig || ! $dest || $orig->id === $dest->id) {
                continue;
            }

            if ($kind === 'vip') {
                $type = FreightOrderTypeEnum::VIP_CHARTER;
                $flightMode = FlightModeEnum::PASSENGER;
                $serviceTier = FlightSubModeEnum::VIP;
                $weightKg = 0;
                $vipPax = random_int(4, 16);
                $title = $vipTitles[array_rand($vipTitles)];

                // Realistic private jet charter pricing by block-hour (~$14k-$19k/hr) + VIP concierge
                $blockHours = max(1.5, ($dist / 850.0) + 0.65);
                $hourlyCharterRate = random_int(13_500, 18_500);
                $reward = (int) (round((($blockHours * $hourlyCharterRate) + ($vipPax * 1_400)) / 500) * 500);
                $ttlRealMins = max(12, (int) round(random_int(22, 34) * (60.0 / max(10.0, $timeScale))));
            } else {
                $isExpress = random_int(1, 100) <= 50;
                $isLightTier = random_int(1, 100) <= 45;
                $flightMode = FlightModeEnum::CARGO;
                $serviceTier = FlightSubModeEnum::CARGO;
                $vipPax = 0;

                if ($isExpress) {
                    $type = FreightOrderTypeEnum::EXPRESS_CARGO;
                    $weightKg = ($isLightTier ? random_int(12, 26) : random_int(28, 65)) * 1000;
                    $title = $expressTitles[array_rand($expressTitles)];
                    // Real express/cold-chain airfreight charter rate (~$1.50 + $0.00072/km per kg -> ~$5.46/kg at 5500km)
                    $ratePerKg = 1.50 + (0.00072 * $dist);
                    $reward = (int) (round(($weightKg * $ratePerKg) / 500) * 500);
                    $ttlRealMins = max(12, (int) round(random_int(22, 34) * (60.0 / max(10.0, $timeScale))));
                } else {
                    $type = FreightOrderTypeEnum::BULK_CARGO;
                    $weightKg = ($isLightTier ? random_int(14, 28) : random_int(30, 95)) * 1000;
                    $title = $bulkTitles[array_rand($bulkTitles)];
                    // Real bulk freighter charter rate (~$0.72 + $0.00034/km per kg -> ~$2.59/kg at 5500km)
                    $ratePerKg = 0.72 + (0.00034 * $dist);
                    $reward = (int) (round(($weightKg * $ratePerKg) / 500) * 500);
                    $ttlRealMins = max(14, (int) round(random_int(26, 40) * (60.0 / max(10.0, $timeScale))));
                }
            }

            FreightOrder::create([
                'game_match_id' => $match->id,
                'origin_match_airport_id' => $orig->id,
                'destination_match_airport_id' => $dest->id,
                'order_type' => $type,
                'flight_mode' => $flightMode,
                'service_tier' => $serviceTier,
                'title_fa' => $title,
                'distance_km' => $dist,
                'weight_kg' => $weightKg,
                'vip_pax_count' => $vipPax,
                'base_reward' => max(15_000, $reward),
                'failure_penalty' => max(5_000, (int) round($reward * 0.35)),
                'deadline_at' => now()->addMinutes($ttlRealMins),
                'status' => FreightOrderStatusEnum::OPEN,
            ]);
        }
    }
}
