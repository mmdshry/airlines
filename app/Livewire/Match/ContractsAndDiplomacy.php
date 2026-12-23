<?php

namespace App\Livewire\Match;

use App\Enums\RouteContractStatusEnum;
use App\Events\ContractUpdated;
use App\Livewire\Concerns\HasGameFeedback;
use App\Models\Airline;
use App\Models\Alliance;
use App\Models\AllianceMember;
use App\Models\GameMatch;
use App\Models\MatchAirport;
use App\Models\RouteContract;
use App\Models\Sanction;
use App\Services\ContractNegotiationService;
use App\Services\DiplomacyService;
use App\Services\GeoCalculator;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class ContractsAndDiplomacy extends Component
{
    use HasGameFeedback;

    public GameMatch $match;

    public Airline $airline;

    // Propose new contract form (Real-world traffic rights & tariff discounts — ZERO Revenue Share!)
    public int|string|null $targetAirportId = null;

    public int|string|null $contractPrice = 350_000;

    public int|string|null $landingFeePerTon = 14;

    public bool $passengerRights = true;

    public bool $cargoRights = false;

    public int|string|null $allocatedSlots = 2;

    public float|int|string|null $landingFeeDiscountPct = 0;

    public float|int|string|null $paxFeeDiscountPct = 0;

    public float|int|string|null $cargoFeeDiscountPct = 0;

    public bool $isExclusive = false;

    public bool $isReciprocal = true;

    public int|string|null $durationGameDays = 60;

    public string $notes = '';

    // Counter-Offer modal
    public ?int $counterContractId = null;

    public int|string|null $counterPrice = 350_000;

    public int|string|null $counterLandingFee = 14;

    public bool $counterPassengerRights = true;

    public bool $counterCargoRights = false;

    public int|string|null $counterAllocatedSlots = 2;

    public float|int|string|null $counterLandingFeeDiscountPct = 0;

    public float|int|string|null $counterPaxFeeDiscountPct = 0;

    public float|int|string|null $counterCargoFeeDiscountPct = 0;

    public bool $counterExclusive = false;

    public bool $counterReciprocal = true;

    public int|string|null $counterDurationDays = 60;

    public string $counterNotes = '';

    // Alliance & Sanctions forms
    public string $allianceName = '';

    public string $allianceTag = '';

    public float|string|null $allianceDiscount = 20.0;

    public int|string|null $inviteAirlineId = null;

    public int|string|null $sanctionAirlineId = null;

    public string $sanctionReason = '';

    public function mount(GameMatch $match): void
    {
        $this->match = $match;
        $this->airline = auth()->user()->airlineForMatch($match);

        $preselect = request()->integer('target');
        if ($preselect > 0) {
            $this->targetAirportId = $preselect;
        }
    }

    public function submitProposal(ContractNegotiationService $service): void
    {
        $g = config('game.guardrails');
        $maxDisc = (float) ($g['fee_discount_max_pct'] ?? 50.0);

        $validated = $this->validate([
            'targetAirportId' => ['required', 'integer'],
            'contractPrice' => ['required', 'integer', 'min:'.($g['contract_price_min'] ?? 0), 'max:'.($g['contract_price_max'] ?? 5_000_000)],
            'landingFeePerTon' => ['required', 'integer', 'min:'.($g['landing_fee_min_per_ton'] ?? 8), 'max:'.($g['landing_fee_max_per_ton'] ?? 32)],
            'allocatedSlots' => ['required', 'integer', 'min:1', 'max:8'],
            'landingFeeDiscountPct' => ['nullable', 'numeric', 'min:0', "max:{$maxDisc}"],
            'paxFeeDiscountPct' => ['nullable', 'numeric', 'min:0', "max:{$maxDisc}"],
            'cargoFeeDiscountPct' => ['nullable', 'numeric', 'min:0', "max:{$maxDisc}"],
            'durationGameDays' => ['required', 'integer', 'min:'.($g['contract_min_game_days'] ?? 15), 'max:'.($g['contract_max_game_days'] ?? 180)],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        if (! $this->passengerRights && ! $this->cargoRights) {
            $msg = 'حداقل یکی از حقوق پروازی مسافری یا باری (CARGO) باید انتخاب شود.';
            $this->addError('passengerRights', $msg);
            $this->notifyError($msg);

            return;
        }

        try {
            $dest = MatchAirport::with('airport')->findOrFail((int) $validated['targetAirportId']);
            $contract = $service->proposeContract(
                proposer: $this->airline->fresh(),
                destinationAirport: $dest,
                contractPrice: (int) $validated['contractPrice'],
                landingFeePerTon: (int) $validated['landingFeePerTon'],
                revenueSharePct: 0.0,
                isExclusive: $this->isExclusive,
                isReciprocal: $this->isReciprocal,
                durationGameDays: (int) $validated['durationGameDays'],
                notes: trim($this->notes) ?: null,
                passengerRights: $this->passengerRights,
                cargoRights: $this->cargoRights,
                allocatedSlots: (int) $validated['allocatedSlots'],
                paxFeeDiscountPct: (float) ($validated['paxFeeDiscountPct'] ?? 0),
                cargoFeeDiscountPct: (float) ($validated['cargoFeeDiscountPct'] ?? 0),
                landingFeeDiscountPct: (float) ($validated['landingFeeDiscountPct'] ?? 0),
            );
            $this->notes = '';
            try {
                event(new ContractUpdated($contract));
            } catch (\Throwable) {
            }

            $this->notifySuccess($contract->status === RouteContractStatusEnum::ACTIVE
                ? "قرارداد با فرودگاه بی‌طرف {$dest->airport->city_fa} به صورت خودکار تأیید و فعال شد!"
                : "پیشنهاد قرارداد مسیر {$contract->code} با موفقیت ارسال شد (مهلت پاسخ: ۶ ساعت).");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function openCounter(int $contractId): void
    {
        $c = RouteContract::findOrFail($contractId);
        $this->clearModalError();
        $this->resetErrorBag();
        $this->counterContractId = $c->id;
        $this->counterPrice = $c->contract_price;
        $this->counterLandingFee = $c->landing_fee_per_ton;
        $this->counterPassengerRights = (bool) $c->passenger_rights;
        $this->counterCargoRights = (bool) $c->cargo_rights;
        $this->counterAllocatedSlots = (int) ($c->allocated_slots ?: 2);
        $this->counterLandingFeeDiscountPct = (float) ($c->landing_fee_discount_pct ?? 0);
        $this->counterPaxFeeDiscountPct = (float) ($c->pax_fee_discount_pct ?? 0);
        $this->counterCargoFeeDiscountPct = (float) ($c->cargo_fee_discount_pct ?? 0);
        $this->counterExclusive = (bool) $c->is_exclusive;
        $this->counterReciprocal = (bool) $c->is_reciprocal;
        $this->counterDurationDays = $c->duration_game_days;
        $this->counterNotes = '';
    }

    public function closeCounter(): void
    {
        $this->counterContractId = null;
        $this->clearModalError();
        $this->resetErrorBag();
    }

    public function submitCounter(ContractNegotiationService $service): void
    {
        $g = config('game.guardrails');
        $maxDisc = (float) ($g['fee_discount_max_pct'] ?? 50.0);

        $validated = $this->validate([
            'counterPrice' => ['required', 'integer', 'min:'.($g['contract_price_min'] ?? 0), 'max:'.($g['contract_price_max'] ?? 5_000_000)],
            'counterLandingFee' => ['required', 'integer', 'min:'.($g['landing_fee_min_per_ton'] ?? 8), 'max:'.($g['landing_fee_max_per_ton'] ?? 32)],
            'counterAllocatedSlots' => ['required', 'integer', 'min:1', 'max:8'],
            'counterLandingFeeDiscountPct' => ['nullable', 'numeric', 'min:0', "max:{$maxDisc}"],
            'counterPaxFeeDiscountPct' => ['nullable', 'numeric', 'min:0', "max:{$maxDisc}"],
            'counterCargoFeeDiscountPct' => ['nullable', 'numeric', 'min:0', "max:{$maxDisc}"],
            'counterDurationDays' => ['required', 'integer', 'min:'.($g['contract_min_game_days'] ?? 15), 'max:'.($g['contract_max_game_days'] ?? 180)],
            'counterNotes' => ['nullable', 'string', 'max:300'],
        ]);

        if (! $this->counterPassengerRights && ! $this->counterCargoRights) {
            $this->notifyError('حداقل یکی از مجوزهای مسافری یا باری باید فعال باشد.', showInModal: true);

            return;
        }

        try {
            $c = RouteContract::findOrFail($this->counterContractId);
            $updated = $service->counterOffer(
                actor: $this->airline->fresh(),
                contract: $c,
                contractPrice: (int) $validated['counterPrice'],
                landingFeePerTon: (int) $validated['counterLandingFee'],
                revenueSharePct: 0.0,
                isExclusive: $this->counterExclusive,
                isReciprocal: $this->counterReciprocal,
                durationGameDays: (int) $validated['counterDurationDays'],
                notes: trim($this->counterNotes) ?: null,
                passengerRights: $this->counterPassengerRights,
                cargoRights: $this->counterCargoRights,
                allocatedSlots: (int) $validated['counterAllocatedSlots'],
                paxFeeDiscountPct: (float) ($validated['counterPaxFeeDiscountPct'] ?? 0),
                cargoFeeDiscountPct: (float) ($validated['counterCargoFeeDiscountPct'] ?? 0),
                landingFeeDiscountPct: (float) ($validated['counterLandingFeeDiscountPct'] ?? 0),
            );
            $this->closeCounter();
            try {
                event(new ContractUpdated($updated));
            } catch (\Throwable) {
            }
            $this->notifySuccess("پیشنهاد متقابل (دور {$updated->negotiation_round}) ارسال شد.");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage(), showInModal: true);
        }
    }

    public function acceptContract(int $contractId, ContractNegotiationService $service): void
    {
        try {
            $c = RouteContract::findOrFail($contractId);
            $accepted = $service->accept($this->airline->fresh(), $c);
            try {
                event(new ContractUpdated($accepted));
            } catch (\Throwable) {
            }
            $this->notifySuccess("قرارداد مسیر {$accepted->code} امضا و فعال شد!");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function rejectContract(int $contractId, ContractNegotiationService $service): void
    {
        try {
            $c = RouteContract::findOrFail($contractId);
            $service->reject($this->airline->fresh(), $c);
            $this->notifySuccess('پیشنهاد قرارداد رد شد.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function breach(int $contractId, ContractNegotiationService $service): void
    {
        try {
            $c = RouteContract::findOrFail($contractId);
            $service->breachContract($this->airline->fresh(), $c);
            $this->notifySuccess('قرارداد یک‌طرفه لغو شد و جریمه قانونی اعمال گردید.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function createAlliance(DiplomacyService $diplomacy): void
    {
        $validated = $this->validate([
            'allianceName' => ['required', 'string', 'min:3', 'max:60'],
            'allianceTag' => ['required', 'string', 'min:2', 'max:6'],
        ]);

        try {
            $diplomacy->createAlliance($this->airline->fresh(), trim($validated['allianceName']), trim($validated['allianceTag']), (float) $this->allianceDiscount);
            $this->allianceName = '';
            $this->allianceTag = '';
            $this->notifySuccess('اتحاد جدید با موفقیت تأسیس شد!');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function inviteAirline(DiplomacyService $diplomacy): void
    {
        if (! $this->airline->alliance_id) {
            $this->notifyError('شما عضو هیچ اتحادی نیستید.');

            return;
        }
        if (! $this->inviteAirlineId) {
            $msg = 'لطفاً ابتدا یک ایرلاین رقیب برای دعوت به اتحاد انتخاب کنید.';
            $this->addError('inviteAirlineId', $msg);
            $this->notifyError($msg);

            return;
        }

        try {
            $alliance = Alliance::findOrFail($this->airline->alliance_id);
            $target = Airline::findOrFail((int) $this->inviteAirlineId);
            $diplomacy->inviteToAlliance($this->airline->fresh(), $alliance, $target);
            $this->inviteAirlineId = null;
            $this->notifySuccess("دعوتنامه عضویت در اتحاد برای {$target->name} ارسال شد.");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function acceptInvite(int $allianceId, DiplomacyService $diplomacy): void
    {
        try {
            $alliance = Alliance::findOrFail($allianceId);
            $diplomacy->acceptAllianceInvite($this->airline->fresh(), $alliance);
            $this->notifySuccess("شما عضو اتحاد {$alliance->name} شدید!");
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function leaveAlliance(DiplomacyService $diplomacy): void
    {
        try {
            $diplomacy->leaveAlliance($this->airline->fresh());
            $this->notifySuccess('از اتحاد خارج شدید.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function imposeSanction(DiplomacyService $diplomacy): void
    {
        if (! $this->sanctionAirlineId) {
            $msg = 'لطفاً ابتدا ایرلاین هدف برای اعمال تحریم هوایی را انتخاب کنید.';
            $this->addError('sanctionAirlineId', $msg);
            $this->notifyError($msg);

            return;
        }

        try {
            $target = Airline::findOrFail((int) $this->sanctionAirlineId);
            $sanction = $diplomacy->imposeSanction($this->airline->fresh(), $target, trim($this->sanctionReason));
            $this->sanctionReason = '';
            $this->sanctionAirlineId = null;
            $this->notifySuccess("تحریم هوایی علیه {$target->name} با هزینه پویا $".number_format($sanction->penalty_paid).' اعمال شد.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function liftSanction(int $sanctionId, DiplomacyService $diplomacy): void
    {
        try {
            $sanction = Sanction::findOrFail($sanctionId);
            $lifted = $diplomacy->liftSanction($this->airline->fresh(), $sanction);
            $this->notifySuccess('تحریم با پرداخت $'.number_format($lifted->lift_fee_paid).' لغو شد و ۵ امتیاز دیپلماسی احیا گردید.');
        } catch (\Throwable $e) {
            $this->notifyError($e->getMessage());
        }
    }

    public function render(GeoCalculator $geo, DiplomacyService $diplomacy): View
    {
        $this->airline->refresh();
        $home = $this->airline->homeAirport()->with('airport')->first();

        $otherAirports = $this->match->matchAirports()
            ->with(['airport', 'ownerAirline'])
            ->where('id', '!=', $home?->id)
            ->get()
            ->map(function (MatchAirport $ma) use ($home, $geo) {
                $ma->distance_from_home = $home ? $geo->distanceKm($home->airport, $ma->airport) : 0;

                return $ma;
            })
            ->sortBy('distance_from_home');

        $selectedDestAirport = $this->targetAirportId
            ? $otherAirports->firstWhere('id', (int) $this->targetAirportId)
            : null;

        $contracts = $this->match->routeContracts()
            ->with(['proposerAirline', 'targetAirline', 'originAirport.airport', 'destinationAirport.airport'])
            ->where(fn ($q) => $q->where('proposer_airline_id', $this->airline->id)->orWhere('target_airline_id', $this->airline->id))
            ->latest()
            ->get();

        $myAlliance = $this->airline->alliance_id
            ? Alliance::with(['members.airline', 'leader'])->find($this->airline->alliance_id)
            : null;

        $pendingInvites = AllianceMember::with('alliance.leader')
            ->where('airline_id', $this->airline->id)
            ->where('status', 'invited')
            ->get();

        $rivals = $this->match->airlines()->where('id', '!=', $this->airline->id)->get();

        $activeSanctions = Sanction::with(['imposer', 'target'])
            ->where('game_match_id', $this->match->id)
            ->where('is_active', true)
            ->where('ends_at', '>', now())
            ->latest()
            ->get();

        $sanctionQuote = null;
        if ($this->sanctionAirlineId) {
            $target = $rivals->firstWhere('id', (int) $this->sanctionAirlineId);
            if ($target) {
                $sanctionQuote = $diplomacy->quoteImposeSanction($this->airline, $target);
            }
        }

        $liftQuotes = [];
        foreach ($activeSanctions as $s) {
            if ($s->imposer_airline_id === $this->airline->id) {
                $liftQuotes[$s->id] = $diplomacy->quoteLiftSanction($this->airline, $s);
            }
        }

        return view('livewire.match.contracts-and-diplomacy', [
            'home' => $home,
            'otherAirports' => $otherAirports,
            'selectedDestAirport' => $selectedDestAirport,
            'contracts' => $contracts,
            'myAlliance' => $myAlliance,
            'pendingInvites' => $pendingInvites,
            'rivals' => $rivals,
            'activeSanctions' => $activeSanctions,
            'sanctionQuote' => $sanctionQuote,
            'liftQuotes' => $liftQuotes,
            'guardrails' => config('game.guardrails'),
            'allianceCreationCost' => (int) config('game.diplomacy.alliance_creation_cost', 2_500_000),
            'breachPenaltyMin' => (int) config('game.diplomacy.breach_penalty_min', 750_000),
        ])->layoutData([
            'match' => $this->match,
            'title' => "قراردادهای حقوق ترافیکی و دیپلماسی — {$this->match->name}",
        ]);
    }
}
