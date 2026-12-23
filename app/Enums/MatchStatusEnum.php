<?php

namespace App\Enums;

enum MatchStatusEnum: string
{
    case LOBBY = 'lobby';
    case ACTIVE = 'active';
    case FINISHED = 'finished';

    public function labelFa(): string
    {
        return match ($this) {
            self::LOBBY => 'در انتظار شروع',
            self::ACTIVE => 'در حال برگزاری',
            self::FINISHED => 'پایان‌یافته',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::LOBBY => 'badge-warning',
            self::ACTIVE => 'badge-success',
            self::FINISHED => 'badge-neutral',
        };
    }
}
