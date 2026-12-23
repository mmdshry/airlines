<?php

namespace App\Livewire\Academy;

use App\Enums\AiDifficultyEnum;
use App\Enums\AiPersonaEnum;
use App\Enums\AtcRequestTypeEnum;
use App\Enums\EmergencyTypeEnum;
use App\Livewire\Concerns\HasGameFeedback;
use App\Services\OnboardingMissionService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class FlightAcademy extends Component
{
    use HasGameFeedback;

    public string $chapter = 'chess-start';

    public string $search = '';

    public function mount(?string $chapter = null): void
    {
        $slugs = array_column($this->chaptersMeta(), 'slug');
        if ($chapter && in_array($chapter, $slugs, true)) {
            $this->chapter = $chapter;
        }
    }

    public function selectChapter(string $slug): void
    {
        $slugs = array_column($this->chaptersMeta(), 'slug');
        if (in_array($slug, $slugs, true)) {
            $this->chapter = $slug;
            $this->search = '';
        }
    }

    public function resetTour(OnboardingMissionService $missions): void
    {
        $user = auth()->user();
        if (! $user) {
            return;
        }

        $missions->reset($user);
        $this->notifySuccess('تور آموزشی ۱۰ مأموریتی با موفقیت بازنشانی شد! با ورود به مسابقه، راهنمای گام‌به‌گام دوباره فعال می‌شود.');
    }

    /**
     * Returns metadata for all 12 Flight Academy chapters.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function chaptersMeta(): array
    {
        $g = config('game', []);
        $startingCash = number_format((int) ($g['starting_cash'] ?? 50_000_000));
        $presets = $g['singleplayer']['presets'] ?? [];
        $cabin = $g['cabin_layouts'] ?? [];
        $fuel = $g['fuel'] ?? [];
        $maint = $g['maintenance'] ?? [];
        $modules = $g['airport_modules'] ?? [];
        $seasons = $g['seasons'] ?? [];
        $fees = $g['airport_fees'] ?? [];
        $lease = $g['lease'] ?? [];
        $finance = $g['finance'] ?? [];
        $comp = $g['competition'] ?? [];
        $atc = $g['atc_requests'] ?? [];
        $tcas = $g['tcas'] ?? [];
        $emg = $g['emergency'] ?? [];
        $dip = $g['diplomacy'] ?? [];
        $notam = $g['notam'] ?? [];
        $airspace = $g['airspace'] ?? [];

        return [
            [
                'number' => 1,
                'slug' => 'chess-start',
                'title' => 'شروع سریع، قانون شطرنج، پریست‌ها و سرعت زمان',
                'short_title' => 'شروع و قانون شطرنج',
                'level' => 'مبتدی',
                'level_badge' => 'badge-success',
                'icon' => 'scale',
                'calculator' => null,
                'keywords' => 'شروع قانون شطرنج net worth ارزش خالص سرعت زمان 1x 240x preset تک نفره چند نفره استراتژی',
                'summary' => 'آشنایی با قواعد پایه مسابقه، برابری ۱۰۰٪ شطرنجی، سرعت زمان از 1x تا 240x، تقویم ۴فصلی و ۵ مسیر اصلی پیروزی.',
                'sections' => [
                    [
                        'title' => 'قانون شطرنج (۱۰۰٪ متقارن و بدون Pay-to-Win)',
                        'body' => "در ایرلاینز کامند هیچ مزیت پنهانی بین کشورها وجود ندارد. تمام ۲۰ هاب جهانی در شروع مسابقه دقیقاً با شرایط برابر وارد میدان می‌شوند: سرمایه اولیه چندنفره \${$startingCash}، یک فروند هواپیمای پایه (Boeing 737-700) و فرودگاه سطح ۱ با ۶ اسلات آزاد (۴ اسلات مسافری + ۲ اسلات باری). معیار قطعی قهرمانی در پایان مسابقه، بالاترین «ارزش خالص کل» (Net Worth) است.",
                        'formula' => 'Net Worth = Cash + Depreciated Fleet Value + (85% × Airport Upgrades) - Bank Loan Balance',
                        'bullets' => [
                            'فرودگاه‌های بدون بازیکن (بی‌طرف دولتی) با تعرفه استاندارد فعال هستند تا از دقیقه اول مسیر بین‌المللی باز کنید.',
                            'موجودی نقد شما محرمانه است، اما ارزش خالص، اندازه ناوگان، سطح فرودگاه و قیمت بلیط شما در اتاق شفاف است.',
                            'مسابقات چندنفره در بازه‌های ۲، ۴ و ۷ روز واقعی (۱۲۰ تا ۴۲۰ روز بازی در سرعت 60x) برگزار می‌شوند.',
                        ],
                    ],
                    [
                        'title' => 'کنترل سرعت زمان (1x تا 240x) و پریست‌های تک‌نفره',
                        'body' => 'در حالت تک‌نفره (Singleplayer) می‌توانید مسابقه را در هر لحظه متوقف (Pause) کنید و سرعت را روی ۶ پله دقیق تنظیم نمایید: 1x (زمان واقعی)، 10x، 30x، 60x (۱ دقیقه واقعی = ۱ ساعت بازی)، 120x و 240x. همچنین ۴ پریست آغازین از «استارتاپ سخت» ($30M) تا «غول هوانوردی» ($150M) در دسترس است.',
                        'table' => [
                            'headers' => ['پریست شروع', 'سرمایه اولیه', 'ناوگان آغازین', 'سطح فرودگاه'],
                            'rows' => array_map(fn ($p): array => [
                                (string) ($p['label_fa'] ?? ''),
                                '$'.number_format((int) ($p['starting_cash'] ?? 0)),
                                (string) ($g['singleplayer']['fleet_profiles'][$p['fleet_profile'] ?? '']['label_fa'] ?? ''),
                                'سطح '.(int) ($p['airport_level'] ?? 1),
                            ], array_values($presets)),
                        ],
                    ],
                    [
                        'title' => '۵ مسیر استراتژیک پیروزی برای فرماندهان',
                        'body' => 'هیچ نسخه واحدی برای قهرمانی نیست؛ بسته به موقعیت جغرافیایی هاب و رفتار رقبا می‌توانید یکی از ۵ رویکرد اصلی یا ترکیبی از آن‌ها را اجرا کنید:',
                        'bullets' => [
                            '۱) ایرلاین ارزان‌قیمت پرتکرار (LCC): چیدمان تمام‌اکونومی، بلیط زیر قیمت مرجع و گردش نقدی سریع.',
                            '۲) پرچم‌دار لوکس و VIP: پهن‌پیکرهای مدرن (A350 / 787)، جت‌های شخصی و Concorde با حاشیه سود نجومی.',
                            '۳) امپراتوری باربری (Cargo & P2F): ناوگان باری اختصاصی + تبدیل P2F + زنجیره سرد + تابلوی چارتر بار.',
                            '۴) سلطان هاب و ترانزیت: توسعه باند و ترمینال، کاهش عوارض برای جذب رقبا و کسب درآمد مستمر فرودگاهی.',
                            '۵) دیپلمات و تاجر ناوگان: ساخت اتحاد (Alliance)، اجاره LRF، قرارداد انحصاری و تحریم هدفمند.',
                        ],
                        'tip' => 'در ۲۰ دقیقه اول هر مسابقه، نقدینگی را صرف خرید هواپیمای دوم با نقد کامل نکنید! با اجاره Dry (۰٫۸۵٪ ماهانه) دو برابر سریع‌تر خط پروازی فعال بسازید و جریان نقدی مثبت ایجاد کنید.',
                    ],
                ],
            ],
            [
                'number' => 2,
                'slug' => 'aircraft-catalog',
                'title' => 'کاتالوگ ۱۳۶ هواپیما، فیزیک کابین و چیدمان صندلی',
                'short_title' => '۱۳۶ هواپیما و کابین',
                'level' => 'مبتدی',
                'level_badge' => 'badge-success',
                'icon' => 'plane',
                'calculator' => null,
                'keywords' => '136 کاتالوگ هواپیما cabin layout retrofit max_exit_seats LCC luxury all_vip footprint صندلی',
                'summary' => 'شناخت ۶ دسته هواپیمای واقعی، تفاوت نسل‌های مدرن و کلاسیک، فیزیک واقعی فضای صندلی (1.0x / 2.2x / 4.0x) و قوانین پیکربندی کابین.',
                'sections' => [
                    [
                        'title' => '۶ رده هواپیما و اثر نسل بر استهلاک و سوخت',
                        'body' => 'کاتالوگ بازی شامل ۱۳۶ مدل واقعی هوانوردی در ۶ دسته است: منطقه‌ای (Regional)، باریک‌پیکر (Narrowbody)، پهن‌پیکر (Widebody)، باری خالص (Cargo Freighter)، جت خصوصی (Private Jet) و فراصوت (Supersonic مانند Concorde). هواپیماهای مدرن (مثل A321XLR, A350-1000, B787-9) مصرف سوخت و نرخ استهلاک بسیار کمتری نسبت به کلاسیک‌ها دارند.',
                        'bullets' => [
                            'بهای خرید بر اساس ارزش واقعی بازار است و ارزش مستهلک‌شده ناوگان هر ساعت پروازی و متناسب با سلامت بدنه به‌روز می‌شود.',
                            'بخش «کلاسیک و کارکرده (Used Market)» امکان خرید هواپیما با تخفیف چشمگیر (۵۵٪ تا ۱۳۵٪ ارزش بازار بسته به سلامت) را می‌دهد — مناسب زمانی که شاخص سوخت زیر 0.90x است.',
                            'ابزار «مقایسه کنار هم تا ۳ مدل» در آشیانه ناوگان، طول باند مورد نیاز، ماخ کروز، Max Payload و هزینه خدمه را روبه‌روی هم می‌گذارد.',
                        ],
                    ],
                    [
                        'title' => 'فیزیک واقعی فضای صندلی (Seat Footprint) و سقف خروجی اضطراری',
                        'body' => 'ظرفیت کابین در ایرلاینز کامند عددی دلخواه نیست؛ هر صندلی بیزنس ۲٫۲ برابر و هر سوئیت VIP/First دقیقاً ۴٫۰ برابر یک صندلی اکونومی فضا اشغال می‌کند. در حالت LCC (تمام‌اکونومی) ظرفیت تا سقف گواهی‌شده خروجی‌های اضطراری هواپیما (max_exit_seats) افزایش می‌یابد.',
                        'formula' => 'Used Cabin Floor = (Eco × 1.0) + (Biz × 2.2) + (VIP × 4.0)  ≤  Certified Cabin Footprint',
                        'table' => [
                            'headers' => ['چیدمان کابین', 'آسایش (Comfort)', 'ضریب زمان توقف', 'ضریب OpEx', 'کاربرد اصلی'],
                            'rows' => [
                                ['تمام‌اکونومی (LCC)', (string) ($cabin['lcc']['comfort_delta'] ?? -12), (string) ($cabin['lcc']['turnaround_multiplier'] ?? 0.88).'x', (string) ($cabin['lcc']['opex_multiplier'] ?? 0.93).'x', 'سقف max_exit_seats برای جنگ قیمتی'],
                                ['متعادل (Standard)', '0', '1.00x', '1.00x', 'ترکیب ۶۸٪ Eco / ۱۴٪ Biz / ۲٪ VIP'],
                                ['لوکس و بیزنس (Luxury)', '+'.(int) ($cabin['luxury']['comfort_delta'] ?? 18), (string) ($cabin['luxury']['turnaround_multiplier'] ?? 1.12).'x', (string) ($cabin['luxury']['opex_multiplier'] ?? 1.14).'x', 'مسیرهای تجاری پرتقاضای بیزنس و VIP'],
                                ['تمام VIP تجاری (All-VIP)', '+'.(int) ($cabin['all_vip']['comfort_delta'] ?? 28), (string) ($cabin['all_vip']['turnaround_multiplier'] ?? 1.10).'x', (string) ($cabin['all_vip']['opex_multiplier'] ?? 1.22).'x', 'مجاز به انجام مأموریت‌های چارتر VIP'],
                                ['جت شخصی (VIP Private)', '+'.(int) ($cabin['vip_private']['comfort_delta'] ?? 15), '0.90x', '1.00x', 'مخصوص جت‌های خصوصی و چارتر VIP'],
                                ['باری خالص (Cargo Only)', '0', '1.00x', '1.00x', 'فقط هواپیماهای باری و تبدیل‌شده P2F'],
                            ],
                        ],
                    ],
                    [
                        'title' => 'هزینه و زمان بازآرایی کابین (Cabin Retrofit)',
                        'body' => 'تغییر چیدمان کابین (Retrofit) روی هواپیمای آزاد (Idle) معادل '.round(((float) ($cabin['retrofit_cost_ratio'] ?? 0.035)) * 100, 1).'٪ قیمت بازار هواپیما هزینه دارد و '.(int) ($cabin['retrofit_game_minutes'] ?? 180).' دقیقه زمان بازی طول می‌کشد.',
                        'tip' => 'تبدیل یک هواپیمای باریک‌پیکر ارزان‌قیمت به چیدمان «تمام VIP تجاری (All-VIP)» راهی هوشمندانه برای ورود به بازار پرسود چارترهای VIP بدون خرید جت شخصی گران‌قیمت است!',
                    ],
                ],
            ],
            [
                'number' => 3,
                'slug' => 'pax-cargo-separation',
                'title' => 'تفکیک مطلق مسافری/VIP از باری (CARGO) و حقوق ترافیکی',
                'short_title' => 'تفکیک مسافری و باری',
                'level' => 'مبتدی',
                'level_badge' => 'badge-success',
                'icon' => 'box',
                'calculator' => null,
                'keywords' => 'تفکیک مسافری باری belly cargo freighter p2f traffic rights passenger_rights cargo_rights ferry',
                'summary' => 'قانون طلایی بدون بار زیرکف (Zero Belly Cargo)، حقوق ترافیکی مجزا در قراردادها و قانون عدم تله‌پورت (Ferry Flight).',
                'sections' => [
                    [
                        'title' => 'قانون صفر بار زیرکف (Zero Belly Cargo)',
                        'body' => 'برای ایجاد عمق استراتژیک واقعی و جلوگیری از یکنواختی، پروازهای مسافری و باری ۱۰۰٪ از هم جدا هستند. یک هواپیمای مسافری هرگز بار تجاری حمل نمی‌کند و یک هواپیمای باری (Freighter یا P2F) هرگز مسافر سوار نمی‌کند. انتخاب هواپیما در فرم عملیات پرواز، حالت خط را خودکار روی یکی از ۳ وضعیت قفل می‌کند:',
                        'bullets' => [
                            '✈ مسافری عادی (PASSENGER / REGULAR): حمل مسافر اکونومی، بیزنس و VIP (قیمت‌گذاری ۳ کلاسه).',
                            '👑 VIP اختصاصی (PASSENGER / VIP): فقط جت‌های خصوصی و کابین All-VIP (حمل مسافران VIP و چارترهای ویژه).',
                            '📦 باری خالص (CARGO): فقط هواپیماهای Freighter کارخانه‌ای و هواپیماهای مسافری تبدیل‌شده به باری (P2F) برای بار عمومی و اکسپرس.',
                        ],
                    ],
                    [
                        'title' => 'تفکیک حقوق ترافیکی (Traffic Rights) و اسلات‌های فرودگاهی',
                        'body' => 'هنگام امضای قرارداد مسیر می‌توانید «حق پرواز مسافری/VIP» (passenger_rights)، «حق پرواز باری» (cargo_rights) یا هر دو را انتخاب کنید. به همین ترتیب، اسلات‌های هر فرودگاه نیز به دو استخر مجزا تقسیم می‌شوند (مثلاً در سطح ۱: ۴ اسلات مسافری و ۲ اسلات باری).',
                        'bullets' => [
                            'اگر قراردادی فقط حق مسافری داشته باشد، سیستم اجازه قرار دادن هواپیمای باری روی آن مسیر را نمی‌دهد.',
                            'ترمینال مسافری فقط تقاضای مسافر/VIP را تقویت می‌کند و پایانه بار/سردخانه منحصراً برای پروازهای باری است.',
                        ],
                    ],
                    [
                        'title' => 'قانون عدم تله‌پورت و پرواز انتقال خالی (Ferry Flight)',
                        'body' => 'هر هواپیما در لحظه دقیقاً در یک فرودگاه فیزیکی پارک شده است. برای شروع خط جدید روی مسیری که هواپیما در هیچ‌کدام از دو سر آن نیست (یا پس از فرود اضطراری در یکی از ۷۷ فرودگاه جایگزین)، باید یک پرواز انتقال خالی (Ferry) روی رادار انجام شود تا هواپیما فیزیکی جابه‌جا گردد.',
                        'tip' => 'قبل از بستن قرارداد انحصاری، بررسی کنید آیا قصد دارید انحصار را در بازار مسافری بگیرید یا باری؛ بسیاری از رقبا بازار باری را نادیده می‌گیرند و سودآورترین کریدورهای خالی در اختیار باربری است.',
                    ],
                ],
            ],
            [
                'number' => 4,
                'slug' => 'payload-fuel-mro',
                'title' => 'منحنی Payload-Range، سوخت ICAO، استهلاک FH+FC، MRO و P2F',
                'short_title' => 'سوخت ICAO، MRO و P2F',
                'level' => 'متوسط',
                'level_badge' => 'badge-info',
                'icon' => 'compass',
                'calculator' => 'fuel_payload',
                'keywords' => 'payload range icao fuel reserve contingency alternate final 30 45 mayday check a c d mro p2f fh fc wear',
                'summary' => 'موازنه واقعی وزن سوخت و محموله، فرمول کامل ذخیره سوخت ICAO، مدیریت سلامت FH+FC، چک‌های MRO و تبدیل مسافری به باری (P2F).',
                'sections' => [
                    [
                        'title' => 'منحنی Payload-Range (موازنه وزن سوخت با مسافر/بار)',
                        'body' => 'حداکثر وزن برخاست (MTOW) ثابت است! در مسیرهای نزدیک به حداکثر بُرد هواپیما، پر کردن باک سوخت باعث کاهش ظرفیت مجاز محموله (Payload) می‌شود تا وزن کل از MTOW تجاوز نکند. این دقیقاً همان فیزیک واقعی هوانوردی است که انتخاب ذخیره سوخت ۱۵٪ در برابر ۲۵٪ را به یک تصمیم حیاتی تبدیل می‌کند.',
                        'formula' => 'Available Payload = min(Max Payload, MTOW - OEW - Total Loaded Fuel)',
                    ],
                    [
                        'title' => 'فرمول رسمی ذخیره سوخت ICAO و آستانه‌های اضطراری',
                        'body' => 'سوخت بارگیری هر پرواز شامل ۴ لایه استاندارد ICAO به علاوه درصد احتیاطی انتخابی شما ('.implode('٪ / ', $fuel['allowed_reserve_pcts'] ?? [10, 15, 25]).'٪) است:',
                        'formula' => 'ICAO Fuel = Trip Fuel + 5% Contingency + Alternate (350 km) + Final Reserve (30m Jet / 45m Prop)',
                        'bullets' => [
                            'حداقل سوخت مجاز (MINIMUM FUEL): وقتی مداومت سوخت باقیمانده زیر '.(int) ($fuel['minimum_fuel_margin_minutes'] ?? 45).' دقیقه بازی برسد، اخطار مخابره می‌شود.',
                            'وضعیت بحرانی MAYDAY FUEL (Squawk 7700): زیر '.(int) ($fuel['mayday_fuel_margin_minutes'] ?? 30).' دقیقه یا '.(float) ($fuel['mayday_threshold_pct'] ?? 8).'٪ باک — نیاز به فرود اضطراری فوری!',
                            'سوخت در حالت Holding Pattern با نرخ بهینه '.round(((float) ($fuel['holding_burn_ratio'] ?? 0.68)) * 100).'٪ مصرف کروز می‌سوزد.',
                            'اگر سلامت بدنه زیر '.(float) ($fuel['neglect_leak_condition_threshold'] ?? 25).'٪ بیفتد، خطر نشت سوخت و بحران در پرواز به‌شدت بالا می‌رود.',
                        ],
                    ],
                    [
                        'title' => 'استهلاک دوگانه (FH + FC)، تعمیرات Check A / C / D و تبدیل P2F',
                        'body' => 'فرسودگی هواپیما هم به ساعت پرواز (Flight Hours) و هم به تعداد نشست‌وبرخاست (Flight Cycles) وابسته است؛ بنابراین مسیرهای خیلی کوتاه استهلاک سیکلی بالاتری ایجاد می‌کنند. نرخ استهلاک پایه برای هواپیماهای مدرن ('.($maint['wear_per_flight_hour_modern'] ?? 0.08).'/FH + '.($maint['wear_per_flight_cycle_modern'] ?? 0.12).'/FC) کمتر از کلاسیک و فراصوت است.',
                        'table' => [
                            'headers' => ['نوع سرویس MRO', 'بازگردانی سلامت', 'مدت زمان بازی', 'نسبت هزینه به قیمت بازار', 'توضیح'],
                            'rows' => [
                                ['Check A (سرویس سبک)', '+'.(int) ($maint['check_a_restore'] ?? 35).'%', (int) ($maint['check_a_game_minutes'] ?? 360).' دقیقه', round(((float) ($maint['check_a_cost_ratio'] ?? 0.0045)) * 100, 2).'%', 'پیشنهادی هر ~'.(int) ($maint['check_a_interval_fh_default'] ?? 500).' FH'],
                                ['Check C (اورهال میان‌دوره)', 'تا '.(int) ($maint['check_c_restore'] ?? 100).'%', (int) ($maint['check_c_game_minutes'] ?? 1440).' دقیقه', round(((float) ($maint['check_c_cost_ratio'] ?? 0.022)) * 100, 2).'%', 'پیشنهادی هر ~'.(int) ($maint['check_c_interval_fh_default'] ?? 6000).' FH'],
                                ['Check D (بازسازی کامل بدنه)', 'تا '.(int) ($maint['check_d_restore'] ?? 100).'%', (int) ($maint['check_d_game_minutes'] ?? 2880).' دقیقه', round(((float) ($maint['check_d_cost_ratio'] ?? 0.048)) * 100, 2).'%', 'بازسازی عمیق ناوگان فرسوده'],
                            ],
                        ],
                        'tip' => 'آشیانه MRO سطح ۲ مجوز دائمی «تبدیل مسافری به باری (P2F)» را باز می‌کند! خرید یک B767 یا A330 کارکرده ارزان و تبدیل آن به P2F اغلب نصف قیمت خرید یک Freighter نو تمام می‌شود.',
                    ],
                ],
            ],
            [
                'number' => 5,
                'slug' => 'airports-ils',
                'title' => 'فرودگاه‌ها، طول باند، ILS Cat I–IIIc و ۴ ماژول ارتقا',
                'short_title' => 'فرودگاه، باند و ILS',
                'level' => 'متوسط',
                'level_badge' => 'badge-info',
                'icon' => 'runway',
                'calculator' => 'runway',
                'keywords' => 'فرودگاه باند runway ils cat i ii iiia iiic wet contaminated mro terminal cargo cold chain اسلات',
                'summary' => 'قوانین طول باند متری، اثر ارتفاع و باند خیس/برفی، سیستم ناوبری ILS در مه غلیظ و جدول کامل ۴ ماژول ارتقای فرودگاه.',
                'sections' => [
                    [
                        'title' => 'فیزیک طول باند، سطح خیس/آلوده و حداقل دید ILS',
                        'body' => 'هواپیماهای سنگین (مانند B747, A380, B777) برای برخاست و فرود ایمن نیازمند باندهای طولانی‌تر هستند. ارتفاع فرودگاه از سطح دریا (Density Altitude)، سطح باند خیس ('.($emg['wet_runway_factor'] ?? 1.15).'x) یا برفی/آلوده ('.($emg['contaminated_runway_factor'] ?? 1.35).'x) و نقص هیدرولیک ('.($emg['hydraulic_landing_runway_factor'] ?? 1.30).'x) مسافت مورد نیاز فرود را افزایش می‌دهند.',
                        'formula' => 'Required Runway = Base Runway × (1 + 0.07 × Elevation_ft / 1000) × Surface Factor × Emergency Factor',
                        'bullets' => [
                            'اگر دید افقی METAR کمتر از حداقل دید ILS فرودگاه باشد، پرواز نمی‌تواند فرود بیاید و وارد مدار Holding یا Diversion می‌شود!',
                            'ارتقای باند به سطح ۲ (CAT II: دید ۳۵۰متر)، سطح ۳ (CAT IIIa: ۲۰۰متر) و سطح ۴ (CAT IIIc: دید صفر / تمام‌جوی) عملیات شما را در زمستان بی‌توقف می‌کند.',
                        ],
                    ],
                    [
                        'title' => 'جدول کامل ۴ ماژول ارتقای فرودگاه (سطح ۱ تا ۴)',
                        'body' => 'هر فرودگاه دارای ۴ ماژول مستقل است و ۸۵٪ کل سرمایه‌گذاری ارتقا مستقیم به ارزش خالص (Net Worth) شما اضافه می‌شود:',
                        'table' => [
                            'headers' => ['ماژول', 'سطح ۱ (پایه)', 'سطح ۲', 'سطح ۳', 'سطح ۴ (مگاهاب)'],
                            'rows' => [
                                [
                                    '۱. باند و ILS/ATC',
                                    '6 اسلات (4P/2C) • CAT I (800m)',
                                    '$'.number_format((int) ($modules['runway_atc'][2]['cost'] ?? 12_000_000)).' • 12 اسلات • باند موازی • CAT II',
                                    '$'.number_format((int) ($modules['runway_atc'][3]['cost'] ?? 28_000_000)).' • 20 اسلات • CAT IIIa',
                                    '$'.number_format((int) ($modules['runway_atc'][4]['cost'] ?? 55_000_000)).' • 32 اسلات • CAT IIIc (0m)',
                                ],
                                [
                                    '۲. ترمینال مسافر و VIP',
                                    'ضریب 1.0x • 6 گیت',
                                    '$'.number_format((int) ($modules['passenger_terminal'][2]['cost'] ?? 10_000_000)).' • 1.30x مسافر / 1.45x VIP',
                                    '$'.number_format((int) ($modules['passenger_terminal'][3]['cost'] ?? 24_000_000)).' • 1.70x مسافر / 2.00x VIP',
                                    '$'.number_format((int) ($modules['passenger_terminal'][4]['cost'] ?? 48_000_000)).' • 2.20x مسافر / 2.80x VIP',
                                ],
                                [
                                    '۳. پایانه بار و زنجیره سرد',
                                    '1.0x بار • سردخانه 25%',
                                    '$'.number_format((int) ($modules['cargo_terminal'][2]['cost'] ?? 9_000_000)).' • 1.40x بار • سردخانه 55%',
                                    '$'.number_format((int) ($modules['cargo_terminal'][3]['cost'] ?? 22_000_000)).' • 1.90x بار • سردخانه 82%',
                                    '$'.number_format((int) ($modules['cargo_terminal'][4]['cost'] ?? 44_000_000)).' • 2.60x بار • سردخانه 100%',
                                ],
                                [
                                    '۴. آشیانه MRO و P2F',
                                    'تخفیف 0% • P2F قفل',
                                    '$'.number_format((int) ($modules['mro_hangar'][2]['cost'] ?? 8_500_000)).' • تخفیف 15% • بازشدن P2F',
                                    '$'.number_format((int) ($modules['mro_hangar'][3]['cost'] ?? 20_000_000)).' • تخفیف 28% • P2F -12%',
                                    '$'.number_format((int) ($modules['mro_hangar'][4]['cost'] ?? 42_000_000)).' • تخفیف 40% • سرعت +50%',
                                ],
                            ],
                        ],
                        'tip' => 'ارتقای باند به سطح ۲ نه تنها اسلات‌های شما را دو برابر می‌کند، بلکه باند موازی (Parallel Runway) می‌سازد که گلوگاه ترافیک را در اوج پروازها از بین می‌برد.',
                    ],
                ],
            ],
            [
                'number' => 6,
                'slug' => 'weather-metar',
                'title' => 'هواشناسی METAR، جت‌استریم، طوفان‌ها، فصل‌های نیم‌کره‌ای و شاخص سوخت',
                'short_title' => 'هواشناسی METAR و فصل‌ها',
                'level' => 'متوسط',
                'level_badge' => 'badge-info',
                'icon' => 'compass',
                'calculator' => null,
                'keywords' => 'metar باد jetstream headwind tailwind storm طوفان فصل تابستان زمستان fuel index شاخص سوخت نیمکره',
                'summary' => 'خواندن کد METAR، تأثیر باد موافق و مخالف روی سرعت و سوخت، سلول‌های طوفان زنده، تقاضای فصلی نیم‌کره‌ای و چرخه قیمت سوخت.',
                'sections' => [
                    [
                        'title' => 'گزارش زنده METAR و انتخاب خودکار باند مقابل باد',
                        'body' => 'هر فرودگاه دارای گزارش METAR پویا شامل جهت و سرعت باد، تندباد (Gust)، دید افقی (Visibility)، وضعیت سطح باند (DRY / WET / CONTAMINATED)، فشار QNH و دما است. برج مراقبت به‌صورت خودکار باند فعال را مقابل باد (Headwind) انتخاب می‌کند تا ایمنی تیک‌آف و فرود حداکثر باشد.',
                        'bullets' => [
                            'باد موافق (Tailwind +kt) در ارتفاع کروز سرعت زمینی (GS) را افزایش و زمان/سوخت سفر را کاهش می‌دهد.',
                            'باد مخالف شدید (Headwind -kt) مصرف سوخت را بالا می‌برد — در زمستان انتخاب ذخیره سوخت ۱۵٪ یا ۲۵٪ از MAYDAY FUEL جلوگیری می‌کند.',
                            'سلول‌های طوفان فعال روی رادار حرکت می‌کنند؛ در صورت تلاقی با مسیر پیش‌رو می‌توانید از عرشه فرمان خلبان دستور «انحراف از طوفان» بدهید.',
                        ],
                    ],
                    [
                        'title' => 'تقاضای فصلی نیم‌کره‌ای (Hemisphere-Aware Seasons)',
                        'body' => 'موتور تقاضا نیم‌کره شمالی و جنوبی را تشخیص می‌دهد (مثلاً تابستان اروپا هم‌زمان با زمستان سیدنی و سائوپائولو است). شناخت ضرایب فصلی به شما کمک می‌کند نرخ بلیط و ناوگان را پیشاپیش بچینید:',
                        'table' => [
                            'headers' => ['فصل بازی', 'ضریب مسافر عادی', 'ضریب مسافر VIP', 'ضریب تقاضای بار (Cargo)'],
                            'rows' => array_map(fn ($s): array => [
                                (string) ($s['label_fa'] ?? ''),
                                (string) ($s['pax'] ?? 1.0).'x',
                                (string) ($s['vip'] ?? 1.0).'x',
                                (string) ($s['cargo'] ?? 1.0).'x',
                            ], array_values($seasons)),
                        ],
                    ],
                    [
                        'title' => 'شاخص جهانی سوخت ('.number_format((float) ($finance['fuel_index_min'] ?? 0.70), 2).'x تا '.number_format((float) ($finance['fuel_index_max'] ?? 1.80), 2).'x)',
                        'body' => 'قیمت پایه سوخت '.number_format((float) ($finance['base_fuel_price_per_kg'] ?? 0.85), 2).' دلار بر کیلوگرم است که در شاخص جهانی سوخت ضرب می‌شود. در جهش‌های بالای 1.25x، هواپیماهای مدرن (A320neo / B787 / A350) و حالت پرواز ECON مزیت رقابتی ویرانگری دارند؛ در افت زیر 0.90x هواپیماهای کلاسیک کارکرده سود خالص فوق‌العاده‌ای می‌سازند.',
                    ],
                ],
            ],
            [
                'number' => 7,
                'slug' => 'economy-fees-lrf',
                'title' => 'اقتصاد واقعی (بدون RevShare)، عوارض فرودگاهی/Eurocontrol، اجاره LRF و وام',
                'short_title' => 'اقتصاد، عوارض و اجاره LRF',
                'level' => 'متوسط',
                'level_badge' => 'badge-info',
                'icon' => 'bank',
                'calculator' => 'economy_lrf',
                'keywords' => 'اقتصاد عوارض landing fee eurocontrol overflight nav lrf dry wet acmi deposit وام loan apr bankruptcy shield',
                'summary' => 'ساختار ۱۰۰٪ واقعی هزینه‌های هوانوردی (صفر Revenue Share)، فرمول ناوبری Eurocontrol، مقایسه اجاره Dry و Wet، وام 7.5% APR و سپر ورشکستگی.',
                'sections' => [
                    [
                        'title' => 'حذف Revenue Share و ساختار واقعی ۷ قلم هزینه پرواز',
                        'body' => 'برخلاف بازی‌های آرکید، هیچ فرودگاهی درصد درآمد بلیط شما را نمی‌گیرد (Revenue Share = 0%). تمام عوارض دقیقاً مشابه استاندارد بین‌المللی هوانوردی محاسبه می‌شوند و پرواز از/به هاب خانگی شما شامل ۵۰٪ تخفیف عوارض فرودگاهی (Home Hub Discount) است:',
                        'formula' => 'Eurocontrol Overflight Fee = sqrt(MTOW_tons / 50) × (Distance_km / 100) × $'.number_format((float) ($fees['overflight_nav_unit_rate'] ?? 65.0), 0),
                        'bullets' => [
                            'عوارض فرود (Landing Fee): $'.(int) ($fees['landing_fee_per_ton']['min'] ?? 8).' تا $'.(int) ($fees['landing_fee_per_ton']['max'] ?? 32).' به ازای هر تن MTOW (پیش‌فرض دولتی $'.(int) ($fees['landing_fee_per_ton']['default'] ?? 14).'/t).',
                            'عوارض ترمینال مسافر: $'.(int) ($fees['pax_terminal_fee_per_pax']['min'] ?? 12).' تا $'.(int) ($fees['pax_terminal_fee_per_pax']['max'] ?? 65).' به ازای هر مسافر (VIP ضریب '.($fees['pax_terminal_fee_per_pax']['vip_multiplier'] ?? 2.0).'x).',
                            'هندلینگ پایانه بار: $'.(int) ($fees['cargo_handling_fee_per_ton']['min'] ?? 50).' تا $'.(int) ($fees['cargo_handling_fee_per_ton']['max'] ?? 190).' به ازای هر تن (اکسپرس ضریب '.($fees['cargo_handling_fee_per_ton']['express_multiplier'] ?? 1.35).'x).',
                            'کترینگ کابین: اکونومی $'.(int) ($fees['catering_handling_per_pax']['economy'] ?? 14).'، بیزنس $'.(int) ($fees['catering_handling_per_pax']['business'] ?? 48).' و VIP معادل $'.(int) ($fees['catering_handling_per_pax']['vip'] ?? 125).' به ازای هر مسافر.',
                            'پارکینگ گیت ساعتی: منطقه‌ای $'.(int) ($fees['gate_parking_fee_per_hour']['regional'] ?? 220).'، باریک‌پیکر $'.(int) ($fees['gate_parking_fee_per_hour']['narrowbody'] ?? 380).'، باری $'.(int) ($fees['gate_parking_fee_per_hour']['cargo'] ?? 620).' و پهن‌پیکر $'.(int) ($fees['gate_parking_fee_per_hour']['widebody'] ?? 750).'.',
                        ],
                    ],
                    [
                        'title' => 'اجاره ناوگان بر مبنای LRF: تفاوت Dry Lease و Wet Lease (ACMI)',
                        'body' => 'ضریب اجاره ماهانه (Lease Rate Factor) بر پایه ارزش بازار هواپیما محاسبه و به نرخ ساعتی ('.(int) ($lease['hours_per_month'] ?? 720).' ساعت در ماه) تبدیل می‌شود. هر دو نوع اجاره نیازمند '.(int) ($lease['deposit_months'] ?? 2).' ماه ودیعه قابل بازگشت (Refundable Deposit) هنگام بازگردانی سالم هواپیما هستند.',
                        'table' => [
                            'headers' => ['نوع اجاره', 'نرخ ماهانه (LRF)', 'ودیعه قابل استرداد', 'هزینه‌های تحت پوشش موجر (Lessor)'],
                            'rows' => [
                                ['اجاره خشک (Dry Lease)', round(((float) ($lease['monthly_lrf_dry'] ?? 0.0085)) * 100, 2).'% ارزش بازار / ماه', (int) ($lease['deposit_months'] ?? 2).' ماه اجاره', 'فقط بدنه هواپیما (خدمه، MRO و بیمه با مستأجر)'],
                                ['اجاره مرطوب (Wet / ACMI)', round(((float) ($lease['monthly_lrf_wet'] ?? 0.0135)) * 100, 2).'% ارزش بازار / ماه', (int) ($lease['deposit_months'] ?? 2).' ماه اجاره', 'خدمه (Crew) + تعمیرات دوره‌ای (MRO) + بیمه بدنه (Insurance)'],
                            ],
                        ],
                    ],
                    [
                        'title' => 'وام بانکی ('.round(((float) ($finance['emergency_loan_annual_interest_rate'] ?? 0.075)) * 100, 1).'% APR) و سپر ۲۴ساعته ضدورشکستگی',
                        'body' => 'تا سقف '.round(((float) ($finance['emergency_loan_max_equity_ratio'] ?? 0.40)) * 100).'٪ ارزش خالص می‌توانید وام بانکی با بهره سالانه '.round(((float) ($finance['emergency_loan_annual_interest_rate'] ?? 0.075)) * 100, 1).'٪ ('.round(((float) ($finance['emergency_loan_monthly_interest_rate'] ?? 0.00625)) * 100, 3).'٪ ماهانه) دریافت کنید. اگر نقدینگی منفی شود، «سپر ضدورشکستگی» به مدت '.(int) ($finance['grace_period_game_hours'] ?? 24).' ساعت بازی فرصت بازسازی و فروش دارایی می‌دهد.',
                        'tip' => 'برای تست سریع یک مسیر جدید یا فصل پیک تابستان، Wet Lease ریسک تعمیرات و خدمه را به صفر می‌رساند و پس از اتمام فصل ودیعه شما برمی‌گردد.',
                    ],
                ],
            ],
            [
                'number' => 8,
                'slug' => 'competition-hub',
                'title' => 'موتور رقابت Softmax پنج‌بخشی و استراتژی هاب ترانزیت (1-Stop)',
                'short_title' => 'رقابت Softmax و هاب ترانزیت',
                'level' => 'پیشرفته',
                'level_badge' => 'badge-warning text-slate-950',
                'icon' => 'chart',
                'calculator' => null,
                'keywords' => 'softmax رقابت سهم بازار market share walk away economy business vip general express cargo hub spoke transit',
                'summary' => 'چگونه مسافران و صاحبان بار بین ایرلاین‌ها انتخاب می‌کنند؟ وزن دقیق ۵ سگمنت بازار، آستانه انصراف و قدرت شبکه Hub & Spoke.',
                'sections' => [
                    [
                        'title' => 'معادله انتخاب مسافر و بار (Multi-Segment Softmax)',
                        'body' => 'در هر مسیر، تقاضای کل به ۵ بازار کاملاً مستقل تقسیم می‌شود. هر سگمنت با ضریب حساسیت Softmax λ='.($comp['softmax_lambda'] ?? 3.2).' و آستانه انصراف (Walk-away Utility = '.($comp['walk_away_utility'] ?? 0.42).') بین پروازهای شما و رقبا تصمیم می‌گیرد. اگر قیمت شما از «سقف تحمل قیمت» سگمنت بالاتر برود، مسافر ترجیح می‌دهد اصلاً سفر نکند!',
                        'table' => [
                            'headers' => ['سگمنت بازار', 'سقف قیمت مجاز', 'وزن قیمت', 'کیفیت/کابین', 'اعتبار', 'سرعت', 'فرکانس', 'فرودگاه'],
                            'rows' => [
                                ['اکونومی (Economy)', ($comp['segments']['economy']['max_price_ratio'] ?? 1.35).'x', '55%', '5%', '10%', '10%', '15%', '5%'],
                                ['بیزنس (Business)', ($comp['segments']['business']['max_price_ratio'] ?? 1.60).'x', '25%', '15%', '20%', '25%', '10%', '5%'],
                                ['وی‌آی‌پی (VIP)', ($comp['segments']['vip']['max_price_ratio'] ?? 2.20).'x', '10%', '35%', '25%', '20%', '0%', '10%'],
                                ['بار عمومی (General)', ($comp['segments']['general_cargo']['max_price_ratio'] ?? 1.30).'x', '60%', '10%', '10%', '10%', '0%', '10%'],
                                ['بار فوری (Express)', ($comp['segments']['express_cargo']['max_price_ratio'] ?? 1.85).'x', '20%', '25%', '20%', '35%', '0%', '0%'],
                            ],
                        ],
                    ],
                    [
                        'title' => 'قدرت هاب ترانزیت (1-Stop Hub & Spoke)',
                        'body' => 'زمانی که ایرلاین شما حداقل ۲ مقصد متفاوت را به هاب اصلی وصل کند، مسافران و بارهای بین شهرهای غیرمتصل از طریق هاب شما سفر 1-Stop (ترانزیت) انجام می‌دهند! این ترافیک اضافی ضریب اشغال (Load Factor) هر دو لگ را به‌طور چشمگیری بالا می‌برد و عوارض ترانزیت فرودگاه شما را فعال می‌کند.',
                        'bullets' => [
                            'در سگمنت VIP، کیفیت کابین (۳۵٪) و اعتبار ایرلاین (۲۵٪) بسیار مهم‌تر از ارزان بودن (۱۰٪) است — ارزان‌فروشی در VIP فقط سودتان را می‌سوزاند!',
                            'در سگمنت Express Cargo، سرعت هواپیما (۳۵٪) و زنجیره سرد پایانه بار نقش کلیدی دارند.',
                            'در صفحه عملیات پرواز، پنل «آنالیز سودآوری و سهم بازار» سهم بازار مسافری و باری شما را جداگانه نمایش می‌دهد.',
                        ],
                    ],
                ],
            ],
            [
                'number' => 9,
                'slug' => 'radar-atc',
                'title' => 'رادار زنده ۶۰fps، چرخه پرواز ۴بعدی، ۱۳ فرمان خلبان و برج مراقبت (ATC)',
                'short_title' => 'رادار، فرمان خلبان و ATC',
                'level' => 'پیشرفته',
                'level_badge' => 'badge-warning text-slate-950',
                'icon' => 'radar',
                'calculator' => null,
                'keywords' => 'رادار 60fps flightradar atc step climb direct to econ high speed priority holding tower timeout 13 commands',
                'summary' => 'چرخه کامل پرواز از گیت تا فرود، اجرای واقعی هر ۱۳ دستور ATC، قفل‌های فاز پروازی، کول‌داون و مدیریت صف برج مراقبت انسانی.',
                'sections' => [
                    [
                        'title' => 'چرخه واقعی ۱۰فازی پرواز (از گیت مبدأ تا گیت مقصد)',
                        'body' => 'هر پرواز با موتور تراژکتوری ۴بعدی (عرض، طول، ارتفاع، سرعت/زاویه) و منحنی‌های واقعی Dubins روی باند و تاکسی‌وی‌های ۲۰ هاب حرکت می‌کند. دستورات کروز و ارتفاع منحصراً پس از تیک‌آف (در فازهای هوایی) فعال می‌شوند و در حالت روی زمین یا توقف (Pause) قفل هستند.',
                        'formula' => 'GATE_BOARDING → PUSHBACK → TAXI_OUT → LINEUP_WAIT → TAKEOFF_ROLL → SID_CLIMB → ENROUTE_CRUISE → STAR_APPROACH → FLARE_ROLLOUT → TAXI_IN → OFFBOARDING',
                    ],
                    [
                        'title' => 'تمام ۱۳ فرمان خلبان و مجوز برج مراقبت (AtcRequestTypeEnum)',
                        'body' => 'وقتی پرواز روی رادار انتخاب شود، از عرشه فرمان خلبان می‌توانید دستورات واقعی بدهید که مستقیماً تراژکتوری، سرعت، ارتفاع و مسیر هواپیما را تغییر می‌دهند:',
                        'table' => [
                            'headers' => ['فرمان / مجوز ATC', 'دسته', 'تأثیر واقعی روی پرواز و قفل ایمنی'],
                            'rows' => array_map(fn (AtcRequestTypeEnum $c): array => [
                                $c->labelFa(),
                                match ($c->category()) {
                                    'ground' => 'زمینی / تقرب',
                                    'enroute' => 'کروز و مسیر',
                                    'weather_traffic' => 'آب‌وهوا و ترافیک',
                                    default => 'اضطراری',
                                },
                                match ($c) {
                                    AtcRequestTypeEnum::STEP_CLIMB_FL => 'صعود/نزول واقعی ±2000ft با نرخ 1500–2000 fpm تا سقف پروازی هواپیما (کول‌داون ۱۵ثانیه)',
                                    AtcRequestTypeEnum::SPEED_CHANGE => 'حالت سه‌گانه ECON (0.93x سوخت کمتر) / عادی (1.00x) / سرعت بالا (1.06x) بدون تکرار ترکیبی',
                                    AtcRequestTypeEnum::DIRECT_TO => 'کوتاه‌سازی مستقیم مسیر به مقصد (فقط در کروز و زمانی که مسیر هنوز مستقیم نیست)',
                                    AtcRequestTypeEnum::WEATHER_DEVIATION => 'دور زدن واقعی سلول طوفان پیش‌رو بدون ورود به حریم‌های تحریمی/ممنوعه',
                                    AtcRequestTypeEnum::PRIORITY_APPROACH => 'فعال‌سازی اولویت واقعی اسلات فرود + تسریع تقرب (از پیشرفت ۴۵٪ به بالا، یک‌بار در پرواز)',
                                    AtcRequestTypeEnum::HOLDING_RELEASE => 'خروج فوری از مدار انتظار (فقط وقتی پرواز در وضعیت Holding است)',
                                    AtcRequestTypeEnum::PAN_PAN_DIVERSION => 'درخواست فرود اضطراری فوری با اولویت بالا (بدون تغییر Squawk به 7700)',
                                    AtcRequestTypeEnum::MAYDAY_DIVERSION => 'اعلام وضعیت بحرانی Squawk 7700 و فرود اضطراری با قوانین بشردوستانه ICAO',
                                    default => 'مجوزهای عملیاتی باند، تاکسی، تیک‌آف، فرود و انصراف از فرود (Go-Around)',
                                },
                            ], AtcRequestTypeEnum::cases()),
                        ],
                    ],
                    [
                        'title' => 'مدیریت صف برج مراقبت (مهلت ۲۰ / ۱۵ ثانیه و جریمه رد MAYDAY)',
                        'body' => 'درخواست‌های پروازهایی که به هاب شما نزدیک می‌شوند در صف برج مراقبت (روی پنل فرودگاه و نوار زنده پایین رادار) ظاهر می‌شوند. برای درخواست عادی '.(int) ($atc['human_tower_timeout_normal_sec'] ?? 20).' ثانیه و برای اضطرار '.(int) ($atc['human_tower_timeout_emergency_sec'] ?? 15).' ثانیه مهلت دارید؛ اگر پاسخ ندهید کنترلر آفلاین به‌طور خودکار طبق قواعد ایمنی پاسخ می‌دهد.',
                        'tip' => 'رد کردن یک پرواز دارای MAYDAY 7700 نقض قوانین بشردوستانه ICAO است و بلافاصله '.(int) ($atc['mayday_denial_diplomatic_hit'] ?? 25).' امتیاز دیپلماسی و '.(int) ($atc['mayday_denial_reputation_hit'] ?? 15).'٪ اعتبار ایرلاین شما را کسر می‌کند!',
                    ],
                ],
            ],
            [
                'number' => 10,
                'slug' => 'tcas-emergencies',
                'title' => 'TCAS II، اضطرارهای ۸گانه، قوانین MAYDAY (7700)، ۷۷ جایگزین و مونترال',
                'short_title' => 'TCAS، اضطرارها و MAYDAY',
                'level' => 'پیشرفته',
                'level_badge' => 'badge-warning text-slate-950',
                'icon' => 'shield-alert',
                'calculator' => null,
                'keywords' => 'tcas ta ra 7700 mayday pan-pan emergency fire hydraulic engine depressurization 77 alternates diversion montreal crash',
                'summary' => 'حریم ایمنی TCAS II، جدول کامل ۸ وضعیت اضطراری، شبکه ۷۷ فرودگاه جایگزین + ETOPS، بازگشت Ferry و مسئولیت سنگین کنوانسیون مونترال.',
                'sections' => [
                    [
                        'title' => 'سامانه ضدبرخورد هوایی TCAS II واقعی',
                        'body' => 'موتور شبیه‌سازی جداسازی هواپیماها را به‌طور پیوسته رصد می‌کند. اگر دو پرواز به حریم هشدار نزدیک شوند، سامانه TCAS به‌صورت خودکار دستور تغییر ارتفاع می‌دهد (مگر اینکه سلامت هواپیما زیر '.(int) ($tcas['avionics_fail_condition'] ?? 30).'٪ باشد و اویونیک از کار بیفتد!).',
                        'bullets' => [
                            'هشدار Traffic Advisory (TA): فاصله افقی کمتر از '.($tcas['ta_horizontal_nm'] ?? 7.5).' ناتیکال مایل و عمودی کمتر از '.(int) ($tcas['ta_vertical_ft'] ?? 1200).' فوت.',
                            'فرمان Resolution Advisory (RA): زیر '.($tcas['ra_horizontal_nm'] ?? 5.0).' NM و '.(int) ($tcas['ra_vertical_ft'] ?? 1000).' فوت — یک هواپیما با نرخ '.(int) ($tcas['ra_climb_descent_fpm'] ?? 2000).' fpm صعود و دیگری نزول می‌کند تا ±'.(int) ($tcas['ra_altitude_delta_ft'] ?? 1000).' فوت جدا شوند.',
                            'آستانه برخورد فاجعه‌بار (Mid-Air Collision): زیر '.($tcas['collision_horizontal_nm'] ?? 0.35).' NM و '.(int) ($tcas['collision_vertical_ft'] ?? 200).' فوت.',
                        ],
                    ],
                    [
                        'title' => 'جدول ۸ وضعیت اضطراری (EmergencyTypeEnum) و محدودیت‌های فیزیکی',
                        'body' => 'خرابی‌ها می‌توانند بر اثر استهلاک شدید (سلامت پایین تا '.(int) ($emg['low_condition_fault_multiplier'] ?? 18).'x احتمال بیشتر) یا بحران سوخت رخ دهند. از اسکنر «۷۷ فرودگاه جایگزین + ۲۰ هاب» نزدیک‌ترین باند ایمن با سوخت کافی را انتخاب کنید:',
                        'table' => [
                            'headers' => ['وضعیت اضطراری', 'کد رادیویی', 'تأثیر عملیاتی و مهلت حیاتی'],
                            'rows' => array_map(fn (EmergencyTypeEnum $e): array => [
                                $e->labelFa(),
                                $e->icaoCall().($e->squawkCode() ? ' ('.$e->squawkCode().')' : ''),
                                match ($e) {
                                    EmergencyTypeEnum::ONBOARD_FIRE => 'بحرانی! مهلت حیاتی فقط '.(int) ($emg['fire_deadline_game_minutes'] ?? 22).' دقیقه بازی برای فرود پیش از سقوط!',
                                    EmergencyTypeEnum::MAYDAY_FUEL => 'بحران شدید سوخت — فرود فوری در نزدیک‌ترین فرودگاه قابل دسترسی',
                                    EmergencyTypeEnum::ENGINE_FAILURE => 'کاهش سرعت به '.round(((float) ($emg['engine_failure_speed_factor'] ?? 0.78)) * 100).'%، افزایش مصرف سوخت '.round(((float) ($emg['engine_failure_fuel_factor'] ?? 1.24)) * 100).'%، سقف '.number_format((int) ($emg['engine_failure_max_fl_ft'] ?? 26000)).'ft و باند 1.15x',
                                    EmergencyTypeEnum::HYDRAULIC_FAULT => 'نیاز به '.($emg['hydraulic_landing_runway_factor'] ?? 1.30).'x طول باند فرود (خطر خروج از باند روی باند کوتاه/خیس!)',
                                    EmergencyTypeEnum::CABIN_DEPRESSURIZATION => 'نزول اضطراری به '.number_format((int) ($emg['depressurization_target_alt_ft'] ?? 10000)).'ft و افزایش مصرف سوخت به '.round(((float) ($emg['depressurization_fuel_factor'] ?? 1.35)) * 100).'%',
                                    EmergencyTypeEnum::MEDICAL_EMERGENCY => 'فقط پروازهای مسافری (PAN-PAN) — نیازمند فرود سریع برای نجات جان مسافر',
                                    EmergencyTypeEnum::AVIONICS_FAULT => 'اختلال ناوبری و هشدار TCAS — نیازمند تغییر مسیر به فرودگاه دارای ILS مناسب',
                                    EmergencyTypeEnum::MINIMUM_FUEL => 'اخطار کمبود ذخیره سوخت زیر ۴۵ دقیقه — اولویت تقرب یا تغییر مسیر ایمن',
                                },
                            ], EmergencyTypeEnum::cases()),
                        ],
                    ],
                    [
                        'title' => 'کنوانسیون مونترال (جلوگیری از اکسپلویت بیمه سقوط) و بازیابی Ferry',
                        'body' => 'پس از فرود اضطراری موفق در یکی از ۷۷ فرودگاه جایگزین، هزینه عملیات اضطراری ($'.number_format((int) ($fees['emergency_diversion_base_fee'] ?? 18_500)).' پایه + مراقبت مسافر/بار) ثبت و هواپیما تا زمان اعزام پرواز بازگشت (Ferry) در همان فرودگاه زمین‌گیر می‌ماند. اما در صورت سقوط، جریمه‌های سنگین کنوانسیون مونترال اعمال می‌شود:',
                        'bullets' => [
                            'غرامت هر مسافر: $'.number_format((int) ($fuel['crash_pax_liability_usd'] ?? 220_000)).' | غرامت هر کیلو بار: $'.(int) ($fuel['crash_cargo_liability_per_kg'] ?? 30).'.',
                            'جریمه رگولاتوری: حداقل $'.number_format((int) ($fuel['crash_regulatory_fine_min'] ?? 2_500_000)).' و افت فوری '.(int) ($fuel['crash_reputation_hit'] ?? 25).'٪ اعتبار ایرلاین.',
                            'بیمه بدنه تنها با فرانشیز '.round(((float) ($fuel['crash_insurance_deductible_ratio'] ?? 0.30)) * 100).'٪ پرداخت می‌شود، پس سقوط هرگز به‌صرفه نیست!',
                        ],
                    ],
                ],
            ],
            [
                'number' => 11,
                'slug' => 'diplomacy-notam',
                'title' => 'قراردادها، اتحادها (Alliances)، تحریم‌ها، دور زدن حریم و NOTAM',
                'short_title' => 'دیپلماسی، اتحاد و NOTAM',
                'level' => 'استاد بزرگ',
                'level_badge' => 'badge-error',
                'icon' => 'handshake',
                'calculator' => null,
                'keywords' => 'قرارداد breach alliance اتحاد تحریم sanction no fly zone detour notam بستن حریم هوایی',
                'summary' => 'مذاکره و پیشنهاد متقابل قراردادها، قوانین اتحاد ۴ نفره، هزینه و شعاع تحریم حریم هوایی و سلاح استراتژیک NOTAM.',
                'sections' => [
                    [
                        'title' => 'مذاکره قراردادها، انحصار و جریمه فسخ یک‌طرفه (Breach)',
                        'body' => 'در مذاکره با رقبای انسانی یا AI می‌توانید حق‌امتیاز اولیه، اسلات، مدت (۱۵ تا ۱۸۰ روز بازی)، تخفیف عوارض تا ۵۰٪ و شرط دوطرفه یا انحصاری را پیشنهاد و متقابلاً اصلاح (Counter-Offer) کنید. فسخ یک‌طرفه قرارداد فعال شامل جریمه '.round(((float) ($dip['breach_penalty_pct'] ?? 0.25)) * 100).'٪ (حداقل $'.number_format((int) ($dip['breach_penalty_min'] ?? 750_000)).') و افت '.(int) ($dip['breach_diplomatic_hit'] ?? 15).' امتیاز دیپلماسی است.',
                    ],
                    [
                        'title' => 'اتحادها (Alliances) و تحریم حریم هوایی (Sanctions)',
                        'body' => 'تشکیل یک اتحاد هزینه $'.number_format((int) ($dip['alliance_creation_cost'] ?? 2_500_000)).' دارد، تا '.(int) ($dip['alliance_max_members'] ?? 4).' عضو می‌پذیرد و '.round((float) ($dip['alliance_default_discount_pct'] ?? 20)).'٪ تخفیف خودکار روی عوارض فرودگاهی اعضای اتحاد می‌دهد. در مقابل، تحریم یک رقیب حریم هوایی کشور شما (با شعاع واقعی ۲۴۰ تا ۹۵۰ کیلومتر؛ مثل SVO: '.(int) ($airspace['country_radius_km']['SVO'] ?? 950).'km و IKA: '.(int) ($airspace['country_radius_km']['IKA'] ?? 620).'km) را به روی پروازهایش می‌بندد و او را مجبور به دور زدن پرهزینه (Detour) می‌کند.',
                        'bullets' => [
                            'مدت تحریم: '.(int) ($dip['sanction_duration_real_hours'] ?? 6).' ساعت واقعی با کولداون '.(int) ($dip['sanction_cooldown_real_hours'] ?? 2).' ساعت و افت '.(int) ($dip['sanction_diplomatic_hit'] ?? 15).' امتیاز دیپلماسی.',
                            'هزینه تحریم پویا بوده و با ارزش خالص رقیب، قراردادها و عضویت در اتحاد (ضریب '.($dip['sanction_alliance_multiplier'] ?? 1.35).'x) افزایش می‌یابد.',
                        ],
                    ],
                    [
                        'title' => 'بولتن رسمی NOTAM (بستن سراسری آسمان کشور)',
                        'body' => 'صدور نوتام ('.implode(' / ', $notam['allowed_durations_minutes'] ?? [15, 30, 60]).' دقیقه) کل حریم هوایی کشور شما را برای ۱۰۰٪ پروازها (حتی خودتان و متحدان) می‌بندد و ۵ دلیل رسمی ICAO (رزمایش، بروزرسانی رادار، وضعیت امنیتی، ابر خاکستر آتشفشانی و کریدور VIP) دارد.',
                        'bullets' => [
                            'هزینه پایه: ۱۵دقیقه $'.number_format((int) ($notam['base_cost_by_duration'][15] ?? 400_000)).' | ۳۰دقیقه $'.number_format((int) ($notam['base_cost_by_duration'][30] ?? 750_000)).' | ۶۰دقیقه $'.number_format((int) ($notam['base_cost_by_duration'][60] ?? 1_400_000)).' + هزینه هر پرواز منحرف‌شده.',
                            'تنها پروازهای دارای MAYDAY 7700 تحت قوانین بشردوستانه ICAO (مگر در نوتام خطر فیزیکی خاکستر آتشفشانی) اجازه فرود اضطراری می‌گیرند.',
                        ],
                    ],
                ],
            ],
            [
                'number' => 12,
                'slug' => 'grandmaster-ai',
                'title' => 'استراتژی‌های سطح استاد بزرگ (Grandmaster) و مقابله با ۵ تیپ AI',
                'short_title' => 'استاد بزرگ و ۵ تیپ AI',
                'level' => 'استاد بزرگ',
                'level_badge' => 'badge-error',
                'icon' => 'trophy',
                'calculator' => null,
                'keywords' => 'grandmaster استاد بزرگ ai هوش مصنوعی lcc shark luxury flagship cargo baron hub master shrewd diplomat تاکتیک',
                'summary' => 'آنالیز ۴ سطح هوش مصنوعی آفلاین (Amateur تا Grandmaster)، الگوهای رفتاری ۵ تیپ شخصیتی و تاکتیک‌های قطعی شکست آن‌ها.',
                'sections' => [
                    [
                        'title' => '۴ سطح سختی هوش مصنوعی (از مبتدی تا استاد بزرگ)',
                        'body' => 'رقبای AI با تاخیر انسانی و خطای قیمت‌گذاری واقعی عمل می‌کنند تا حس رقابت با مدیران واقعی را بدهند:',
                        'table' => [
                            'headers' => ['سطح AI', 'بازه ELO', 'خطای قیمت', 'سقف اقدام در هر چرخه', 'قابلیت‌های تاکتیکی'],
                            'rows' => array_map(fn (AiDifficultyEnum $d): array => [
                                $d->labelFa(),
                                $d->eloRange()[0].'–'.$d->eloRange()[1],
                                round($d->pricingNoisePct() * 100, 1).'%',
                                (string) $d->maxActionsPerCycle(),
                                implode('، ', array_filter([
                                    $d->canDynamicReprice() ? 'قیمت‌گذاری پویا' : 'قیمت ثابت',
                                    $d->canOptimizeTariffs() ? 'بهینه‌سازی تعرفه هاب' : null,
                                    $d->canUseP2fConversion() ? 'تبدیل P2F' : null,
                                    $d->canUseTacticalSanctions() ? 'تحریم تاکتیکی' : null,
                                ])),
                            ], AiDifficultyEnum::cases()),
                        ],
                    ],
                    [
                        'title' => 'شناخت ۵ تیپ شخصیتی AI و ضدتاکتیک شکست هرکدام',
                        'body' => 'برچسب شخصیت هر رقیب هوش مصنوعی در جدول رتبه‌بندی و رادار نمایش داده می‌شود. کلید برد در سطح Grandmaster خواندن شخصیت رقیب و حمله به نقطه ضعف اوست:',
                        'table' => [
                            'headers' => ['تیپ شخصیتی AI', 'استراتژی اصلی و ناوگان', 'نقطه ضعف و ضدتاکتیک استاد بزرگ'],
                            'rows' => array_map(fn (AiPersonaEnum $p): array => [
                                $p->labelFa().' ('.$p->shortTagFa().')',
                                match ($p) {
                                    AiPersonaEnum::LCC_SHARK => 'کابین تمام-LCC، قیمت اکونومی 0.87x مرجع، باریک‌پیکر و منطقه‌ای',
                                    AiPersonaEnum::LUXURY_FLAGSHIP => 'کابین لوکس/All-VIP، قیمت 1.13x–1.20x، پهن‌پیکر و جت شخصی',
                                    AiPersonaEnum::CARGO_BARON => '۱۰۰٪ باری خالص (CARGO)، نرخ بار 0.89x، تمرکز روی پایانه بار و سردخانه',
                                    AiPersonaEnum::HUB_MASTER => 'تعرفه فرود و ترانزیت پایین ($11/$18)، شبکه چندمقصدی ترانزیتی',
                                    AiPersonaEnum::SHREWD_DIPLOMAT => 'مذاکره سخت‌گیرانه، قراردادهای دوجانبه، اتحادها و آربیتراژ سوخت',
                                },
                                match ($p) {
                                    AiPersonaEnum::LCC_SHARK => 'وارد جنگ قیمتی اکونومی نشوید! سگمنت بیزنس/VIP و بازار باری مسیرش را تصاحب کنید که هیچ دفاعی ندارد.',
                                    AiPersonaEnum::LUXURY_FLAGSHIP => 'در زمان جهش شاخص سوخت (>1.3x) هزینه‌های لوکسش بالا می‌رود؛ با ناوگان مدرن و فرکانس بالا در Eco/Biz سهمش را بگیرید.',
                                    AiPersonaEnum::CARGO_BARON => 'با ارتقای سریع پایانه بار به سطح ۳ (سردخانه ۸۲٪) و هواپیماهای سریع‌تر، بازار بار فوری (Express) با وزن سرعت ۳۵٪ را از او بگیرید.',
                                    AiPersonaEnum::HUB_MASTER => 'از عوارض پایین فرودگاهش به نفع خودتان پرواز کنید و قراردادهای انحصاری روی مسیرهای پرسودش ببندید!',
                                    AiPersonaEnum::SHREWD_DIPLOMAT => 'امتیاز دیپلماسی خود را بالا نگه دارید، زودتر اتحاد بسازید و در مذاکرات تخفیف عوارض را به جای حق‌امتیاز نقدی معامله کنید.',
                                },
                            ], AiPersonaEnum::cases()),
                        ],
                        'tip' => 'چک‌لیست طلایی استاد بزرگ: (۱) هیچ هواپیمایی را بیش از چند دقیقه Idle نگذارید، (۲) سلامت کل ناوگان را بالای ۷۰٪ نگه دارید، (۳) در شاخص سوخت بالا روی ECON و هواپیمای مدرن سوییچ کنید، (۴) با ۲ مسیر وصل به هاب خودتان، موتور ترانزیت 1-Stop را از ساعت اول روشن کنید!',
                    ],
                ],
            ],
        ];
    }

    /**
     * Exact constants from config('game') passed into the 4 Alpine mini-calculators.
     *
     * @return array<string, mixed>
     */
    protected function calculatorConfig(): array
    {
        return [
            'fuel' => [
                'contingency_pct' => (float) config('game.fuel.contingency_pct', 5.0),
                'alternate_default_km' => (int) config('game.fuel.alternate_default_km', 350),
                'final_reserve_minutes_jet' => (int) config('game.fuel.final_reserve_minutes_jet', 30),
                'final_reserve_minutes_prop' => (int) config('game.fuel.final_reserve_minutes_prop', 45),
                'allowed_reserve_pcts' => config('game.fuel.allowed_reserve_pcts', [10, 15, 25]),
                'base_fuel_price_per_kg' => (float) config('game.finance.base_fuel_price_per_kg', 0.85),
                'fuel_index_min' => (float) config('game.finance.fuel_index_min', 0.70),
                'fuel_index_max' => (float) config('game.finance.fuel_index_max', 1.80),
            ],
            'runway' => [
                'wet_factor' => (float) config('game.emergency.wet_runway_factor', 1.15),
                'contaminated_factor' => (float) config('game.emergency.contaminated_runway_factor', 1.35),
                'hydraulic_factor' => (float) config('game.emergency.hydraulic_landing_runway_factor', 1.30),
                'engine_failure_factor' => 1.15,
                'excursion_margin_ratio' => (float) config('game.emergency.excursion_margin_ratio', 0.88),
            ],
            'lease' => [
                'monthly_lrf_dry' => (float) config('game.lease.monthly_lrf_dry', 0.0085),
                'monthly_lrf_wet' => (float) config('game.lease.monthly_lrf_wet', 0.0135),
                'deposit_months' => (int) config('game.lease.deposit_months', 2),
                'hours_per_month' => (int) config('game.lease.hours_per_month', 720),
            ],
            'fees' => [
                'landing_default' => (int) config('game.airport_fees.landing_fee_per_ton.default', 14),
                'pax_default' => (int) config('game.airport_fees.pax_terminal_fee_per_pax.default', 28),
                'pax_vip_mult' => (float) config('game.airport_fees.pax_terminal_fee_per_pax.vip_multiplier', 2.0),
                'cargo_default' => (int) config('game.airport_fees.cargo_handling_fee_per_ton.default', 95),
                'cargo_express_mult' => (float) config('game.airport_fees.cargo_handling_fee_per_ton.express_multiplier', 1.35),
                'overflight_unit_rate' => (float) config('game.airport_fees.overflight_nav_unit_rate', 65.0),
                'catering' => config('game.airport_fees.catering_handling_per_pax', ['economy' => 14, 'business' => 48, 'vip' => 125]),
                'gate_parking' => config('game.airport_fees.gate_parking_fee_per_hour', ['regional' => 220, 'narrowbody' => 380, 'private' => 320, 'widebody' => 750, 'cargo' => 620, 'supersonic' => 950]),
                'home_hub_discount_ratio' => (float) config('game.airport_fees.home_hub_discount_ratio', 0.50),
                'alliance_discount_pct' => (float) config('game.diplomacy.alliance_default_discount_pct', 20.0),
            ],
        ];
    }

    public function render(OnboardingMissionService $missions): View
    {
        $chapters = $this->chaptersMeta();
        $term = mb_strtolower(trim($this->search));
        $searchResults = [];

        if ($term !== '') {
            foreach ($chapters as $ch) {
                $haystackParts = [$ch['title'], $ch['short_title'], $ch['summary'], $ch['keywords']];
                $matchedSections = [];

                foreach ($ch['sections'] as $sec) {
                    $secText = mb_strtolower(
                        ($sec['title'] ?? '').' '.
                        ($sec['body'] ?? '').' '.
                        ($sec['formula'] ?? '').' '.
                        ($sec['tip'] ?? '').' '.
                        implode(' ', $sec['bullets'] ?? [])
                    );
                    if (isset($sec['table']['rows'])) {
                        foreach ($sec['table']['rows'] as $row) {
                            $secText .= ' '.mb_strtolower(implode(' ', $row));
                        }
                    }

                    if (str_contains($secText, $term)) {
                        $matchedSections[] = $sec['title'];
                    }
                    $haystackParts[] = $secText;
                }

                $fullHaystack = mb_strtolower(implode(' ', $haystackParts));
                if (str_contains($fullHaystack, $term)) {
                    $searchResults[] = [
                        'number' => $ch['number'],
                        'slug' => $ch['slug'],
                        'title' => $ch['title'],
                        'summary' => $ch['summary'],
                        'level' => $ch['level'],
                        'level_badge' => $ch['level_badge'],
                        'matched_sections' => array_slice($matchedSections, 0, 3),
                    ];
                }
            }
        }

        $activeIndex = 0;
        foreach ($chapters as $idx => $ch) {
            if ($ch['slug'] === $this->chapter) {
                $activeIndex = $idx;
                break;
            }
        }

        $activeChapter = $chapters[$activeIndex];
        $prevChapter = $activeIndex > 0 ? $chapters[$activeIndex - 1] : null;
        $nextChapter = $activeIndex < count($chapters) - 1 ? $chapters[$activeIndex + 1] : null;

        $missionStatus = auth()->check()
            ? $missions->evaluate(auth()->user())
            : null;

        return view('livewire.academy.flight-academy', [
            'chapters' => $chapters,
            'activeChapter' => $activeChapter,
            'prevChapter' => $prevChapter,
            'nextChapter' => $nextChapter,
            'searchResults' => $searchResults,
            'calcConfig' => $this->calculatorConfig(),
            'missionStatus' => $missionStatus,
        ])->layoutData([
            'title' => "آکادمی آموزش پرواز — فصل {$activeChapter['number']}: {$activeChapter['short_title']}",
        ]);
    }
}
