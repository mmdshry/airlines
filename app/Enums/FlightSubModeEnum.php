<?php

namespace App\Enums;

enum FlightSubModeEnum: string
{
    case REGULAR = 'regular';
    case VIP = 'vip';
    case CARGO = 'cargo';

    public function labelFa(): string
    {
        return match ($this) {
            self::REGULAR => 'مسافری منظم',
            self::VIP => 'اختصاصی VIP',
            self::CARGO => 'باری (Cargo)',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::REGULAR => 'badge-info',
            self::VIP => 'badge-secondary',
            self::CARGO => 'badge-warning',
        };
    }

    public function flightMode(): FlightModeEnum
    {
        return $this === self::CARGO ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER;
    }
}
