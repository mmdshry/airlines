<?php

namespace App\Enums;

enum AirplaneEraEnum: string
{
    case VINTAGE = 'vintage';
    case CLASSIC = 'classic';
    case MODERN = 'modern';
    case SUPERSONIC = 'supersonic';

    public function labelFa(): string
    {
        return match ($this) {
            self::VINTAGE => 'وینتج (ارزان / پرمصرف)',
            self::CLASSIC => 'کلاسیک (دست‌دوم)',
            self::MODERN => 'مدرن (کم‌مصرف)',
            self::SUPERSONIC => 'افسانه‌ای فراصوت',
        };
    }
}
