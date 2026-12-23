<?php

namespace App\Enums;

enum FreightOrderTypeEnum: string
{
    case EXPRESS_CARGO = 'express_cargo';
    case BULK_CARGO = 'bulk_cargo';
    case VIP_CHARTER = 'vip_charter';

    public function labelFa(): string
    {
        return match ($this) {
            self::EXPRESS_CARGO => 'بار فوری / زنجیره سرد',
            self::BULK_CARGO => 'بار سنگین تناژی',
            self::VIP_CHARTER => 'پرواز چارتری اختصاصی VIP',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::EXPRESS_CARGO => 'badge-warning',
            self::BULK_CARGO => 'badge-accent',
            self::VIP_CHARTER => 'badge-secondary',
        };
    }

    public function isCargo(): bool
    {
        return in_array($this, [self::EXPRESS_CARGO, self::BULK_CARGO], true);
    }

    public function isVipPassenger(): bool
    {
        return $this === self::VIP_CHARTER;
    }

    public function flightMode(): FlightModeEnum
    {
        return $this->isCargo() ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER;
    }

    public function subMode(): FlightSubModeEnum
    {
        return $this->isCargo() ? FlightSubModeEnum::CARGO : FlightSubModeEnum::VIP;
    }
}
