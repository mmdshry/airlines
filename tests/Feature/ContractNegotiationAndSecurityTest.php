<?php

use App\Enums\MatchTypeEnum;
use App\Enums\RouteContractStatusEnum;
use App\Models\Airport;
use App\Models\User;
use App\Services\ContractNegotiationService;
use App\Services\DiplomacyService;
use App\Services\MatchLifecycleService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;

beforeEach(function () {
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);
});

test('bilateral counter-offer flow works, prevents self-approval, and enforces anti-collusion guardrails', function () {
    $lifecycle = app(MatchLifecycleService::class);
    $contracts = app(ContractNegotiationService::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();
    $fra = Airport::where('iata_code', 'FRA')->firstOrFail();

    $match = $lifecycle->createMatch($u1, 'مذاکره', MatchTypeEnum::PRIVATE, 4, 14);
    $a1 = $lifecycle->joinMatch($match, $u1, $ika->id);
    $a2 = $lifecycle->joinMatch($match, $u2, $dxb->id);
    $match = $lifecycle->startMatch($match);

    $dxbAp = $match->matchAirports()->where('airport_id', $dxb->id)->firstOrFail();
    $fraAp = $match->matchAirports()->where('airport_id', $fra->id)->firstOrFail();

    // Anti-collusion rejects absurd contract price > $5M
    expect(fn () => $contracts->proposeContract($a1, $dxbAp, 9_000_000, 15, 0.0))
        ->toThrow(RuntimeException::class);

    // Valid proposal from A1 -> A2 (revenue share is always forced to 0.0% in real-world aviation model)
    $c = $contracts->proposeContract($a1, $dxbAp, 300_000, 14, 12.0, true, true, 60);
    expect($c->status)->toBe(RouteContractStatusEnum::PENDING)
        ->and((float) $c->revenue_share_pct)->toBe(0.0);

    // Security: proposer CANNOT self-approve!
    expect(fn () => $contracts->accept($a1, $c))->toThrow(RuntimeException::class);

    // Target submits Counter-Offer
    $c = $contracts->counterOffer($a2, $c, 450_000, 18, 0.0, true, true, 60, 'نرخ منصفانه‌تر');
    expect($c->status)->toBe(RouteContractStatusEnum::COUNTERED)
        ->and($c->negotiation_round)->toBe(2)
        ->and((float) $c->revenue_share_pct)->toBe(0.0);

    // Target cannot self-accept its own counter-offer!
    expect(fn () => $contracts->accept($a2, $c))->toThrow(RuntimeException::class);

    // Proposer accepts Counter-Offer -> money transfers atomically ($50M start) and slots increment
    $startingCash = (int) config('game.starting_cash', 50_000_000);
    $c = $contracts->accept($a1, $c);
    expect($c->status)->toBe(RouteContractStatusEnum::ACTIVE)
        ->and($a1->fresh()->balanceInt)->toBe($startingCash - 450_000)
        ->and($a2->fresh()->balanceInt)->toBe($startingCash + 450_000)
        ->and($dxbAp->fresh()->used_slots)->toBe(1);

    // Neutral government airport auto-approves immediately
    $neutralContract = $contracts->proposeContract($a1->fresh(), $fraAp, 0, 12, 12.0);
    expect($neutralContract->status)->toBe(RouteContractStatusEnum::ACTIVE);

    // Unilateral breach deducts penalty & lowers diplomatic score
    $contracts->breachContract($a1->fresh(), $c);
    expect($c->fresh()->status)->toBe(RouteContractStatusEnum::BREACHED)
        ->and($a1->fresh()->diplomatic_score)->toBeLessThan(80.0);
});

test('alliances enable codeshare and sanctions suspend active contracts with diplomatic cost', function () {
    $lifecycle = app(MatchLifecycleService::class);
    $contracts = app(ContractNegotiationService::class);
    $diplomacy = app(DiplomacyService::class);

    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $match = $lifecycle->createMatch($u1, 'دیپلماسی', MatchTypeEnum::PRIVATE, 4, 14);
    $a1 = $lifecycle->joinMatch($match, $u1, $ika->id);
    $a2 = $lifecycle->joinMatch($match, $u2, $dxb->id);
    $match = $lifecycle->startMatch($match);

    $dxbAp = $match->matchAirports()->where('airport_id', $dxb->id)->firstOrFail();
    $c = $contracts->proposeContract($a1, $dxbAp, 100_000, 12, 10.0);
    $c = $contracts->accept($a2, $c);

    // Impose sanction -> contract becomes SANCTIONED
    $diplomacy->imposeSanction($a1->fresh(), $a2->fresh(), 'جنگ اقتصادی');
    expect($c->fresh()->status)->toBe(RouteContractStatusEnum::SANCTIONED)
        ->and($a1->fresh()->diplomatic_score)->toBe(65.0);

    // Create Alliance & invite
    $alliance = $diplomacy->createAlliance($a1->fresh(), 'اتحاد آسمان', 'SKY', 25.0);
    $diplomacy->inviteToAlliance($a1->fresh(), $alliance, $a2->fresh());
    $diplomacy->acceptAllianceInvite($a2->fresh(), $alliance);

    expect($a1->fresh()->alliance_id)->toBe($alliance->id)
        ->and($a2->fresh()->alliance_id)->toBe($alliance->id);
});
