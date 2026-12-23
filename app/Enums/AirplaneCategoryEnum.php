<?php

namespace App\Enums;

enum AirplaneCategoryEnum: string
{
    case REGIONAL = 'regional';
    case NARROWBODY = 'narrowbody';
    case WIDEBODY = 'widebody';
    case PRIVATE = 'private';
    case CARGO = 'cargo';
    case SUPERSONIC = 'supersonic';

    public function labelFa(): string
    {
        return match ($this) {
            self::REGIONAL => 'منطقه‌ای / ملخی',
            self::NARROWBODY => 'مسافری باریک‌پیکر',
            self::WIDEBODY => 'پهن‌پیکر دوربرد',
            self::PRIVATE => 'جت شخصی VIP',
            self::CARGO => 'باری اختصاصی (Cargo)',
            self::SUPERSONIC => 'فراصوت (Supersonic)',
        };
    }

    public function defaultFlightMode(): FlightModeEnum
    {
        return $this === self::CARGO ? FlightModeEnum::CARGO : FlightModeEnum::PASSENGER;
    }

    public function defaultSubMode(): FlightSubModeEnum
    {
        return match ($this) {
            self::CARGO => FlightSubModeEnum::CARGO,
            self::PRIVATE => FlightSubModeEnum::VIP,
            default => FlightSubModeEnum::REGULAR,
        };
    }

    public function isCargoOnly(): bool
    {
        return $this === self::CARGO;
    }

    public function isPrivateJet(): bool
    {
        return $this === self::PRIVATE;
    }

    public function isPassengerCapable(): bool
    {
        return $this !== self::CARGO;
    }

    public function isVipCapable(): bool
    {
        return $this !== self::CARGO;
    }

    public function supportsCabinConfig(): bool
    {
        return in_array($this, [self::REGIONAL, self::NARROWBODY, self::WIDEBODY, self::SUPERSONIC], true);
    }
}
