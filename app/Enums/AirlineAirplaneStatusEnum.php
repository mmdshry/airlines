<?php

namespace App\Enums;

enum AirlineAirplaneStatusEnum: string
{
    case IDLE = 'idle';
    case SCHEDULED = 'scheduled';
    case FLYING = 'flying';
    case MAINTENANCE = 'maintenance';
    case P2F_CONVERTING = 'p2f_converting';
    case DIVERTED_GROUNDED = 'diverted_grounded';
    case LEASED_OUT = 'leased_out';
    case FOR_SALE = 'for_sale';
    case CRASHED = 'crashed';

    public function labelFa(): string
    {
        return match ($this) {
            self::IDLE => 'آماده پرواز',
            self::SCHEDULED => 'در خط منظم',
            self::FLYING => 'در حال پرواز',
            self::MAINTENANCE => 'در آشیانه / تعمیرات',
            self::P2F_CONVERTING => 'در حال تبدیل P2F به باری',
            self::DIVERTED_GROUNDED => 'زمین‌گیر در فرودگاه جایگزین',
            self::LEASED_OUT => 'اجاره داده شده',
            self::FOR_SALE => 'آگهی فروش دست‌دوم',
            self::CRASHED => 'سانحه‌دیده / خارج از سرویس',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::IDLE => 'badge-success',
            self::SCHEDULED => 'badge-info',
            self::FLYING => 'badge-warning',
            self::MAINTENANCE => 'badge-secondary',
            self::P2F_CONVERTING => 'badge-accent',
            self::DIVERTED_GROUNDED => 'badge-error',
            self::LEASED_OUT => 'badge-accent',
            self::FOR_SALE => 'badge-ghost',
            self::CRASHED => 'badge-error',
        };
    }

    public function isDispatchable(): bool
    {
        return in_array($this, [self::IDLE, self::SCHEDULED], true);
    }
}
