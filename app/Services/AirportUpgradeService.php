<?php

namespace App\Services;

use App\Models\Airline;
use App\Models\MatchAirport;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AirportUpgradeService
{
    public const MODULES = [
        'runway_atc' => 'runway_level',
        'passenger_terminal' => 'passenger_terminal_level',
        'cargo_terminal' => 'cargo_terminal_level',
        'mro_hangar' => 'mro_level',
    ];

    public const LEGACY_MODULE_ALIASES = [
        'runway' => 'runway_atc',
        'transit_hub' => 'mro_hangar',
    ];

    public const MODULE_LABELS_FA = [
        'runway_atc' => 'باند موازی و سیستم ناوبری ILS/ATC',
        'passenger_terminal' => 'ترمینال مسافری و لانژ VIP',
        'cargo_terminal' => 'پایانه بار و زنجیره سرد',
        'mro_hangar' => 'آشیانه MRO و مرکز تبدیل P2F',
    ];

    public function __construct(
        private readonly FinanceLedgerService $finance,
    ) {}

    public function normalizeModuleKey(string $module): string
    {
        return self::LEGACY_MODULE_ALIASES[$module] ?? $module;
    }

    public function upgradeModule(Airline $airline, MatchAirport $airport, string $module): MatchAirport
    {
        if ($airport->owner_airline_id !== $airline->id) {
            throw new RuntimeException('شما مالک این فرودگاه نیستید.');
        }

        $canonicalModule = $this->normalizeModuleKey($module);
        if (! isset(self::MODULES[$canonicalModule])) {
            throw new RuntimeException('ماژول انتخابی نامعتبر است.');
        }

        $column = self::MODULES[$canonicalModule];
        $currentLevel = $canonicalModule === 'mro_hangar'
            ? $airport->effectiveMroLevel()
            : (int) $airport->{$column};
        $nextLevel = $currentLevel + 1;

        $moduleTable = config("game.airport_modules.{$canonicalModule}");
        if (! isset($moduleTable[$nextLevel])) {
            throw new RuntimeException('این بخش به حداکثر سطح ممکن (سطح ۴) رسیده است.');
        }

        $cost = (int) $moduleTable[$nextLevel]['cost'];

        return DB::transaction(function () use ($airline, $airport, $canonicalModule, $column, $nextLevel, $cost, $moduleTable): MatchAirport {
            $labelFa = self::MODULE_LABELS_FA[$canonicalModule] ?? $canonicalModule;
            $this->finance->chargeStrict(
                $airline,
                $cost,
                'airport_upgrade',
                "ارتقای بخش {$labelFa} فرودگاه به سطح {$nextLevel}",
                ['match_airport_id' => $airport->id, 'module' => $canonicalModule, 'level' => $nextLevel]
            );

            $updates = [
                $column => $nextLevel,
                'total_upgrade_invested' => $airport->total_upgrade_invested + $cost,
            ];

            if ($canonicalModule === 'runway_atc') {
                $levelCfg = $moduleTable[$nextLevel];
                $updates['ils_level'] = $nextLevel;
                $updates['max_slots'] = (int) ($levelCfg['max_slots'] ?? $airport->max_slots);
                $updates['pax_slots'] = (int) ($levelCfg['pax_slots'] ?? $airport->pax_slots);
                $updates['cargo_slots'] = (int) ($levelCfg['cargo_slots'] ?? $airport->cargo_slots);
            } elseif ($canonicalModule === 'mro_hangar') {
                // Keep legacy column synchronized for any legacy queries/analytics
                $updates['transit_hub_level'] = $nextLevel;
            }

            $airport->update($updates);
            $this->finance->recalculateMatchLeaderboard($airline->gameMatch);

            return $airport->fresh();
        });
    }

    /**
     * Updates real-world airport tariffs (zero revenue share!).
     * Accepts canonical array form:
     *   updateTariffs($airline, $airport, ['landing_fee_per_ton' => 14, 'pax_terminal_fee' => 28, 'cargo_handling_fee' => 95, 'transit_fee_per_pax' => 28])
     * Also keeps backward-compatible positional signature for legacy Livewire callers until Wave 3 UI upgrade.
     */
    public function updateTariffs(
        Airline $airline,
        MatchAirport $airport,
        array|int $tariffs,
        ?float $legacyRevenueSharePct = null,
        ?int $legacyTransitFeePerPax = null,
    ): MatchAirport {
        if ($airport->owner_airline_id !== $airline->id) {
            throw new RuntimeException('شما مالک این فرودگاه نیستید.');
        }

        $g = config('game.guardrails');

        if (is_array($tariffs)) {
            $landingFeePerTon = array_key_exists('landing_fee_per_ton', $tariffs)
                ? (int) $tariffs['landing_fee_per_ton']
                : (int) $airport->default_landing_fee_per_ton;
            $paxTerminalFee = array_key_exists('pax_terminal_fee', $tariffs)
                ? (int) $tariffs['pax_terminal_fee']
                : (int) ($airport->pax_terminal_fee ?: config('game.airport_fees.pax_terminal_fee_per_pax.default', 28));
            $cargoHandlingFee = array_key_exists('cargo_handling_fee', $tariffs)
                ? (int) $tariffs['cargo_handling_fee']
                : (int) ($airport->cargo_handling_fee ?: config('game.airport_fees.cargo_handling_fee_per_ton.default', 95));
            $transitFeePerPax = array_key_exists('transit_fee_per_pax', $tariffs)
                ? (int) $tariffs['transit_fee_per_pax']
                : (int) $airport->default_transit_fee_per_pax;
        } else {
            $landingFeePerTon = $tariffs;
            $paxTerminalFee = (int) ($airport->pax_terminal_fee ?: config('game.airport_fees.pax_terminal_fee_per_pax.default', 28));
            $cargoHandlingFee = (int) ($airport->cargo_handling_fee ?: config('game.airport_fees.cargo_handling_fee_per_ton.default', 95));
            $transitFeePerPax = $legacyTransitFeePerPax ?? (int) $airport->default_transit_fee_per_pax;
        }

        $landingFeePerTon = max((int) ($g['landing_fee_min_per_ton'] ?? 8), min((int) ($g['landing_fee_max_per_ton'] ?? 32), $landingFeePerTon));
        $paxTerminalFee = max((int) ($g['pax_terminal_fee_min'] ?? 12), min((int) ($g['pax_terminal_fee_max'] ?? 65), $paxTerminalFee));
        $cargoHandlingFee = max((int) ($g['cargo_handling_fee_min'] ?? 50), min((int) ($g['cargo_handling_fee_max'] ?? 190), $cargoHandlingFee));
        $transitFeePerPax = max((int) ($g['transit_fee_min_per_pax'] ?? 12), min((int) ($g['transit_fee_max_per_pax'] ?? 65), $transitFeePerPax));

        $airport->update([
            'default_landing_fee_per_ton' => $landingFeePerTon,
            'pax_terminal_fee' => $paxTerminalFee,
            'cargo_handling_fee' => $cargoHandlingFee,
            'default_revenue_share_pct' => 0.0, // Real-world aviation model: zero revenue share
            'default_transit_fee_per_pax' => $transitFeePerPax,
        ]);

        return $airport->fresh();
    }
}
