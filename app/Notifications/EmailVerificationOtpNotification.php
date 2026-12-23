<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmailVerificationOtpNotification extends Notification
{
    public function __construct(
        public readonly string $code,
        public readonly int $ttlMinutes = 10,
    ) {}

    /**
     * Deliver synchronously via mail (never queued so OTP delivery is immediate).
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $userName = trim((string) ($notifiable->name ?? ''));
        if ($userName === '') {
            $userName = 'فرمانده';
        }

        $email = (string) ($notifiable->email ?? '');
        $appUrl = rtrim((string) config('app.url', 'https://airlinex.ir'), '/');

        $plainText = implode("\n", [
            'مرکز فرماندهی ایرلاینز (Airlines Command)',
            '========================================',
            '',
            "سلام {$userName} عزیز،",
            '',
            'برای تکمیل ثبت‌نام و تأیید آدرس ایمیل خود، کد ۶رقمی زیر را در صفحه تأیید وارد کنید:',
            '',
            "کد تأیید شما: {$this->code}",
            '',
            "مدت اعتبار این کد: {$this->ttlMinutes} دقیقه",
            'لطفاً این کد را در اختیار هیچ فرد دیگری قرار ندهید.',
            'اگر شما این درخواست را ثبت نکرده‌اید، می‌توانید این ایمیل را نادیده بگیرید.',
            '',
            "سامانه: {$appUrl}",
            'airlinex.ir — مرکز فرماندهی ایرلاینز',
        ]);

        return (new MailMessage)
            ->subject('کد تأیید ثبت‌نام در Airlines Command')
            ->view([
                'html' => 'mail.email-verification-otp',
                'raw' => $plainText,
            ], [
                'code' => $this->code,
                'ttlMinutes' => $this->ttlMinutes,
                'userName' => $userName,
                'email' => $email,
                'appUrl' => $appUrl,
            ]);
    }
}
