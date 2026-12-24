<?php

namespace App\Enums;

use App\Models\Airplane;

enum AiPersonaEnum: string
{
    case LCC_SHARK = 'lcc_shark';
    case LUXURY_FLAGSHIP = 'luxury_flagship';
    case CARGO_BARON = 'cargo_baron';
    case HUB_MASTER = 'hub_master';
    case SHREWD_DIPLOMAT = 'shrewd_diplomat';

    public function labelFa(): string
    {
        return match ($this) {
            self::LCC_SHARK => 'کوسه ارزان‌قیمت',
            self::LUXURY_FLAGSHIP => 'برند لوکس VIP',
            self::CARGO_BARON => 'سلطان بار',
            self::HUB_MASTER => 'استاد هاب و ترانزیت',
            self::SHREWD_DIPLOMAT => 'دیپلمات تاجر',
        };
    }

    public function shortTagFa(): string
    {
        return match ($this) {
            self::LCC_SHARK => 'LCC',
            self::LUXURY_FLAGSHIP => 'VIP',
            self::CARGO_BARON => 'Cargo',
            self::HUB_MASTER => 'Hub',
            self::SHREWD_DIPLOMAT => 'دیپلمات',
        };
    }

    public function preferredFlightMode(): FlightModeEnum
    {
        return $this === self::CARGO_BARON
            ? FlightModeEnum::CARGO
            : FlightModeEnum::PASSENGER;
    }

    public function isPureCargo(): bool
    {
        return $this === self::CARGO_BARON;
    }

    public function prefersVipCharters(): bool
    {
        return $this === self::LUXURY_FLAGSHIP;
    }

    public function wantsPassengerRights(): bool
    {
        return $this !== self::CARGO_BARON;
    }

    public function wantsCargoRights(bool $operatesCargoFleet = false): bool
    {
        if ($this === self::CARGO_BARON) {
            return true;
        }

        return $operatesCargoFleet && in_array($this, [self::HUB_MASTER, self::SHREWD_DIPLOMAT], true);
    }

    public function preferredCabinLayout(): CabinLayoutEnum
    {
        return match ($this) {
            self::LCC_SHARK => CabinLayoutEnum::LCC,
            self::LUXURY_FLAGSHIP => CabinLayoutEnum::LUXURY,
            self::CARGO_BARON => CabinLayoutEnum::CARGO_ONLY,
            default => CabinLayoutEnum::BALANCED,
        };
    }

    /**
     * Resolves a mode-safe cabin layout for a specific aircraft model under this persona.
     */
    public function cabinLayoutForAirplane(Airplane $model, bool $preferAllVip = false): CabinLayoutEnum
    {
        if ($model->isCargoOnly()) {
            return CabinLayoutEnum::CARGO_ONLY;
        }

        if ($model->isPrivateJet()) {
            return CabinLayoutEnum::VIP_PRIVATE;
        }

        if ($this === self::LUXURY_FLAGSHIP && $preferAllVip && $model->category->supportsCabinConfig()) {
            return CabinLayoutEnum::ALL_VIP;
        }

        $preferred = $this->preferredCabinLayout();
        if (! $preferred->isCommercialConfigurable()) {
            return CabinLayoutEnum::BALANCED;
        }

        return $preferred;
    }

    /**
     * Preferred aircraft categories in strict role-aligned priority order.
     * CARGO_BARON is strictly pure CARGO only — never acquires passenger widebodies.
     *
     * @return array<int, string>
     */
    public function preferredCategories(): array
    {
        return match ($this) {
            self::LCC_SHARK => ['narrowbody', 'regional'],
            self::LUXURY_FLAGSHIP => ['widebody', 'private', 'supersonic', 'narrowbody'],
            self::CARGO_BARON => ['cargo'],
            self::HUB_MASTER => ['widebody', 'narrowbody', 'regional'],
            self::SHREWD_DIPLOMAT => ['narrowbody', 'widebody', 'regional'],
        };
    }

    /**
     * Real-world 4-module airport upgrade priority order (matches config/game.php airport_modules).
     * When CARGO_BARON owns a P2F-convertible passenger aircraft and MRO < L2, prioritizes mro_hangar
     * ahead of L3+ terminal/runway upgrades so P2F conversion actually unlocks and executes!
     *
     * @return array<int, string>
     */
    public function airportUpgradeOrder(bool $prioritizeP2fMro = false): array
    {
        return match ($this) {
            self::LCC_SHARK => ['runway_atc', 'passenger_terminal', 'mro_hangar', 'cargo_terminal'],
            self::LUXURY_FLAGSHIP => ['passenger_terminal', 'runway_atc', 'mro_hangar', 'cargo_terminal'],
            self::CARGO_BARON => $prioritizeP2fMro
                ? ['mro_hangar', 'cargo_terminal', 'runway_atc', 'passenger_terminal']
                : ['cargo_terminal', 'mro_hangar', 'runway_atc', 'passenger_terminal'],
            self::HUB_MASTER => ['runway_atc', 'passenger_terminal', 'cargo_terminal', 'mro_hangar'],
            self::SHREWD_DIPLOMAT => ['runway_atc', 'mro_hangar', 'passenger_terminal', 'cargo_terminal'],
        };
    }

    /**
     * Target multiplier relative to market reference prices.
     *
     * @return array{eco: float, biz: float, vip: float, gen_cargo: float, exp_cargo: float}
     */
    public function basePricingMultipliers(): array
    {
        return match ($this) {
            self::LCC_SHARK => ['eco' => 0.87, 'biz' => 0.92, 'vip' => 0.95, 'gen_cargo' => 0.96, 'exp_cargo' => 0.98],
            self::LUXURY_FLAGSHIP => ['eco' => 1.06, 'biz' => 1.13, 'vip' => 1.20, 'gen_cargo' => 1.02, 'exp_cargo' => 1.08],
            self::CARGO_BARON => ['eco' => 1.00, 'biz' => 1.02, 'vip' => 1.05, 'gen_cargo' => 0.89, 'exp_cargo' => 0.92],
            self::HUB_MASTER => ['eco' => 0.94, 'biz' => 0.98, 'vip' => 1.02, 'gen_cargo' => 0.94, 'exp_cargo' => 0.97],
            self::SHREWD_DIPLOMAT => ['eco' => 0.96, 'biz' => 1.02, 'vip' => 1.06, 'gen_cargo' => 0.95, 'exp_cargo' => 1.00],
        };
    }

    /**
     * Baseline hub airport tariffs tailored to this persona's competitive strategy (zero revenue share).
     *
     * @return array{landing_fee_per_ton: int, pax_terminal_fee: int, cargo_handling_fee: int, transit_fee_per_pax: int}
     */
    public function preferredHubTariffs(): array
    {
        return match ($this) {
            self::LCC_SHARK => [
                'landing_fee_per_ton' => 12,
                'pax_terminal_fee' => 22,
                'cargo_handling_fee' => 100,
                'transit_fee_per_pax' => 24,
            ],
            self::LUXURY_FLAGSHIP => [
                'landing_fee_per_ton' => 18,
                'pax_terminal_fee' => 38,
                'cargo_handling_fee' => 110,
                'transit_fee_per_pax' => 34,
            ],
            self::CARGO_BARON => [
                'landing_fee_per_ton' => 13,
                'pax_terminal_fee' => 32,
                'cargo_handling_fee' => 78,
                'transit_fee_per_pax' => 30,
            ],
            self::HUB_MASTER => [
                'landing_fee_per_ton' => 11,
                'pax_terminal_fee' => 24,
                'cargo_handling_fee' => 84,
                'transit_fee_per_pax' => 18,
            ],
            self::SHREWD_DIPLOMAT => [
                'landing_fee_per_ton' => 15,
                'pax_terminal_fee' => 29,
                'cargo_handling_fee' => 94,
                'transit_fee_per_pax' => 26,
            ],
        };
    }
}
