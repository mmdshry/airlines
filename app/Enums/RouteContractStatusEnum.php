<?php

namespace App\Enums;

enum RouteContractStatusEnum: string
{
    case PENDING = 'pending';
    case COUNTERED = 'countered';
    case ACTIVE = 'active';
    case REJECTED = 'rejected';
    case EXPIRED = 'expired';
    case BREACHED = 'breached';
    case SANCTIONED = 'sanctioned';

    public function labelFa(): string
    {
        return match ($this) {
            self::PENDING => 'در انتظار پاسخ',
            self::COUNTERED => 'پیشنهاد متقابل',
            self::ACTIVE => 'فعال',
            self::REJECTED => 'رد شده',
            self::EXPIRED => 'منقضی شده',
            self::BREACHED => 'لغو یک‌طرفه',
            self::SANCTIONED => 'تحریم‌شده',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::PENDING => 'badge-warning',
            self::COUNTERED => 'badge-info',
            self::ACTIVE => 'badge-success',
            self::REJECTED => 'badge-error',
            self::EXPIRED => 'badge-neutral',
            self::BREACHED => 'badge-error',
            self::SANCTIONED => 'badge-error',
        };
    }
}
