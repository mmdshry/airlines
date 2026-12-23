<?php

namespace App\Enums;

enum AtcRequestStatusEnum: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case DENIED = 'denied';
    case HOLDING = 'holding';
    case AUTO_RESOLVED = 'auto_resolved';
    case EXPIRED = 'expired';
    case CANCELED = 'canceled';

    public function labelFa(): string
    {
        return match ($this) {
            self::PENDING => 'در انتظار پاسخ برج',
            self::APPROVED => 'تأیید شده',
            self::DENIED => 'رد شده',
            self::HOLDING => 'هدایت به مدار انتظار',
            self::AUTO_RESOLVED => 'تأیید خودکار ATC',
            self::EXPIRED => 'منقضی‌شده',
            self::CANCELED => 'لغو شده',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::PENDING => 'badge-warning',
            self::APPROVED => 'badge-success',
            self::DENIED => 'badge-error',
            self::HOLDING => 'badge-info',
            self::AUTO_RESOLVED => 'badge-accent',
            self::EXPIRED, self::CANCELED => 'badge-ghost',
        };
    }

    public function isOpen(): bool
    {
        return $this === self::PENDING;
    }

    public function isResolved(): bool
    {
        return $this !== self::PENDING;
    }
}
