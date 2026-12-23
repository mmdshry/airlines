<?php

namespace App\Enums;

enum EmergencyTypeEnum: string
{
    case MINIMUM_FUEL = 'minimum_fuel';
    case MAYDAY_FUEL = 'mayday_fuel';
    case ENGINE_FAILURE = 'engine_failure';
    case HYDRAULIC_FAULT = 'hydraulic_fault';
    case CABIN_DEPRESSURIZATION = 'cabin_depressurization';
    case AVIONICS_FAULT = 'avionics_fault';
    case ONBOARD_FIRE = 'onboard_fire';
    case MEDICAL_EMERGENCY = 'medical_emergency';

    public function labelFa(): string
    {
        return match ($this) {
            self::MINIMUM_FUEL => 'حداقل سوخت مجاز (Minimum Fuel)',
            self::MAYDAY_FUEL => 'بحران شدید سوخت (MAYDAY Fuel)',
            self::ENGINE_FAILURE => 'از کار افتادن موتور (Engine Failure)',
            self::HYDRAULIC_FAULT => 'نقص سیستم هیدرولیک و ترمز',
            self::CABIN_DEPRESSURIZATION => 'افت فشار کابین (Depressurization)',
            self::AVIONICS_FAULT => 'نقص سامانه ناوبری و اویونیک',
            self::ONBOARD_FIRE => 'آتش‌سوزی داخل هواپیما (Onboard Fire)',
            self::MEDICAL_EMERGENCY => 'اورژانس پزشکی مسافر',
        };
    }

    public function icaoCall(): string
    {
        return $this->isMayday() ? 'MAYDAY' : 'PAN-PAN';
    }

    public function isMayday(): bool
    {
        return in_array($this, [
            self::MAYDAY_FUEL,
            self::ENGINE_FAILURE,
            self::CABIN_DEPRESSURIZATION,
            self::ONBOARD_FIRE,
        ], true);
    }

    public function squawkCode(): ?string
    {
        return $this->isMayday() ? '7700' : null;
    }

    public function defaultSeverity(): string
    {
        return match ($this) {
            self::ONBOARD_FIRE, self::MAYDAY_FUEL => 'critical',
            self::ENGINE_FAILURE, self::CABIN_DEPRESSURIZATION, self::HYDRAULIC_FAULT => 'urgent',
            default => 'warning',
        };
    }

    public function passengerOnly(): bool
    {
        return $this === self::MEDICAL_EMERGENCY;
    }

    public function runwayLengthMultiplier(): float
    {
        return match ($this) {
            self::HYDRAULIC_FAULT => (float) config('game.emergency.hydraulic_landing_runway_factor', 1.30),
            self::ENGINE_FAILURE => 1.15,
            default => 1.0,
        };
    }
}
