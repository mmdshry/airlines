<?php

namespace App\Services;

use App\Enums\FlightStatusEnum;
use App\Enums\MatchEventTypeEnum;
use App\Enums\RouteContractStatusEnum;
use App\Models\Airline;
use App\Models\FlightSchedule;
use App\Models\GameMatch;
use App\Models\MatchEvent;
use App\Models\Notam;
use App\Models\RouteContract;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class NotamService
{
    public const PHYSICAL_HAZARD_REASONS = [
        'volcanic_weather',
    ];

    public function __construct(
        private readonly FinanceLedgerService $finance,
        private readonly FlightOperationsService $flights,
        private readonly AirspaceRoutingService $airspace,
    ) {}

    /**
     * Determines whether a NOTAM reason represents an insurmountable physical hazard
     * (such as volcanic ash / severe runway closure) that even ICAO MAYDAY cannot override.
     */
    public static function isPhysicalHazardReason(?string $reasonCode): bool
    {
        if (! $reasonCode) {
            return false;
        }

        return in_array($reasonCode, self::PHYSICAL_HAZARD_REASONS, true);
    }

    /**
     * Instance helper checking whether the given NOTAM is a physical hazard (volcanic_weather).
     */
    public function isPhysicalHazard(?Notam $notam): bool
    {
        return self::isPhysicalHazardReason($notam?->reason_code);
    }

    /**
     * Returns true if an active ICAO MAYDAY flight may request humanitarian override
     * despite this NOTAM (political, security, VIP, military, or ATC maintenance closures).
     */
    public function allowsIcaoMaydayOverride(?Notam $notam): bool
    {
        if (! $notam) {
            return true;
        }

        return ! $this->isPhysicalHazard($notam);
    }

    /**
     * Returns enriched ICAO metadata for a NOTAM reason code.
     *
     * @return array{
     *     reason_code: string,
     *     label_fa: string,
     *     icao_code_text: string,
     *     is_physical_hazard: bool,
     *     allows_icao_mayday_override: bool
     * }
     */
    public function reasonMetadata(string $reasonCode): array
    {
        $presets = config('game.notam.reason_presets', []);
        $preset = $presets[$reasonCode] ?? $presets['military_exercise'] ?? [];
        $physical = self::isPhysicalHazardReason($reasonCode);

        return [
            'reason_code' => $reasonCode,
            'label_fa' => (string) ($preset['label_fa'] ?? 'بستن کامل حریم هوایی کشور'),
            'icao_code_text' => (string) ($preset['icao_code_text'] ?? 'AIRSPACE CLOSED'),
            'is_physical_hazard' => $physical,
            'allows_icao_mayday_override' => ! $physical,
        ];
    }

    /**
     * Quotes dynamic cost, eligibility, cooldown, and impact metrics for issuing a blanket NOTAM
     * closing the airline's entire home country airspace.
     *
     * @return array{
     *     can_issue: bool,
     *     block_reason: ?string,
     *     duration_minutes: int,
     *     base_cost: int,
     *     hub_level_fee: int,
     *     disrupted_flights_count: int,
     *     disrupted_flights_fee: int,
     *     active_contracts_count: int,
     *     disrupted_contracts_fee: int,
     *     net_worth_fee: int,
     *     total_cost: int,
     *     reputation_hit: float,
     *     diplomatic_hit: int,
     *     cooldown_minutes: int,
     *     active_notam: ?Notam,
     *     cooldown_remaining_minutes: int
     * }
     */
    public function quoteIssueNotam(Airline $issuer, int $durationMinutes = 15): array
    {
        $issuer->refresh();
        $issuer->loadMissing(['homeAirport.airport', 'gameMatch']);
        $match = $issuer->gameMatch;
        $home = $issuer->homeAirport;

        $cfg = config('game.notam', []);
        $allowed = $cfg['allowed_durations_minutes'] ?? [15, 30, 60];
        if (! in_array($durationMinutes, $allowed, true)) {
            $durationMinutes = 15;
        }

        $canIssue = true;
        $blockReason = null;
        $activeNotam = null;
        $cooldownRemainingMins = 0;

        if (! $home) {
            $canIssue = false;
            $blockReason = 'فرودگاه خانگی برای این ایرلاین تعریف نشده است.';
        } else {
            $activeNotam = Notam::where('game_match_id', $match->id)
                ->where('match_airport_id', $home->id)
                ->where('is_active', true)
                ->where('ends_at', '>', now())
                ->latest('id')
                ->first();

            if ($activeNotam) {
                $canIssue = false;
                $minsLeft = max(1, (int) ceil(now()->diffInSeconds($activeNotam->ends_at, false) / 60));
                $blockReason = "نوتام {$activeNotam->notam_code} هم‌اکنون روی حریم هوایی شما فعال است ({$minsLeft} دقیقه باقیمانده).";
            } else {
                $recent = Notam::where('game_match_id', $match->id)
                    ->where('match_airport_id', $home->id)
                    ->where('cooldown_ends_at', '>', now())
                    ->latest('id')
                    ->first();

                if ($recent) {
                    $canIssue = false;
                    $cooldownRemainingMins = max(1, (int) ceil(now()->diffInSeconds($recent->cooldown_ends_at, false) / 60));
                    $blockReason = "کولداون هوانوردی فعال است؛ تا {$cooldownRemainingMins} دقیقه دیگر امکان اعلام نوتام جدید وجود ندارد.";
                }
            }
        }

        // Count flights currently airborne or boarding that would be disrupted (inbound or overflying this country)
        $disruptedFlights = 0;
        if ($home?->airport) {
            $iata = $home->airport->iata_code;
            $flying = $match->flights()
                ->with(['originAirport.airport', 'destinationAirport.airport'])
                ->whereIn('status', [
                    FlightStatusEnum::FLYING,
                    FlightStatusEnum::HOLDING,
                    FlightStatusEnum::BOARDING,
                    FlightStatusEnum::DELAYED,
                ])
                ->get();

            foreach ($flying as $fl) {
                if ($fl->destination_match_airport_id === $home->id || $fl->origin_match_airport_id === $home->id) {
                    $disruptedFlights++;
                } elseif (in_array($fl->status, [FlightStatusEnum::FLYING, FlightStatusEnum::HOLDING], true)) {
                    $pos = $this->airspace->interpolateFlightPosition($fl);
                    if ($this->airspace->polylineIntersectsCountry($pos['remaining_waypoints'], $iata)) {
                        $disruptedFlights++;
                    }
                }
            }
        }

        $activeContracts = $home
            ? RouteContract::where('game_match_id', $match->id)
                ->where('status', RouteContractStatusEnum::ACTIVE)
                ->where(fn ($q) => $q->where('origin_match_airport_id', $home->id)->orWhere('destination_match_airport_id', $home->id))
                ->count()
            : 0;

        $baseCost = (int) ($cfg['base_cost_by_duration'][$durationMinutes] ?? 400_000);
        $hubLevels = $home
            ? ($home->runway_level + $home->passenger_terminal_level + $home->cargo_terminal_level + $home->effectiveMroLevel())
            : 4;
        $hubLevelFee = max(0, $hubLevels - 4) * (int) ($cfg['per_hub_level_cost'] ?? 140_000);
        $disruptedFlightsFee = $disruptedFlights * (int) ($cfg['per_disrupted_flight_cost'] ?? 95_000);
        $disruptedContractsFee = $activeContracts * (int) ($cfg['per_active_contract_cost'] ?? 160_000);

        $equity = $this->finance->calculateAssetEquity($issuer);
        $netWorthFee = (int) min(
            (int) ($cfg['net_worth_cap'] ?? 3_500_000),
            round(max(0, $equity['net_worth']) * (float) ($cfg['net_worth_pct'] ?? 0.012))
        );

        $rawTotal = $baseCost + $hubLevelFee + $disruptedFlightsFee + $disruptedContractsFee + $netWorthFee;
        $totalCost = (int) (round($rawTotal / 1000) * 1000);

        $repHit = (float) ($cfg['reputation_hit'][$durationMinutes] ?? 1.5);
        $dipHit = (int) ($cfg['diplomatic_hit'][$durationMinutes] ?? 4);
        $cooldownMins = max(
            (int) ($cfg['min_full_cooldown_minutes'] ?? 30),
            (int) round($durationMinutes * (float) ($cfg['cooldown_multiplier'] ?? 2.0))
        );

        return [
            'can_issue' => $canIssue,
            'block_reason' => $blockReason,
            'duration_minutes' => $durationMinutes,
            'base_cost' => $baseCost,
            'hub_level_fee' => $hubLevelFee,
            'disrupted_flights_count' => $disruptedFlights,
            'disrupted_flights_fee' => $disruptedFlightsFee,
            'active_contracts_count' => $activeContracts,
            'disrupted_contracts_fee' => $disruptedContractsFee,
            'net_worth_fee' => $netWorthFee,
            'total_cost' => $totalCost,
            'reputation_hit' => $repHit,
            'diplomatic_hit' => $dipHit,
            'cooldown_minutes' => $cooldownMins,
            'active_notam' => $activeNotam,
            'cooldown_remaining_minutes' => $cooldownRemainingMins,
        ];
    }

    /**
     * Issues a blanket NOTAM closing the issuer's entire country airspace for all civil flights
     * (including issuer, rivals, and allies) and immediately redirects/RTBs all affected aircraft.
     */
    public function issueNotam(
        Airline $issuer,
        int $durationMinutes,
        string $reasonCode = 'military_exercise',
        ?string $notes = null,
    ): Notam {
        return DB::transaction(function () use ($issuer, $durationMinutes, $reasonCode, $notes): Notam {
            $issuer->refresh();
            $issuer->loadMissing(['homeAirport.airport', 'gameMatch']);
            $match = $issuer->gameMatch;
            $home = $issuer->homeAirport;

            if (! $home) {
                throw new RuntimeException('فرودگاه خانگی یافت نشد.');
            }

            // Lock existing NOTAMs on this hub against concurrent duplicate submissions
            Notam::where('game_match_id', $match->id)
                ->where('match_airport_id', $home->id)
                ->lockForUpdate()
                ->get();

            $quote = $this->quoteIssueNotam($issuer, $durationMinutes);
            if (! $quote['can_issue']) {
                throw new RuntimeException($quote['block_reason'] ?? 'امکان صدور نوتام وجود ندارد.');
            }

            $presets = config('game.notam.reason_presets', []);
            if (! isset($presets[$reasonCode])) {
                $reasonCode = 'military_exercise';
            }
            $meta = $this->reasonMetadata($reasonCode);
            $reasonFa = $meta['label_fa'];

            $cost = $quote['total_cost'];
            $this->finance->chargeStrict(
                $issuer,
                $cost,
                'notam_closure_cost',
                "هزینه صدور نوتام بستن حریم هوایی {$home->airport->country_fa} ({$quote['duration_minutes']} دقیقه)"
            );

            $issuer->update([
                'reputation' => max(10.0, round($issuer->reputation - $quote['reputation_hit'], 2)),
                'diplomatic_score' => max(0.0, round($issuer->diplomatic_score - $quote['diplomatic_hit'], 2)),
            ]);

            $speedScale = max(0.0167, $match->effectiveTimeScale() / 60.0);
            $effectiveRealSeconds = max(60, (int) round(($quote['duration_minutes'] * 60.0) / $speedScale));
            $cooldownRealSeconds = max(120, (int) round(($quote['cooldown_minutes'] * 60.0) / $speedScale));

            $startsAt = now();
            $endsAt = $startsAt->copy()->addSeconds($effectiveRealSeconds);
            $cooldownEndsAt = $endsAt->copy()->addSeconds($cooldownRealSeconds);

            $icaoCode = $home->airport->icao_code ?: $home->airport->iata_code;
            $seq = str_pad((string) random_int(100, 9999), 4, '0', STR_PAD_LEFT);
            $year = now()->format('y');
            $notamCode = "A{$seq}/{$year} {$icaoCode}";

            $breakdown = array_merge($quote, [
                'is_physical_hazard' => $meta['is_physical_hazard'],
                'allows_icao_mayday_override' => $meta['allows_icao_mayday_override'],
                'icao_code_text' => $meta['icao_code_text'],
            ]);

            $notam = Notam::create([
                'game_match_id' => $match->id,
                'issuer_airline_id' => $issuer->id,
                'match_airport_id' => $home->id,
                'notam_code' => $notamCode,
                'reason_code' => $reasonCode,
                'reason_fa' => $reasonFa,
                'notes' => $notes ? mb_substr(trim(strip_tags($notes)), 0, 280) : null,
                'duration_minutes' => $quote['duration_minutes'],
                'cost_paid' => $cost,
                'cancel_fee_paid' => 0,
                'cost_breakdown' => $breakdown,
                'affected_flights_count' => 0,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'cooldown_ends_at' => $cooldownEndsAt,
                'is_active' => true,
            ]);

            // Immediately enforce 0%-intrusion redirection & RTB on every flight in/approaching this airspace!
            $affected = $this->flights->handleNotamAirspaceClosure($match, $notam);
            $notam->update(['affected_flights_count' => $affected]);

            $this->finance->recalculateMatchLeaderboard($match);

            $maydayNote = $meta['is_physical_hazard']
                ? ' (خطر فیزیکی — حتی فرود اضطراری MAYDAY مجاز نیست)'
                : ' (فرود اضطراری ICAO MAYDAY همچنان اولویت بشردوستانه دارد)';

            MatchEvent::create([
                'game_match_id' => $match->id,
                'airline_id' => null,
                'match_airport_id' => $home->id,
                'type' => MatchEventTypeEnum::NOTAM,
                'severity' => 'warning',
                'title_fa' => "⚠ اطلاعیه فوری نوتام ({$notamCode}) — حریم هوایی {$home->airport->country_fa} بسته شد!",
                'description_fa' => "ایرلاین {$issuer->name} به علت «{$reasonFa}» حریم هوایی {$home->airport->country_fa} ({$home->airport->iata_code}) را به مدت {$quote['duration_minutes']} دقیقه کاملاً بست ({$affected} پرواز تغییر مسیر یا بازگشت دادند){$maydayNote}.",
            ]);

            return $notam->fresh();
        });
    }

    /**
     * Quotes early cancellation (10% ATC reopen fee, no refund of initial cost, proportional cooldown >= 15 min).
     *
     * @return array{can_cancel: bool, block_reason: ?string, cancel_fee: int, cooldown_minutes: int}
     */
    public function quoteCancelNotam(Airline $issuer, Notam $notam): array
    {
        if ($notam->issuer_airline_id !== $issuer->id) {
            return [
                'can_cancel' => false,
                'block_reason' => 'فقط ایرلاین صادرکننده نوتام مجاز به لغو زودهنگام آن است.',
                'cancel_fee' => 0,
                'cooldown_minutes' => 0,
            ];
        }

        if (! $notam->isCurrentlyActive()) {
            return [
                'can_cancel' => false,
                'block_reason' => 'این نوتام دیگر فعال نیست یا زمان آن به پایان رسیده است.',
                'cancel_fee' => 0,
                'cooldown_minutes' => 0,
            ];
        }

        $cfg = config('game.notam', []);
        $ratio = (float) ($cfg['cancel_fee_ratio'] ?? 0.10);
        $minFee = (int) ($cfg['cancel_min_cost'] ?? 90_000);
        $fee = max($minFee, (int) (round(($notam->cost_paid * $ratio) / 1000) * 1000));

        $speedScale = max(0.0167, (($notam->gameMatch?->effectiveTimeScale() ?? 60.0) / 60.0));
        $elapsedMins = max(1, (int) ceil(($notam->starts_at->diffInSeconds(now(), false) * $speedScale) / 60.0));
        $cooldownMins = max(
            (int) ($cfg['min_cancel_cooldown_minutes'] ?? 15),
            (int) round($elapsedMins * (float) ($cfg['cooldown_multiplier'] ?? 2.0))
        );

        return [
            'can_cancel' => true,
            'block_reason' => null,
            'cancel_fee' => $fee,
            'cooldown_minutes' => $cooldownMins,
        ];
    }

    public function cancelNotam(Airline $issuer, Notam $notam): Notam
    {
        return DB::transaction(function () use ($issuer, $notam): Notam {
            $locked = Notam::where('id', $notam->id)
                ->with(['matchAirport.airport', 'gameMatch'])
                ->lockForUpdate()
                ->firstOrFail();

            $quote = $this->quoteCancelNotam($issuer->fresh(), $locked);
            if (! $quote['can_cancel']) {
                throw new RuntimeException($quote['block_reason'] ?? 'امکان لغو این نوتام وجود ندارد.');
            }

            $fee = $quote['cancel_fee'];
            $match = $locked->gameMatch;
            $home = $locked->matchAirport;

            $this->finance->chargeOperational(
                $issuer,
                $fee,
                'notam_reopen_fee',
                "کارمزد بازگشایی زودهنگام ATC و لغو {$locked->notam_code}"
            );

            $speedScale = max(0.0167, $match->effectiveTimeScale() / 60.0);
            $cooldownSecs = max(120, (int) round(($quote['cooldown_minutes'] * 60.0) / $speedScale));

            $locked->update([
                'is_active' => false,
                'cancelled_at' => now(),
                'cancel_fee_paid' => $fee,
                'cooldown_ends_at' => now()->addSeconds($cooldownSecs),
            ]);

            // Immediately resume paused schedules touching this airport!
            FlightSchedule::where('game_match_id', $match->id)
                ->where('is_active', true)
                ->where(fn ($q) => $q->where('outbound_origin_id', $home->id)->orWhere('outbound_destination_id', $home->id))
                ->where('next_departure_at', '>', now()->addSeconds(20))
                ->update(['next_departure_at' => now()->addSeconds(15)]);

            $this->finance->recalculateMatchLeaderboard($match);

            MatchEvent::create([
                'game_match_id' => $match->id,
                'airline_id' => null,
                'match_airport_id' => $home->id,
                'type' => MatchEventTypeEnum::NOTAM,
                'severity' => 'info',
                'title_fa' => "بازگشایی حریم هوایی {$home->airport->country_fa} (لغو {$locked->notam_code})",
                'description_fa' => "ایرلاین {$issuer->name} با پرداخت $".number_format($fee)." کارمزد بازگشایی ATC، نوتام {$locked->notam_code} را لغو کرد. پروازها به حالت عادی بازگشتند.",
            ]);

            return $locked->fresh();
        });
    }

    public function expireNotams(GameMatch $match): void
    {
        $expired = Notam::where('game_match_id', $match->id)
            ->where('is_active', true)
            ->where('ends_at', '<=', now())
            ->with('matchAirport.airport')
            ->get();

        foreach ($expired as $notam) {
            $notam->update(['is_active' => false]);
            $ap = $notam->matchAirport?->airport;
            if ($ap) {
                MatchEvent::create([
                    'game_match_id' => $match->id,
                    'airline_id' => null,
                    'match_airport_id' => $notam->match_airport_id,
                    'type' => MatchEventTypeEnum::NOTAM,
                    'severity' => 'info',
                    'title_fa' => "پایان نوتام {$notam->notam_code} — حریم هوایی {$ap->country_fa} باز شد",
                    'description_fa' => "مدت زمان نوتام {$notam->notam_code} به پایان رسید و حریم هوایی {$ap->country_fa} ({$ap->iata_code}) مجدداً برای پروازها باز است.",
                ]);
            }
        }
    }
}
