<?php

namespace App\Services;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\FlightModeEnum;
use App\Enums\LeaseStatusEnum;
use App\Enums\LeaseTypeEnum;
use App\Enums\MatchEventTypeEnum;
use App\Models\AircraftLease;
use App\Models\Airline;
use App\Models\AirlineAirplane;
use App\Models\Airplane;
use App\Models\Flight;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\MatchEvent;
use App\Models\RouteContract;
use Bavix\Wallet\Services\AtomicServiceInterface;
use Bavix\Wallet\Services\CastServiceInterface;
use Bavix\Wallet\Services\PrepareServiceInterface;
use Bavix\Wallet\Services\TransactionServiceInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class FinanceLedgerService
{
    /** @var array<int, int> */
    private static array $leaderboardDeferDepth = [];

    /** @var array<int, GameMatch> */
    private static array $leaderboardDirtyMatches = [];

    /** @var array<string, bool> */
    private static array $knownGraceAirlines = [];

    public static function categoryLabelFa(?string $category): string
    {
        return match ($category) {
            'starting_capital' => 'سرمایه شروع',
            'flight_revenue' => 'درآمد پرواز',
            'passenger_revenue' => 'درآمد بلیت مسافری',
            'vip_revenue' => 'درآمد پرواز و صندلی VIP',
            'cargo_revenue' => 'درآمد حمل بار (Cargo)',
            'vip_charter_revenue' => 'درآمد چارتِر VIP',
            'cargo_charter_revenue' => 'درآمد چارتِر باری',
            'charter_revenue' => 'درآمد چارتِر اختصاصی',
            'fuel_cost' => 'هزینه سوخت',
            'airport_landing_fee' => 'عوارض فرود (MTOW)',
            'pax_terminal_fee' => 'عوارض ترمینال مسافر',
            'cargo_handling_fee' => 'هزینه هندلینگ پایانه بار',
            'overflight_nav_fee' => 'عوارض ناوبری و عبور هوایی (FIR)',
            'catering_handling_cost' => 'هزینه کترینگ و خدمات زمینی',
            'gate_parking_fee' => 'هزینه پارکینگ گیت و اپرون',
            'airport_service_fee' => 'عوارض خدمات فرودگاهی',
            'transit_hub_fee' => 'کارمزد هاب ترانزیت',
            'crew_cost' => 'هزینه خدمه پروازی و کابین',
            'maintenance_reserve' => 'ذخیره و تعمیرات دوره‌ای',
            'hull_insurance' => 'بیمه بدنه و مسئولیت',
            'fixed_opex' => 'هزینه ثابت ناوگان و آشیانه',
            'contract_upfront' => 'حق‌امتیاز قرارداد',
            'contract_breach_penalty' => 'جریمه لغو قرارداد',
            'airport_upgrade' => 'ارتقای زیرساخت فرودگاه',
            'aircraft_purchase' => 'خرید هواپیما',
            'aircraft_sale' => 'فروش هواپیما',
            'used_aircraft_trade' => 'معامله دست‌دوم هواپیما',
            'cabin_retrofit' => 'تغییر چیدمان کابین',
            'p2f_conversion' => 'تبدیل هواپیما به باری (P2F)',
            'maintenance' => 'سرویس و نگهداری فنی',
            'lease_deposit' => 'ودیعه اجاره هواپیما',
            'lease_deposit_refund' => 'بازگشت ودیعه اجاره',
            'lease_payment' => 'اجاره‌بهای هواپیما',
            'alliance_creation' => 'تأسیس اتحاد هوایی',
            'sanction_cost' => 'هزینه تحریم هوایی',
            'sanction_lift_cost' => 'هزینه لغو زودهنگام تحریم',
            'notam_closure_cost' => 'هزینه صدور نوتام (بستن حریم هوایی)',
            'notam_reopen_fee' => 'کارمزد بازگشایی زودهنگام نوتام (ATC)',
            'cancellation_refund_penalty' => 'خسارت لغو پرواز',
            'emergency_diversion_cost' => 'هزینه فرود اضطراری و جابه‌جایی',
            'incident_penalty' => 'خسارت سانحه فنی / خروج از باند',
            'crash_liability' => 'غرامت سقوط (کنوانسیون مونترال)',
            'crash_insurance_payout' => 'پرداخت بیمه بدنه سانحه',
            'emergency_loan' => 'وام اضطراری بانکی',
            'loan_repayment' => 'بازپرداخت وام بانکی',
            'forced_liquidation' => 'فروش اضطراری دارایی',
            'emergency_rescue' => 'تزریق وام نجات خودکار',
            'deposit' => 'واریز',
            'withdraw' => 'برداشت',
            default => 'تراکنش مالی',
        };
    }

    /**
     * Exact real-world itemized flight operating cost breakdown (zero Revenue Share).
     * Strictly separates PASSENGER (pax terminal + catering) vs CARGO (cargo handling) fees,
     * applies home-hub & negotiated contract tariff discounts, and shifts crew/maintenance/insurance
     * onto the lessor when operated under an active Wet Lease (ACMI).
     *
     * @return array{
     *     fuel_cost: int,
     *     mtow_landing_fee: int,
     *     pax_terminal_fee: int,
     *     cargo_handling_fee: int,
     *     overflight_nav_fee: int,
     *     catering_handling_cost: int,
     *     gate_parking_fee: int,
     *     crew_cost: int,
     *     maintenance_reserve_cost: int,
     *     insurance_cost: int,
     *     revenue_share_cost: int,
     *     wet_lease_lessor_covered_cost: int,
     *     raw_crew_cost: int,
     *     raw_maintenance_reserve_cost: int,
     *     raw_insurance_cost: int,
     *     is_wet_leased: bool,
     *     lessor_airline_id: ?int,
     *     total_cost: int,
     *     operator_total_cost: int
     * }
     */
    public function calculateFlightCostBreakdown(
        Flight $flight,
        Airplane $airplane,
        MatchAirport $origin,
        MatchAirport $destination,
        ?RouteContract $contract,
        float $durationHours,
        float $distanceKm,
        int $fuelBurnKg,
        float $fuelIndex,
    ): array {
        $durationHours = max(0.25, $durationHours);
        $distanceKm = max(0.0, $distanceKm);

        $aircraft = $flight->relationLoaded('airlineAirplane')
            ? $flight->airlineAirplane
            : ($flight->airline_airplane_id ? AirlineAirplane::with('activeLease')->find($flight->airline_airplane_id) : null);

        $isCargo = $flight->flight_mode !== null
            ? $flight->flight_mode === FlightModeEnum::CARGO
            : ($flight->flight_type?->isCargo() ?? ($aircraft ? $aircraft->effectiveFlightMode() === FlightModeEnum::CARGO : $airplane->isCargoOnly()));

        $isFerry = $flight->flight_type?->isFerry() ?? false;

        // 1. Fuel cost
        $baseFuelPerKg = (float) config('game.finance.base_fuel_price_per_kg', 0.85);
        $fuelCost = max(0, (int) round(max(0, $fuelBurnKg) * $baseFuelPerKg * max(0.5, $fuelIndex)));

        // Home hub & contract tariff discounts
        $homeDiscountRatio = (float) config('game.airport_fees.home_hub_discount_ratio', 0.50);
        $isDestHome = $destination->owner_airline_id !== null && $destination->owner_airline_id === $flight->airline_id;

        $allianceDiscountPct = 0.0;
        if (! $isDestHome && $destination->owner_airline_id !== null && $flight->airline_id !== null) {
            $opAirline = $flight->relationLoaded('airline') ? $flight->airline : Airline::find($flight->airline_id);
            $destOwner = $destination->relationLoaded('ownerAirline') ? $destination->ownerAirline : Airline::find($destination->owner_airline_id);
            if ($opAirline && $destOwner && $opAirline->alliance_id !== null && $opAirline->alliance_id === $destOwner->alliance_id) {
                $allianceDiscountPct = (float) ($opAirline->alliance?->codeshare_discount_pct ?? config('game.diplomacy.alliance_default_discount_pct', 20.0));
            }
        }

        $maxDiscountPct = (float) config('game.guardrails.fee_discount_max_pct', 50.0);
        $landingDiscountPct = min($maxDiscountPct, max((float) ($contract?->landing_fee_discount_pct ?? 0.0), $allianceDiscountPct));
        $paxDiscountPct = min($maxDiscountPct, max((float) ($contract?->pax_fee_discount_pct ?? 0.0), $allianceDiscountPct));
        $cargoDiscountPct = min($maxDiscountPct, max((float) ($contract?->cargo_fee_discount_pct ?? 0.0), $allianceDiscountPct));

        // 2. MTOW Landing Fee
        $landingRate = (int) ($contract?->landing_fee_per_ton
            ?: ($destination->default_landing_fee_per_ton
                ?: config('game.airport_fees.landing_fee_per_ton.default', 14)));
        $rawLanding = max(1, (int) $airplane->mtow_tons) * $landingRate;
        $landingFactor = $isDestHome ? (1.0 - $homeDiscountRatio) : (1.0 - ($landingDiscountPct / 100.0));
        $mtowLandingFee = max(0, (int) round($rawLanding * $landingFactor));

        // 3. Passenger Terminal Fee (strictly 0 on CARGO and FERRY flights)
        $paxTerminalFee = 0;
        if (! $isCargo && ! $isFerry) {
            $paxRate = (int) ($destination->pax_terminal_fee ?: config('game.airport_fees.pax_terminal_fee_per_pax.default', 28));
            $vipMult = (float) config('game.airport_fees.pax_terminal_fee_per_pax.vip_multiplier', 2.0);
            $stdPax = max(0, (int) $flight->booked_eco) + max(0, (int) $flight->booked_biz);
            $vipPax = max(0, (int) $flight->booked_vip);
            $rawPaxFee = ($stdPax * $paxRate) + ($vipPax * $paxRate * $vipMult);
            $paxFactor = $isDestHome ? (1.0 - $homeDiscountRatio) : (1.0 - ($paxDiscountPct / 100.0));
            $paxTerminalFee = max(0, (int) round($rawPaxFee * $paxFactor));
        }

        // 4. Cargo Handling Fee (strictly 0 on PASSENGER and FERRY flights)
        $cargoHandlingFee = 0;
        if ($isCargo && ! $isFerry) {
            $cargoRatePerTon = (int) ($destination->cargo_handling_fee ?: config('game.airport_fees.cargo_handling_fee_per_ton.default', 95));
            $expMult = (float) config('game.airport_fees.cargo_handling_fee_per_ton.express_multiplier', 1.35);
            $genTons = max(0, (int) $flight->booked_general_cargo_kg) / 1000.0;
            $expTons = max(0, (int) $flight->booked_express_cargo_kg) / 1000.0;
            $rawCargoFee = ($genTons * $cargoRatePerTon) + ($expTons * $cargoRatePerTon * $expMult);
            $cargoFactor = $isDestHome ? (1.0 - $homeDiscountRatio) : (1.0 - ($cargoDiscountPct / 100.0));
            $cargoHandlingFee = max(0, (int) round($rawCargoFee * $cargoFactor));
        }

        // 5. Overflight / FIR Air Navigation Fee (Eurocontrol / ICAO formula)
        $navUnitRate = (float) config('game.airport_fees.overflight_nav_unit_rate', 65.0);
        $overflightNavFee = max(0, (int) round(
            sqrt(max(1.0, (float) $airplane->mtow_tons) / 50.0)
            * ($distanceKm / 100.0)
            * $navUnitRate
        ));

        // 6. Catering & Passenger Cabin Handling (strictly 0 on CARGO and FERRY flights)
        $cateringHandlingCost = 0;
        if (! $isCargo && ! $isFerry) {
            $catCfg = config('game.airport_fees.catering_handling_per_pax', [
                'economy' => 14,
                'business' => 48,
                'vip' => 125,
            ]);
            $durScale = max(0.75, min(1.50, 0.75 + ($durationHours * 0.08)));
            $rawCatering = (max(0, (int) $flight->booked_eco) * (float) ($catCfg['economy'] ?? 14))
                + (max(0, (int) $flight->booked_biz) * (float) ($catCfg['business'] ?? 48))
                + (max(0, (int) $flight->booked_vip) * (float) ($catCfg['vip'] ?? 125));
            $cateringHandlingCost = max(0, (int) round($rawCatering * $durScale));
        }

        // 7. Gate / Apron Parking Fee
        $categoryKey = $isCargo ? 'cargo' : ($airplane->category?->value ?? 'narrowbody');
        $gateHourlyRate = (float) config("game.airport_fees.gate_parking_fee_per_hour.{$categoryKey}", 380);
        $turnaroundHours = max(0.30, ((int) ($airplane->turnaround_minutes ?: 45)) / 60.0);
        $gateParkingFee = max(0, (int) round($gateHourlyRate * $turnaroundHours * ($isDestHome ? (1.0 - $homeDiscountRatio) : 1.0)));

        // 8. Cockpit & Cabin Crew Cost
        $crewHourly = max(150, (int) ($airplane->crew_cost_per_hour ?: config('game.finance.crew_cost_per_hour_base', 1050)));
        $layoutKey = $aircraft?->cabin_layout?->value ?? ($isCargo ? 'cargo_only' : 'balanced');
        $opexMult = $isCargo ? 1.0 : (float) config("game.cabin_layouts.{$layoutKey}.opex_multiplier", 1.0);
        $rawCrewCost = max(0, (int) round($durationHours * $crewHourly * ($isFerry ? 0.55 : $opexMult)));

        // 9. Variable Maintenance Reserve (with Home Hub MRO discount)
        $mroDiscount = 0.0;
        if ($flight->airline_id) {
            $homeHub = $origin->owner_airline_id === $flight->airline_id
                ? $origin
                : ($destination->owner_airline_id === $flight->airline_id ? $destination : null);
            if ($homeHub) {
                $mroLvl = $homeHub->effectiveMroLevel();
                $mroDiscount = (float) config("game.airport_modules.mro_hangar.{$mroLvl}.maintenance_cost_discount", 0.0);
            }
        }
        $maintHourly = max(150, (int) ($airplane->maintenance_cost_per_hour ?: round($airplane->mtow_tons * 12)));
        $rawMaintReserve = max(0, (int) round($durationHours * $maintHourly * (1.0 - $mroDiscount)));

        // 10. Flight Hull & Liability Insurance Allocation
        $hullVal = max(1_000_000, (int) ($aircraft?->depreciatedValue() ?? $airplane->purchase_price));
        $monthlyHullRate = (float) config('game.finance.insurance_monthly_hull_rate', 0.0018);
        $hoursPerMonth = max(1.0, (float) config('game.lease.hours_per_month', 720));
        $flightHullIns = ($hullVal * ($monthlyHullRate / $hoursPerMonth)) * $durationHours;
        $payloadLiability = $isFerry
            ? 0.0
            : ($isCargo ? ($flight->totalCargoKg() * 0.015) : ($flight->totalPassengers() * 1.25));
        $rawInsuranceCost = max(0, (int) round($flightHullIns + $payloadLiability));

        // 11. Wet Lease (ACMI) Lessor Coverage Check
        $activeWetLease = null;
        if ($aircraft && $aircraft->exists) {
            $lease = $aircraft->relationLoaded('activeLease')
                ? $aircraft->activeLease
                : AircraftLease::where('airline_airplane_id', $aircraft->id)
                    ->where('status', LeaseStatusEnum::ACTIVE)
                    ->first();

            if ($lease && $lease->lease_type === LeaseTypeEnum::WET && $lease->lessee_airline_id === $flight->airline_id) {
                $activeWetLease = $lease;
            }
        }

        $isWetLeased = $activeWetLease !== null;
        $lessorAirlineId = $activeWetLease?->lessor_airline_id;

        if ($isWetLeased) {
            $wetLeaseLessorCoveredCost = $rawCrewCost + $rawMaintReserve + $rawInsuranceCost;
            $crewCost = 0;
            $maintReserveCost = 0;
            $insuranceCost = 0;
        } else {
            $wetLeaseLessorCoveredCost = 0;
            $crewCost = $rawCrewCost;
            $maintReserveCost = $rawMaintReserve;
            $insuranceCost = $rawInsuranceCost;
        }

        $operatorTotalCost = $fuelCost
            + $mtowLandingFee
            + $paxTerminalFee
            + $cargoHandlingFee
            + $overflightNavFee
            + $cateringHandlingCost
            + $gateParkingFee
            + $crewCost
            + $maintReserveCost
            + $insuranceCost;

        return [
            'fuel_cost' => $fuelCost,
            'mtow_landing_fee' => $mtowLandingFee,
            'pax_terminal_fee' => $paxTerminalFee,
            'cargo_handling_fee' => $cargoHandlingFee,
            'overflight_nav_fee' => $overflightNavFee,
            'catering_handling_cost' => $cateringHandlingCost,
            'gate_parking_fee' => $gateParkingFee,
            'crew_cost' => $crewCost,
            'maintenance_reserve_cost' => $maintReserveCost,
            'insurance_cost' => $insuranceCost,
            'revenue_share_cost' => 0,
            'wet_lease_lessor_covered_cost' => $wetLeaseLessorCoveredCost,
            'raw_crew_cost' => $rawCrewCost,
            'raw_maintenance_reserve_cost' => $rawMaintReserve,
            'raw_insurance_cost' => $rawInsuranceCost,
            'is_wet_leased' => $isWetLeased,
            'lessor_airline_id' => $lessorAirlineId,
            'total_cost' => $operatorTotalCost,
            'operator_total_cost' => $operatorTotalCost,
        ];
    }

    public function deposit(Airline $airline, int $amount, string $category, string $descriptionFa, array $meta = []): void
    {
        if ($amount <= 0) {
            return;
        }

        $airline->deposit($amount, array_merge([
            'category' => $category,
            'description_fa' => $descriptionFa,
            'match_id' => $airline->game_match_id,
        ], $meta));

        $this->checkGraceRecovery($airline);
    }

    /**
     * Strict withdrawal for voluntary purchases (must have sufficient funds).
     */
    public function chargeStrict(Airline $airline, int $amount, string $category, string $descriptionFa, array $meta = []): void
    {
        if ($amount <= 0) {
            return;
        }

        $airline->refresh();
        if ($airline->balanceInt < $amount) {
            throw new RuntimeException('موجودی نقد ایرلاین برای انجام این تراکنش کافی نیست.');
        }

        $airline->withdraw($amount, array_merge([
            'category' => $category,
            'description_fa' => $descriptionFa,
            'match_id' => $airline->game_match_id,
        ], $meta));
    }

    /**
     * Forced operational withdrawal (fuel, landing fee, penalties). Allows dipping negative -> triggers bankruptcy shield.
     */
    public function chargeOperational(Airline $airline, int $amount, string $category, string $descriptionFa, array $meta = []): void
    {
        if ($amount <= 0) {
            return;
        }

        $airline->forceWithdraw($amount, array_merge([
            'category' => $category,
            'description_fa' => $descriptionFa,
            'match_id' => $airline->game_match_id,
        ], $meta));

        $this->evaluateBankruptcyShield($airline);
    }

    public function transferStrict(Airline $from, Airline $to, int $amount, string $category, string $descriptionFa, array $meta = []): void
    {
        if ($amount <= 0 || $from->id === $to->id) {
            return;
        }

        DB::transaction(function () use ($from, $to, $amount, $category, $descriptionFa, $meta): void {
            $this->chargeStrict($from, $amount, $category, $descriptionFa, array_merge($meta, ['counterparty_airline_id' => $to->id]));
            $this->deposit($to, $amount, $category, $descriptionFa, array_merge($meta, ['counterparty_airline_id' => $from->id]));
        });
    }

    public function transferOperational(Airline $from, Airline $to, int $amount, string $category, string $descriptionFa, array $meta = []): void
    {
        if ($amount <= 0 || $from->id === $to->id) {
            return;
        }

        $this->applyBatchEntries([
            [
                'airline' => $from,
                'type' => 'withdraw',
                'amount' => $amount,
                'category' => $category,
                'description_fa' => $descriptionFa,
                'meta' => array_merge($meta, ['counterparty_airline_id' => $to->id]),
            ],
            [
                'airline' => $to,
                'type' => 'deposit',
                'amount' => $amount,
                'category' => $category,
                'description_fa' => $descriptionFa,
                'meta' => array_merge($meta, ['counterparty_airline_id' => $from->id]),
            ],
        ]);
    }

    /**
     * Executes multiple itemized operational deposits and withdrawals in a single atomic wallet batch:
     * preserves every itemized transaction row in the ledger while collapsing N lock/insert/balance-update
     * roundtrips down to 1 bulk INSERT + 1 balance update per affected airline wallet.
     *
     * @param  array<int, array{
     *     airline: Airline,
     *     type: 'deposit'|'withdraw',
     *     amount: int,
     *     category: string,
     *     description_fa: string,
     *     meta?: array<string, mixed>
     * }>  $entries
     */
    public function applyBatchEntries(array $entries): void
    {
        $valid = [];
        /** @var array<int, Airline> $uniqueAirlines */
        $uniqueAirlines = [];
        /** @var array<int, bool> $hadWithdraw */
        $hadWithdraw = [];
        /** @var array<int, bool> $hadDeposit */
        $hadDeposit = [];

        foreach ($entries as $entry) {
            $amount = (int) ($entry['amount'] ?? 0);
            if ($amount <= 0) {
                continue;
            }
            /** @var Airline $airline */
            $airline = $entry['airline'];
            $type = $entry['type'] === 'deposit' ? 'deposit' : 'withdraw';

            if (! isset($uniqueAirlines[$airline->id])) {
                $airline->loadMissing('wallet');
                $uniqueAirlines[$airline->id] = $airline;
            }

            if ($type === 'withdraw') {
                $hadWithdraw[$airline->id] = true;
            } else {
                $hadDeposit[$airline->id] = true;
            }

            $valid[] = [
                'airline' => $uniqueAirlines[$airline->id],
                'type' => $type,
                'amount' => $amount,
                'category' => (string) $entry['category'],
                'description_fa' => (string) $entry['description_fa'],
                'meta' => is_array($entry['meta'] ?? null) ? $entry['meta'] : [],
            ];
        }

        if ($valid === []) {
            return;
        }

        $castService = app(CastServiceInterface::class);
        $prepareService = app(PrepareServiceInterface::class);
        $transactionService = app(TransactionServiceInterface::class);
        $atomicService = app(AtomicServiceInterface::class);

        $airlineList = array_values($uniqueAirlines);

        $atomicService->blocks($airlineList, function () use ($valid, $castService, $prepareService, $transactionService): void {
            $walletsById = [];
            $dtos = [];

            foreach ($valid as $item) {
                /** @var Airline $airline */
                $airline = $item['airline'];
                $wallet = $castService->getWallet($airline);
                $walletsById[$wallet->getKey()] = $airline;

                $meta = array_merge([
                    'category' => $item['category'],
                    'description_fa' => $item['description_fa'],
                    'match_id' => $airline->game_match_id,
                ], $item['meta']);

                $dtos[] = $item['type'] === 'deposit'
                    ? $prepareService->deposit($airline, (string) $item['amount'], $meta, true)
                    : $prepareService->withdraw($airline, (string) $item['amount'], $meta, true);
            }

            $transactionService->apply($walletsById, $dtos);
        });

        foreach ($uniqueAirlines as $airlineId => $airline) {
            if (! empty($hadWithdraw[$airlineId])) {
                $this->evaluateBankruptcyShield($airline);
            }
            if (! empty($hadDeposit[$airlineId])) {
                $this->checkGraceRecovery($airline);
            }
        }
    }

    /**
     * @param  Collection<int, AircraftLease>|null  $preloadedActiveLesseeLeases
     */
    public function calculateAssetEquity(Airline $airline, ?Collection $preloadedActiveLesseeLeases = null): array
    {
        $airline->loadMissing(['ownedAirplanes.airplane', 'homeAirport', 'wallet']);

        $fleetValue = 0;
        foreach ($airline->ownedAirplanes as $plane) {
            if ($plane->status !== AirlineAirplaneStatusEnum::CRASHED && $plane->purchase_value > 0) {
                $fleetValue += $plane->depreciatedValue();
            }
        }

        $activeLesseeLeases = $preloadedActiveLesseeLeases ?? AircraftLease::with('airlineAirplane')
            ->where('game_match_id', $airline->game_match_id)
            ->where('lessee_airline_id', $airline->id)
            ->where('status', LeaseStatusEnum::ACTIVE)
            ->where('deposit_amount', '>', 0)
            ->get();

        $leaseDepositValue = 0;
        foreach ($activeLesseeLeases as $lease) {
            $leasedPlane = $lease->airlineAirplane;
            if (! $leasedPlane || $leasedPlane->status === AirlineAirplaneStatusEnum::CRASHED) {
                continue;
            }
            $condRatio = max(0.0, min(1.0, ((float) $leasedPlane->condition) / 100.0));
            $leaseDepositValue += (int) round(((int) $lease->deposit_amount) * $condRatio);
        }

        $airportInvested = (int) ($airline->homeAirport?->total_upgrade_invested ?? 0);
        $airportValue = (int) round($airportInvested * 0.95);
        $cash = $airline->relationLoaded('wallet') && $airline->wallet !== null
            ? (int) $airline->wallet->balanceInt
            : (int) $airline->balanceInt;
        $loan = (int) $airline->loan_balance;
        $netWorth = $cash + $fleetValue + $airportValue + $leaseDepositValue - $loan;

        return [
            'cash' => $cash,
            'fleet_value' => $fleetValue,
            'airport_value' => $airportValue,
            'lease_deposit_value' => $leaseDepositValue,
            'loan_balance' => $loan,
            'net_worth' => $netWorth,
        ];
    }

    /**
     * Defers nested recalculateMatchLeaderboard() calls for the given match until the callback completes,
     * executing a single consolidated recalculation at the outermost boundary only if marked dirty.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function withDeferredLeaderboard(GameMatch $match, callable $callback): mixed
    {
        $matchId = (int) $match->id;
        self::$leaderboardDeferDepth[$matchId] = (self::$leaderboardDeferDepth[$matchId] ?? 0) + 1;

        try {
            return $callback();
        } finally {
            $remaining = (self::$leaderboardDeferDepth[$matchId] ?? 1) - 1;
            if ($remaining <= 0) {
                unset(self::$leaderboardDeferDepth[$matchId]);
                $dirtyMatch = self::$leaderboardDirtyMatches[$matchId] ?? null;
                unset(self::$leaderboardDirtyMatches[$matchId]);

                if ($dirtyMatch !== null) {
                    $this->recalculateMatchLeaderboard($dirtyMatch);
                }
            } else {
                self::$leaderboardDeferDepth[$matchId] = $remaining;
            }
        }
    }

    public function recalculateMatchLeaderboard(GameMatch $match): void
    {
        $matchId = (int) $match->id;
        if ((self::$leaderboardDeferDepth[$matchId] ?? 0) > 0) {
            self::$leaderboardDirtyMatches[$matchId] = $match;

            return;
        }

        $airlines = $match->airlines()
            ->with(['ownedAirplanes.airplane', 'homeAirport', 'wallet'])
            ->get()
            ->keyBy('id');

        $activeLesseeLeasesByAirline = AircraftLease::with('airlineAirplane')
            ->where('game_match_id', $match->id)
            ->where('status', LeaseStatusEnum::ACTIVE)
            ->whereNotNull('lessee_airline_id')
            ->where('deposit_amount', '>', 0)
            ->get()
            ->groupBy('lessee_airline_id');

        $scores = [];

        foreach ($airlines as $airline) {
            $eq = $this->calculateAssetEquity($airline, $activeLesseeLeasesByAirline->get($airline->id, collect()));
            $scores[$airline->id] = $eq['net_worth'];
        }

        arsort($scores);
        $rank = 1;
        $dirty = [];
        foreach ($scores as $airlineId => $netWorth) {
            /** @var Airline|null $airline */
            $airline = $airlines->get($airlineId);
            if ($airline && (int) $airline->net_worth_cached === $netWorth && (int) $airline->rank_cached === $rank) {
                $rank++;

                continue;
            }

            $dirty[(int) $airlineId] = ['net_worth' => $netWorth, 'rank' => $rank];
            $rank++;
        }

        if ($dirty !== []) {
            $nwCases = [];
            $rankCases = [];
            $bindings = [];
            $rankBindings = [];
            $ids = [];

            foreach ($dirty as $id => $vals) {
                $nwCases[] = 'WHEN ? THEN ?';
                $bindings[] = $id;
                $bindings[] = $vals['net_worth'];

                $rankCases[] = 'WHEN ? THEN ?';
                $rankBindings[] = $id;
                $rankBindings[] = $vals['rank'];

                $ids[] = $id;
            }

            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $sql = 'UPDATE airlines SET net_worth_cached = CASE id '.implode(' ', $nwCases).' END, '
                .'rank_cached = CASE id '.implode(' ', $rankCases).' END, '
                .'updated_at = ? WHERE id IN ('.$placeholders.')';

            DB::update($sql, array_merge($bindings, $rankBindings, [now()->toDateTimeString()], $ids));
        }
    }

    public function takeEmergencyLoan(Airline $airline, int $amount): void
    {
        if ($amount <= 0) {
            throw new RuntimeException('مبلغ وام باید بزرگ‌تر از صفر باشد.');
        }

        $eq = $this->calculateAssetEquity($airline);
        $maxCap = (int) round(($eq['fleet_value'] + $eq['airport_value']) * (float) config('game.finance.emergency_loan_max_equity_ratio', 0.40));
        $available = max(0, $maxCap - $airline->loan_balance);

        if ($amount > $available) {
            throw new RuntimeException('سقف مجاز وام اضطراری شما '.number_format($available).' دلار است.');
        }

        DB::transaction(function () use ($airline, $amount): void {
            $airline->increment('loan_balance', $amount);
            $this->deposit($airline, $amount, 'emergency_loan', 'دریافت وام اضطراری بانکی (نرخ ۷.۵٪ سالانه)');
            $this->recalculateMatchLeaderboard($airline->gameMatch);
        });
    }

    public function repayLoan(Airline $airline, int $amount): void
    {
        $airline->refresh();
        $payable = min($amount, $airline->loan_balance);
        if ($payable <= 0) {
            throw new RuntimeException('بدهی فعالی برای بازپرداخت وجود ندارد.');
        }

        DB::transaction(function () use ($airline, $payable): void {
            $this->chargeStrict($airline, $payable, 'loan_repayment', 'بازپرداخت وام بانکی');
            $airline->decrement('loan_balance', $payable);
            $this->recalculateMatchLeaderboard($airline->gameMatch);
        });
    }

    /**
     * Accrues realistic 7.5% APR (0.625%/month) loan interest proportional to elapsed game minutes.
     */
    public function accrueLoanInterest(GameMatch $match, int $elapsedGameMinutes): void
    {
        if ($elapsedGameMinutes <= 0) {
            return;
        }

        $annualRate = (float) config('game.finance.emergency_loan_annual_interest_rate', 0.075);
        $monthlyRate = (float) config('game.finance.emergency_loan_monthly_interest_rate', $annualRate / 12.0);
        $fractionOfMonth = $elapsedGameMinutes / (30.0 * 1440.0);

        $debtors = $match->airlines()->where('loan_balance', '>', 0)->get();
        foreach ($debtors as $airline) {
            $rawInterest = $airline->loan_balance * $monthlyRate * $fractionOfMonth;
            $interest = (int) floor($rawInterest);
            $frac = $rawInterest - $interest;

            if ($frac > 0.0001) {
                $stride = max(1, (int) round(1.0 / $frac));
                if ((($match->game_clock_minutes + $airline->id) % $stride) === 0) {
                    $interest++;
                }
            }

            if ($interest > 0) {
                $airline->increment('loan_balance', $interest);
            }
        }
    }

    public function evaluateBankruptcyShield(Airline $airline): void
    {
        $airline->loadMissing('wallet');
        if ($airline->balanceInt >= 0) {
            return;
        }

        $airline->refresh();
        if ($airline->balanceInt < 0 && ! $airline->is_bankrupt_grace) {
            $graceGameHours = (int) config('game.finance.grace_period_game_hours', 24);
            $scale = max(1.0, (float) ($airline->gameMatch?->effectiveTimeScale() ?? 60.0));
            $graceRealSecs = max(120, (int) round(($graceGameHours * 3600.0) / $scale));

            $airline->update([
                'is_bankrupt_grace' => true,
                'grace_ends_at' => now()->addSeconds($graceRealSecs),
            ]);

            self::$knownGraceAirlines[$this->graceCacheKey($airline->id)] = true;

            MatchEvent::create([
                'game_match_id' => $airline->game_match_id,
                'airline_id' => $airline->id,
                'type' => MatchEventTypeEnum::BANKRUPTCY_SHIELD,
                'severity' => 'warning',
                'title_fa' => 'فعال‌سازی سپر ضدورشکستگی',
                'description_fa' => "ایرلاین {$airline->name} وارد کسری نقدینگی شد و {$graceGameHours} ساعت بازی فرصت تأمین مالی یا فروش دارایی دارد.",
            ]);
        }
    }

    public function enforceExpiredGracePeriods(GameMatch $match): void
    {
        $expired = $match->airlines()
            ->where('is_bankrupt_grace', true)
            ->whereNotNull('grace_ends_at')
            ->where('grace_ends_at', '<=', now())
            ->get();

        foreach ($expired as $airline) {
            $airline->refresh();
            if ($airline->balanceInt >= 0) {
                $airline->update(['is_bankrupt_grace' => false, 'grace_ends_at' => null]);

                continue;
            }

            // Forced liquidation of cheapest non-starter owned aircraft
            $cheapest = $airline->ownedAirplanes()
                ->with('airplane')
                ->where('is_starter', false)
                ->where('purchase_value', '>', 0)
                ->whereIn('status', [AirlineAirplaneStatusEnum::IDLE, AirlineAirplaneStatusEnum::SCHEDULED, AirlineAirplaneStatusEnum::FOR_SALE])
                ->get()
                ->sortBy(fn (AirlineAirplane $p) => $p->depreciatedValue())
                ->first();

            if ($cheapest) {
                DB::transaction(function () use ($airline, $cheapest): void {
                    $cheapest->schedules()->update(['is_active' => false]);
                    $proceeds = (int) round($cheapest->depreciatedValue() * (float) config('game.guardrails.market_instant_sell_ratio', 0.72));
                    $callsign = $cheapest->callsign;
                    $cheapest->delete();
                    $this->deposit($airline, $proceeds, 'forced_liquidation', "فروش اضطراری هواپیمای {$callsign} توسط سپر ضدورشکستگی");

                    MatchEvent::create([
                        'game_match_id' => $airline->game_match_id,
                        'airline_id' => $airline->id,
                        'type' => MatchEventTypeEnum::BANKRUPTCY_SHIELD,
                        'severity' => 'danger',
                        'title_fa' => 'نقدشدن خودکار دارایی',
                        'description_fa' => "هواپیمای {$callsign} از ناوگان {$airline->name} به مبلغ ".number_format($proceeds).' دلار برای جبران کسری نقدینگی فروخته شد.',
                    ]);
                });
            } else {
                // Emergency rescue credit converted to realistic bridge loan so player is never eliminated
                $rescue = abs($airline->balanceInt) + 2_500_000;
                DB::transaction(function () use ($airline, $rescue): void {
                    $airline->increment('loan_balance', (int) round($rescue * 1.10));
                    $this->deposit($airline, $rescue, 'emergency_rescue', 'تزریق وام نجات خودکار (سپر ضدحذف)');
                    $airline->update(['is_bankrupt_grace' => false, 'grace_ends_at' => null]);
                });
            }
        }
    }

    private function checkGraceRecovery(Airline $airline): void
    {
        $graceKey = $this->graceCacheKey($airline->id);
        if (! $airline->is_bankrupt_grace && ! isset(self::$knownGraceAirlines[$graceKey])) {
            return;
        }

        $airline->refresh();
        if ($airline->is_bankrupt_grace && $airline->balanceInt >= 0) {
            $airline->update(['is_bankrupt_grace' => false, 'grace_ends_at' => null]);
            unset(self::$knownGraceAirlines[$graceKey]);
        }
    }

    private function graceCacheKey(int $airlineId): string
    {
        return spl_object_id(app()).':'.$airlineId;
    }
}
