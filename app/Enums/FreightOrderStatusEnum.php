<?php

namespace App\Enums;

enum FreightOrderStatusEnum: string
{
    case OPEN = 'open';
    case CLAIMED = 'claimed';
    case IN_TRANSIT = 'in_transit';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case EXPIRED = 'expired';

    public function labelFa(): string
    {
        return match ($this) {
            self::OPEN => 'آزاد برای پذیرش',
            self::CLAIMED => 'رزروشده',
            self::IN_TRANSIT => 'در حال ارسال',
            self::COMPLETED => 'تحویل موفق',
            self::FAILED => 'ناموفق (جریمه)',
            self::EXPIRED => 'منقضی شده',
        };
    }
}
