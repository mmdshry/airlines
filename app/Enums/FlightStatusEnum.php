<?php

namespace App\Enums;

enum FlightStatusEnum: string
{
    case SCHEDULED = 'scheduled';
    case BOARDING = 'boarding';
    case DELAYED = 'delayed';
    case FLYING = 'flying';
    case HOLDING = 'holding';
    case RETURNING = 'returning';
    case DIVERTING = 'diverting';
    case OFFBOARDING = 'offboarding';
    case LANDED = 'landed';
    case DIVERTED = 'diverted';
    case EMERGENCY_LANDED = 'emergency_landed';
    case RETURNED = 'returned';
    case CRASHED = 'crashed';
    case INCIDENT = 'incident';
    case CANCELED = 'canceled';

    public function labelFa(): string
    {
        return match ($this) {
            self::SCHEDULED => 'زمان‌بندی‌شده',
            self::BOARDING => 'در حال سوارشدن / بارگیری',
            self::DELAYED => 'تأخیر خورده',
            self::FLYING => 'در حال پرواز',
            self::HOLDING => 'در مدار انتظار (Holding)',
            self::RETURNING => 'در حال بازگشت به مبدأ',
            self::DIVERTING => 'در حال انحراف اضطراری (Diverting)',
            self::OFFBOARDING => 'در حال تخلیه در گیت',
            self::LANDED => 'فرود آمده',
            self::DIVERTED => 'فرود اضطراری در فرودگاه جایگزین',
            self::EMERGENCY_LANDED => 'فرود اضطراری موفق',
            self::RETURNED => 'بازگشته به مبدأ',
            self::CRASHED => 'سقوط کرده',
            self::INCIDENT => 'خروج از باند / سانحه فنی',
            self::CANCELED => 'لغو شده',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::SCHEDULED => 'badge-ghost',
            self::BOARDING => 'badge-info',
            self::DELAYED => 'badge-warning',
            self::FLYING => 'badge-primary',
            self::HOLDING => 'badge-warning',
            self::RETURNING => 'badge-error',
            self::DIVERTING => 'badge-error',
            self::OFFBOARDING => 'badge-info',
            self::LANDED => 'badge-success',
            self::DIVERTED => 'badge-warning',
            self::EMERGENCY_LANDED => 'badge-warning',
            self::RETURNED => 'badge-warning',
            self::CRASHED => 'badge-error',
            self::INCIDENT => 'badge-error',
            self::CANCELED => 'badge-error',
        };
    }

    public function isActiveAirborne(): bool
    {
        return in_array($this, [
            self::FLYING,
            self::HOLDING,
            self::RETURNING,
            self::DIVERTING,
        ], true);
    }

    public function isActiveOperational(): bool
    {
        return in_array($this, [
            self::BOARDING,
            self::DELAYED,
            self::FLYING,
            self::HOLDING,
            self::RETURNING,
            self::DIVERTING,
            self::OFFBOARDING,
        ], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::LANDED,
            self::DIVERTED,
            self::EMERGENCY_LANDED,
            self::RETURNED,
            self::CRASHED,
            self::INCIDENT,
            self::CANCELED,
        ], true);
    }
}
