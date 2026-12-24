<?php

namespace App\Services;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\CabinLayoutEnum;
use App\Enums\FlightModeEnum;
use App\Enums\FlightSubModeEnum;
use App\Enums\LeaseStatusEnum;
use App\Enums\LeaseTypeEnum;
use App\Enums\MatchEventTypeEnum;
use App\Models\AircraftLease;
use App\Models\Airline;
use App\Models\AirlineAirplane;
use App\Models\Airplane;
use App\Models\GameMatch;
use App\Models\MatchEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class FleetManagementService
{
    public function __construct(
        private readonly GeoCalculator $geo,
        private readonly FinanceLedgerService $finance,
        private readonly MatchLifecycleService $matchLifecycle,
    ) {}

    /**
     * Calculates real-world Lease Rate Factor (LRF) monthly/hourly rent and refundable 2-month deposit.
     *
     * @return array{monthly_rate: int, hourly_rate: int, deposit_amount: int, lrf: float}
     */
    public function calculateLeaseTerms(int $assetValue, LeaseTypeEnum $leaseType = LeaseTypeEnum::DRY): array
    {
        $lrf = $leaseType === LeaseTypeEnum::WET
            ? (float) config('game.lease.monthly_lrf_wet', 0.0135)
            : (float) config('game.lease.monthly_lrf_dry', 0.0085);
        $hoursPerMonth = max(1.0, (float) config('game.lease.hours_per_month', 720));
        $depositMonths = max(1, (int) config('game.lease.deposit_months', 2));

        $monthlyRate = max(15_000, (int) round(max(500_000, $assetValue) * $lrf));
        $hourlyRate = max(50, (int) round($monthlyRate / $hoursPerMonth));
        $depositAmount = $monthlyRate * $depositMonths;

        return [
            'monthly_rate' => $monthlyRate,
            'hourly_rate' => $hourlyRate,
            'deposit_amount' => $depositAmount,
            'lrf' => $lrf,
        ];
    }

    public function buyNewOrClassicFromMarket(
        Airline $airline,
        Airplane $model,
        ?CabinLayoutEnum $layout = null,
    ): AirlineAirplane {
        $homeAirport = $airline->homeAirport;
        if (! $homeAirport) {
            throw new RuntimeException('فرودگاه مبدأ برای این ایرلاین یافت نشد.');
        }

        // aircraft_specs.json already holds exact real-world Net Market / Used Market USD prices
        $isUsedClassic = (bool) $model->is_used_market_only;
        $price = (int) $model->purchase_price;
        $initialCondition = $isUsedClassic ? 82.0 : 100.0;
        $initialHours = $isUsedClassic ? 3_200.0 : 0.0;
        $initialCycles = $isUsedClassic ? 1_600 : 0;
        $fhSinceA = $isUsedClassic ? 120.0 : 0.0;
        $fhSinceC = $isUsedClassic ? 1_200.0 : 0.0;

        $resolvedLayout = $this->resolveLayout($model, $layout);
        $seats = $this->matchLifecycle->computeCabinSeats($model, $resolvedLayout);
        $flightMode = $resolvedLayout->flightMode();
        $serviceTier = $resolvedLayout->subMode();
        $cargoCapKg = $flightMode === FlightModeEnum::CARGO ? $model->effectiveCargoKg() : 0;

        return DB::transaction(function () use (
            $airline,
            $model,
            $homeAirport,
            $price,
            $initialCondition,
            $initialHours,
            $initialCycles,
            $fhSinceA,
            $fhSinceC,
            $resolvedLayout,
            $flightMode,
            $serviceTier,
            $seats,
            $cargoCapKg,
            $isUsedClassic
        ): AirlineAirplane {
            $this->finance->chargeStrict(
                $airline,
                $price,
                'aircraft_purchase',
                ($isUsedClassic ? 'خرید هواپیمای کارکرده/کلکسیونی ' : 'خرید هواپیمای نو ').$model->name,
                ['airplane_id' => $model->id]
            );

            $plane = AirlineAirplane::create([
                'game_match_id' => $airline->game_match_id,
                'owner_airline_id' => $airline->id,
                'operator_airline_id' => $airline->id,
                'airplane_id' => $model->id,
                'current_match_airport_id' => $homeAirport->id,
                'callsign' => $this->geo->generateCallsign($airline, $model),
                'cabin_layout' => $resolvedLayout,
                'flight_mode' => $flightMode,
                'service_tier' => $serviceTier,
                'eco_seats' => $seats['eco'],
                'biz_seats' => $seats['biz'],
                'vip_seats' => $seats['vip'],
                'cargo_capacity_kg' => $cargoCapKg,
                'condition' => $initialCondition,
                'total_flight_hours' => $initialHours,
                'total_flight_cycles' => $initialCycles,
                'fh_since_check_a' => $fhSinceA,
                'fh_since_check_c' => $fhSinceC,
                'auto_maintenance_threshold' => 75,
                'status' => AirlineAirplaneStatusEnum::IDLE,
                'purchase_value' => $price,
                'is_starter' => false,
            ]);

            $this->finance->recalculateMatchLeaderboard($airline->gameMatch);

            return $plane;
        });
    }

    public function retrofitCabin(Airline $airline, AirlineAirplane $aircraft, CabinLayoutEnum $newLayout): AirlineAirplane
    {
        if ($aircraft->operator_airline_id !== $airline->id) {
            throw new RuntimeException('شما بهره‌بردار این هواپیما نیستید.');
        }

        if ($aircraft->status !== AirlineAirplaneStatusEnum::IDLE) {
            throw new RuntimeException('برای تغییر چیدمان کابین، هواپیما باید در وضعیت آماده پرواز (Idle) باشد.');
        }

        $aircraft->loadMissing('airplane');
        if ($aircraft->effectiveFlightMode() === FlightModeEnum::CARGO || ! $aircraft->airplane->category->supportsCabinConfig()) {
            throw new RuntimeException('این مدل هواپیما (یا هواپیمای باری/P2F) قابلیت تغییر چیدمان کابین مسافری ندارد.');
        }

        if (! $newLayout->isCommercialConfigurable()) {
            throw new RuntimeException('چیدمان انتخابی برای هواپیمای مسافری معتبر نیست.');
        }

        $mroLvl = ($aircraft->current_match_airport_id === $airline->homeAirport?->id && $airline->homeAirport)
            ? $airline->homeAirport->effectiveMroLevel()
            : 1;
        $costDisc = (float) config("game.airport_modules.mro_hangar.{$mroLvl}.maintenance_cost_discount", 0.0);
        $speedBonus = (float) config("game.airport_modules.mro_hangar.{$mroLvl}.maintenance_speed_bonus", 0.0);

        $cost = max(50_000, (int) round(
            $aircraft->airplane->purchase_price
            * (float) config('game.cabin_layouts.retrofit_cost_ratio', 0.035)
            * (1.0 - $costDisc)
        ));
        $seats = $this->matchLifecycle->computeCabinSeats($aircraft->airplane, $newLayout);
        $gameMins = (int) round(
            (int) config('game.cabin_layouts.retrofit_game_minutes', 180)
            * max(0.40, 1.0 - $speedBonus)
        );
        $downtimeSeconds = $this->gameMinutesToRealSeconds($airline->gameMatch, $gameMins);

        return DB::transaction(function () use ($airline, $aircraft, $newLayout, $cost, $seats, $downtimeSeconds): AirlineAirplane {
            $this->finance->chargeStrict($airline, $cost, 'cabin_retrofit', "تغییر چیدمان کابین {$aircraft->callsign} به {$newLayout->labelFa()}");

            $aircraft->update([
                'cabin_layout' => $newLayout,
                'flight_mode' => FlightModeEnum::PASSENGER,
                'service_tier' => $newLayout->subMode(),
                'eco_seats' => $seats['eco'],
                'biz_seats' => $seats['biz'],
                'vip_seats' => $seats['vip'],
                'cargo_capacity_kg' => 0,
                'status' => AirlineAirplaneStatusEnum::MAINTENANCE,
                'maintenance_ends_at' => now()->addSeconds($downtimeSeconds),
            ]);

            Cache::put("aircraft_maint_meta:{$aircraft->id}", [
                'type' => 'retrofit',
                'restore' => 0.0,
            ], now()->addDays(7));

            return $aircraft->fresh();
        });
    }

    /**
     * Formal Passenger-to-Freighter (P2F) structural conversion inside the airline's Home Hub MRO Hangar.
     */
    public function convertPassengerToFreighter(Airline $airline, AirlineAirplane $aircraft): AirlineAirplane
    {
        if ($aircraft->owner_airline_id !== $airline->id || $aircraft->operator_airline_id !== $airline->id) {
            throw new RuntimeException('فقط مالکِ در اختیار هواپیما می‌تواند تبدیل P2F انجام دهد.');
        }

        if ($aircraft->status !== AirlineAirplaneStatusEnum::IDLE) {
            throw new RuntimeException('برای تبدیل P2F، هواپیما باید در وضعیت آماده پرواز (Idle) باشد.');
        }

        $aircraft->loadMissing('airplane');
        if ($aircraft->isP2fConverted() || $aircraft->effectiveFlightMode() === FlightModeEnum::CARGO) {
            throw new RuntimeException('این هواپیما هم‌اکنون در حالت باری (Cargo) قرار دارد.');
        }

        if (! $aircraft->airplane->isP2fConvertible()) {
            throw new RuntimeException("مدل {$aircraft->airplane->name} در استاندارد واقعی هوانوردی قابلیت تبدیل P2F ندارد.");
        }

        $homeAirport = $airline->homeAirport;
        if (! $homeAirport || ! $homeAirport->supportsP2fConversion()) {
            throw new RuntimeException('برای تبدیل P2F باید آشیانه MRO فرودگاه مبدأ خود را حداقل به سطح ۲ ارتقا دهید.');
        }

        if ($aircraft->current_match_airport_id !== $homeAirport->id || $aircraft->isGroundedAtDiversion()) {
            throw new RuntimeException('هواپیما برای ورود به خط تبدیل P2F باید به‌صورت فیزیکی در فرودگاه اصلی (Home Hub) شما حضور داشته باشد.');
        }

        $mroLvl = $homeAirport->effectiveMroLevel();
        $p2fDiscount = (float) config("game.airport_modules.mro_hangar.{$mroLvl}.p2f_discount", 0.0);
        if ($p2fDiscount <= 0.0 && $mroLvl > 2) {
            $p2fDiscount = min(0.30, ($mroLvl - 2) * (float) config('game.maintenance.p2f_mro_discount_per_level', 0.08));
        }
        $speedBonus = (float) config("game.airport_modules.mro_hangar.{$mroLvl}.maintenance_speed_bonus", 0.0);

        $baseCost = max(1_000_000, (int) $aircraft->airplane->p2f_conversion_cost);
        $cost = (int) round($baseCost * max(0.50, 1.0 - $p2fDiscount));
        $baseGameHours = max(12, (int) ($aircraft->airplane->p2f_conversion_game_hours ?: 24));
        $effectiveGameMins = max(180, (int) round($baseGameHours * 60.0 * max(0.40, 1.0 - $speedBonus)));
        $realSeconds = $this->gameMinutesToRealSeconds($airline->gameMatch, $effectiveGameMins);

        return DB::transaction(function () use ($airline, $aircraft, $cost, $realSeconds): AirlineAirplane {
            $this->finance->chargeStrict(
                $airline,
                $cost,
                'p2f_conversion',
                "تبدیل ساختاری P2F هواپیمای {$aircraft->callsign} ({$aircraft->airplane->name}) به باری خالص",
                ['airline_airplane_id' => $aircraft->id]
            );

            $aircraft->schedules()->update(['is_active' => false]);

            $aircraft->update([
                'status' => AirlineAirplaneStatusEnum::P2F_CONVERTING,
                'p2f_completes_at' => now()->addSeconds($realSeconds),
            ]);

            $this->finance->recalculateMatchLeaderboard($airline->gameMatch);

            return $aircraft->fresh();
        });
    }

    /**
     * Completes all due P2F conversions cleanly, turning the airframe into a pure CARGO freighter.
     */
    public function processP2fCompletions(GameMatch $match): int
    {
        $due = $match->airlineAirplanes()
            ->with(['airplane', 'ownerAirline'])
            ->where('status', AirlineAirplaneStatusEnum::P2F_CONVERTING)
            ->whereNotNull('p2f_completes_at')
            ->where('p2f_completes_at', '<=', now())
            ->get();

        $completed = 0;

        foreach ($due as $plane) {
            DB::transaction(function () use ($match, $plane, &$completed): void {
                $locked = AirlineAirplane::where('id', $plane->id)->lockForUpdate()->with('airplane')->first();
                if (! $locked || $locked->status !== AirlineAirplaneStatusEnum::P2F_CONVERTING) {
                    return;
                }

                $cargoKg = max(5_000, (int) $locked->airplane->p2f_cargo_capacity_kg);

                $locked->update([
                    'p2f_converted_at' => now(),
                    'p2f_completes_at' => null,
                    'flight_mode' => FlightModeEnum::CARGO,
                    'service_tier' => FlightSubModeEnum::CARGO,
                    'cabin_layout' => CabinLayoutEnum::CARGO_ONLY,
                    'eco_seats' => 0,
                    'biz_seats' => 0,
                    'vip_seats' => 0,
                    'cargo_capacity_kg' => $cargoKg,
                    'condition' => 100.0,
                    'fh_since_check_a' => 0.0,
                    'fh_since_check_c' => 0.0,
                    'status' => AirlineAirplaneStatusEnum::IDLE,
                ]);

                MatchEvent::create([
                    'game_match_id' => $match->id,
                    'airline_id' => $locked->owner_airline_id,
                    'type' => MatchEventTypeEnum::P2F_CONVERSION,
                    'severity' => 'success',
                    'title_fa' => "تکمیل تبدیل باری P2F ({$locked->callsign})",
                    'description_fa' => "هواپیمای {$locked->callsign} ({$locked->airplane->name}) پس از تبدیل ساختاری در آشیانه MRO با ظرفیت خالص ".number_format($cargoKg).' کیلوگرم بار آماده عملیات باری (Cargo) شد.',
                ]);

                $completed++;
            });
        }

        return $completed;
    }

    /**
     * Initiates realistic Check A / Check C / Check D maintenance.
     * IMPORTANT: Condition is NOT restored immediately on start—restoration happens on completion
     * inside processCompletedMaintenance()!
     */
    public function startMaintenance(Airline $airline, AirlineAirplane $aircraft, string $checkType = 'check_a'): AirlineAirplane
    {
        if ($aircraft->operator_airline_id !== $airline->id) {
            throw new RuntimeException('شما بهره‌بردار این هواپیما نیستید.');
        }

        if (! in_array($aircraft->status, [
            AirlineAirplaneStatusEnum::IDLE,
            AirlineAirplaneStatusEnum::SCHEDULED,
            AirlineAirplaneStatusEnum::DIVERTED_GROUNDED,
        ], true)) {
            throw new RuntimeException('هواپیما برای ورود به آشیانه تعمیرات نباید در حال پرواز باشد.');
        }

        $aircraft->loadMissing(['airplane', 'activeLease.lessorAirline']);

        $normalizedType = in_array($checkType, ['check_a', 'check_c', 'check_d'], true) ? $checkType : 'check_a';

        $ratio = (float) config("game.maintenance.{$normalizedType}_cost_ratio", 0.0045);
        $baseGameMins = (int) config("game.maintenance.{$normalizedType}_game_minutes", 360);
        $restore = (float) config("game.maintenance.{$normalizedType}_restore", 35.0);

        $isAtHomeHub = ! $aircraft->isGroundedAtDiversion()
            && $airline->homeAirport !== null
            && $aircraft->current_match_airport_id === $airline->homeAirport->id;
        $mroLvl = $isAtHomeHub ? $airline->homeAirport->effectiveMroLevel() : 1;
        $costDisc = (float) config("game.airport_modules.mro_hangar.{$mroLvl}.maintenance_cost_discount", 0.0);
        $speedBonus = (float) config("game.airport_modules.mro_hangar.{$mroLvl}.maintenance_speed_bonus", 0.0);

        // Emergency repair at a diversion airport incurs a 25% mobile MRO surcharge
        $diversionSurcharge = $aircraft->isGroundedAtDiversion() ? 1.25 : 1.0;

        $cost = max(25_000, (int) round(
            $aircraft->airplane->purchase_price * $ratio * (1.0 - $costDisc) * $diversionSurcharge
        ));
        $effectiveGameMins = max(30, (int) round($baseGameMins * max(0.35, 1.0 - $speedBonus)));
        $realSeconds = $this->gameMinutesToRealSeconds($airline->gameMatch, $effectiveGameMins);

        $label = match ($normalizedType) {
            'check_d' => 'بازسازی اساسی Check D',
            'check_c' => 'اورهال کامل Check C',
            default => 'سرویس دوره‌ای Check A',
        };

        // Wet Lease: lessor is responsible for scheduled maintenance cost!
        $activeLease = $aircraft->activeLease;
        $isWetLease = $activeLease
            && $activeLease->lease_type === LeaseTypeEnum::WET
            && $activeLease->lessee_airline_id === $airline->id;

        return DB::transaction(function () use ($airline, $aircraft, $normalizedType, $label, $cost, $restore, $realSeconds, $isWetLease, $activeLease): AirlineAirplane {
            if ($isWetLease) {
                if ($activeLease->lessorAirline) {
                    $this->finance->chargeOperational(
                        $activeLease->lessorAirline,
                        $cost,
                        'maintenance',
                        "{$label} (تعهد موجر اجاره Wet) برای {$aircraft->callsign}"
                    );
                }
                // Market wet-lease lessor covers maintenance internally ($0 to lessee)
            } else {
                $this->finance->chargeOperational($airline, $cost, 'maintenance', "{$label} برای {$aircraft->callsign}");
            }

            // Do NOT restore condition now; condition restores when maintenance completes!
            $aircraft->update([
                'status' => AirlineAirplaneStatusEnum::MAINTENANCE,
                'maintenance_ends_at' => now()->addSeconds($realSeconds),
            ]);

            Cache::put("aircraft_maint_meta:{$aircraft->id}", [
                'type' => $normalizedType,
                'restore' => $restore,
            ], now()->addDays(7));

            return $aircraft->fresh();
        });
    }

    /**
     * Completes all due maintenance checks, restoring condition & resetting FH Check A / Check C counters
     * ONLY upon completion.
     */
    public function processCompletedMaintenance(GameMatch $match): int
    {
        $due = $match->airlineAirplanes()
            ->with(['airplane', 'activeSchedule'])
            ->where('status', AirlineAirplaneStatusEnum::MAINTENANCE)
            ->whereNotNull('maintenance_ends_at')
            ->where('maintenance_ends_at', '<=', now())
            ->get();

        $completed = 0;

        foreach ($due as $plane) {
            DB::transaction(function () use ($plane, &$completed): void {
                $locked = AirlineAirplane::where('id', $plane->id)->lockForUpdate()->with(['airplane', 'activeSchedule'])->first();
                if (! $locked || $locked->status !== AirlineAirplaneStatusEnum::MAINTENANCE) {
                    return;
                }

                $meta = Cache::pull("aircraft_maint_meta:{$locked->id}");
                if (is_array($meta) && isset($meta['type'])) {
                    $checkType = (string) $meta['type'];
                    $restore = (float) ($meta['restore'] ?? 0.0);
                } else {
                    // Deterministic fallback if cache was cleared mid-maintenance
                    if ($locked->needsCheckC() || $locked->condition < 55.0) {
                        $checkType = 'check_c';
                        $restore = (float) config('game.maintenance.check_c_restore', 100.0);
                    } else {
                        $checkType = 'check_a';
                        $restore = (float) config('game.maintenance.check_a_restore', 35.0);
                    }
                }

                $updates = [
                    'maintenance_ends_at' => null,
                ];

                if ($checkType === 'check_c' || $checkType === 'check_d') {
                    $updates['condition'] = 100.0;
                    $updates['fh_since_check_a'] = 0.0;
                    $updates['fh_since_check_c'] = 0.0;
                } elseif ($checkType === 'check_a') {
                    $updates['condition'] = min(100.0, round($locked->condition + $restore, 2));
                    $updates['fh_since_check_a'] = 0.0;
                }
                // 'retrofit' keeps existing condition & FH counters intact

                if ($locked->current_diversion_airport_id !== null) {
                    $updates['status'] = AirlineAirplaneStatusEnum::DIVERTED_GROUNDED;
                } elseif ($locked->activeSchedule !== null) {
                    $updates['status'] = AirlineAirplaneStatusEnum::SCHEDULED;
                } else {
                    $updates['status'] = AirlineAirplaneStatusEnum::IDLE;
                }

                $locked->update($updates);
                $completed++;
            });
        }

        return $completed;
    }

    public function updateAutoMaintenance(Airline $airline, AirlineAirplane $aircraft, int $threshold): AirlineAirplane
    {
        if ($aircraft->operator_airline_id !== $airline->id) {
            throw new RuntimeException('دسترسی غیرمجاز.');
        }

        $aircraft->update([
            'auto_maintenance_threshold' => max(0, min(95, $threshold)),
        ]);

        return $aircraft->fresh();
    }

    public function listForUsedSale(Airline $airline, AirlineAirplane $aircraft, int $askingPrice): AirlineAirplane
    {
        if ($aircraft->owner_airline_id !== $airline->id || $aircraft->operator_airline_id !== $airline->id) {
            throw new RuntimeException('فقط مالکِ در اختیار هواپیما می‌تواند آن را برای فروش بگذارد.');
        }

        if ((int) $aircraft->purchase_value <= 0 || $aircraft->activeLease()->exists()) {
            throw new RuntimeException('هواپیمای استیجاری متعلق به بازار لیزینگ است و امکان فروش آن وجود ندارد؛ برای بازگرداندن از گزینه فسخ اجاره استفاده کنید.');
        }

        if ($aircraft->status !== AirlineAirplaneStatusEnum::IDLE) {
            throw new RuntimeException('هواپیما برای فروش باید در وضعیت آماده پرواز باشد.');
        }

        $fairValue = $aircraft->depreciatedValue();
        $min = (int) round($fairValue * (float) config('game.guardrails.used_sale_min_ratio', 0.55));
        $max = (int) round($fairValue * (float) config('game.guardrails.used_sale_max_ratio', 1.35));

        if ($askingPrice < $min || $askingPrice > $max) {
            throw new RuntimeException('قیمت فروش دست‌دوم برای جلوگیری از تبانی باید بین '.number_format($min).' تا '.number_format($max).' دلار باشد.');
        }

        $aircraft->update([
            'status' => AirlineAirplaneStatusEnum::FOR_SALE,
            'sale_price' => $askingPrice,
        ]);

        return $aircraft->fresh();
    }

    public function buyUsedFromPlayer(Airline $buyer, AirlineAirplane $aircraft): AirlineAirplane
    {
        if ($aircraft->game_match_id !== $buyer->game_match_id) {
            throw new RuntimeException('این هواپیما متعلق به این مسابقه نیست.');
        }

        if ($aircraft->status !== AirlineAirplaneStatusEnum::FOR_SALE || ! $aircraft->sale_price) {
            throw new RuntimeException('این هواپیما در حال حاضر برای فروش نیست.');
        }

        if ($aircraft->owner_airline_id === $buyer->id) {
            throw new RuntimeException('نمی‌توانید هواپیمای خودتان را بخرید.');
        }

        $seller = $aircraft->ownerAirline;
        $price = (int) $aircraft->sale_price;

        return DB::transaction(function () use ($buyer, $seller, $aircraft, $price): AirlineAirplane {
            $this->finance->transferStrict($buyer, $seller, $price, 'used_aircraft_trade', "معامله دست‌دوم هواپیمای {$aircraft->callsign}");

            // Zero teleport: used aircraft bought from another player remains physically at its current airport!
            $aircraft->update([
                'owner_airline_id' => $buyer->id,
                'operator_airline_id' => $buyer->id,
                'status' => AirlineAirplaneStatusEnum::IDLE,
                'sale_price' => null,
                'is_starter' => false,
            ]);

            return $aircraft->fresh();
        });
    }

    public function sellInstantToMarket(Airline $airline, AirlineAirplane $aircraft): int
    {
        if ($aircraft->owner_airline_id !== $airline->id || $aircraft->operator_airline_id !== $airline->id) {
            throw new RuntimeException('شما مالک این هواپیما نیستید.');
        }

        if ((int) $aircraft->purchase_value <= 0 || $aircraft->activeLease()->exists()) {
            throw new RuntimeException('هواپیمای استیجاری متعلق به بازار لیزینگ است و امکان فروش آن وجود ندارد؛ برای بازگرداندن از گزینه فسخ اجاره استفاده کنید.');
        }

        if ($aircraft->is_starter && $airline->ownedAirplanes()->count() <= 1) {
            throw new RuntimeException('نمی‌توانید تنها هواپیمای پایه خود را بفروشید.');
        }

        if (! in_array($aircraft->status, [AirlineAirplaneStatusEnum::IDLE, AirlineAirplaneStatusEnum::FOR_SALE], true)) {
            throw new RuntimeException('ابتدا خط پروازی این هواپیما را متوقف کنید.');
        }

        $proceeds = (int) round($aircraft->depreciatedValue() * (float) config('game.guardrails.market_instant_sell_ratio', 0.72));

        return DB::transaction(function () use ($airline, $aircraft, $proceeds): int {
            $callsign = $aircraft->callsign;
            $aircraft->schedules()->update(['is_active' => false]);
            $aircraft->delete();
            $this->finance->deposit($airline, $proceeds, 'aircraft_sale', "فروش فوری هواپیمای {$callsign} به بازار");
            $this->finance->recalculateMatchLeaderboard($airline->gameMatch);

            return $proceeds;
        });
    }

    /**
     * Market Dry or Wet (ACMI) Lease with real-world LRF (0.85%/mo Dry, 1.35%/mo Wet) and 2-month refundable deposit.
     */
    public function leaseFromMarket(
        Airline $lessee,
        Airplane $model,
        int $durationGameDays = 30,
        ?CabinLayoutEnum $layout = null,
        LeaseTypeEnum $leaseType = LeaseTypeEnum::DRY,
    ): AircraftLease {
        $homeAirport = $lessee->homeAirport;
        if (! $homeAirport) {
            throw new RuntimeException('فرودگاه مبدأ یافت نشد.');
        }

        $durationGameDays = max(15, min(180, $durationGameDays));
        $terms = $this->calculateLeaseTerms((int) $model->purchase_price, $leaseType);
        $deposit = $terms['deposit_amount'];
        $hourlyRate = $terms['hourly_rate'];

        $resolvedLayout = $this->resolveLayout($model, $layout);
        $seats = $this->matchLifecycle->computeCabinSeats($model, $resolvedLayout);
        $flightMode = $resolvedLayout->flightMode();
        $serviceTier = $resolvedLayout->subMode();
        $cargoCapKg = $flightMode === FlightModeEnum::CARGO ? $model->effectiveCargoKg() : 0;
        $match = $lessee->gameMatch;

        return DB::transaction(function () use (
            $lessee,
            $model,
            $homeAirport,
            $deposit,
            $hourlyRate,
            $durationGameDays,
            $resolvedLayout,
            $flightMode,
            $serviceTier,
            $seats,
            $cargoCapKg,
            $leaseType,
            $match
        ): AircraftLease {
            $typeLabel = $leaseType === LeaseTypeEnum::WET ? 'اجاره Wet (ACMI)' : 'اجاره Dry';
            $this->finance->chargeStrict($lessee, $deposit, 'lease_deposit', "ودیعه ۲ ماهه قابل بازگشت {$typeLabel} برای {$model->name}");

            $plane = AirlineAirplane::create([
                'game_match_id' => $match->id,
                'owner_airline_id' => $lessee->id,
                'operator_airline_id' => $lessee->id,
                'airplane_id' => $model->id,
                'current_match_airport_id' => $homeAirport->id,
                'callsign' => $this->geo->generateCallsign($lessee, $model),
                'cabin_layout' => $resolvedLayout,
                'flight_mode' => $flightMode,
                'service_tier' => $serviceTier,
                'eco_seats' => $seats['eco'],
                'biz_seats' => $seats['biz'],
                'vip_seats' => $seats['vip'],
                'cargo_capacity_kg' => $cargoCapKg,
                'condition' => 98.0,
                'total_flight_hours' => 0.0,
                'total_flight_cycles' => 0,
                'fh_since_check_a' => 0.0,
                'fh_since_check_c' => 0.0,
                'auto_maintenance_threshold' => 75,
                'status' => AirlineAirplaneStatusEnum::IDLE,
                'purchase_value' => 0, // Leased from market: not owned equity!
                'is_starter' => false,
            ]);

            $startMin = $match->game_clock_minutes;

            return AircraftLease::create([
                'game_match_id' => $match->id,
                'lessor_airline_id' => null,
                'lessee_airline_id' => $lessee->id,
                'airline_airplane_id' => $plane->id,
                'lease_type' => $leaseType,
                'deposit_amount' => $deposit,
                'hourly_rate' => $hourlyRate,
                'duration_game_days' => $durationGameDays,
                'starts_at_game_min' => $startMin,
                'ends_at_game_min' => $startMin + ($durationGameDays * 1440),
                'last_billed_game_min' => $startMin,
                'status' => LeaseStatusEnum::ACTIVE,
            ]);
        });
    }

    /**
     * Player-to-Player Lease offer (Dry or Wet) with real-world LRF anti-collusion guardrails.
     */
    public function offerPlayerLease(
        Airline $lessor,
        AirlineAirplane $aircraft,
        LeaseTypeEnum $leaseType,
        int $hourlyRate,
        int $durationGameDays = 30,
    ): AircraftLease {
        if ($aircraft->owner_airline_id !== $lessor->id || $aircraft->operator_airline_id !== $lessor->id) {
            throw new RuntimeException('فقط مالکِ در اختیار هواپیما می‌تواند آن را اجاره دهد.');
        }

        if ((int) $aircraft->purchase_value <= 0 || $aircraft->activeLease()->exists()) {
            throw new RuntimeException('هواپیمای استیجاری متعلق به بازار لیزینگ است و امکان اجاره مجدد آن وجود ندارد.');
        }

        if ($aircraft->status !== AirlineAirplaneStatusEnum::IDLE) {
            throw new RuntimeException('هواپیما برای آگهی اجاره باید در وضعیت آماده پرواز باشد.');
        }

        $aircraft->loadMissing('airplane');
        $terms = $this->calculateLeaseTerms($aircraft->depreciatedValue(), $leaseType);
        $fairHourly = $terms['hourly_rate'];
        $min = (int) round($fairHourly * (float) config('game.guardrails.lease_hourly_min_ratio', 0.70));
        $max = (int) round($fairHourly * (float) config('game.guardrails.lease_hourly_max_ratio', 1.40));

        if ($hourlyRate < $min || $hourlyRate > $max) {
            throw new RuntimeException('نرخ ساعتی اجاره (بر مبنای LRF واقعی) باید بین '.number_format($min).' تا '.number_format($max).' دلار باشد.');
        }

        $deposit = $hourlyRate * (int) config('game.lease.hours_per_month', 720) * (int) config('game.lease.deposit_months', 2);
        $aircraft->update(['status' => AirlineAirplaneStatusEnum::LEASED_OUT]);

        return AircraftLease::create([
            'game_match_id' => $lessor->game_match_id,
            'lessor_airline_id' => $lessor->id,
            'lessee_airline_id' => null,
            'airline_airplane_id' => $aircraft->id,
            'lease_type' => $leaseType,
            'deposit_amount' => $deposit,
            'hourly_rate' => $hourlyRate,
            'duration_game_days' => max(15, min(180, $durationGameDays)),
            'status' => LeaseStatusEnum::PENDING,
        ]);
    }

    public function acceptPlayerLease(Airline $lessee, AircraftLease $lease): AircraftLease
    {
        if ($lease->status !== LeaseStatusEnum::PENDING || $lease->game_match_id !== $lessee->game_match_id) {
            throw new RuntimeException('این آگهی اجاره دیگر فعال نیست.');
        }

        if ($lease->lessor_airline_id === $lessee->id) {
            throw new RuntimeException('نمی‌توانید هواپیمای خودتان را اجاره کنید.');
        }

        $match = $lessee->gameMatch;
        $lessor = $lease->lessorAirline;
        $aircraft = $lease->airlineAirplane;

        return DB::transaction(function () use ($lessee, $lessor, $lease, $aircraft, $match): AircraftLease {
            if ($lessor && $lease->deposit_amount > 0) {
                $this->finance->transferStrict($lessee, $lessor, $lease->deposit_amount, 'lease_deposit', "ودیعه ۲ ماهه اجاره هواپیمای {$aircraft->callsign}");
            }

            $startMin = $match->game_clock_minutes;
            $lease->update([
                'lessee_airline_id' => $lessee->id,
                'starts_at_game_min' => $startMin,
                'ends_at_game_min' => $startMin + ($lease->duration_game_days * 1440),
                'last_billed_game_min' => $startMin,
                'status' => LeaseStatusEnum::ACTIVE,
            ]);

            // Zero teleport: player-leased aircraft stays physically at its current airport!
            $aircraft->update([
                'operator_airline_id' => $lessee->id,
                'status' => AirlineAirplaneStatusEnum::IDLE,
            ]);

            return $lease->fresh();
        });
    }

    /**
     * Bills real hourly LRF leases (with 2-month refundable deposit on healthy return)
     * AND fixed hourly fleet OPEX (hull insurance + base hangar/crew overhead, respecting wet lease lessor responsibility).
     */
    public function billHourlyLeasesAndFixedOpex(GameMatch $match): void
    {
        $nowMin = (int) $match->game_clock_minutes;

        // 1. Active aircraft leases
        $activeLeases = $match->leases()
            ->with(['lessorAirline.wallet', 'lesseeAirline.wallet', 'airlineAirplane'])
            ->where('status', LeaseStatusEnum::ACTIVE)
            ->get();

        $leaseLedgerEntries = [];

        foreach ($activeLeases as $lease) {
            $aircraft = $lease->airlineAirplane;
            if (! $aircraft) {
                $lease->update(['status' => LeaseStatusEnum::ENDED]);

                continue;
            }

            $elapsedHours = (int) floor(($nowMin - (int) $lease->last_billed_game_min) / 60);
            if ($elapsedHours >= 1 && $lease->lesseeAirline) {
                $amount = $elapsedHours * (int) $lease->hourly_rate;
                if ($lease->lessorAirline) {
                    $leaseLedgerEntries[] = [
                        'airline' => $lease->lesseeAirline,
                        'type' => 'withdraw',
                        'amount' => $amount,
                        'category' => 'lease_payment',
                        'description_fa' => "اجاره‌بهای {$aircraft->callsign}",
                        'meta' => ['counterparty_airline_id' => $lease->lessorAirline->id],
                    ];
                    $leaseLedgerEntries[] = [
                        'airline' => $lease->lessorAirline,
                        'type' => 'deposit',
                        'amount' => $amount,
                        'category' => 'lease_payment',
                        'description_fa' => "اجاره‌بهای {$aircraft->callsign}",
                        'meta' => ['counterparty_airline_id' => $lease->lesseeAirline->id],
                    ];
                } else {
                    $leaseLedgerEntries[] = [
                        'airline' => $lease->lesseeAirline,
                        'type' => 'withdraw',
                        'amount' => $amount,
                        'category' => 'lease_payment',
                        'description_fa' => "اجاره‌بهای بازار {$aircraft->callsign}",
                        'meta' => [],
                    ];
                }
                $lease->update(['last_billed_game_min' => (int) $lease->last_billed_game_min + ($elapsedHours * 60)]);
            }

            if ($lease->ends_at_game_min !== null && $nowMin >= (int) $lease->ends_at_game_min) {
                $aircraft->schedules()->update(['is_active' => false]);

                // Refundable 2-month deposit upon healthy return (forfeited if crashed; prorated if damaged <70%)
                if ($lease->deposit_amount > 0 && $lease->lesseeAirline && $aircraft->status !== AirlineAirplaneStatusEnum::CRASHED) {
                    $condRatio = $aircraft->condition >= 70.0
                        ? 1.0
                        : max(0.0, ($aircraft->condition - 20.0) / 50.0);
                    $refund = (int) round($lease->deposit_amount * $condRatio);

                    if ($refund > 0) {
                        if ($lease->lessorAirline) {
                            $leaseLedgerEntries[] = [
                                'airline' => $lease->lessorAirline,
                                'type' => 'withdraw',
                                'amount' => $refund,
                                'category' => 'lease_deposit_refund',
                                'description_fa' => "بازگشت ودیعه اجاره هواپیمای {$aircraft->callsign}",
                                'meta' => ['counterparty_airline_id' => $lease->lesseeAirline->id],
                            ];
                            $leaseLedgerEntries[] = [
                                'airline' => $lease->lesseeAirline,
                                'type' => 'deposit',
                                'amount' => $refund,
                                'category' => 'lease_deposit_refund',
                                'description_fa' => "بازگشت ودیعه اجاره هواپیمای {$aircraft->callsign}",
                                'meta' => ['counterparty_airline_id' => $lease->lessorAirline->id],
                            ];
                        } else {
                            $leaseLedgerEntries[] = [
                                'airline' => $lease->lesseeAirline,
                                'type' => 'deposit',
                                'amount' => $refund,
                                'category' => 'lease_deposit_refund',
                                'description_fa' => "بازگشت ودیعه اجاره بازار هواپیمای {$aircraft->callsign}",
                                'meta' => [],
                            ];
                        }
                    }
                }

                if ($lease->lessorAirline) {
                    // Zero teleport: returned aircraft stays physically where it last landed!
                    $aircraft->update([
                        'operator_airline_id' => $lease->lessor_airline_id,
                        'status' => $aircraft->isGroundedAtDiversion()
                            ? AirlineAirplaneStatusEnum::DIVERTED_GROUNDED
                            : AirlineAirplaneStatusEnum::IDLE,
                    ]);
                } else {
                    $aircraft->delete();
                }

                $lease->update(['status' => LeaseStatusEnum::ENDED]);
            }
        }

        if ($leaseLedgerEntries !== []) {
            $this->finance->applyBatchEntries($leaseLedgerEntries);
        }

        // 2. Fixed hourly Hull Insurance & Base Hangar/Crew Overhead per active fleet aircraft
        $cacheKey = "match_fixed_opex_last_min:{$match->id}";
        $lastBilledMin = Cache::get($cacheKey);
        if ($lastBilledMin === null) {
            Cache::put($cacheKey, (int) (floor($nowMin / 60) * 60), now()->addDays(7));

            return;
        }

        $elapsedOpexHours = (int) floor(($nowMin - (int) $lastBilledMin) / 60);
        if ($elapsedOpexHours < 1) {
            return;
        }

        $monthlyHullRate = (float) config('game.finance.insurance_monthly_hull_rate', 0.0018);
        $hoursPerMonth = max(1.0, (float) config('game.lease.hours_per_month', 720));
        $baseOverheadHourly = (float) config('game.finance.fixed_overhead_per_aircraft_hourly', 180);

        $wetLeasesByPlane = $activeLeases
            ->filter(fn (AircraftLease $l) => $l->lease_type === LeaseTypeEnum::WET && $l->status === LeaseStatusEnum::ACTIVE)
            ->keyBy('airline_airplane_id');

        $airplanes = $match->airlineAirplanes()
            ->with('airplane')
            ->where('status', '!=', AirlineAirplaneStatusEnum::CRASHED)
            ->get();

        $chargesByAirline = [];
        $countByAirline = [];

        foreach ($airplanes as $plane) {
            if (! $plane->airplane) {
                continue;
            }

            /** @var AircraftLease|null $wetLease */
            $wetLease = $wetLeasesByPlane->get($plane->id);
            if ($wetLease) {
                // Wet lease: lessor bears fixed hull insurance & base hangar/crew overhead (market lessor covers internally)
                if (! $wetLease->lessor_airline_id) {
                    continue;
                }
                $payerId = (int) $wetLease->lessor_airline_id;
            } else {
                $payerId = (int) $plane->operator_airline_id;
            }

            $hullVal = max(1_000_000, $plane->depreciatedValue());
            $hullHourly = $hullVal * ($monthlyHullRate / $hoursPerMonth);
            $sizeFactor = max(0.50, min(2.50, ((float) $plane->airplane->mtow_tons) / 75.0));
            $overheadHourly = $baseOverheadHourly * $sizeFactor;

            $totalForPlane = (int) round(($hullHourly + $overheadHourly) * $elapsedOpexHours);
            $chargesByAirline[$payerId] = ($chargesByAirline[$payerId] ?? 0) + $totalForPlane;
            $countByAirline[$payerId] = ($countByAirline[$payerId] ?? 0) + 1;
        }

        if (! empty($chargesByAirline)) {
            $airlines = $match->airlines()->with('wallet')->whereIn('id', array_keys($chargesByAirline))->get()->keyBy('id');
            $opexEntries = [];
            foreach ($chargesByAirline as $airlineId => $amount) {
                $airline = $airlines->get($airlineId);
                if ($airline && $amount > 0) {
                    $cnt = $countByAirline[$airlineId] ?? 1;
                    $opexEntries[] = [
                        'airline' => $airline,
                        'type' => 'withdraw',
                        'amount' => $amount,
                        'category' => 'fixed_opex',
                        'description_fa' => "بیمه بدنه و هزینه ثابت آشیانه ({$cnt} فروند — {$elapsedOpexHours} ساعت بازی)",
                        'meta' => [],
                    ];
                }
            }
            if ($opexEntries !== []) {
                $this->finance->applyBatchEntries($opexEntries);
            }
        }

        Cache::put($cacheKey, (int) $lastBilledMin + ($elapsedOpexHours * 60), now()->addDays(7));
    }

    /**
     * Backward-compatible alias for billHourlyLeasesAndFixedOpex().
     */
    public function billHourlyLeases(GameMatch $match): void
    {
        $this->billHourlyLeasesAndFixedOpex($match);
    }

    /**
     * Backward-compatible alias for legacy GameTickEngine callers.
     */
    public function processLeasesTick(GameMatch $match): void
    {
        $this->billHourlyLeasesAndFixedOpex($match);
    }

    private function gameMinutesToRealSeconds(?GameMatch $match, int $gameMinutes): int
    {
        $scale = max(1.0, (float) ($match?->effectiveTimeScale() ?? 60.0));

        return max(10, (int) round(($gameMinutes * 60.0) / $scale));
    }

    private function resolveLayout(Airplane $model, ?CabinLayoutEnum $requested): CabinLayoutEnum
    {
        if ($model->isCargoOnly()) {
            return CabinLayoutEnum::CARGO_ONLY;
        }
        if ($model->isPrivateJet()) {
            return CabinLayoutEnum::VIP_PRIVATE;
        }
        if ($requested && $requested->isCommercialConfigurable()) {
            return $requested;
        }

        return CabinLayoutEnum::BALANCED;
    }
}
