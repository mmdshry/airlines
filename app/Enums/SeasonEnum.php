<?php

namespace App\Enums;

enum SeasonEnum: string
{
    case SPRING = 'spring';
    case SUMMER = 'summer';
    case AUTUMN = 'autumn';
    case WINTER = 'winter';

    public function labelFa(): string
    {
        return match ($this) {
            self::SPRING => 'بهار',
            self::SUMMER => 'تابستان (اوج سفر)',
            self::AUTUMN => 'پاییز (اوج بار)',
            self::WINTER => 'زمستان (VIP و طوفان)',
        };
    }

    public function next(): self
    {
        return match ($this) {
            self::SPRING => self::SUMMER,
            self::SUMMER => self::AUTUMN,
            self::AUTUMN => self::WINTER,
            self::WINTER => self::SPRING,
        };
    }
}
