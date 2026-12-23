<?php

namespace App\Enums;

enum LeaseStatusEnum: string
{
    case PENDING = 'pending';
    case ACTIVE = 'active';
    case ENDED = 'ended';
    case DEFAULTED = 'defaulted';

    public function labelFa(): string
    {
        return match ($this) {
            self::PENDING => 'در انتظار تأیید',
            self::ACTIVE => 'فعال',
            self::ENDED => 'پایان‌یافته',
            self::DEFAULTED => 'لغو بر اثر بدهی',
        };
    }
}
