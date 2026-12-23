<?php

namespace App\Enums;

enum MatchTypeEnum: string
{
    case PUBLIC_SCHEDULED = 'public_scheduled';
    case PRIVATE = 'private';
    case SINGLEPLAYER = 'singleplayer';

    public function labelFa(): string
    {
        return match ($this) {
            self::PUBLIC_SCHEDULED => 'مسابقه عمومی رسمی',
            self::PRIVATE => 'اتاق خصوصی (با کد دعوت)',
            self::SINGLEPLAYER => 'تک‌نفره (مقابل هوش مصنوعی)',
        };
    }
}
