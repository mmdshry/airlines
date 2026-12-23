<?php

namespace App\Enums;

enum AiDifficultyEnum: string
{
    case AMATEUR = 'amateur';
    case PROFESSIONAL = 'professional';
    case ELITE = 'elite';
    case GRANDMASTER = 'grandmaster';

    public function labelFa(): string
    {
        return match ($this) {
            self::AMATEUR => 'مبتدی',
            self::PROFESSIONAL => 'حرفه‌ای',
            self::ELITE => 'نخبه',
            self::GRANDMASTER => 'استاد بزرگ',
        };
    }

    public function descriptionFa(): string
    {
        return match ($this) {
            self::AMATEUR => 'تصمیم‌گیری کندتر با اشتباهات انسانی در قیمت‌گذاری، مذاکره ساده و توسعه آهسته ناوگان.',
            self::PROFESSIONAL => 'رقابت متعادل مثل بازیکن واقعی؛ قراردادهای منطقی، سرویس منظم و قیمت‌گذاری استاندارد.',
            self::ELITE => 'پایش قیمت رقبا، شکار فعال تابلوی بار و VIP، پیشنهادهای متقابل هوشمند و آربیتراژ سوخت.',
            self::GRANDMASTER => 'استراتژی شطرنجی تمام‌عیار؛ جنگ قیمتی دقیق، ساخت هاب ترانزیت، اتحادهای تاکتیکی و واکنش قاطع به تحریم.',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::AMATEUR => 'badge-ghost',
            self::PROFESSIONAL => 'badge-info',
            self::ELITE => 'badge-warning text-slate-950',
            self::GRANDMASTER => 'badge-error',
        };
    }

    /** @return array{0: int, 1: int} */
    public function eloRange(): array
    {
        return match ($this) {
            self::AMATEUR => [860, 990],
            self::PROFESSIONAL => [1020, 1180],
            self::ELITE => [1210, 1390],
            self::GRANDMASTER => [1440, 1680],
        };
    }

    /** Human-like thinking delay (seconds at 1x) before responding to contracts. @return array{0: int, 1: int} */
    public function contractDelaySeconds(): array
    {
        return match ($this) {
            self::AMATEUR => [25, 65],
            self::PROFESSIONAL => [18, 45],
            self::ELITE => [12, 32],
            self::GRANDMASTER => [10, 26],
        };
    }

    /** Human-like cadence (seconds at 1x) between strategic AI action bursts. @return array{0: int, 1: int} */
    public function decisionCadenceSeconds(): array
    {
        return match ($this) {
            self::AMATEUR => [55, 95],
            self::PROFESSIONAL => [35, 65],
            self::ELITE => [22, 42],
            self::GRANDMASTER => [15, 30],
        };
    }

    /** Max autonomous actions executed in a single burst so AI never feels robotic. */
    public function maxActionsPerCycle(): int
    {
        return match ($this) {
            self::AMATEUR => 1,
            self::PROFESSIONAL => 2,
            self::ELITE => 3,
            self::GRANDMASTER => 4,
        };
    }

    /** Pricing inaccuracy (human imperfection) around optimal price. */
    public function pricingNoisePct(): float
    {
        return match ($this) {
            self::AMATEUR => 0.14,
            self::PROFESSIONAL => 0.06,
            self::ELITE => 0.025,
            self::GRANDMASTER => 0.01,
        };
    }

    public function canDynamicReprice(): bool
    {
        return in_array($this, [self::PROFESSIONAL, self::ELITE, self::GRANDMASTER], true);
    }

    public function canUseAggressiveRepricing(): bool
    {
        return in_array($this, [self::ELITE, self::GRANDMASTER], true);
    }

    public function canUseTacticalSanctions(): bool
    {
        return in_array($this, [self::ELITE, self::GRANDMASTER], true);
    }

    public function canOptimizeTariffs(): bool
    {
        return in_array($this, [self::PROFESSIONAL, self::ELITE, self::GRANDMASTER], true);
    }

    public function canReassignLosingRoutes(): bool
    {
        return in_array($this, [self::PROFESSIONAL, self::ELITE, self::GRANDMASTER], true);
    }

    public function canUseP2fConversion(): bool
    {
        return in_array($this, [self::ELITE, self::GRANDMASTER], true);
    }

    /** Proactive aircraft maintenance health threshold (%). */
    public function maintenanceThreshold(): float
    {
        return match ($this) {
            self::AMATEUR => 58.0,
            self::PROFESSIONAL => 70.0,
            self::ELITE => 74.0,
            self::GRANDMASTER => 78.0,
        };
    }

    /** Real-world cash liquidity safety buffer before voluntary fleet capex (USD). */
    public function fleetSafetyReserveUsd(): int
    {
        return match ($this) {
            self::AMATEUR => 12_000_000,
            self::PROFESSIONAL => 9_000_000,
            self::ELITE => 7_000_000,
            self::GRANDMASTER => 5_000_000,
        };
    }

    /** Real-world cash liquidity safety buffer before non-urgent airport capex (USD). */
    public function airportSafetyReserveUsd(): int
    {
        return match ($this) {
            self::AMATEUR => 14_000_000,
            self::PROFESSIONAL => 10_000_000,
            self::ELITE => 7_500_000,
            self::GRANDMASTER => 5_500_000,
        };
    }

    /** Negotiation firmness factor (0..1). */
    public function negotiationToughness(): float
    {
        return match ($this) {
            self::AMATEUR => 0.30,
            self::PROFESSIONAL => 0.55,
            self::ELITE => 0.78,
            self::GRANDMASTER => 0.92,
        };
    }

    /** Willingness of an AI Tower to weigh ruthless denial vs ICAO diplomatic penalty on sanctioned rivals. */
    public function towerRuthlessness(): float
    {
        return match ($this) {
            self::AMATEUR => 0.0,
            self::PROFESSIONAL => 0.05,
            self::ELITE => 0.15,
            self::GRANDMASTER => 0.35,
        };
    }
}
