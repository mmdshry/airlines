<?php

namespace App\Services;

use App\Enums\EmergencyTypeEnum;
use App\Enums\FlightTypeEnum;
use App\Models\AtcRequest;
use App\Models\AtcTransmission;
use App\Models\DiversionAirport;
use App\Models\Flight;

class AtcRadioService
{
    public function __construct(
        private readonly RunwayGeometryService $runways,
        private readonly WeatherAndWindService $weather,
    ) {}

    /**
     * Phase 1: Boarding / Cargo Loading & IFR Clearance Delivery.
     */
    public function emitOnboardingAndClearance(Flight $flight, ?DiversionAirport $diversionOrigin = null): void
    {
        if ($this->hasPhase($flight, 'onboarding')) {
            return;
        }

        $flight->loadMissing(['gameMatch', 'originAirport.airport', 'destinationAirport.airport', 'airline']);
        $dest = $flight->destinationAirport->airport;
        $fl = (int) round((($flight->cleared_cruise_alt_ft ?: $flight->assigned_cruise_alt_ft) ?: 35000) / 100);
        $sq = $flight->squawk_code ?: '4215';

        if ($diversionOrigin) {
            $origIata = $diversionOrigin->iata_code;
            $gate = 'REMOTE-1';
            $freq = $diversionOrigin->ground_freq ?: '121.900';
            $airportId = null;
        } else {
            $orig = $flight->originAirport->airport;
            $origIata = $orig->iata_code;
            $rwy = $this->runways->forIata($origIata);
            $gate = $flight->assigned_gate_code ?: $this->runways->gateCode($origIata, (int) $flight->gate_index);
            $freq = $rwy['frequencies']['ground'] ?? '121.700';
            $airportId = $flight->origin_match_airport_id;
        }

        [$opEn, $opFa] = $this->boardingLabel($flight);

        $this->log(
            $flight,
            $airportId,
            'onboarding',
            'pilot',
            "{$origIata} Delivery",
            $freq,
            "{$flight->flight_number} at Stand {$gate}, requesting {$opEn} & IFR clearance to {$dest->iata_code}.",
            "پرواز {$flight->flight_number} در استند {$gate}: درخواست مجوز {$opFa} و طرح پرواز IFR به مقصد {$dest->city_fa} ({$dest->iata_code}).",
            'info'
        );

        $this->log(
            $flight,
            $airportId,
            'clearance',
            'delivery',
            "{$origIata} Delivery",
            $freq,
            "{$flight->flight_number}, {$opEn} authorized. Cleared to {$dest->iata_code} as filed, climb FL{$fl}, squawk {$sq}.",
            "پرواز {$flight->flight_number}، {$opFa} مجاز است. مسیر به {$dest->city_fa} تأیید شد، ارتفاع کروز FL{$fl}، کد راداری {$sq}.",
            'info'
        );
    }

    /**
     * Phase 2: Pushback & Taxi-Out to Active Runway (using real METAR-selected runway & accurate Pax/Cargo/Ferry phraseology).
     */
    public function emitTaxiOutClearance(Flight $flight, ?DiversionAirport $diversionOrigin = null): void
    {
        if ($this->hasPhase($flight, 'taxi_out')) {
            return;
        }

        $flight->loadMissing(['gameMatch', 'originAirport.airport']);

        if ($diversionOrigin) {
            $origIata = $diversionOrigin->iata_code;
            $metar = $this->resolveMetar($flight, $origIata, $diversionOrigin);
            $rwyId = $flight->active_runway_dep ?: ($metar['active_runway_id'] ?? $diversionOrigin->runway_id);
            $gate = 'REMOTE-1';
            $freq = $diversionOrigin->ground_freq ?: '121.900';
            $towerFreq = $diversionOrigin->tower_freq ?: '118.100';
            $airportId = null;
        } else {
            $orig = $flight->originAirport->airport;
            $origIata = $orig->iata_code;
            $rwy = $this->runways->forIata($origIata);
            $metar = $this->resolveMetar($flight, $origIata);
            $rwyId = $flight->active_runway_dep ?: ($metar['active_runway_id'] ?? ($rwy['runway_id'] ?? '29R'));
            $gate = $flight->assigned_gate_code ?: $this->runways->gateCode($origIata, (int) $flight->gate_index);
            $freq = $rwy['frequencies']['ground'] ?? '121.700';
            $towerFreq = $rwy['frequencies']['tower'] ?? '118.100';
            $airportId = $flight->origin_match_airport_id;
        }

        [$doneEn, $doneFa] = $this->boardingCompletedPhrase($flight);
        $qnh = (int) ($metar['qnh_hpa'] ?? 1013);

        $this->log(
            $flight,
            $airportId,
            'taxi_out',
            'pilot',
            "{$origIata} Ground",
            $freq,
            "{$flight->flight_number} {$doneEn} at Stand {$gate}, QNH {$qnh}, request pushback and taxi to Runway {$rwyId}.",
            "پرواز {$flight->flight_number}: {$doneFa} در استند {$gate} تکمیل شد (فشار {$qnh})، درخواست پوش‌بک و تاکسی به سمت باند {$rwyId}.",
            'info'
        );

        $this->log(
            $flight,
            $airportId,
            'taxi_out',
            'ground',
            "{$origIata} Ground",
            $freq,
            "{$flight->flight_number}, pushback approved. Taxi to holding point Runway {$rwyId}, monitor Tower {$towerFreq}.",
            "پرواز {$flight->flight_number}، پوش‌بک مجاز است. به سمت نقطه انتظار باند {$rwyId} تاکسی کرده و روی فرکانس {$towerFreq} با برج تماس بگیرید.",
            'info'
        );
    }

    /**
     * Phase 3: Takeoff Clearance on Real METAR-Selected Active Runway.
     */
    public function emitTakeoffClearance(Flight $flight, ?DiversionAirport $diversionOrigin = null): void
    {
        if ($this->hasPhase($flight, 'takeoff')) {
            return;
        }

        $flight->loadMissing(['gameMatch', 'originAirport.airport']);

        if ($diversionOrigin) {
            $origIata = $diversionOrigin->iata_code;
            $metar = $this->resolveMetar($flight, $origIata, $diversionOrigin);
            $rwyId = $flight->active_runway_dep ?: ($metar['active_runway_id'] ?? $diversionOrigin->runway_id);
            $freq = $diversionOrigin->tower_freq ?: '118.100';
            $airportId = null;
        } else {
            $orig = $flight->originAirport->airport;
            $origIata = $orig->iata_code;
            $rwy = $this->runways->forIata($origIata);
            $metar = $this->resolveMetar($flight, $origIata);
            $rwyId = $flight->active_runway_dep ?: ($metar['active_runway_id'] ?? ($rwy['runway_id'] ?? '29R'));
            $freq = $rwy['frequencies']['tower'] ?? '118.100';
            $airportId = $flight->origin_match_airport_id;
        }

        [$windEn, $windFa] = $this->formatMetarWind($metar);
        $qnh = (int) ($metar['qnh_hpa'] ?? 1013);
        $visM = (int) ($metar['visibility_m'] ?? 10000);
        $visEn = $visM >= 9999 ? 'CAVOK' : "vis {$visM}m";
        $visFa = $visM >= 9999 ? 'دید کامل' : "دید {$visM} متر";

        $this->log(
            $flight,
            $airportId,
            'takeoff',
            'pilot',
            "{$origIata} Tower",
            $freq,
            "{$flight->flight_number}, holding short Runway {$rwyId}, ready for departure.",
            "پرواز {$flight->flight_number} در نقطه انتظار باند {$rwyId}، آماده برای تیک‌آف.",
            'info'
        );

        $this->log(
            $flight,
            $airportId,
            'takeoff',
            'tower',
            "{$origIata} Tower",
            $freq,
            "{$flight->flight_number}, {$windEn}, {$visEn}, QNH {$qnh}. Cleared for takeoff Runway {$rwyId}!",
            "پرواز {$flight->flight_number}، {$windFa}، {$visFa}، فشار {$qnh}. مجاز به تیک‌آف از باند {$rwyId}!",
            'success'
        );
    }

    /**
     * Phase 4: Departure & FIR Airspace Handoff.
     */
    public function emitFirHandoff(Flight $flight, string $fromCenterEn, string $toCenterEn, string $toCenterFa, string $toFreq, string $countryFa): void
    {
        $baseAlt = (int) (($flight->cleared_cruise_alt_ft ?: $flight->assigned_cruise_alt_ft) ?: 35000);
        $fl = (int) round(($baseAlt + (int) $flight->tcas_altitude_offset_ft) / 100);

        $this->log(
            $flight,
            null,
            'fir_handoff',
            'center',
            $fromCenterEn,
            $toFreq,
            "{$flight->flight_number}, leaving airspace — contact {$toCenterEn} on {$toFreq}. Good day!",
            "پرواز {$flight->flight_number}، در حال خروج از حریم هوایی فعلی هستید؛ با مرکز {$toCenterFa} روی فرکانس {$toFreq} تماس بگیرید.",
            'info'
        );

        $this->log(
            $flight,
            null,
            'fir_handoff',
            'pilot',
            $toCenterEn,
            $toFreq,
            "{$toCenterEn}, {$flight->flight_number} with you level FL{$fl}, squawk ".($flight->squawk_code ?: '4215').'.',
            "مرکز {$toCenterFa}، پرواز {$flight->flight_number} وارد حریم هوایی {$countryFa} شد، ارتفاع FL{$fl}.",
            'info'
        );
    }

    /**
     * Airspace Closure / NOTAM / Sanction / Storm Reroute Vectoring.
     */
    public function emitAirspaceDetourVector(Flight $flight, string $headlineEn, string $headlineFa): void
    {
        $flight->loadMissing(['originAirport.airport']);
        $origRwy = $this->runways->forIata($flight->originAirport->airport->iata_code);
        $center = $origRwy['center_name_en'] ?? 'Regional Control';
        $freq = $origRwy['frequencies']['center'] ?? '132.450';

        $this->log(
            $flight,
            null,
            'detour_notam',
            'center',
            $center,
            $freq,
            "{$flight->flight_number}, {$headlineEn}",
            "پرواز {$flight->flight_number}: {$headlineFa}",
            'warning'
        );
    }

    /**
     * Live TCAS II Resolution Advisory (smooth ±2000 fpm separation).
     */
    public function emitTcasResolution(Flight $climbFlight, Flight $descendFlight, int $deltaFt): void
    {
        $climbTarget = (int) ($climbFlight->tcas_target_alt_ft
            ?: ((($climbFlight->cleared_cruise_alt_ft ?: $climbFlight->assigned_cruise_alt_ft) ?: 35000) + $deltaFt));
        $descTarget = (int) ($descendFlight->tcas_target_alt_ft
            ?: ((($descendFlight->cleared_cruise_alt_ft ?: $descendFlight->assigned_cruise_alt_ft) ?: 35000) - $deltaFt));
        $climbFl = (int) round($climbTarget / 100);
        $descFl = (int) round($descTarget / 100);

        $this->log(
            $climbFlight,
            null,
            'tcas_ra',
            'tcas',
            'TCAS II / ATC',
            '121.500',
            "TCAS RA! {$climbFlight->flight_number} traffic {$descendFlight->flight_number} — CLIMB, CLIMB +2000 fpm to FL{$climbFl}!",
            "هشدار TCAS RA! ترافیک نزدیک ({$descendFlight->flight_number}) — صعود کنترل‌شده (+۲۰۰۰ فوت/دقیقه) به ارتفاع FL{$climbFl}!",
            'warning'
        );

        $this->log(
            $descendFlight,
            null,
            'tcas_ra',
            'tcas',
            'TCAS II / ATC',
            '121.500',
            "TCAS RA! {$descendFlight->flight_number} traffic {$climbFlight->flight_number} — DESCEND, DESCEND -2000 fpm to FL{$descFl}!",
            "هشدار TCAS RA! ترافیک نزدیک ({$climbFlight->flight_number}) — نزول کنترل‌شده (-۲۰۰۰ فوت/دقیقه) به ارتفاع FL{$descFl}!",
            'warning'
        );
    }

    /**
     * TCAS II Clear of Conflict — smooth return to cleared flight level.
     */
    public function emitTcasClearOfConflict(Flight $flight, int $targetFl): AtcTransmission
    {
        return $this->log(
            $flight,
            null,
            'tcas_clear',
            'pilot',
            'TCAS II / ATC',
            '121.500',
            "{$flight->flight_number}, TCAS Clear of Conflict — returning smoothly to cleared FL{$targetFl}.",
            "پرواز {$flight->flight_number}: وضعیت TCAS ایمن شد (Clear of Conflict) — بازگشت نرم به ارتفاع مجاز FL{$targetFl}.",
            'info'
        );
    }

    /**
     * Critical Low-Fuel Distress Call (MAYDAY FUEL — Squawk 7700).
     */
    public function emitMaydayFuel(Flight $flight, int $remainingKg, int $pct): void
    {
        if ($this->hasPhase($flight, 'mayday_fuel')) {
            return;
        }

        $this->log(
            $flight,
            null,
            'mayday_fuel',
            'pilot',
            'Emergency Guard',
            '121.500',
            "MAYDAY MAYDAY MAYDAY! {$flight->flight_number}, CRITICAL FUEL ({$remainingKg} kg / {$pct}%), squawking 7700, requesting immediate diversion vectors!",
            "می‌دی می‌دی! پرواز {$flight->flight_number} در وضعیت بحرانی سوخت ({$remainingKg} کیلوگرم / {$pct}٪) — کد اضطراری ۷۷۰۰ فعال شد و درخواست فرود فوری!",
            'danger'
        );
    }

    /**
     * Logs Pilot Emergency Declaration (PAN-PAN or MAYDAY 7700) linked optionally to AtcRequest.
     */
    public function emitEmergencyDeclaration(
        Flight $flight,
        EmergencyTypeEnum $type,
        string $targetIata,
        string $targetNameFa,
        ?AtcRequest $request = null,
        ?string $freq = null,
    ): AtcTransmission {
        $icaoCall = $type->icaoCall();
        $isMayday = $type->isMayday();
        $sq = $isMayday ? '7700' : ($flight->squawk_code ?: '4215');
        $station = "{$targetIata} Emergency Tower";
        $radioFreq = $freq ?: '121.500';

        $msgEn = $isMayday
            ? "MAYDAY MAYDAY MAYDAY! {$flight->flight_number} declaring {$type->value}, squawk {$sq}, requesting immediate priority diversion to {$targetIata}!"
            : "PAN-PAN PAN-PAN! {$flight->flight_number} reporting {$type->value}, requesting priority diversion to {$targetIata}.";

        $msgFa = $isMayday
            ? "می‌دی می‌دی! پرواز {$flight->flight_number} اعلام وضعیت بحرانی ({$type->labelFa()}) با کد ۷۷۰۰ — درخواست فرود اضطراری فوری در {$targetNameFa} ({$targetIata})!"
            : "پن-پن! پرواز {$flight->flight_number} گزارش {$type->labelFa()} — درخواست تغییر مسیر و اولویت فرود در {$targetNameFa} ({$targetIata}).";

        return $this->log(
            $flight,
            $request?->target_match_airport_id,
            $isMayday ? 'mayday_emergency' : 'pan_pan_emergency',
            'pilot',
            $station,
            $radioFreq,
            $msgEn,
            $msgFa,
            $isMayday ? 'danger' : 'warning',
            $request?->id
        );
    }

    /**
     * Logs Emergency Landing Outcome (safe emergency landing vs survivable runway excursion incident).
     */
    public function emitEmergencyLandingOutcome(
        Flight $flight,
        string $targetIata,
        string $targetNameFa,
        string $outcome,
        string $detailFa,
        ?string $freq = null,
    ): AtcTransmission {
        $isSafe = $outcome === 'emergency_landed';

        return $this->log(
            $flight,
            $flight->diverted_to_match_airport_id,
            $isSafe ? 'emergency_landed' : 'emergency_incident',
            'tower',
            "{$targetIata} Tower",
            $freq ?: '118.100',
            $isSafe
                ? "{$flight->flight_number} safely down at {$targetIata}. Emergency ARFF units standing by — all souls safe!"
                : "{$flight->flight_number} runway excursion incident at {$targetIata} — ARFF responding, all souls evacuated safely!",
            $detailFa,
            $isSafe ? 'success' : 'warning'
        );
    }

    /**
     * Logs a pilot transmission linked directly to an interactive AtcRequest.
     */
    public function emitAtcRequestPilotCall(
        AtcRequest $request,
        string $stationName,
        string $frequency,
        string $messageEn,
        string $messageFa,
        string $severity = 'info',
    ): AtcTransmission {
        $request->loadMissing('flight');

        return $this->log(
            $request->flight,
            $request->target_match_airport_id,
            'atc_req_'.$request->request_type->value,
            'pilot',
            $stationName,
            $frequency,
            $messageEn,
            $messageFa,
            $severity,
            $request->id
        );
    }

    /**
     * Logs a Tower / Center response linked directly to an interactive AtcRequest.
     */
    public function emitAtcRequestTowerResponse(
        AtcRequest $request,
        string $speaker,
        string $stationName,
        string $frequency,
        string $messageEn,
        string $messageFa,
        string $severity = 'success',
    ): AtcTransmission {
        $request->loadMissing('flight');

        return $this->log(
            $request->flight,
            $request->target_match_airport_id,
            'atc_res_'.$request->request_type->value,
            $speaker,
            $stationName,
            $frequency,
            $messageEn,
            $messageFa,
            $severity,
            $request->id
        );
    }

    /**
     * Go-Around / Mid-Flight RTB Order.
     */
    public function emitGoAroundRtb(Flight $flight, string $reasonFa): void
    {
        $flight->loadMissing(['originAirport.airport', 'destinationAirport.airport']);
        $dest = $flight->destinationAirport->airport;
        $orig = $flight->originAirport->airport;
        $rwy = $this->runways->forIata($dest->iata_code);
        $freq = $rwy['frequencies']['approach'] ?? '124.200';

        $this->log(
            $flight,
            $flight->destination_match_airport_id,
            'go_around_rtb',
            'approach',
            "{$dest->iata_code} Approach",
            $freq,
            "{$flight->flight_number}, approach denied — execute smooth turn and return to origin {$orig->iata_code}.",
            "پرواز {$flight->flight_number}، مجوز فرود صادر نشد ({$reasonFa}) — چرخش نرم و بازگشت به فرودگاه مبدأ {$orig->city_fa} ({$orig->iata_code}).",
            'danger'
        );
    }

    /**
     * Phase 5: Approach & Landing Clearance on Real METAR-Selected Active Runway (Hub or DiversionAirport).
     */
    public function emitApproachAndLandingClearance(Flight $flight, bool $isReturning = false, ?DiversionAirport $diversionTarget = null): void
    {
        if ($this->hasPhase($flight, 'landing')) {
            return;
        }

        $flight->loadMissing(['gameMatch', 'originAirport.airport', 'destinationAirport.airport']);

        if ($diversionTarget) {
            $iata = $diversionTarget->iata_code;
            $cityFa = $diversionTarget->city_fa;
            $metar = $this->resolveMetar($flight, $iata, $diversionTarget);
            $rwyId = $flight->active_runway_arr ?: ($metar['active_runway_id'] ?? $diversionTarget->runway_id);
            $freq = $diversionTarget->tower_freq ?: '118.100';
            $airportId = null;
        } else {
            $targetAp = $isReturning ? $flight->originAirport : $flight->destinationAirport;
            $ap = $targetAp->airport;
            $iata = $ap->iata_code;
            $cityFa = $ap->city_fa;
            $rwy = $this->runways->forIata($iata);
            $metar = $this->resolveMetar($flight, $iata);
            $rwyId = $flight->active_runway_arr ?: ($metar['active_runway_id'] ?? ($rwy['runway_id'] ?? '29R'));
            $freq = $rwy['frequencies']['tower'] ?? '118.100';
            $airportId = $targetAp->id;
        }

        [$windEn, $windFa] = $this->formatMetarWind($metar);
        $qnh = (int) ($metar['qnh_hpa'] ?? 1013);
        $surface = strtoupper((string) ($metar['surface'] ?? 'DRY'));
        $surfEn = $surface === 'DRY' ? '' : ", runway {$surface}";
        $surfFa = match ($surface) {
            'WET' => '، سطح باند خیس',
            'CONTAMINATED' => '، سطح باند لغزنده/آلوده',
            default => '',
        };

        $this->log(
            $flight,
            $airportId,
            'approach',
            'pilot',
            "{$iata} Tower",
            $freq,
            "{$iata} Tower, {$flight->flight_number} established ILS Runway {$rwyId}, gear down, request landing clearance.",
            "برج {$cityFa}، پرواز {$flight->flight_number} روی مسیر تقرب ILS باند {$rwyId}، چرخ‌ها باز، درخواست مجوز لندینگ.",
            'info'
        );

        $this->log(
            $flight,
            $airportId,
            'landing',
            'tower',
            "{$iata} Tower",
            $freq,
            "{$flight->flight_number}, {$windEn}, QNH {$qnh}{$surfEn}. Runway {$rwyId} clear — cleared to land!",
            "پرواز {$flight->flight_number}، {$windFa}، فشار {$qnh}{$surfFa}. باند {$rwyId} آزاد است — مجاز به فرود هستید!",
            'success'
        );
    }

    /**
     * Phase 6: Taxi-In to Parking Gate / Cargo Ramp.
     */
    public function emitTaxiInClearance(Flight $flight, bool $isReturning = false, ?DiversionAirport $diversionTarget = null): void
    {
        if ($this->hasPhase($flight, 'taxi_in')) {
            return;
        }

        $flight->loadMissing(['gameMatch', 'originAirport.airport', 'destinationAirport.airport']);

        if ($diversionTarget) {
            $iata = $diversionTarget->iata_code;
            $cityFa = $diversionTarget->city_fa;
            $rwyId = $flight->active_runway_arr ?: $diversionTarget->runway_id;
            $gate = 'REMOTE-1';
            $freq = $diversionTarget->ground_freq ?: '121.900';
            $airportId = null;
        } else {
            $targetAp = $isReturning ? $flight->originAirport : $flight->destinationAirport;
            $ap = $targetAp->airport;
            $iata = $ap->iata_code;
            $cityFa = $ap->city_fa;
            $rwy = $this->runways->forIata($iata);
            $rwyId = $flight->active_runway_arr ?: ($rwy['runway_id'] ?? '29R');
            $gate = $flight->assigned_gate_code ?: $this->runways->gateCode($iata, (int) $flight->gate_index);
            $freq = $rwy['frequencies']['ground'] ?? '121.700';
            $airportId = $targetAp->id;
        }

        $standNounEn = $flight->isCargo() ? 'cargo ramp stand' : 'gate';
        $standNounFa = $flight->isCargo() ? 'استند پایانه باری' : 'گیت پارکینگ';

        $this->log(
            $flight,
            $airportId,
            'taxi_in',
            'pilot',
            "{$iata} Ground",
            $freq,
            "{$iata} Ground, {$flight->flight_number} vacated Runway {$rwyId}, request taxi to {$standNounEn}.",
            "کنترل زمینی {$cityFa}، پرواز {$flight->flight_number} باند {$rwyId} را تخلیه کرد، درخواست تاکسی به {$standNounFa}.",
            'info'
        );

        $this->log(
            $flight,
            $airportId,
            'taxi_in',
            'ground',
            "{$iata} Ground",
            $freq,
            "{$flight->flight_number}, welcome to {$iata}. Taxi to {$standNounEn} {$gate}.",
            "پرواز {$flight->flight_number} خوش آمدید؛ به سمت {$standNounFa} {$gate} تاکسی کنید.",
            'info'
        );
    }

    /**
     * Phase 7: At Gate & Offboarding / Cargo Unloading / Ferry Shutdown Clearance.
     */
    public function emitOffboarding(Flight $flight, bool $isReturning = false, ?DiversionAirport $diversionTarget = null): void
    {
        if ($this->hasPhase($flight, 'offboarding')) {
            return;
        }

        $flight->loadMissing(['gameMatch', 'originAirport.airport', 'destinationAirport.airport']);

        if ($diversionTarget) {
            $iata = $diversionTarget->iata_code;
            $gate = 'REMOTE-1';
            $freq = $diversionTarget->ground_freq ?: '121.900';
            $airportId = null;
        } else {
            $targetAp = $isReturning ? $flight->originAirport : $flight->destinationAirport;
            $ap = $targetAp->airport;
            $iata = $ap->iata_code;
            $rwy = $this->runways->forIata($iata);
            $gate = $flight->assigned_gate_code ?: $this->runways->gateCode($iata, (int) $flight->gate_index);
            $freq = $rwy['frequencies']['ground'] ?? '121.700';
            $airportId = $targetAp->id;
        }

        [$offEn, $offFa, $equipEn, $equipFa] = $this->offboardingPhrases($flight);

        $this->log(
            $flight,
            $airportId,
            'offboarding',
            'pilot',
            "{$iata} Ground",
            $freq,
            "{$flight->flight_number} parked at Stand {$gate}, engines shut down, requesting {$equipEn} & {$offEn}.",
            "پرواز {$flight->flight_number} در استند {$gate} پارک شد، موتورها خاموش، درخواست {$equipFa} و {$offFa}.",
            'info'
        );

        $this->log(
            $flight,
            $airportId,
            'offboarding',
            'ground',
            "{$iata} Ground",
            $freq,
            "{$flight->flight_number}, {$equipEn} in position at Stand {$gate}. {$offEn} approved — flight complete.",
            "پرواز {$flight->flight_number}، {$equipFa} در استند {$gate} مستقر شد. {$offFa} تأیید شد — عملیات پرواز پایان یافت.",
            'success'
        );
    }

    /**
     * Crash Emergency Broadcast.
     */
    public function emitCrashAlert(Flight $flight, string $reasonFa): void
    {
        $this->log(
            $flight,
            null,
            'crash',
            'center',
            'Emergency Guard',
            '121.500',
            "ALERT — Radar & transponder contact lost with {$flight->flight_number}! Crash emergency units dispatched.",
            "هشدار اضطراری — ارتباط راداری پرواز {$flight->flight_number} قطع و سقوط ثبت شد ({$reasonFa})!",
            'danger'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveMetar(Flight $flight, string $iata, ?DiversionAirport $divAirport = null): array
    {
        $match = $flight->gameMatch;
        if (! $match) {
            return ['wind_dir_deg' => 270, 'wind_kts' => 8, 'gust_kts' => 0, 'qnh_hpa' => 1013, 'visibility_m' => 10000, 'surface' => 'DRY'];
        }

        try {
            if ($divAirport && method_exists($this->weather, 'getDiversionMetar')) {
                return $this->weather->getDiversionMetar($match, $divAirport);
            }
            if (method_exists($this->weather, 'getHubMetar')) {
                return $this->weather->getHubMetar($match, $iata);
            }
        } catch (\Throwable) {
        }

        return ['wind_dir_deg' => 270, 'wind_kts' => 8, 'gust_kts' => 0, 'qnh_hpa' => 1013, 'visibility_m' => 10000, 'surface' => 'DRY'];
    }

    /**
     * @param  array<string, mixed>  $metar
     * @return array{0: string, 1: string}
     */
    private function formatMetarWind(array $metar): array
    {
        $spd = (int) round((float) ($metar['wind_kts'] ?? 0));
        $dir = (int) round((float) ($metar['wind_dir_deg'] ?? 0));
        $gust = (int) round((float) ($metar['gust_kts'] ?? 0));

        if ($spd <= 3) {
            return ['wind calm', 'باد آرام'];
        }

        $dirStr = str_pad((string) ($dir % 360), 3, '0', STR_PAD_LEFT);
        if ($gust > $spd + 4) {
            return [
                "wind {$dirStr}° at {$spd} kts gusting {$gust}",
                "باد {$spd} نات (تندباد {$gust} نات) از سمت {$dirStr} درجه",
            ];
        }

        return [
            "wind {$dirStr}° at {$spd} kts",
            "باد {$spd} نات از سمت {$dirStr} درجه",
        ];
    }

    /**
     * Strict mode-accurate boarding/loading phraseology (NEVER mixes pax and cargo or ferry).
     *
     * @return array{0: string, 1: string}
     */
    private function boardingLabel(Flight $flight): array
    {
        if ($flight->flight_type === FlightTypeEnum::FERRY) {
            return ['positioning checks', 'آماده‌سازی انتقال خالی (Ferry)'];
        }
        if ($flight->isCargo()) {
            return ['cargo loading', 'بارگیری محموله باری'];
        }
        if ($flight->isVip()) {
            return ['VIP boarding', 'سوارشدن مسافران VIP'];
        }

        return ['passenger boarding', 'سوارشدن مسافران'];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function boardingCompletedPhrase(Flight $flight): array
    {
        if ($flight->flight_type === FlightTypeEnum::FERRY) {
            return ['ferry preflight checks complete', 'بررسی‌های پیش از پرواز انتقال خالی'];
        }
        if ($flight->isCargo()) {
            return ['cargo loading and weight-balance complete', 'بارگیری محموله و تراز وزن باری'];
        }
        if ($flight->isVip()) {
            return ['VIP boarding complete', 'سوارشدن مسافران VIP'];
        }

        return ['passenger boarding complete', 'سوارشدن مسافران'];
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function offboardingPhrases(Flight $flight): array
    {
        if ($flight->flight_type === FlightTypeEnum::FERRY) {
            return ['ferry shutdown', 'تکمیل انتقال خالی', 'ground power & chocks', 'برق زمینی و مهار چرخ'];
        }
        if ($flight->isCargo()) {
            return ['cargo offloading', 'تخلیه محموله باری', 'cargo loaders', 'لیفتراک و لودرهای باری'];
        }
        if ($flight->isVip()) {
            return ['VIP disembarkation', 'پیاده‌شدن مسافران VIP', 'VIP stairs & lounge transfer', 'پله و ترانسفر اختصاصی VIP'];
        }

        return ['passenger offboarding', 'پیاده‌شدن مسافران', 'jetbridge', 'پل فرودگاهی'];
    }

    private function hasPhase(Flight $flight, string $phase): bool
    {
        return AtcTransmission::where('flight_id', $flight->id)
            ->where('phase', $phase)
            ->exists();
    }

    private function log(
        Flight $flight,
        ?int $matchAirportId,
        string $phase,
        string $speaker,
        string $stationName,
        string $frequency,
        string $messageEn,
        string $messageFa,
        string $severity,
        ?int $atcRequestId = null,
    ): AtcTransmission {
        return AtcTransmission::create([
            'game_match_id' => $flight->game_match_id,
            'flight_id' => $flight->id,
            'airline_id' => $flight->airline_id,
            'match_airport_id' => $matchAirportId,
            'atc_request_id' => $atcRequestId,
            'phase' => $phase,
            'speaker' => $speaker,
            'station_name' => $stationName,
            'frequency' => $frequency,
            'message_en' => $messageEn,
            'message_fa' => $messageFa,
            'severity' => $severity,
        ]);
    }
}
