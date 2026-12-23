<?php

namespace App\Enums;

enum FlightModeEnum: string
{
    case PASSENGER = 'passenger';
    case CARGO = 'cargo';

    public function labelFa(): string
    {
        return match ($this) {
            self::PASSENGER => 'مسافری / VIP',
            self::CARGO => 'باری اختصاصی (Cargo)',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::PASSENGER => 'badge-info',
            self::CARGO => 'badge-warning',
        };
    }

    public function isPassenger(): bool
    {
        return $this === self::PASSENGER;
    }

    public function isCargo(): bool
    {
        return $this === self::CARGO;
    }
}
