<?php

namespace App\Services;

use App\Enums\MatchEventTypeEnum;
use App\Enums\RouteContractStatusEnum;
use App\Models\Airline;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\MatchEvent;
use App\Models\RouteContract;
use App\Models\Sanction;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ContractNegotiationService
{
    public function __construct(
        private readonly FinanceLedgerService $finance,
    ) {}

    public function signNeutralContract(
        Airline $proposer,
        MatchAirport $destinationAirport,
        bool $passengerRights = true,
        bool $cargoRights = false,
        int $allocatedSlots = 2,
        bool $isExclusive = false,
        ?int $durationGameDays = null,
    ): RouteContract {
        if (! $destinationAirport->isNeutral()) {
            throw new RuntimeException('این فرودگاه بی‌طرف نیست و نیاز به مذاکره مستقیم با مالک آن دارد.');
        }

        $neutral = config('game.neutral_airport');

        return $this->proposeContract(
            proposer: $proposer,
            destinationAirport: $destinationAirport,
            contractPrice: $isExclusive ? (int) ($neutral['contract_price'] ?? 350_000) * 4 : (int) ($neutral['contract_price'] ?? 350_000),
            landingFeePerTon: (int) ($neutral['landing_fee_per_ton'] ?? 14),
            revenueSharePct: 0.0,
            isExclusive: $isExclusive,
            isReciprocal: false,
            durationGameDays: $durationGameDays ?? (int) ($neutral['default_duration_game_days'] ?? 60),
            notes: null,
            passengerRights: $passengerRights,
            cargoRights: $cargoRights,
            allocatedSlots: $allocatedSlots,
        );
    }

    public function proposeContract(
        Airline $proposer,
        MatchAirport $destinationAirport,
        int $contractPrice,
        int $landingFeePerTon,
        float $revenueSharePct = 0.0,
        bool $isExclusive = false,
        bool $isReciprocal = true,
        int $durationGameDays = 60,
        ?string $notes = null,
        bool $passengerRights = true,
        bool $cargoRights = false,
        int $allocatedSlots = 2,
        float $paxFeeDiscountPct = 0.0,
        float $cargoFeeDiscountPct = 0.0,
        float $landingFeeDiscountPct = 0.0,
    ): RouteContract {
        $match = $proposer->gameMatch;
        $originAirport = $proposer->homeAirport;

        if (! $originAirport) {
            throw new RuntimeException('فرودگاه مبدأ برای ایرلاین شما تعریف نشده است.');
        }

        if ($destinationAirport->game_match_id !== $match->id) {
            throw new RuntimeException('فرودگاه مقصد متعلق به این مسابقه نیست.');
        }

        if ($destinationAirport->id === $originAirport->id) {
            throw new RuntimeException('مبدأ و مقصد نمی‌توانند یکسان باشند.');
        }

        if (! $passengerRights && ! $cargoRights) {
            throw new RuntimeException('حداقل یکی از مجوزهای پرواز مسافری یا باری باید در قرارداد فعال باشد.');
        }

        // Real-world aviation tariffs: revenue share is strictly eliminated (forced 0.0%)
        $revenueSharePct = 0.0;
        $allocatedSlots = max(1, min(8, $allocatedSlots));
        $maxDisc = (float) config('game.guardrails.fee_discount_max_pct', 50.0);
        $paxFeeDiscountPct = max(0.0, min($maxDisc, round($paxFeeDiscountPct, 2)));
        $cargoFeeDiscountPct = max(0.0, min($maxDisc, round($cargoFeeDiscountPct, 2)));
        $landingFeeDiscountPct = max(0.0, min($maxDisc, round($landingFeeDiscountPct, 2)));

        $targetAirline = $destinationAirport->ownerAirline;

        if ($targetAirline && $this->isSanctionedBetween($match, $proposer->id, $targetAirline->id)) {
            throw new RuntimeException('به دلیل تحریم فعال بین دو ایرلاین، امکان ثبت قرارداد جدید وجود ندارد.');
        }

        // Check active exclusive lock on this corridor by another airline (mode-aware)
        $exclusiveLocks = RouteContract::where('game_match_id', $match->id)
            ->where('status', RouteContractStatusEnum::ACTIVE)
            ->where('is_exclusive', true)
            ->where(function ($q) use ($originAirport, $destinationAirport): void {
                $q->where(function ($sub) use ($originAirport, $destinationAirport): void {
                    $sub->where('origin_match_airport_id', $originAirport->id)
                        ->where('destination_match_airport_id', $destinationAirport->id);
                })->orWhere(function ($sub) use ($originAirport, $destinationAirport): void {
                    $sub->where('origin_match_airport_id', $destinationAirport->id)
                        ->where('destination_match_airport_id', $originAirport->id);
                });
            })
            ->where('proposer_airline_id', '!=', $proposer->id)
            ->get();

        foreach ($exclusiveLocks as $lock) {
            if (($passengerRights && $lock->passenger_rights) || ($cargoRights && $lock->cargo_rights)) {
                throw new RuntimeException('این مسیر در حالت پروازی درخواستی تحت قرارداد انحصاری ایرلاین دیگری است.');
            }
        }

        // Check overlapping pending/countered/active contract by this proposer on same pair & mode
        $existingContracts = RouteContract::where('game_match_id', $match->id)
            ->where('proposer_airline_id', $proposer->id)
            ->where('origin_match_airport_id', $originAirport->id)
            ->where('destination_match_airport_id', $destinationAirport->id)
            ->whereIn('status', [RouteContractStatusEnum::PENDING, RouteContractStatusEnum::COUNTERED, RouteContractStatusEnum::ACTIVE])
            ->get();

        foreach ($existingContracts as $existing) {
            if (($passengerRights && $existing->passenger_rights) || ($cargoRights && $existing->cargo_rights)) {
                throw new RuntimeException('شما هم‌اکنون قرارداد فعال یا در حال مذاکره برای همین نوع عملیات (مسافری/باری) روی این مسیر دارید.');
            }
        }

        $this->assertAirportHasModeSlots($destinationAirport, $passengerRights, $cargoRights, 'مقصد');

        // Neutral government airport: fixed real-world tariff + instant auto-approval!
        if ($destinationAirport->isNeutral()) {
            $neutral = config('game.neutral_airport');
            $baseNeutralPrice = (int) ($neutral['contract_price'] ?? 350_000);
            if ($passengerRights && $cargoRights) {
                $baseNeutralPrice = (int) round($baseNeutralPrice * 1.5);
            }
            $neutralPrice = $isExclusive ? $baseNeutralPrice * 4 : $baseNeutralPrice;
            $neutralDays = max(
                (int) config('game.guardrails.contract_min_game_days', 15),
                min((int) config('game.guardrails.contract_max_game_days', 180), $durationGameDays ?: (int) ($neutral['default_duration_game_days'] ?? 60))
            );

            return DB::transaction(function () use (
                $match,
                $proposer,
                $originAirport,
                $destinationAirport,
                $neutral,
                $neutralPrice,
                $neutralDays,
                $isExclusive,
                $passengerRights,
                $cargoRights,
                $allocatedSlots
            ): RouteContract {
                $lockedDest = MatchAirport::where('id', $destinationAirport->id)->lockForUpdate()->with('airport')->firstOrFail();
                $this->assertAirportHasModeSlots($lockedDest, $passengerRights, $cargoRights, 'مقصد');

                $rightsLabel = $this->rightsLabelFa($passengerRights, $cargoRights);
                $this->finance->chargeStrict(
                    $proposer,
                    $neutralPrice,
                    'contract_upfront',
                    "حق‌امتیاز قرارداد دولتی ({$rightsLabel}) با فرودگاه بی‌طرف {$lockedDest->airport->iata_code}"
                );

                $this->consumeModeSlots($lockedDest, $passengerRights, $cargoRights);

                $contract = RouteContract::create([
                    'game_match_id' => $match->id,
                    'code' => $originAirport->airport->iata_code.'-'.$lockedDest->airport->iata_code,
                    'proposer_airline_id' => $proposer->id,
                    'target_airline_id' => null,
                    'origin_match_airport_id' => $originAirport->id,
                    'destination_match_airport_id' => $lockedDest->id,
                    'last_actor_airline_id' => $proposer->id,
                    'negotiation_round' => 1,
                    'contract_price' => $neutralPrice,
                    'landing_fee_per_ton' => (int) ($neutral['landing_fee_per_ton'] ?? 14),
                    'revenue_share_pct' => 0.0,
                    'pax_fee_discount_pct' => 0.0,
                    'cargo_fee_discount_pct' => 0.0,
                    'landing_fee_discount_pct' => 0.0,
                    'is_exclusive' => $isExclusive,
                    'is_reciprocal' => false,
                    'passenger_rights' => $passengerRights,
                    'cargo_rights' => $cargoRights,
                    'allocated_slots' => $allocatedSlots,
                    'duration_game_days' => $neutralDays,
                    'status' => RouteContractStatusEnum::ACTIVE,
                    'starts_at_game_min' => $match->game_clock_minutes,
                    'ends_at_game_min' => $match->game_clock_minutes + ($neutralDays * 1440),
                ]);

                MatchEvent::create([
                    'game_match_id' => $match->id,
                    'airline_id' => $proposer->id,
                    'match_airport_id' => $lockedDest->id,
                    'type' => MatchEventTypeEnum::CONTRACT,
                    'severity' => 'info',
                    'title_fa' => 'تأیید خودکار مسیر بی‌طرف',
                    'description_fa' => "خط پروازی {$contract->code} ({$rightsLabel}) با فرودگاه بی‌طرف {$lockedDest->airport->city_fa} فعال شد.",
                ]);

                return $contract;
            });
        }

        // Clamp legacy out-of-range landing fee into real-world guardrails before checking strict rules
        $g = config('game.guardrails');
        $landingFeePerTon = max((int) ($g['landing_fee_min_per_ton'] ?? 8), min((int) ($g['landing_fee_max_per_ton'] ?? 32), $landingFeePerTon));

        // Human/AI bilateral negotiation with anti-collusion guardrails
        $this->assertWithinGuardrails($contractPrice, $landingFeePerTon, 0.0, $durationGameDays);

        if ($proposer->balanceInt < $contractPrice) {
            throw new RuntimeException('موجودی نقد شما برای پرداخت حق‌امتیاز اولیه پیشنهادی کافی نیست.');
        }

        $ttlHours = (int) config('game.guardrails.contract_offer_ttl_real_hours', 6);

        return RouteContract::create([
            'game_match_id' => $match->id,
            'code' => $originAirport->airport->iata_code.'-'.$destinationAirport->airport->iata_code,
            'proposer_airline_id' => $proposer->id,
            'target_airline_id' => $targetAirline->id,
            'origin_match_airport_id' => $originAirport->id,
            'destination_match_airport_id' => $destinationAirport->id,
            'last_actor_airline_id' => $proposer->id,
            'negotiation_round' => 1,
            'contract_price' => $contractPrice,
            'landing_fee_per_ton' => $landingFeePerTon,
            'revenue_share_pct' => 0.0,
            'pax_fee_discount_pct' => $paxFeeDiscountPct,
            'cargo_fee_discount_pct' => $cargoFeeDiscountPct,
            'landing_fee_discount_pct' => $landingFeeDiscountPct,
            'is_exclusive' => $isExclusive,
            'is_reciprocal' => $isReciprocal,
            'passenger_rights' => $passengerRights,
            'cargo_rights' => $cargoRights,
            'allocated_slots' => $allocatedSlots,
            'duration_game_days' => $durationGameDays,
            'status' => RouteContractStatusEnum::PENDING,
            'notes' => $notes,
            'offer_expires_at' => now()->addHours($ttlHours),
        ]);
    }

    public function counterOffer(
        Airline $actor,
        RouteContract $contract,
        int $contractPrice,
        int $landingFeePerTon,
        float $revenueSharePct = 0.0,
        bool $isExclusive = false,
        bool $isReciprocal = true,
        int $durationGameDays = 60,
        ?string $notes = null,
        ?bool $passengerRights = null,
        ?bool $cargoRights = null,
        ?int $allocatedSlots = null,
        ?float $paxFeeDiscountPct = null,
        ?float $cargoFeeDiscountPct = null,
        ?float $landingFeeDiscountPct = null,
    ): RouteContract {
        if (! $contract->isPendingDecisionBy($actor)) {
            throw new RuntimeException('در این مرحله نوبت پاسخ شما نیست یا قرارداد بسته شده است.');
        }

        if ($contract->offer_expires_at && $contract->offer_expires_at->isPast()) {
            $contract->update(['status' => RouteContractStatusEnum::EXPIRED]);
            throw new RuntimeException('مهلت ۶ ساعته این پیشنهاد به پایان رسیده است.');
        }

        $resolvedPaxRights = $passengerRights ?? (bool) $contract->passenger_rights;
        $resolvedCargoRights = $cargoRights ?? (bool) $contract->cargo_rights;
        if (! $resolvedPaxRights && ! $resolvedCargoRights) {
            throw new RuntimeException('حداقل یکی از مجوزهای پرواز مسافری یا باری باید فعال باشد.');
        }

        $g = config('game.guardrails');
        $landingFeePerTon = max((int) ($g['landing_fee_min_per_ton'] ?? 8), min((int) ($g['landing_fee_max_per_ton'] ?? 32), $landingFeePerTon));
        $maxDisc = (float) ($g['fee_discount_max_pct'] ?? 50.0);

        $this->assertWithinGuardrails($contractPrice, $landingFeePerTon, 0.0, $durationGameDays);

        $ttlHours = (int) config('game.guardrails.contract_offer_ttl_real_hours', 6);
        $contract->update([
            'last_actor_airline_id' => $actor->id,
            'negotiation_round' => $contract->negotiation_round + 1,
            'contract_price' => $contractPrice,
            'landing_fee_per_ton' => $landingFeePerTon,
            'revenue_share_pct' => 0.0,
            'pax_fee_discount_pct' => max(0.0, min($maxDisc, round($paxFeeDiscountPct ?? (float) $contract->pax_fee_discount_pct, 2))),
            'cargo_fee_discount_pct' => max(0.0, min($maxDisc, round($cargoFeeDiscountPct ?? (float) $contract->cargo_fee_discount_pct, 2))),
            'landing_fee_discount_pct' => max(0.0, min($maxDisc, round($landingFeeDiscountPct ?? (float) $contract->landing_fee_discount_pct, 2))),
            'is_exclusive' => $isExclusive,
            'is_reciprocal' => $isReciprocal,
            'passenger_rights' => $resolvedPaxRights,
            'cargo_rights' => $resolvedCargoRights,
            'allocated_slots' => max(1, min(8, $allocatedSlots ?? (int) $contract->allocated_slots)),
            'duration_game_days' => $durationGameDays,
            'status' => RouteContractStatusEnum::COUNTERED,
            'notes' => $notes,
            'offer_expires_at' => now()->addHours($ttlHours),
        ]);

        return $contract->fresh();
    }

    public function accept(Airline $actor, RouteContract $contract): RouteContract
    {
        if (! $contract->isPendingDecisionBy($actor)) {
            throw new RuntimeException('شما مجاز به تأیید این پیشنهاد نیستید (امکان خودتأییدی وجود ندارد).');
        }

        if ($contract->offer_expires_at && $contract->offer_expires_at->isPast()) {
            $contract->update(['status' => RouteContractStatusEnum::EXPIRED]);
            throw new RuntimeException('مهلت ۶ ساعته این پیشنهاد به پایان رسیده است.');
        }

        return DB::transaction(function () use ($contract): RouteContract {
            $contract = RouteContract::where('id', $contract->id)->lockForUpdate()->firstOrFail();
            $match = $contract->gameMatch;
            $proposer = $contract->proposerAirline;
            $target = $contract->targetAirline;
            $destAirport = MatchAirport::where('id', $contract->destination_match_airport_id)->lockForUpdate()->firstOrFail();
            $origAirport = MatchAirport::where('id', $contract->origin_match_airport_id)->lockForUpdate()->firstOrFail();

            $paxRights = (bool) $contract->passenger_rights;
            $cargoRights = (bool) $contract->cargo_rights;

            $this->assertAirportHasModeSlots($destAirport, $paxRights, $cargoRights, 'مقصد');
            if ($contract->is_reciprocal) {
                $this->assertAirportHasModeSlots($origAirport, $paxRights, $cargoRights, 'مبدأ');
            }

            if ($contract->contract_price > 0 && $target) {
                $this->finance->transferStrict(
                    $proposer,
                    $target,
                    (int) $contract->contract_price,
                    'contract_upfront',
                    "حق‌امتیاز عقد قرارداد مسیر {$contract->code}",
                    ['route_contract_id' => $contract->id]
                );
            }

            $this->consumeModeSlots($destAirport, $paxRights, $cargoRights);
            if ($contract->is_reciprocal) {
                $this->consumeModeSlots($origAirport, $paxRights, $cargoRights);
            }

            $startMin = $match->game_clock_minutes;
            $contract->update([
                'revenue_share_pct' => 0.0,
                'status' => RouteContractStatusEnum::ACTIVE,
                'starts_at_game_min' => $startMin,
                'ends_at_game_min' => $startMin + ($contract->duration_game_days * 1440),
                'offer_expires_at' => null,
            ]);

            $rightsLabel = $this->rightsLabelFa($paxRights, $cargoRights);
            MatchEvent::create([
                'game_match_id' => $match->id,
                'airline_id' => $proposer->id,
                'type' => MatchEventTypeEnum::CONTRACT,
                'severity' => 'success',
                'title_fa' => 'امضای قرارداد خط هوایی',
                'description_fa' => "قرارداد مسیر {$contract->code} ({$rightsLabel}) بین {$proposer->name} و ".($target?->name ?? 'دولت محلی').($contract->is_exclusive ? ' (انحصاری)' : '').' امضا شد.',
            ]);

            return $contract->fresh();
        });
    }

    public function reject(Airline $actor, RouteContract $contract): RouteContract
    {
        if (! $contract->isPendingDecisionBy($actor)) {
            throw new RuntimeException('شما مجاز به رد کردن این پیشنهاد نیستید.');
        }

        $contract->update(['status' => RouteContractStatusEnum::REJECTED]);

        return $contract->fresh();
    }

    public function breachContract(Airline $actor, RouteContract $contract): RouteContract
    {
        if ($contract->status !== RouteContractStatusEnum::ACTIVE) {
            throw new RuntimeException('فقط قراردادهای فعال قابل لغو یک‌طرفه هستند.');
        }

        if ($contract->proposer_airline_id !== $actor->id && $contract->target_airline_id !== $actor->id) {
            throw new RuntimeException('شما طرف این قرارداد نیستید.');
        }

        return DB::transaction(function () use ($actor, $contract): RouteContract {
            $match = $contract->gameMatch;
            $other = $contract->proposer_airline_id === $actor->id
                ? $contract->targetAirline
                : $contract->proposerAirline;

            $penaltyPct = (float) config('game.diplomacy.breach_penalty_pct', 0.25);
            $penaltyMin = (int) config('game.diplomacy.breach_penalty_min', 750_000);
            $penalty = max($penaltyMin, (int) round($contract->contract_price * $penaltyPct));

            if ($other) {
                $this->finance->transferOperational($actor, $other, $penalty, 'contract_breach_penalty', "جریمه لغو یک‌طرفه قرارداد {$contract->code}");
            } else {
                $this->finance->chargeOperational($actor, $penalty, 'contract_breach_penalty', "جریمه لغو یک‌طرفه قرارداد {$contract->code}");
            }

            $hit = (float) config('game.diplomacy.breach_diplomatic_hit', 15);
            $actor->update(['diplomatic_score' => max(0.0, $actor->diplomatic_score - $hit)]);

            $this->releaseContractSlotsAndSchedules($contract);
            $contract->update(['status' => RouteContractStatusEnum::BREACHED]);

            MatchEvent::create([
                'game_match_id' => $match->id,
                'airline_id' => $actor->id,
                'type' => MatchEventTypeEnum::DIPLOMACY,
                'severity' => 'danger',
                'title_fa' => 'لغو یک‌طرفه قرارداد',
                'description_fa' => "ایرلاین {$actor->name} قرارداد {$contract->code} را یک‌طرفه لغو کرد و ".number_format($penalty).' دلار جریمه پرداخت.',
            ]);

            return $contract->fresh();
        });
    }

    public function expireStaleContracts(GameMatch $match): void
    {
        // Expire unanswered offers
        RouteContract::where('game_match_id', $match->id)
            ->whereIn('status', [RouteContractStatusEnum::PENDING, RouteContractStatusEnum::COUNTERED])
            ->whereNotNull('offer_expires_at')
            ->where('offer_expires_at', '<=', now())
            ->update(['status' => RouteContractStatusEnum::EXPIRED]);

        // Expire ended active contracts & release slots
        $ended = RouteContract::where('game_match_id', $match->id)
            ->where('status', RouteContractStatusEnum::ACTIVE)
            ->whereNotNull('ends_at_game_min')
            ->where('ends_at_game_min', '<=', $match->game_clock_minutes)
            ->get();

        foreach ($ended as $contract) {
            $this->releaseContractSlotsAndSchedules($contract);
            $contract->update(['status' => RouteContractStatusEnum::EXPIRED]);
        }
    }

    public function releaseContractSlotsAndSchedules(RouteContract $contract): void
    {
        $contract->schedules()->update(['is_active' => false]);

        $paxRights = (bool) $contract->passenger_rights;
        $cargoRights = (bool) $contract->cargo_rights;

        $dest = $contract->destinationAirport;
        if ($dest) {
            $this->releaseModeSlots($dest, $paxRights, $cargoRights);
        }

        if ($contract->is_reciprocal) {
            $orig = $contract->originAirport;
            if ($orig) {
                $this->releaseModeSlots($orig, $paxRights, $cargoRights);
            }
        }
    }

    public function isSanctionedBetween(GameMatch $match, int $airlineA, int $airlineB): bool
    {
        return Sanction::where('game_match_id', $match->id)
            ->where('is_active', true)
            ->where('ends_at', '>', now())
            ->where(function ($q) use ($airlineA, $airlineB): void {
                $q->where(function ($sub) use ($airlineA, $airlineB): void {
                    $sub->where('imposer_airline_id', $airlineA)->where('target_airline_id', $airlineB);
                })->orWhere(function ($sub) use ($airlineA, $airlineB): void {
                    $sub->where('imposer_airline_id', $airlineB)->where('target_airline_id', $airlineA);
                });
            })
            ->exists();
    }

    private function assertAirportHasModeSlots(MatchAirport $airport, bool $paxRights, bool $cargoRights, string $sideFa): void
    {
        if ($paxRights && $airport->availablePaxSlots() < 1) {
            throw new RuntimeException("ظرفیت اسلات مسافری فرودگاه {$sideFa} تکمیل است. مالک فرودگاه باید باند و ATC را ارتقا دهد.");
        }

        if ($cargoRights && $airport->availableCargoSlots() < 1) {
            throw new RuntimeException("ظرفیت اسلات باری (Cargo) فرودگاه {$sideFa} تکمیل است. مالک فرودگاه باید باند و ATC را ارتقا دهد.");
        }

        $needed = ($paxRights ? 1 : 0) + ($cargoRights ? 1 : 0);
        if ($airport->availableSlots() < $needed) {
            throw new RuntimeException("ظرفیت کل اسلات فرودگاه {$sideFa} تکمیل است.");
        }
    }

    private function consumeModeSlots(MatchAirport $airport, bool $paxRights, bool $cargoRights): void
    {
        $usedPax = (int) $airport->used_pax_slots + ($paxRights ? 1 : 0);
        $usedCargo = (int) $airport->used_cargo_slots + ($cargoRights ? 1 : 0);
        $usedTotal = (int) $airport->used_slots + ($paxRights ? 1 : 0) + ($cargoRights ? 1 : 0);

        $airport->update([
            'used_pax_slots' => $usedPax,
            'used_cargo_slots' => $usedCargo,
            'used_slots' => max($usedTotal, $usedPax + $usedCargo),
        ]);
    }

    private function releaseModeSlots(MatchAirport $airport, bool $paxRights, bool $cargoRights): void
    {
        $delta = ($paxRights ? 1 : 0) + ($cargoRights ? 1 : 0);
        $airport->update([
            'used_pax_slots' => max(0, (int) $airport->used_pax_slots - ($paxRights ? 1 : 0)),
            'used_cargo_slots' => max(0, (int) $airport->used_cargo_slots - ($cargoRights ? 1 : 0)),
            'used_slots' => max(0, (int) $airport->used_slots - max(1, $delta)),
        ]);
    }

    private function rightsLabelFa(bool $paxRights, bool $cargoRights): string
    {
        if ($paxRights && $cargoRights) {
            return 'مسافری + باری';
        }

        return $cargoRights ? 'باری اختصاصی (Cargo)' : 'مسافری / VIP';
    }

    private function assertWithinGuardrails(int $contractPrice, int $landingFeePerTon, float $revenueSharePct, int $durationGameDays): void
    {
        $g = config('game.guardrails');

        if ($contractPrice < $g['contract_price_min'] || $contractPrice > $g['contract_price_max']) {
            throw new RuntimeException('حق‌امتیاز قرارداد باید بین 0 تا '.number_format($g['contract_price_max']).' دلار باشد (قانون ضدتقلب).');
        }
        if ($landingFeePerTon < $g['landing_fee_min_per_ton'] || $landingFeePerTon > $g['landing_fee_max_per_ton']) {
            throw new RuntimeException("هزینه فرود باید بین {$g['landing_fee_min_per_ton']} تا {$g['landing_fee_max_per_ton']} دلار به ازای هر تن باشد.");
        }
        if ($revenueSharePct > 0.001) {
            throw new RuntimeException('در مدل هوانوردی واقعی، سهم درآمد (Revenue Share) حذف شده و باید ۰٪ باشد.');
        }
        if ($durationGameDays < $g['contract_min_game_days'] || $durationGameDays > $g['contract_max_game_days']) {
            throw new RuntimeException("مدت قرارداد باید بین {$g['contract_min_game_days']} تا {$g['contract_max_game_days']} روز بازی باشد.");
        }
    }
}
