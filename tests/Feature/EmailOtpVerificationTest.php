<?php

use App\Enums\MatchTypeEnum;
use App\Models\Airport;
use App\Models\EmailVerificationCode;
use App\Models\User;
use App\Notifications\EmailVerificationOtpNotification;
use App\Services\EmailVerificationOtpService;
use App\Services\MatchLifecycleService;
use Database\Seeders\AirplaneSeeder;
use Database\Seeders\AirportSeeder;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Volt\Volt;

function toPersianDigits(string $digits): string
{
    return strtr($digits, [
        '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
        '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
    ]);
}

function toArabicDigits(string $digits): string
{
    return strtr($digits, [
        '0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤',
        '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩',
    ]);
}

test('registration issues a hashed 6-digit OTP synchronously and sends Persian RTL EmailVerificationOtpNotification', function (): void {
    Notification::fake();

    $capturedCode = null;

    Volt::test('pages.auth.register')
        ->set('name', 'کاپیتان آرش')
        ->set('email', 'arash.otp@example.com')
        ->set('password', 'StrongPass123!')
        ->set('password_confirmation', 'StrongPass123!')
        ->call('register')
        ->assertRedirect(route('verification.notice', absolute: false));

    $user = User::where('email', 'arash.otp@example.com')->firstOrFail();
    expect($user->hasVerifiedEmail())->toBeFalse();

    Notification::assertSentTo($user, EmailVerificationOtpNotification::class, function (EmailVerificationOtpNotification $notif) use (&$capturedCode, $user): bool {
        expect($notif)->not->toBeInstanceOf(ShouldQueue::class)
            ->and($notif->via($user))->toBe(['mail'])
            ->and($notif->code)->toMatch('/^\d{6}$/')
            ->and($notif->ttlMinutes)->toBe(EmailVerificationOtpService::TTL_MINUTES);

        $mail = $notif->toMail($user);
        expect($mail->subject)->toBe('کد تأیید ثبت‌نام در Airlines Command')
            ->and($mail->view)->toBeArray()
            ->and($mail->view['html'] ?? null)->toBe('mail.email-verification-otp')
            ->and($mail->view['raw'] ?? '')->toContain($notif->code);

        $renderedHtml = view('mail.email-verification-otp', $mail->viewData)->render();
        expect($renderedHtml)->toContain('dir="rtl"')
            ->toContain('lang="fa"')
            ->toContain('dir="ltr"')
            ->toContain($notif->code)
            ->toContain('airlinex.ir');

        $capturedCode = $notif->code;

        return true;
    });

    // Verify DB stores HMAC-SHA256 hash — NEVER plaintext OTP!
    $row = EmailVerificationCode::where('user_id', $user->id)->latest('id')->firstOrFail();
    expect($row->email)->toBe('arash.otp@example.com')
        ->and($row->code_hash)->not->toBe($capturedCode)
        ->and($row->code_hash)->toBe(hash_hmac('sha256', (string) $capturedCode, (string) config('app.key')))
        ->and($row->consumed_at)->toBeNull()
        ->and($row->attempts)->toBe(0);
});

test('Persian (۰-۹) and Arabic (٠-٩) OTP numerals verify cleanly and mark user verified', function (): void {
    // 1. Persian digits via Volt verify-email component (including spacing & Verified event!)
    Notification::fake();
    Event::fake([Verified::class]);

    $uPersian = User::factory()->unverified()->create(['email' => 'persian.otp@example.com']);
    $otpSvc = app(EmailVerificationOtpService::class);
    $otpSvc->issueCode($uPersian, '127.0.0.1', false);

    $persianCode = null;
    Notification::assertSentTo($uPersian, EmailVerificationOtpNotification::class, function ($n) use (&$persianCode): bool {
        $persianCode = $n->code;

        return true;
    });

    $formattedPersian = toPersianDigits(substr($persianCode, 0, 3).' - '.substr($persianCode, 3, 3));

    $this->actingAs($uPersian);
    Volt::test('pages.auth.verify-email')
        ->set('code', $formattedPersian)
        ->call('verifyCode')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false).'?verified=1');

    expect($uPersian->fresh()->hasVerifiedEmail())->toBeTrue();
    Event::assertDispatched(Verified::class, fn ($e) => $e->user->id === $uPersian->id);

    // 2. Arabic-Indic digits via service
    Notification::fake();
    $uArabic = User::factory()->unverified()->create(['email' => 'arabic.otp@example.com']);
    $otpSvc->issueCode($uArabic, '127.0.0.1', false);

    $arabicCode = null;
    Notification::assertSentTo($uArabic, EmailVerificationOtpNotification::class, function ($n) use (&$arabicCode): bool {
        $arabicCode = $n->code;

        return true;
    });

    $res = $otpSvc->verifyCode($uArabic, toArabicDigits($arabicCode), '127.0.0.1');
    expect($res['verified'])->toBeTrue()
        ->and($res['error_fa'])->toBeNull()
        ->and($uArabic->fresh()->hasVerifiedEmail())->toBeTrue();
});

test('wrong OTP codes increment attempts and lock out at 5 failures, expired code (>10m) is rejected, and 60s resend cooldown is enforced', function (): void {
    Notification::fake();
    $otpSvc = app(EmailVerificationOtpService::class);

    // 1. 5 wrong attempts exhaust and lock out the code!
    $uLock = User::factory()->unverified()->create(['email' => 'lockout.otp@example.com']);
    RateLimiter::clear('otp-verify:'.$uLock->id.'|127.0.0.1');
    $otpSvc->issueCode($uLock, '127.0.0.1', false);

    $realCode = null;
    Notification::assertSentTo($uLock, EmailVerificationOtpNotification::class, function ($n) use (&$realCode): bool {
        $realCode = $n->code;

        return true;
    });
    $wrongCode = $realCode === '000000' ? '111111' : '000000';

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $res = $otpSvc->verifyCode($uLock, $wrongCode, '127.0.0.1');
        expect($res['verified'])->toBeFalse()
            ->and($res['remaining_attempts'])->toBe(5 - $attempt);
    }

    $lockedRow = EmailVerificationCode::where('user_id', $uLock->id)->latest('id')->firstOrFail();
    expect($lockedRow->attempts)->toBe(5)
        ->and($lockedRow->consumed_at)->not->toBeNull();

    // Even supplying the exact real code now MUST fail because the code was invalidated at 5 attempts!
    $afterLock = $otpSvc->verifyCode($uLock, $realCode, '127.0.0.1');
    expect($afterLock['verified'])->toBeFalse()
        ->and($uLock->fresh()->hasVerifiedEmail())->toBeFalse();

    // 2. Expired code (> 10 minutes old) is rejected!
    $uExp = User::factory()->unverified()->create(['email' => 'expired.otp@example.com']);
    $otpSvc->issueCode($uExp, '127.0.0.1', false);
    $expCode = null;
    Notification::assertSentTo($uExp, EmailVerificationOtpNotification::class, function ($n) use (&$expCode): bool {
        $expCode = $n->code;

        return true;
    });

    EmailVerificationCode::where('user_id', $uExp->id)->update([
        'sent_at' => now()->subMinutes(12),
        'expires_at' => now()->subMinutes(2),
    ]);

    $expRes = $otpSvc->verifyCode($uExp, $expCode, '127.0.0.1');
    expect($expRes['verified'])->toBeFalse()
        ->and($expRes['error_fa'])->toContain('پایان')
        ->and($uExp->fresh()->hasVerifiedEmail())->toBeFalse();

    // 3. 60-second resend cooldown enforced via service & Volt component, lifts cleanly after 61s!
    Notification::fake();
    $uCool = User::factory()->unverified()->create(['email' => 'cooldown.otp@example.com']);
    $first = $otpSvc->issueCode($uCool, '127.0.0.1', true);
    expect($first['sent'])->toBeTrue()
        ->and($first['cooldown_remaining'])->toBe(60);

    $blocked = $otpSvc->issueCode($uCool, '127.0.0.1', true);
    expect($blocked['sent'])->toBeFalse()
        ->and($blocked['cooldown_remaining'])->toBeGreaterThan(0);

    $this->actingAs($uCool);
    Volt::test('pages.auth.verify-email')
        ->call('sendVerification')
        ->assertHasErrors('code');

    Notification::assertSentTimes(EmailVerificationOtpNotification::class, 1);

    // Travel past 60s cooldown -> resend succeeds and invalidates old code!
    $this->travel(61)->seconds();
    $second = $otpSvc->issueCode($uCool, '127.0.0.1', true);
    expect($second['sent'])->toBeTrue();
    Notification::assertSentTimes(EmailVerificationOtpNotification::class, 2);
});

test('unverified login redirects to verification.notice, verified middleware blocks all game routes while /profile remains accessible', function (): void {
    Notification::fake();
    $this->seed(AirportSeeder::class);
    $this->seed(AirplaneSeeder::class);

    // Prepare an active match so we can also verify /m/{match} is blocked for unverified participants!
    $lifecycle = app(MatchLifecycleService::class);
    $host = User::factory()->create();
    $unverified = User::factory()->unverified()->create(['email' => 'unverified.pilot@example.com']);
    $ika = Airport::where('iata_code', 'IKA')->firstOrFail();
    $dxb = Airport::where('iata_code', 'DXB')->firstOrFail();

    $match = $lifecycle->createMatch($host, 'تست میان‌افزار ایمیل', MatchTypeEnum::PRIVATE, 4, 20);
    $lifecycle->joinMatch($match, $host, $ika->id);
    $lifecycle->joinMatch($match, $unverified, $dxb->id);
    $match = $lifecycle->startMatch($match);

    // 1. Unverified login triggers OTP issuance & redirects straight to verification.notice!
    Volt::test('pages.auth.login')
        ->set('form.email', $unverified->email)
        ->set('form.password', 'password')
        ->call('login')
        ->assertRedirect(route('verification.notice', absolute: false));

    Notification::assertSentTo($unverified, EmailVerificationOtpNotification::class);

    // 2. verified middleware blocks /dashboard, /matches, /singleplayer, /academy, and /m/{match}
    foreach ([
        route('dashboard'),
        route('matches.index'),
        route('singleplayer.setup'),
        route('academy.index'),
        route('academy.index', ['chapter' => 'radar-atc']),
        route('match.dashboard', $match),
    ] as $protectedUrl) {
        $this->actingAs($unverified)
            ->get($protectedUrl)
            ->assertRedirect(route('verification.notice'));
    }

    // 3. /profile stays accessible (HTTP 200) so unverified user can fix a mistyped email!
    $this->actingAs($unverified)
        ->get(route('profile'))
        ->assertOk();
});

test('profile email change resets verification, blocks game routes, and sends OTP to the new email', function (): void {
    Notification::fake();

    $user = User::factory()->create(['email' => 'old.email@example.com']);
    expect($user->hasVerifiedEmail())->toBeTrue();

    $this->actingAs($user);

    // 1. Changing email in profile resets email_verified_at to null
    $profileForm = Volt::test('profile.update-profile-information-form')
        ->set('name', $user->name)
        ->set('email', 'new.email@example.com')
        ->call('updateProfileInformation')
        ->assertHasNoErrors();

    $user->refresh();
    expect($user->email)->toBe('new.email@example.com')
        ->and($user->hasVerifiedEmail())->toBeFalse();

    // Game routes immediately blocked until new email is verified
    $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('verification.notice'));

    // 2. Sending verification from profile issues hashed 6-digit OTP to new email & verifies cleanly!
    $profileForm->call('sendVerification');

    $newCode = null;
    Notification::assertSentTo($user, EmailVerificationOtpNotification::class, function ($n) use (&$newCode): bool {
        $newCode = $n->code;

        return true;
    });

    $row = EmailVerificationCode::where('user_id', $user->id)->where('email', 'new.email@example.com')->latest('id')->first();
    expect($row)->not->toBeNull();

    $verifyRes = app(EmailVerificationOtpService::class)->verifyCode($user, (string) $newCode, '127.0.0.1');
    expect($verifyRes['verified'])->toBeTrue()
        ->and($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

test('demo login credentials helper box is shown in testing env and hidden when APP_ENV=production', function (): void {
    // 1. Visible in testing environment
    $this->get('/login')
        ->assertOk()
        ->assertSee('unshields@gmail.com')
        ->assertSee('123456789');

    // 2. Strictly hidden when APP_ENV=production!
    $originalEnv = $this->app->environment();
    try {
        $this->app->detectEnvironment(fn (): string => 'production');
        expect($this->app->isProduction())->toBeTrue();

        $this->get('/login')
            ->assertOk()
            ->assertDontSee('unshields@gmail.com')
            ->assertDontSee('majid@gmail.com')
            ->assertDontSee('123456789');
    } finally {
        $this->app->detectEnvironment(fn (): string => $originalEnv);
    }
});
