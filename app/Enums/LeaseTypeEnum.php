<?php

namespace App\Enums;

enum LeaseTypeEnum: string
{
    case DRY = 'dry';
    case WET = 'wet';

    public function labelFa(): string
    {
        return match ($this) {
            self::DRY => 'اجاره خشک (Dry Lease)',
            self::WET => 'اجاره با خدمه و سرویس (Wet Lease)',
        };
    }
}
