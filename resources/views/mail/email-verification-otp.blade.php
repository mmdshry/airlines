<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="x-ua-compatible" content="ie=edge">
    <title>کد تأیید ثبت‌نام در Airlines Command</title>
</head>
<body style="margin:0;padding:0;background-color:#0b1120;color:#e2e8f0;font-family:Tahoma,'Segoe UI',Arial,sans-serif;direction:rtl;text-align:right;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#0b1120;padding:32px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:560px;background-color:#0f172a;border:1px solid #1e293b;border-radius:18px;overflow:hidden;">
                    <!-- Top Aviation Header -->
                    <tr>
                        <td style="background:linear-gradient(135deg,#0f172a 0%,#1e293b 100%);border-bottom:2px solid #f59e0b;padding:24px 28px;text-align:right;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    <td style="vertical-align:middle;">
                                        <div style="font-size:20px;font-weight:800;color:#f8fafc;letter-spacing:-0.2px;">
                                            <span style="color:#f59e0b;">&#9992;</span>
                                            مرکز فرماندهی ایرلاینز
                                        </div>
                                        <div style="font-size:12px;color:#94a3b8;margin-top:4px;direction:ltr;text-align:right;">
                                            Airlines Command &bull; airlinex.ir
                                        </div>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Main Body -->
                    <tr>
                        <td style="padding:28px 28px 20px 28px;direction:rtl;text-align:right;">
                            <h1 style="margin:0 0 12px 0;font-size:18px;font-weight:800;color:#f8fafc;">
                                سلام {{ $userName }} عزیز،
                            </h1>
                            <p style="margin:0 0 18px 0;font-size:14px;line-height:1.9;color:#cbd5e1;">
                                به مرکز فرماندهی ایرلاینز خوش آمدید! برای تکمیل ثبت‌نام و فعال‌سازی حساب کاربری خود، لطفاً کد تأیید ۶رقمی زیر را در صفحه تأیید ایمیل وارد نمایید:
                            </p>

                            <!-- OTP Box -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:22px 0;">
                                <tr>
                                    <td align="center" style="background-color:#020617;border:2px dashed #f59e0b;border-radius:14px;padding:20px 16px;">
                                        <div style="font-size:11px;font-weight:700;color:#94a3b8;margin-bottom:8px;">
                                            کد تأیید ایمیل (یک‌بارمصرف)
                                        </div>
                                        <div dir="ltr" style="direction:ltr;unicode-bidi:isolate;font-family:'Courier New',Consolas,monospace;font-size:38px;line-height:1.2;font-weight:800;letter-spacing:12px;color:#fbbf24;padding-left:12px;">
                                            {{ $code }}
                                        </div>
                                    </td>
                                </tr>
                            </table>

                            <!-- Expiry & Security Box -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#1e293b;border-right:4px solid #f59e0b;border-radius:10px;margin:18px 0;">
                                <tr>
                                    <td style="padding:14px 16px;font-size:13px;line-height:1.85;color:#e2e8f0;">
                                        <div style="font-weight:700;color:#fbbf24;margin-bottom:4px;">
                                            مدت اعتبار این کد {{ $ttlMinutes }} دقیقه است.
                                        </div>
                                        <div style="color:#cbd5e1;font-size:12px;">
                                            به دلایل امنیتی این کد را در اختیار دیگران قرار ندهید. اگر شما این درخواست را ثبت نکرده‌اید، می‌توانید با خیال راحت این ایمیل را نادیده بگیرید.
                                        </div>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td style="background-color:#020617;border-top:1px solid #1e293b;padding:18px 28px;text-align:center;">
                            @if (! empty($email))
                                <div style="font-size:11px;color:#64748b;margin-bottom:6px;">
                                    این پیام برای آدرس ایمیل <span dir="ltr" style="direction:ltr;unicode-bidi:isolate;color:#94a3b8;font-family:monospace;">{{ $email }}</span> ارسال شده است.
                                </div>
                            @endif
                            <div style="font-size:12px;color:#94a3b8;">
                                <a href="{{ $appUrl }}" style="color:#f59e0b;text-decoration:none;font-weight:700;">airlinex.ir</a>
                                &nbsp;&bull;&nbsp;
                                مرکز فرماندهی ایرلاینز
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
