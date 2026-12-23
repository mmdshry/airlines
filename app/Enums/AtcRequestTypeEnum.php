<?php

namespace App\Enums;

enum AtcRequestTypeEnum: string
{
    // Ground & Runway
    case PUSHBACK_CLEARANCE = 'pushback_clearance';
    case TAXI_CLEARANCE = 'taxi_clearance';
    case TAKEOFF_CLEARANCE = 'takeoff_clearance';
    case LANDING_CLEARANCE = 'landing_clearance';
    case GO_AROUND = 'go_around';

    // Enroute Altitude / Route / Speed
    case STEP_CLIMB_FL = 'step_climb_fl';
    case DIRECT_TO = 'direct_to';
    case SPEED_CHANGE = 'speed_change';

    // Weather & Traffic
    case WEATHER_DEVIATION = 'weather_deviation';
    case HOLDING_RELEASE = 'holding_release';
    case PRIORITY_APPROACH = 'priority_approach';

    // Emergency
    case PAN_PAN_DIVERSION = 'pan_pan_diversion';
    case MAYDAY_DIVERSION = 'mayday_diversion';

    public function labelFa(): string
    {
        return match ($this) {
            self::PUSHBACK_CLEARANCE => 'مجوز پوش‌بک (Pushback)',
            self::TAXI_CLEARANCE => 'مجوز تاکسی به باند',
            self::TAKEOFF_CLEARANCE => 'مجوز تیک‌آف (Takeoff)',
            self::LANDING_CLEARANCE => 'مجوز فرود (Landing)',
            self::GO_AROUND => 'انصراف از فرود (Go-Around)',
            self::STEP_CLIMB_FL => 'تغییر ارتفاع پروازی (FL)',
            self::DIRECT_TO => 'مسیر مستقیم (Direct-To)',
            self::SPEED_CHANGE => 'تغییر سرعت کروز',
            self::WEATHER_DEVIATION => 'انحراف از سلول طوفان',
            self::HOLDING_RELEASE => 'خروج از مدار انتظار (Holding)',
            self::PRIORITY_APPROACH => 'درخواست اولویت تقرب و فرود',
            self::PAN_PAN_DIVERSION => 'اعلام وضعیت اضطراری PAN-PAN',
            self::MAYDAY_DIVERSION => 'اعلام وضعیت بحرانی MAYDAY (7700)',
        };
    }

    public function category(): string
    {
        return match ($this) {
            self::PUSHBACK_CLEARANCE,
            self::TAXI_CLEARANCE,
            self::TAKEOFF_CLEARANCE,
            self::LANDING_CLEARANCE,
            self::GO_AROUND => 'ground',

            self::STEP_CLIMB_FL,
            self::DIRECT_TO,
            self::SPEED_CHANGE => 'enroute',

            self::WEATHER_DEVIATION,
            self::HOLDING_RELEASE,
            self::PRIORITY_APPROACH => 'weather_traffic',

            self::PAN_PAN_DIVERSION,
            self::MAYDAY_DIVERSION => 'emergency',
        };
    }

    public function defaultPriority(): int
    {
        return match ($this) {
            self::MAYDAY_DIVERSION => 4,
            self::PAN_PAN_DIVERSION, self::GO_AROUND => 3,
            self::WEATHER_DEVIATION, self::PRIORITY_APPROACH, self::HOLDING_RELEASE => 2,
            default => 1,
        };
    }

    public function isEmergency(): bool
    {
        return in_array($this, [self::PAN_PAN_DIVERSION, self::MAYDAY_DIVERSION], true);
    }

    public function defaultTimeoutSeconds(): int
    {
        return $this->isEmergency()
            ? (int) config('game.atc_requests.human_tower_timeout_emergency_sec', 15)
            : (int) config('game.atc_requests.human_tower_timeout_normal_sec', 20);
    }
}
