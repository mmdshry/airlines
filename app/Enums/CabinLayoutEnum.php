<?php

namespace App\Enums;

enum CabinLayoutEnum: string
{
    case LCC = 'lcc';
    case BALANCED = 'balanced';
    case LUXURY = 'luxury';
    case ALL_VIP = 'all_vip';
    case VIP_PRIVATE = 'vip_private';
    case CARGO_ONLY = 'cargo_only';

    public function labelFa(): string
    {
        return match ($this) {
            self::LCC => 'تمام‌اکونومی (LCC)',
            self::BALANCED => 'متعادل (Standard)',
            self::LUXURY => 'لوکس و بیزنس (Premium)',
            self::ALL_VIP => 'تمام VIP تجاری (All-VIP)',
            self::VIP_PRIVATE => 'کابین اختصاصی جت شخصی',
            self::CARGO_ONLY => 'فضای باری کامل (Cargo Only)',
        };
    }

    public function flightMode(): FlightModeEnum
    {
        return $this === self::CARGO_ONLY ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER;
    }

    public function subMode(): FlightSubModeEnum
    {
        return match ($this) {
            self::CARGO_ONLY => FlightSubModeEnum::CARGO,
            self::ALL_VIP, self::VIP_PRIVATE => FlightSubModeEnum::VIP,
            default => FlightSubModeEnum::REGULAR,
        };
    }

    public function isVipOnly(): bool
    {
        return in_array($this, [self::ALL_VIP, self::VIP_PRIVATE], true);
    }

    public function isCommercialConfigurable(): bool
    {
        return in_array($this, [self::LCC, self::BALANCED, self::LUXURY, self::ALL_VIP], true);
    }
}
