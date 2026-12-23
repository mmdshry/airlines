<?php

namespace App\Services;

use App\Models\EmailVerificationCode;
use App\Models\User;
use App\Notifications\EmailVerificationOtpNotification;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;

class EmailVerificationOtpService
{
    public const CODE_LENGTH = 6;

    public const TTL_MINUTES = 10;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public const MAX_ATTEMPTS = 5;

    private const SEND_RATE_LIMIT_MAX = 5;

    private const SEND_RATE_LIMIT_DECAY_SECONDS = 900;

    private const VERIFY_RATE_LIMIT_MAX = 10;

    private const VERIFY_RATE_LIMIT_DECAY_SECONDS = 600;

    /**
     * Issue a new 6-digit email verification OTP and deliver it synchronously.
     *
     * @return array{sent: bool, cooldown_remaining: int, expires_at: ?Carbon, message_fa: string}
     */
    public function issueCode(User $user, ?string $ip = null, bool $enforceCooldown = true): array
    {
        $email = $this->normalizedEmail($user);

        if ($enforceCooldown) {
            $cooldownRemaining = $this->cooldownRemainingSeconds($user);

            if ($cooldownRemaining > 0) {
                return [
                    'sent' => false,
                    'cooldown_remaining' => $cooldownRemaining,
                    'expires_at' => $this->activeCodeFor($user)?->expires_at,
                    'message_fa' => "لطفاً {$cooldownRemaining} ثانیه دیگر برای ارسال مجدد کد تأیید صبر کنید.",
                ];
            }
        }

        $sendKey = $this->sendRateLimitKey($user, $ip);

        if (RateLimiter::tooManyAttempts($sendKey, self::SEND_RATE_LIMIT_MAX)) {
            $availableIn = max(1, RateLimiter::availableIn($sendKey));

            return [
                'sent' => false,
                'cooldown_remaining' => $availableIn,
                'expires_at' => $this->activeCodeFor($user)?->expires_at,
                'message_fa' => "تعداد درخواست‌های ارسال کد بیش از حد مجاز است. لطفاً {$availableIn} ثانیه دیگر دوباره تلاش کنید.",
            ];
        }

        $now = now();

        EmailVerificationCode::query()
            ->where('user_id', $user->id)
            ->where('email', $email)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => $now]);

        $code = str_pad((string) random_int(0, (10 ** self::CODE_LENGTH) - 1), self::CODE_LENGTH, '0', STR_PAD_LEFT);
        $expiresAt = $now->copy()->addMinutes(self::TTL_MINUTES);

        EmailVerificationCode::create([
            'user_id' => $user->id,
            'email' => $email,
            'code_hash' => $this->hashCode($code),
            'attempts' => 0,
            'max_attempts' => self::MAX_ATTEMPTS,
            'sent_at' => $now,
            'expires_at' => $expiresAt,
            'consumed_at' => null,
            'ip_address' => $ip !== null ? mb_substr(trim($ip), 0, 45) : null,
        ]);

        RateLimiter::hit($sendKey, self::SEND_RATE_LIMIT_DECAY_SECONDS);

        $user->notifyNow(new EmailVerificationOtpNotification($code, self::TTL_MINUTES));

        return [
            'sent' => true,
            'cooldown_remaining' => self::RESEND_COOLDOWN_SECONDS,
            'expires_at' => $expiresAt,
            'message_fa' => 'کد تأیید ۶رقمی به آدرس ایمیل شما ارسال شد.',
        ];
    }

    /**
     * Verify a 6-digit OTP code against the user's latest unconsumed record.
     *
     * @return array{verified: bool, error_fa: ?string, remaining_attempts: int}
     */
    public function verifyCode(User $user, string $input, ?string $ip = null): array
    {
        $verifyKey = $this->verifyRateLimitKey($user, $ip);

        if (RateLimiter::tooManyAttempts($verifyKey, self::VERIFY_RATE_LIMIT_MAX)) {
            $availableIn = max(1, RateLimiter::availableIn($verifyKey));

            return [
                'verified' => false,
                'error_fa' => "تعداد تلاش‌های بررسی کد بیش از حد مجاز است. لطفاً {$availableIn} ثانیه دیگر دوباره تلاش کنید.",
                'remaining_attempts' => 0,
            ];
        }

        $normalized = $this->normalizeCode($input);
        $email = $this->normalizedEmail($user);

        $row = EmailVerificationCode::query()
            ->where('user_id', $user->id)
            ->where('email', $email)
            ->whereNull('consumed_at')
            ->latest('id')
            ->first();

        $currentRemaining = $row && $row->isUsable()
            ? max(0, max(1, (int) ($row->max_attempts ?: self::MAX_ATTEMPTS)) - (int) $row->attempts)
            : 0;

        if (! preg_match('/^\d{'.self::CODE_LENGTH.'}$/', $normalized)) {
            return [
                'verified' => false,
                'error_fa' => 'لطفاً کد تأیید ۶رقمی معتبر وارد کنید.',
                'remaining_attempts' => $currentRemaining,
            ];
        }

        if (! $row) {
            return [
                'verified' => false,
                'error_fa' => 'کد تأیید فعالی برای ایمیل شما وجود ندارد. لطفاً کد جدید درخواست کنید.',
                'remaining_attempts' => 0,
            ];
        }

        if ($row->isExpired()) {
            $row->update(['consumed_at' => now()]);

            return [
                'verified' => false,
                'error_fa' => 'اعتبار کد تأیید به پایان رسیده است. لطفاً درخواست ارسال مجدد کد بدهید.',
                'remaining_attempts' => 0,
            ];
        }

        if ($row->isExhausted()) {
            $row->update(['consumed_at' => now()]);

            return [
                'verified' => false,
                'error_fa' => 'حداکثر تعداد تلاش برای این کد به پایان رسیده است. لطفاً کد جدید درخواست کنید.',
                'remaining_attempts' => 0,
            ];
        }

        $expectedHash = $this->hashCode($normalized);

        if (! hash_equals((string) $row->code_hash, $expectedHash)) {
            RateLimiter::hit($verifyKey, self::VERIFY_RATE_LIMIT_DECAY_SECONDS);

            $attempts = (int) $row->attempts + 1;
            $maxAttempts = max(1, (int) ($row->max_attempts ?: self::MAX_ATTEMPTS));
            $remaining = max(0, $maxAttempts - $attempts);
            $updates = ['attempts' => $attempts];

            if ($attempts >= $maxAttempts) {
                $updates['consumed_at'] = now();
            }

            $row->update($updates);

            if ($remaining <= 0) {
                return [
                    'verified' => false,
                    'error_fa' => 'تعداد تلاش‌های اشتباه به حداکثر رسید و این کد باطل شد. لطفاً کد جدید درخواست کنید.',
                    'remaining_attempts' => 0,
                ];
            }

            return [
                'verified' => false,
                'error_fa' => "کد تأیید واردشده نادرست است. {$remaining} تلاش باقی مانده است.",
                'remaining_attempts' => $remaining,
            ];
        }

        $row->update(['consumed_at' => now()]);

        if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        RateLimiter::clear($verifyKey);

        $maxAttempts = max(1, (int) ($row->max_attempts ?: self::MAX_ATTEMPTS));

        return [
            'verified' => true,
            'error_fa' => null,
            'remaining_attempts' => max(0, $maxAttempts - (int) $row->attempts),
        ];
    }

    /**
     * Remaining resend cooldown seconds based on the latest sent code for the user's current email.
     */
    public function cooldownRemainingSeconds(User $user): int
    {
        $latest = EmailVerificationCode::query()
            ->where('user_id', $user->id)
            ->where('email', $this->normalizedEmail($user))
            ->latest('id')
            ->first();

        if (! $latest || ! $latest->sent_at) {
            return 0;
        }

        $unlockAt = $latest->sent_at->copy()->addSeconds(self::RESEND_COOLDOWN_SECONDS);
        $remaining = $unlockAt->getTimestamp() - now()->getTimestamp();

        return max(0, (int) $remaining);
    }

    /**
     * Ensure the user has an active unexpired OTP for their current email; issue one without cooldown if none exists.
     *
     * @return array{sent: bool, cooldown_remaining: int, expires_at: ?Carbon, message_fa: string}
     */
    public function ensureActiveCodeIssued(User $user, ?string $ip = null): array
    {
        $active = $this->activeCodeFor($user);

        if ($active !== null) {
            return [
                'sent' => false,
                'cooldown_remaining' => $this->cooldownRemainingSeconds($user),
                'expires_at' => $active->expires_at,
                'message_fa' => 'کد تأیید فعال پیش‌تر به آدرس ایمیل شما ارسال شده است.',
            ];
        }

        return $this->issueCode($user, $ip, false);
    }

    public function activeCodeFor(User $user): ?EmailVerificationCode
    {
        $row = EmailVerificationCode::query()
            ->where('user_id', $user->id)
            ->where('email', $this->normalizedEmail($user))
            ->whereNull('consumed_at')
            ->latest('id')
            ->first();

        return ($row && $row->isUsable()) ? $row : null;
    }

    /**
     * Normalize Persian/Arabic digits to ASCII and strip whitespace and dash separators.
     */
    public function normalizeCode(string $input): string
    {
        $translated = strtr($input, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        return (string) preg_replace('/[\s\-–—\x{200B}-\x{200F}\x{202A}-\x{202E}]+/u', '', $translated);
    }

    private function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private function normalizedEmail(User $user): string
    {
        return mb_strtolower(trim((string) $user->email));
    }

    private function sendRateLimitKey(User $user, ?string $ip): string
    {
        return 'otp-send:'.$user->id.'|'.($ip ?: 'unknown');
    }

    private function verifyRateLimitKey(User $user, ?string $ip): string
    {
        return 'otp-verify:'.$user->id.'|'.($ip ?: 'unknown');
    }
}
