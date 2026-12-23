<?php

namespace App\Services;

use App\Enums\MatchEventTypeEnum;
use App\Enums\RouteContractStatusEnum;
use App\Models\Airline;
use App\Models\Alliance;
use App\Models\AllianceMember;
use App\Models\GameMatch;
use App\Models\MatchEvent;
use App\Models\MatchMessage;
use App\Models\RouteContract;
use App\Models\Sanction;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DiplomacyService
{
    public function __construct(
        private readonly FinanceLedgerService $finance,
        private readonly ContractNegotiationService $contracts,
        private readonly FlightOperationsService $flights,
    ) {}

    public function createAlliance(Airline $founder, string $name, string $tag, float $discountPct = 20.0): Alliance
    {
        if ($founder->alliance_id !== null) {
            throw new RuntimeException('شما هم‌اکنون عضو یک اتحاد هستید.');
        }

        $tag = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $tag));
        if (strlen($tag) < 2 || strlen($tag) > 6) {
            throw new RuntimeException('تگ اتحاد باید بین ۲ تا ۶ حرف لاتین باشد.');
        }

        $cost = (int) config('game.diplomacy.alliance_creation_cost', 2_500_000);
        $discountPct = max(5.0, min(35.0, $discountPct));

        return DB::transaction(function () use ($founder, $name, $tag, $discountPct, $cost): Alliance {
            $this->finance->chargeStrict($founder, $cost, 'alliance_creation', "تأسیس اتحاد هوایی {$name} ({$tag})");

            $alliance = Alliance::create([
                'game_match_id' => $founder->game_match_id,
                'leader_airline_id' => $founder->id,
                'name' => $name,
                'tag' => $tag,
                'codeshare_discount_pct' => $discountPct,
            ]);

            AllianceMember::create([
                'alliance_id' => $alliance->id,
                'airline_id' => $founder->id,
                'role' => 'leader',
                'status' => 'active',
            ]);

            $founder->update(['alliance_id' => $alliance->id]);
            $this->finance->recalculateMatchLeaderboard($founder->gameMatch);

            MatchEvent::create([
                'game_match_id' => $founder->game_match_id,
                'airline_id' => $founder->id,
                'type' => MatchEventTypeEnum::DIPLOMACY,
                'severity' => 'info',
                'title_fa' => 'تأسیس اتحاد جدید (Alliance)',
                'description_fa' => "ایرلاین {$founder->name} اتحاد [{$tag}] {$name} را با تخفیف کدشیر {$discountPct}% تأسیس کرد.",
            ]);

            return $alliance;
        });
    }

    public function inviteToAlliance(Airline $leader, Alliance $alliance, Airline $invitee): AllianceMember
    {
        if ($alliance->leader_airline_id !== $leader->id) {
            throw new RuntimeException('فقط رهبر اتحاد می‌تواند دعوتنامه ارسال کند.');
        }

        if ($invitee->game_match_id !== $alliance->game_match_id) {
            throw new RuntimeException('ایرلاین هدف در این مسابقه نیست.');
        }

        if ($invitee->alliance_id !== null) {
            throw new RuntimeException('این ایرلاین هم‌اکنون عضو اتحاد دیگری است.');
        }

        $maxMembers = (int) config('game.diplomacy.alliance_max_members', 4);
        if ($alliance->members()->where('status', 'active')->count() >= $maxMembers) {
            throw new RuntimeException("سقف اعضای هر اتحاد ({$maxMembers} ایرلاین) تکمیل شده است.");
        }

        return AllianceMember::updateOrCreate(
            ['alliance_id' => $alliance->id, 'airline_id' => $invitee->id],
            ['role' => 'member', 'status' => 'invited']
        );
    }

    public function acceptAllianceInvite(Airline $airline, Alliance $alliance): void
    {
        if ($airline->alliance_id !== null) {
            throw new RuntimeException('ابتدا باید از اتحاد فعلی خود خارج شوید.');
        }

        $member = AllianceMember::where('alliance_id', $alliance->id)
            ->where('airline_id', $airline->id)
            ->where('status', 'invited')
            ->firstOrFail();

        DB::transaction(function () use ($airline, $alliance, $member): void {
            $member->update(['status' => 'active']);
            $airline->update(['alliance_id' => $alliance->id]);

            MatchEvent::create([
                'game_match_id' => $airline->game_match_id,
                'airline_id' => $airline->id,
                'type' => MatchEventTypeEnum::DIPLOMACY,
                'severity' => 'success',
                'title_fa' => 'پیوستن به اتحاد',
                'description_fa' => "ایرلاین {$airline->name} به اتحاد [{$alliance->tag}] {$alliance->name} پیوست و پروازهای ترانزیتی مشترک (Codeshare) فعال شد.",
            ]);
        });
    }

    public function leaveAlliance(Airline $airline): void
    {
        if (! $airline->alliance_id) {
            return;
        }

        DB::transaction(function () use ($airline): void {
            $alliance = Alliance::find($airline->alliance_id);
            AllianceMember::where('alliance_id', $airline->alliance_id)
                ->where('airline_id', $airline->id)
                ->delete();

            $airline->update(['alliance_id' => null]);

            if ($alliance && $alliance->leader_airline_id === $airline->id) {
                $nextMember = $alliance->members()->where('status', 'active')->first();
                if ($nextMember) {
                    $nextMember->update(['role' => 'leader']);
                    $alliance->update(['leader_airline_id' => $nextMember->airline_id]);
                } else {
                    $alliance->delete();
                }
            }
        });
    }

    /**
     * Applies ICAO humanitarian diplomatic & reputation penalty when a hub Tower deliberately denies a MAYDAY landing.
     */
    public function applyMaydayDenialPenalty(Airline $denier, Airline $victim, ?string $flightNumber = null): void
    {
        $dipHit = (float) config('game.atc_requests.mayday_denial_diplomatic_hit', 25);
        $repHit = (float) config('game.atc_requests.mayday_denial_reputation_hit', 15.0);

        $denier->update([
            'diplomatic_score' => max(0.0, round($denier->diplomatic_score - $dipHit, 2)),
            'reputation' => max(5.0, round($denier->reputation - $repHit, 2)),
        ]);

        $flightTag = $flightNumber ? " پرواز {$flightNumber}" : '';
        MatchEvent::create([
            'game_match_id' => $denier->game_match_id,
            'airline_id' => $denier->id,
            'type' => MatchEventTypeEnum::DIPLOMACY,
            'severity' => 'danger',
            'title_fa' => 'نقض قوانین بشردوستانه ICAO (رد فرود MAYDAY)',
            'description_fa' => "برج مراقبت {$denier->name} درخواست فرود اضطراری MAYDAY{$flightTag} متعلق به {$victim->name} را رد کرد! جریمه بین‌المللی: -{$dipHit} دیپلماسی و -{$repHit} اعتبار.",
        ]);
    }

    /**
     * Computes dynamic geopolitical/economic cost breakdown & eligibility for imposing a sanction.
     *
     * @return array{
     *     can_impose: bool,
     *     block_reason: ?string,
     *     base: int,
     *     net_worth_fee: int,
     *     disrupted_contracts_fee: int,
     *     active_contracts_count: int,
     *     target_hub_fee: int,
     *     alliance_surcharge: int,
     *     repeat_count: int,
     *     repeat_surcharge: int,
     *     diplomacy_surcharge: int,
     *     total_cost: int,
     *     diplomatic_hit: int,
     *     duration_hours: int
     * }
     */
    public function quoteImposeSanction(Airline $imposer, Airline $target): array
    {
        $imposer->refresh();
        $target->loadMissing('homeAirport');

        $cfg = config('game.diplomacy', []);
        $durationHours = (int) ($cfg['sanction_duration_real_hours'] ?? 6);
        $cooldownHours = (int) ($cfg['sanction_cooldown_real_hours'] ?? 2);

        $canImpose = true;
        $blockReason = null;

        if ($imposer->id === $target->id || $imposer->game_match_id !== $target->game_match_id) {
            $canImpose = false;
            $blockReason = 'تحریم نامعتبر است.';
        } elseif ($imposer->alliance_id && $imposer->alliance_id === $target->alliance_id) {
            $canImpose = false;
            $blockReason = 'نمی‌توانید هم‌پیمان داخل اتحاد خودتان را تحریم کنید.';
        } else {
            $alreadyActive = Sanction::where('game_match_id', $imposer->game_match_id)
                ->where('imposer_airline_id', $imposer->id)
                ->where('target_airline_id', $target->id)
                ->where('is_active', true)
                ->where('ends_at', '>', now())
                ->exists();

            if ($alreadyActive) {
                $canImpose = false;
                $blockReason = "ایرلاین {$target->name} هم‌اکنون تحت تحریم فعال شما قرار دارد؛ امکان اعمال تحریم تکراری وجود ندارد.";
            } else {
                $recentPast = Sanction::where('game_match_id', $imposer->game_match_id)
                    ->where('imposer_airline_id', $imposer->id)
                    ->where('target_airline_id', $target->id)
                    ->latest('id')
                    ->first();

                if ($recentPast) {
                    $endedAt = $recentPast->lifted_at ?? $recentPast->ends_at;
                    $cooldownUntil = $endedAt->copy()->addHours($cooldownHours);
                    if ($cooldownUntil->isFuture()) {
                        $minsLeft = max(1, (int) ceil(now()->diffInSeconds($cooldownUntil, false) / 60));
                        $canImpose = false;
                        $blockReason = "کولداون دیپلماتیک فعال است؛ تا {$minsLeft} دقیقه دیگر نمی‌توانید {$target->name} را مجدداً تحریم کنید.";
                    }
                }
            }
        }

        // Dynamic economic & strategic factors (real-world $50M economy scaled)
        $base = (int) ($cfg['sanction_base_cost'] ?? 600_000);
        $equity = $this->finance->calculateAssetEquity($imposer);
        $netWorthFee = (int) min(
            (int) ($cfg['sanction_net_worth_cap'] ?? 6_000_000),
            round(max(0, $equity['net_worth']) * (float) ($cfg['sanction_net_worth_pct'] ?? 0.025))
        );

        $activeContracts = RouteContract::where('game_match_id', $imposer->game_match_id)
            ->where('status', RouteContractStatusEnum::ACTIVE)
            ->where(function ($q) use ($imposer, $target): void {
                $q->where(fn ($s) => $s->where('proposer_airline_id', $imposer->id)->where('target_airline_id', $target->id))
                    ->orWhere(fn ($s) => $s->where('proposer_airline_id', $target->id)->where('target_airline_id', $imposer->id));
            })
            ->get();

        $activeContractsCount = $activeContracts->count();
        $contractsValueSum = (int) $activeContracts->sum('contract_price');
        $disruptedContractsFee = ($activeContractsCount * (int) ($cfg['sanction_per_contract_cost'] ?? 450_000))
            + (int) round($contractsValueSum * (float) ($cfg['sanction_contract_value_pct'] ?? 0.15));

        $targetHubLevels = $target->homeAirport
            ? ($target->homeAirport->runway_level
                + $target->homeAirport->passenger_terminal_level
                + $target->homeAirport->cargo_terminal_level
                + $target->homeAirport->effectiveMroLevel())
            : 4;
        $targetHubFee = max(0, $targetHubLevels - 4) * (int) ($cfg['sanction_per_hub_level_cost'] ?? 180_000);

        $subtotal = $base + $netWorthFee + $disruptedContractsFee + $targetHubFee;

        $allianceMult = (float) ($cfg['sanction_alliance_multiplier'] ?? 1.35);
        $allianceSurcharge = $target->alliance_id !== null
            ? (int) round($subtotal * max(0.0, $allianceMult - 1.0))
            : 0;

        $repeatCount = Sanction::where('game_match_id', $imposer->game_match_id)
            ->where('imposer_airline_id', $imposer->id)
            ->count();
        $repeatStep = (float) ($cfg['sanction_repeat_step_multiplier'] ?? 0.35);
        $repeatSurcharge = (int) round($subtotal * min(1.40, $repeatCount * $repeatStep));

        $diplomacySurcharge = $imposer->diplomatic_score < 70.0
            ? (int) round($subtotal * (((70.0 - $imposer->diplomatic_score) / 70.0) * (float) ($cfg['sanction_low_diplomacy_max_surcharge'] ?? 0.30)))
            : 0;

        $rawTotal = $subtotal + $allianceSurcharge + $repeatSurcharge + $diplomacySurcharge;
        $totalCost = (int) (round($rawTotal / 1000) * 1000);

        $diplomaticHit = (int) ($cfg['sanction_diplomatic_hit'] ?? 15) + ($target->alliance_id !== null ? 3 : 0);

        return [
            'can_impose' => $canImpose,
            'block_reason' => $blockReason,
            'base' => $base,
            'net_worth_fee' => $netWorthFee,
            'disrupted_contracts_fee' => $disruptedContractsFee,
            'active_contracts_count' => $activeContractsCount,
            'target_hub_fee' => $targetHubFee,
            'alliance_surcharge' => $allianceSurcharge,
            'repeat_count' => $repeatCount,
            'repeat_surcharge' => $repeatSurcharge,
            'diplomacy_surcharge' => $diplomacySurcharge,
            'total_cost' => $totalCost,
            'diplomatic_hit' => $diplomaticHit,
            'duration_hours' => $durationHours,
        ];
    }

    public function imposeSanction(Airline $imposer, Airline $target, ?string $reason = null): Sanction
    {
        return DB::transaction(function () use ($imposer, $target, $reason): Sanction {
            Sanction::where('game_match_id', $imposer->game_match_id)
                ->where('imposer_airline_id', $imposer->id)
                ->where('target_airline_id', $target->id)
                ->lockForUpdate()
                ->get();

            $quote = $this->quoteImposeSanction($imposer, $target);
            if (! $quote['can_impose']) {
                throw new RuntimeException($quote['block_reason'] ?? 'امکان اعمال تحریم وجود ندارد.');
            }

            $cost = $quote['total_cost'];
            $hit = $quote['diplomatic_hit'];
            $durationHours = $quote['duration_hours'];

            $this->finance->chargeStrict($imposer, $cost, 'sanction_cost', "هزینه پویای اعمال تحریم هوایی علیه {$target->name}");
            $imposer->update(['diplomatic_score' => max(0.0, round($imposer->diplomatic_score - $hit, 2))]);

            $sanction = Sanction::create([
                'game_match_id' => $imposer->game_match_id,
                'imposer_airline_id' => $imposer->id,
                'target_airline_id' => $target->id,
                'reason' => $reason ?: 'تحریم اقتصادی و بستن حریم فرودگاهی',
                'penalty_paid' => $cost,
                'lift_fee_paid' => 0,
                'cost_breakdown' => $quote,
                'starts_at' => now(),
                'ends_at' => now()->addHours($durationHours),
                'is_active' => true,
            ]);

            $affected = RouteContract::where('game_match_id', $imposer->game_match_id)
                ->where('status', RouteContractStatusEnum::ACTIVE)
                ->where(function ($q) use ($imposer, $target): void {
                    $q->where(function ($sub) use ($imposer, $target): void {
                        $sub->where('proposer_airline_id', $imposer->id)->where('target_airline_id', $target->id);
                    })->orWhere(function ($sub) use ($imposer, $target): void {
                        $sub->where('proposer_airline_id', $target->id)->where('target_airline_id', $imposer->id);
                    });
                })
                ->get();

            foreach ($affected as $contract) {
                $this->contracts->releaseContractSlotsAndSchedules($contract);
                $contract->update(['status' => RouteContractStatusEnum::SANCTIONED]);
            }

            $this->flights->handleMidFlightSanctionImpacts($imposer->gameMatch, $imposer, $target);
            $this->finance->recalculateMatchLeaderboard($imposer->gameMatch);

            MatchEvent::create([
                'game_match_id' => $imposer->game_match_id,
                'airline_id' => $imposer->id,
                'type' => MatchEventTypeEnum::DIPLOMACY,
                'severity' => 'danger',
                'title_fa' => 'اعلام تحریم هوایی!',
                'description_fa' => "ایرلاین {$imposer->name} با پرداخت ".number_format($cost)." دلار حریم فرودگاه خود را به مدت {$durationHours} ساعت به روی {$target->name} بست.",
            ]);

            return $sanction;
        });
    }

    /**
     * Computes dynamic early-lift reconciliation cost for an active sanction (imposer-only).
     *
     * @return array{
     *     can_lift: bool,
     *     block_reason: ?string,
     *     remaining_minutes: int,
     *     remaining_ratio: float,
     *     base_lift_fee: int,
     *     diplomacy_fee: int,
     *     total_cost: int,
     *     diplomatic_recovery: int
     * }
     */
    public function quoteLiftSanction(Airline $imposer, Sanction $sanction): array
    {
        $cfg = config('game.diplomacy', []);
        $recovery = (int) ($cfg['sanction_lift_diplomatic_recovery'] ?? 5);

        if ($sanction->imposer_airline_id !== $imposer->id) {
            return [
                'can_lift' => false,
                'block_reason' => 'فقط ایرلاین تحریم‌کننده مجاز به لغو زودهنگام این تحریم است.',
                'remaining_minutes' => 0,
                'remaining_ratio' => 0.0,
                'base_lift_fee' => 0,
                'diplomacy_fee' => 0,
                'total_cost' => 0,
                'diplomatic_recovery' => 0,
            ];
        }

        if (! $sanction->is_active || $sanction->ends_at->isPast()) {
            return [
                'can_lift' => false,
                'block_reason' => 'این تحریم دیگر فعال نیست یا زمان آن به پایان رسیده است.',
                'remaining_minutes' => 0,
                'remaining_ratio' => 0.0,
                'base_lift_fee' => 0,
                'diplomacy_fee' => 0,
                'total_cost' => 0,
                'diplomatic_recovery' => 0,
            ];
        }

        $totalSec = max(60, (int) $sanction->starts_at->diffInSeconds($sanction->ends_at, false));
        $remainingSec = max(0, (int) now()->diffInSeconds($sanction->ends_at, false));
        $remainingRatio = max(0.15, min(1.0, $remainingSec / $totalSec));

        $origPaid = max((int) ($cfg['sanction_base_cost'] ?? 600_000), (int) $sanction->penalty_paid);
        $baseLift = (int) round($origPaid * (float) ($cfg['sanction_lift_base_ratio'] ?? 0.55) * $remainingRatio);
        $diplomacyFee = $imposer->diplomatic_score < 70.0
            ? (int) round($baseLift * (((70.0 - $imposer->diplomatic_score) / 70.0) * 0.25))
            : 0;

        $minLiftCost = (int) ($cfg['sanction_lift_min_cost'] ?? 250_000);
        $totalCost = max($minLiftCost, (int) (round(($baseLift + $diplomacyFee) / 1000) * 1000));

        return [
            'can_lift' => true,
            'block_reason' => null,
            'remaining_minutes' => (int) ceil($remainingSec / 60),
            'remaining_ratio' => round($remainingRatio, 2),
            'base_lift_fee' => $baseLift,
            'diplomacy_fee' => $diplomacyFee,
            'total_cost' => $totalCost,
            'diplomatic_recovery' => $recovery,
        ];
    }

    public function liftSanction(Airline $imposer, Sanction $sanction): Sanction
    {
        return DB::transaction(function () use ($imposer, $sanction): Sanction {
            $locked = Sanction::where('id', $sanction->id)->lockForUpdate()->with('target')->firstOrFail();
            $imposer->refresh();

            $quote = $this->quoteLiftSanction($imposer, $locked);
            if (! $quote['can_lift']) {
                throw new RuntimeException($quote['block_reason'] ?? 'امکان لغو این تحریم وجود ندارد.');
            }

            $cost = $quote['total_cost'];
            $recovery = $quote['diplomatic_recovery'];

            $this->finance->chargeStrict($imposer, $cost, 'sanction_lift_cost', "هزینه لغو زودهنگام تحریم علیه {$locked->target->name}");

            $locked->update([
                'is_active' => false,
                'lifted_at' => now(),
                'lift_fee_paid' => $cost,
            ]);

            $imposer->update([
                'diplomatic_score' => min(100.0, round($imposer->diplomatic_score + $recovery, 2)),
            ]);

            $this->finance->recalculateMatchLeaderboard($imposer->gameMatch);

            MatchEvent::create([
                'game_match_id' => $imposer->game_match_id,
                'airline_id' => $imposer->id,
                'type' => MatchEventTypeEnum::DIPLOMACY,
                'severity' => 'info',
                'title_fa' => 'لغو زودهنگام تحریم هوایی',
                'description_fa' => "ایرلاین {$imposer->name} با پرداخت ".number_format($cost)." دلار تحریم علیه {$locked->target->name} را لغو کرد (احیای +{$recovery} امتیاز دیپلماسی؛ قراردادهای جدید قابل مذاکره‌اند).",
            ]);

            return $locked->fresh();
        });
    }

    public function expireSanctions(GameMatch $match): void
    {
        Sanction::where('game_match_id', $match->id)
            ->where('is_active', true)
            ->where('ends_at', '<=', now())
            ->update(['is_active' => false]);
    }

    public function sendMessage(Airline $sender, string $body, ?int $recipientAirlineId = null): MatchMessage
    {
        $clean = trim(strip_tags($body));
        if ($clean === '') {
            throw new RuntimeException('متن پیام نمی‌تواند خالی باشد.');
        }

        if ($recipientAirlineId !== null) {
            $exists = Airline::where('id', $recipientAirlineId)
                ->where('game_match_id', $sender->game_match_id)
                ->exists();
            if (! $exists) {
                throw new RuntimeException('گیرنده پیام در این مسابقه یافت نشد.');
            }
        }

        return MatchMessage::create([
            'game_match_id' => $sender->game_match_id,
            'sender_airline_id' => $sender->id,
            'recipient_airline_id' => $recipientAirlineId,
            'body' => mb_substr($clean, 0, 500),
        ]);
    }
}
