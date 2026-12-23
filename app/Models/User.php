<?php

namespace App\Models;

use App\Services\EmailVerificationOtpService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'elo_rating',
        'matches_played',
        'matches_won',
        'sp_matches_played',
        'sp_matches_won',
        'sp_wins_by_difficulty',
        'is_admin',
        'is_bot',
        'tutorial_progress',
        'tutorial_dismissed_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'elo_rating' => 'integer',
            'matches_played' => 'integer',
            'matches_won' => 'integer',
            'sp_matches_played' => 'integer',
            'sp_matches_won' => 'integer',
            'sp_wins_by_difficulty' => 'array',
            'is_admin' => 'boolean',
            'is_bot' => 'boolean',
            'tutorial_progress' => 'array',
            'tutorial_dismissed_at' => 'datetime',
        ];
    }

    public function airlines(): HasMany
    {
        return $this->hasMany(Airline::class);
    }

    public function emailVerificationCodes(): HasMany
    {
        return $this->hasMany(EmailVerificationCode::class)->orderByDesc('id');
    }

    public function sendEmailVerificationNotification(): void
    {
        if (class_exists(EmailVerificationOtpService::class)) {
            app(EmailVerificationOtpService::class)->issueCode($this, request()?->ip(), false);

            return;
        }

        parent::sendEmailVerificationNotification();
    }

    public function airlineForMatch(GameMatch|int $match): ?Airline
    {
        $matchId = $match instanceof GameMatch ? $match->id : $match;

        return $this->airlines()->where('game_match_id', $matchId)->first();
    }

    public function isAdmin(): bool
    {
        return (bool) $this->is_admin;
    }
}
