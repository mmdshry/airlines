<?php

namespace App\Enums;

enum FlightTypeEnum: string
{
    // Canonical Strict 2-Mode Cases
    case SCHEDULED_PASSENGER = 'scheduled_passenger';
    case SCHEDULED_VIP = 'scheduled_vip';
    case SCHEDULED_CARGO = 'scheduled_cargo';
    case CHARTER_VIP = 'charter_vip';
    case CHARTER_CARGO = 'charter_cargo';
    case FERRY = 'ferry';

    // Legacy transition aliases (kept for safe Wave 1 -> Wave 2 migration)
    case SCHEDULED = 'scheduled';
    case CHARTER_FREIGHT = 'charter_freight';

    public function labelFa(): string
    {
        return match ($this) {
            self::SCHEDULED_PASSENGER, self::SCHEDULED => 'پرواز منظم مسافری',
            self::SCHEDULED_VIP => 'پرواز منظم VIP',
            self::SCHEDULED_CARGO => 'پرواز منظم باری (Cargo)',
            self::CHARTER_VIP => 'چارتِر اختصاصی VIP',
            self::CHARTER_CARGO, self::CHARTER_FREIGHT => 'چارتِر باری اختصاصی',
            self::FERRY => 'انتقال خالی (Ferry)',
        };
    }

    public function isScheduled(): bool
    {
        return in_array($this, [
            self::SCHEDULED_PASSENGER,
            self::SCHEDULED_VIP,
            self::SCHEDULED_CARGO,
            self::SCHEDULED,
        ], true);
    }

    public function isCharter(): bool
    {
        return in_array($this, [
            self::CHARTER_VIP,
            self::CHARTER_CARGO,
            self::CHARTER_FREIGHT,
        ], true);
    }

    public function isCargo(): bool
    {
        return in_array($this, [
            self::SCHEDULED_CARGO,
            self::CHARTER_CARGO,
            self::CHARTER_FREIGHT,
        ], true);
    }

    public function isPassenger(): bool
    {
        return in_array($this, [
            self::SCHEDULED_PASSENGER,
            self::SCHEDULED_VIP,
            self::CHARTER_VIP,
            self::SCHEDULED,
        ], true);
    }

    public function isVip(): bool
    {
        return in_array($this, [self::SCHEDULED_VIP, self::CHARTER_VIP], true);
    }

    public function isFerry(): bool
    {
        return $this === self::FERRY;
    }

    public function flightMode(): FlightModeEnum
    {
        return $this->isCargo() ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER;
    }

    public function subMode(): FlightSubModeEnum
    {
        return match ($this) {
            self::SCHEDULED_CARGO, self::CHARTER_CARGO, self::CHARTER_FREIGHT => FlightSubModeEnum::CARGO,
            self::SCHEDULED_VIP, self::CHARTER_VIP => FlightSubModeEnum::VIP,
            default => FlightSubModeEnum::REGULAR,
        };
    }
}
