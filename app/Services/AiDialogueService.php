<?php

namespace App\Services;

use App\Enums\AiPersonaEnum;
use App\Events\MatchMessageSent;
use App\Models\Airline;
use App\Models\GameMatch;
use App\Models\MatchMessage;
use App\Models\RouteContract;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * 100% Strictly Offline Telemetry-Aware Persian NLG Dialogue Engine.
 * Zero external API calls, zero HTTP dependencies — deterministic & procedural local Persian composition
 * grounded in live match telemetry (fuel index, route economics, storms, NOTAMs, MAYDAY, alliances & relations).
 */
class AiDialogueService
{
    public function emitOpeningGreeting(GameMatch $match, Airline $ai, Airline $player): void
    {
        $city = $ai->homeAirport?->airport?->city_fa ?? 'هاب ما';
        $persona = $ai->ai_persona ?? AiPersonaEnum::SHREWD_DIPLOMAT;
        $fuel = number_format((float) $match->global_fuel_index, 2);
        $seasonFa = (string) config("game.seasons.{$match->current_season->value}.label_fa", 'فصل جاری');

        $pool = match ($persona) {
            AiPersonaEnum::LCC_SHARK => [
                "سلام به همه! {$ai->name} از {$city} استارت زد؛ با ناوگان تمام‌اکونومی آماده رقابت جدی روی حجم مسافر هستیم.",
                "درود فرماندهان! فصل {$seasonFa} با شاخص سوخت {$fuel}x شروع شد؛ هر کسی مسیر پرتردد به {$city} می‌خواد خبر بده.",
                "وقتشه بازار اکونومی رو تکون بدیم! تعرفه فرودگاه {$city} رو رقابتی چیدیم، آماده امضای خطوط جدید هستیم.",
            ],
            AiPersonaEnum::LUXURY_FLAGSHIP => [
                "درود فرماندهان! {$ai->name} با تمرکز روی پروازهای بیزنس، تمام-VIP و چارتر اختصاصی وارد لیگ شد.",
                "به امید یه رقابت حرفه‌ای و سطح بالا؛ ترمینال و لانژ VIP فرودگاه {$city} آماده پذیرایی از ایرلاین‌های معتبره.",
                "سلام بر همگی؛ در فصل {$seasonFa}، کیفیت کابین و وقت‌شناسی روی خطوط {$city} حرف اول رو می‌زنه.",
            ],
            AiPersonaEnum::CARGO_BARON => [
                "سلام دوستان! {$ai->name} با ناوگان تمام‌باری وارد شد؛ تابلوی بار و محموله‌های اکسپرس رو جدی بگیرید.",
                "درود! اگر کسی دنبال قرارداد اختصاصی باری (Cargo Rights) روی کریدور {$city} هست، پیشنهاد بفرسته.",
                "فصل {$seasonFa} و شاخص سوخت {$fuel}x برای لجستیک هوایی فوق‌العاده‌ست؛ پایانه باری {$city} ۲۴ ساعته فعاله.",
            ],
            AiPersonaEnum::HUB_MASTER => [
                "سلام به همه فرماندهان؛ {$ai->name} دنبال ساخت شبکه هاب ترانزیت در {$city} هست. برای اتحاد و کدشیر پایه‌ام!",
                "درود! تعرفه ترانزیت فرودگاه {$city} رو طوری تنظیم کردیم که پروازهای اتصالی برای همه سودآور باشه.",
                "هرکس مایل به قرارداد دوطرفه با {$city} برای ساخت شبکه یک‌توقفه هست پیشنهاد بفرسته تا سریع ببندیم.",
            ],
            AiPersonaEnum::SHREWD_DIPLOMAT => [
                "سلام و خسته نباشید! {$ai->name} آماده مذاکرات شفاف روی تعرفه‌های فرود و تخفیف ترمینال در مسیرهای بین‌المللیه.",
                "درود بر همگی؛ ببینیم تو فصل {$seasonFa} با شاخص سوخت {$fuel}x کی بهتر از قراردادها و اتحادها استفاده می‌کنه!",
                "سلام {$player->name} و بقیه دوستان؛ درهای دیپلماسی و تجارت در {$city} همیشه بازه.",
            ],
        };

        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $line = $this->selectFreshLine($pool, $memory);
        $ai->update(['ai_memory' => $memory]);

        $this->sendAiMessage($match, $ai, $line, null);
    }

    /**
     * Composes a real-world tariff-based proposal note (zero revenue share, real landing/terminal tariffs & discounts).
     *
     * @param  array<string, mixed>  $meta
     */
    public function buildProposalNote(
        Airline $ai,
        string $destCityFa,
        int $price,
        float $discountOrFee = 0.0,
        bool $reciprocal = true,
        array $meta = [],
    ): string {
        $persona = $ai->ai_persona ?? AiPersonaEnum::SHREWD_DIPLOMAT;
        $dir = $reciprocal ? 'دوطرفه' : 'یک‌طرفه';
        $priceFmt = number_format($price);
        $landing = (int) ($meta['landing_fee'] ?? 14);
        $paxRights = (bool) ($meta['passenger_rights'] ?? ! $persona->isPureCargo());
        $cargoRights = (bool) ($meta['cargo_rights'] ?? $persona->isPureCargo());
        $rightsLabel = match (true) {
            $paxRights && $cargoRights => 'مسافری و باری',
            $cargoRights => 'اختصاصی باری (Cargo)',
            default => 'مسافری',
        };
        $discountVal = (float) ($meta['discount_pct'] ?? $discountOrFee);
        $discountClause = $discountVal > 0.1
            ? sprintf(' و تخفیف %.0f%% تعرفه ترمینال', $discountVal)
            : '';
        $relation = (int) ($meta['relation'] ?? 0);
        $tonePrefix = $relation >= 25
            ? 'با توجه به همکاری عالی قبلی، '
            : ($relation <= -25 ? 'فارغ از اختلافات قبلی، از نظر اقتصادی ' : '');

        $pool = match ($persona) {
            AiPersonaEnum::LCC_SHARK => [
                "{$tonePrefix}روی خط {$destCityFa} تقاضای مسافر عالیه؛ قرارداد {$dir} ({$rightsLabel}) با حق‌امتیاز \${$priceFmt} و فرود \${$landing}/تن{$discountClause} فرستادم.",
                "پیشنهاد {$dir} {$rightsLabel} برای {$destCityFa} با \${$priceFmt} و تعرفه فرود \${$landing}/تن؛ حجم پرواز بالا هر دو فرودگاه رو پررونق می‌کنه.",
            ],
            AiPersonaEnum::LUXURY_FLAGSHIP => [
                "{$tonePrefix}با توجه به کشش کلاس بیزنس و VIP در {$destCityFa}، قرارداد {$dir} {$rightsLabel} با \${$priceFmt} و فرود \${$landing}/تن{$discountClause} پیشنهاد شد.",
                "پیشنهاد همکاری {$dir} برای مسیر {$destCityFa} (\${$priceFmt} حق‌امتیاز، فرود \${$landing}/تن)؛ پروازهای پریمیوم درآمد ترمینال شما را بالا می‌برد.",
            ],
            AiPersonaEnum::CARGO_BARON => [
                "{$tonePrefix}کریدور باری {$destCityFa} ظرفیت تناژی بالایی داره؛ قرارداد {$dir} اختصاصی باری با \${$priceFmt} و فرود \${$landing}/تن{$discountClause} ارسال شد.",
                "برای پروازهای تمام‌باری به {$destCityFa}، حق‌امتیاز \${$priceFmt} و فرود \${$landing}/تن روی اسلات باری پیشنهاد منصفانه‌ایه.",
            ],
            AiPersonaEnum::HUB_MASTER => [
                "{$tonePrefix}خط {$dir} ({$rightsLabel}) به {$destCityFa} ترافیک ترانزیت هر دو هاب رو بالا می‌بره؛ با \${$priceFmt} و فرود \${$landing}/تن{$discountClause} موافقید؟",
                "پیشنهاد شبکه اتصالی {$dir} با {$destCityFa} (\${$priceFmt}، فرود \${$landing}/تن)؛ می‌تونیم روی ترانزیت و کدشیر هم همکاری کنیم.",
            ],
            AiPersonaEnum::SHREWD_DIPLOMAT => [
                "{$tonePrefix}طبق محاسبه NPV مسیر، با \${$priceFmt} حق‌امتیاز و تعرفه فرود \${$landing}/تن{$discountClause} خط {$rightsLabel} {$destCityFa} برای هر دو طرف سودآوره.",
                "پیشنهاد متعادل {$dir} ({$rightsLabel}) برای {$destCityFa} ارسال شد؛ اگر نرخ فرود یا تخفیف نیاز به تعدیل داشت پیشنهاد متقابل بدید.",
            ],
        };

        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $line = $this->selectFreshLine($pool, $memory);
        $ai->update(['ai_memory' => $memory]);

        return $line;
    }

    /**
     * Composes a crisp, tariff-accurate Persian counter-offer note without any external API call.
     *
     * @param  array<string, mixed>  $meta
     */
    public function buildCounterOfferNote(
        Airline $ai,
        RouteContract $contract,
        int $newPrice,
        float $newDiscountPct,
        int $newLanding,
        array $meta = [],
    ): string {
        $persona = $ai->ai_persona ?? AiPersonaEnum::SHREWD_DIPLOMAT;
        $priceFmt = number_format($newPrice);
        $oldPrice = (int) $contract->contract_price;
        $priceDelta = $newPrice - $oldPrice;
        $deltaHint = abs($priceDelta) >= 25_000
            ? ($priceDelta > 0
                ? ' (+$'.number_format($priceDelta).')'
                : ' (-$'.number_format(abs($priceDelta)).')')
            : '';
        $discStr = $newDiscountPct > 0.1 ? sprintf(' و تخفیف %.0f%% تعرفه', $newDiscountPct) : '';
        $relation = (int) ($meta['relation'] ?? 0);
        $relationTail = $relation >= 25
            ? ' برای همکاران قابل‌اعتماد همیشه راه می‌آییم.'
            : ($relation <= -25 ? ' با توجه به سابقه رقابت‌مون کمتر از این منطقی نیست.' : '');

        $pool = match ($persona) {
            AiPersonaEnum::LCC_SHARK => [
                "اعداد قبلی روی خط {$contract->code} برام نمی‌صرفید؛ حق‌امتیاز \${$priceFmt}{$deltaHint} و فرود \${$newLanding}/تن{$discStr} باشه همین الان امضاست.",
                "حاشیه سود ما روی حجم بالاست؛ اگه روی \${$priceFmt} و فرود \${$newLanding}/تن{$discStr} توافق کنیم سریع پروازها رو می‌چینم.",
            ],
            AiPersonaEnum::LUXURY_FLAGSHIP => [
                "شرایط پیشنهادی با هزینه‌های ترمینال و لانژ ما همخوان نبود؛ با \${$priceFmt}{$deltaHint} و فرود \${$newLanding}/تن{$discStr} آماده امضای {$contract->code} هستیم.{$relationTail}",
                "برای حفظ استاندارد خدمات خط {$contract->code}، حق‌امتیاز \${$priceFmt} و تعرفه فرود \${$newLanding}/تن منطقی‌ترین توازنه.",
            ],
            AiPersonaEnum::CARGO_BARON => [
                "هزینه‌های هندلینگ بار و سوخت روی {$contract->code} بالاست؛ با فرود \${$newLanding}/تن و حق‌امتیاز \${$priceFmt}{$deltaHint}{$discStr} قرارداد باری رو می‌بندم.",
                "روی کریدور باری {$contract->code} فقط با \${$priceFmt} و فرود \${$newLanding}/تن{$discStr} سود خالص مثبت می‌شه.{$relationTail}",
            ],
            AiPersonaEnum::HUB_MASTER => [
                "برای اتصال پایدار هاب‌ها روی {$contract->code} عدد متعادل‌تر \${$priceFmt}{$deltaHint} و فرود \${$newLanding}/تن{$discStr} دادم تا قرارداد برد-برد باشه.",
                "می‌خوایم ترافیک ترانزیت {$contract->code} پایدار بمونه؛ با \${$priceFmt} و فرود \${$newLanding}/تن{$discStr} هر دو هاب سود می‌برن.{$relationTail}",
            ],
            AiPersonaEnum::SHREWD_DIPLOMAT => [
                "پیشنهاد اول کمی نامتعادل بود؛ روی \${$priceFmt}{$deltaHint} حق‌امتیاز و \${$newLanding}/تن فرود{$discStr} برای {$contract->code} به توافق برسیم؟{$relationTail}",
                "برآورد مالی ما نشون می‌ده \${$priceFmt} و فرود \${$newLanding}/تن{$discStr} نقطه تعادل واقعی خط {$contract->code} هست.",
            ],
        };

        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $line = $this->selectFreshLine($pool, $memory);
        $ai->update(['ai_memory' => $memory]);

        return $line;
    }

    /**
     * Composes a natural, live-telemetry-aware Persian reply to a player chat message (100% offline).
     *
     * @param  array<string, mixed>  $telemetry
     */
    public function replyToPlayerMessage(
        GameMatch $match,
        Airline $ai,
        Airline $player,
        string $playerBody,
        bool $isPrivate,
        array $telemetry = [],
    ): void {
        $text = mb_strtolower($playerBody);
        $persona = $ai->ai_persona ?? AiPersonaEnum::SHREWD_DIPLOMAT;
        $fuelIdx = (float) $match->global_fuel_index;
        $fuel = number_format($fuelIdx, 2);
        $aiRank = (int) ($ai->rank_cached ?: 1);
        $playerRank = (int) ($player->rank_cached ?: 1);
        $playerName = $player->name;
        $homeCity = $ai->homeAirport?->airport?->city_fa ?? 'هاب ما';
        $homeIata = $ai->homeAirport?->airport?->iata_code ?? '';

        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $relation = (int) ($memory['relations'][$player->id] ?? 0);
        $activeStormCount = (int) ($telemetry['active_storms'] ?? 0);
        $activeNotamCount = (int) ($telemetry['active_notams'] ?? 0);
        $topRoute = (string) ($telemetry['top_route'] ?? '');
        $avgLf = isset($telemetry['avg_load_factor']) ? (int) round(((float) $telemetry['avg_load_factor']) * 100) : null;
        $allianceTag = $ai->alliance?->tag ? "[{$ai->alliance->tag}]" : '';

        $fuelComment = $fuelIdx >= 1.25
            ? "با جهش سوخت روی {$fuel}x فشار هزینه زیاده"
            : ($fuelIdx <= 0.88 ? "با افت سوخت روی {$fuel}x حاشیه سود عالی شده" : "با شاخص سوخت {$fuel}x بازار متعادله");

        $relationTone = $relation >= 25
            ? 'دوست و همکار خوبم'
            : ($relation <= -25 ? 'رقیب سرسخت' : 'فرمانده');

        // Rich Persian intent detection grounded in live match telemetry
        if (preg_match('/اضطرار|mayday|pan|فرود اضطراری|سانحه|نقص|برج مراقبت|atc/u', $text)) {
            $pool = $relation <= -35
                ? [
                    "برج مراقبت {$homeCity} طبق مقررات ICAO به وضعیت‌های MAYDAY اولویت می‌ده {$playerName}، البته ایمنی باند و روابط دیپلماتیک رو هم می‌سنجیم.",
                    "ایمنی پرواز خط قرمز هوانوردیه؛ تا وقتی باند {$homeIata} ایمن و باز باشه درخواست‌های اضطراری رو بررسی می‌کنیم.",
                ]
                : [
                    "برج مراقبت {$homeCity} ({$homeIata}) همیشه آماده پذیرش فرود اضطراری طبق قانون بشردوستانه ICAO هست {$playerName}؛ اولویت اول جان مسافرهاست.",
                    "در وضعیت MAYDAY یا کمبود سوخت، برج ما مسیر فرود {$homeCity} رو سریع باز می‌کنه؛ امیدوارم هیچ پروازی دچار نقص نشه!",
                ];
        } elseif (preg_match('/طوفان|باد|هوا|متار|metar|مه|باران/u', $text)) {
            $stormTxt = $activeStormCount > 0
                ? "الان {$activeStormCount} سلول طوفان فعال تو مسیرها داریم و برج‌ها دارن انحراف مسیر می‌دن."
                : 'فعلاً وضعیت جوی بیشتر کریدورها پایداره و جت‌استریم کمک خوبی به سرعت پروازهای شرق‌رو می‌کنه.';
            $pool = [
                "{$stormTxt} ارتقای ILS و باند موازی تو این شرایط واقعاً نجات‌بخشه {$playerName}.",
                "هواشناسی و بادهای ارتفاع بالا مصرف سوخت رو مستقیم تغییر می‌ده؛ {$stormTxt}",
            ];
        } elseif (preg_match('/بار|باری|کارگو|cargo|فریتر|p2f/u', $text)) {
            $pool = match ($persona) {
                AiPersonaEnum::CARGO_BARON => [
                    "کارگو دنیای واقعی منه {$playerName}! تمام ناوگان {$ai->name} اختصاصی باریه و با شاخص سوخت {$fuel}x دنبال محموله‌های اکسپرس هستیم.",
                    "حذف بار شکمی از هواپیماهای مسافری بازار کارگو رو طلایی کرده؛ اگه قرارداد باری با {$homeCity} می‌خوای خبر بده.",
                ],
                default => [
                    "بازار باری جدا از مسافری شده و سود خاص خودش رو داره {$playerName}؛ تبدیل P2F تو آشیانه MRO گزینه هوشمندانه‌ایه.",
                    "فعلاً تمرکز اصلی {$ai->name} روی بخش مسافریه، ولی تابلوی بار برای ناوگان باری خیلی جذابه.",
                ],
            };
        } elseif (preg_match('/قرارداد|مسیر|خط|تخفیف|تعرفه|فرود|امضا|قبول|پیشنهاد/u', $text)) {
            $landingTariff = (int) ($ai->homeAirport?->default_landing_fee_per_ton ?? 14);
            $paxFee = (int) ($ai->homeAirport?->pax_terminal_fee ?? 28);
            $cargoFee = (int) ($ai->homeAirport?->cargo_handling_fee ?? 95);

            $pool = match ($persona) {
                AiPersonaEnum::CARGO_BARON => [
                    "برای قرارداد باری (Cargo) در {$homeCity} با تعرفه هندلینگ \${$cargoFee}/تن و فرود \${$landingTariff}/تن پیشنهاد بفرست {$playerName}، سریع بررسی می‌کنم.",
                    "ما فقط روی قراردادهای باری تمرکز داریم {$playerName}؛ اگه اسلات باری آزاد داری پیشنهاد دوطرفه ثبت کن.",
                ],
                AiPersonaEnum::HUB_MASTER => [
                    "تعرفه فرودگاه {$homeCity} الان فرود \${$landingTariff}/تن و ترمینال \${$paxFee} هست {$playerName}؛ قرارداد دوطرفه بفرست تا شبکه ترانزیتمون قوی‌تر بشه.",
                    "پیشنهاد دوطرفه روی {$homeIata} بفرست {$playerName}؛ هر دو از ترافیک یک‌توقفه و بدون سهم درآمد سود می‌بریم.",
                ],
                default => [
                    "حتماً {$playerName}، پیشنهاد قرارداد رو با تعرفه فرود منطقی (حدود \${$landingTariff}/تن) بفرست؛ سود خالص NPV رو حساب می‌کنم و جواب می‌دم.",
                    "شرایط قرارداد و تخفیف تعرفه‌ت رو ثبت کن {$playerName}؛ اگه تو دوره قرارداد سودآور باشه قبول یا تعدیل می‌کنم.",
                ],
            };
        } elseif (preg_match('/اتحاد|متحد|کدشیر|دعوت|همکار/u', $text)) {
            if ($ai->alliance_id && $ai->alliance_id === $player->alliance_id) {
                $pool = [
                    "خوشحالم که تو اتحاد {$allianceTag} هم‌پیمانیم {$playerName}! بیا با خط‌های دوطرفه تخفیف کدشیر و ترانزیت رو به حداکثر برسونیم.",
                    "هم‌پیمانی در {$allianceTag} عالی پیش می‌ره {$playerName}؛ پروازهای اتصالی هر دومون رو جلو می‌ندازه.",
                ];
            } elseif ($ai->alliance_id) {
                $pool = [
                    "من فعلاً عضو اتحاد {$allianceTag} هستم {$playerName}، ولی روی قراردادهای تعرفه‌ای دوطرفه همچنان می‌تونیم کار کنیم.",
                ];
            } elseif ($relation <= -30) {
                $pool = [
                    "با توجه به تنش‌های اخیر بینمون، الان برای اتحاد زود به نظر می‌رسه {$playerName}؛ اول روی چند قرارداد منصفانه اعتماد بسازیم.",
                ];
            } else {
                $pool = [
                    "پیشنهاد اتحاد جذابه {$playerName}! اگه دعوتنامه بفرستی و تخفیف کدشیر خوب باشه با کمال میل بررسی می‌کنم.",
                    "برای اتحاد آماده‌ام {$relationTone}؛ همکاری ترانزیتی می‌تونه هر دومون رو به صدر جدول برسونه.",
                ];
            }
        } elseif (preg_match('/نوتام|notam|حریم هوایی|بسته شده/u', $text)) {
            $notamTxt = $activeNotamCount > 0
                ? "الان {$activeNotamCount} نوتام فعال تو نقشه داریم و پروازها مجبور به دور زدن و مصرف سوخت بیشترن."
                : 'خوشبختانه فعلاً نوتام فعالی مزاحم کریدورها نیست.';
            $pool = [
                "{$notamTxt} یادت باشه نوتام آسمان کشور صادرکننده رو روی خودشم می‌بنده {$playerName}!",
                "تو شرایط نوتام باید ذخیره سوخت ICAO رو دقیق مدیریت کرد تا پرواز مجبور به فرود اضطراری نشه. {$notamTxt}",
            ];
        } elseif (preg_match('/تحریم|بست|لغو|صلح|آشتی|جنگ/u', $text)) {
            $pool = $relation <= -25
                ? [
                    "اگه فشار و رقابت غیرمنصفانه ادامه پیدا کنه از منافع فرودگاه {$homeCity} دفاع می‌کنم {$playerName}، ولی راه مذاکره هنوز بسته‌ نیست.",
                    'تحریم هزینه سنگینی داره، ولی وقتی همکاری خراب بشه گاهی چاره‌ای نمی‌مونه.',
                ]
                : [
                    "تحریم به ضرر هر دو طرفه {$playerName}؛ ترجیح می‌دم به‌جای جنگ دیپلماتیک روی بهینه‌سازی خطوط و تعرفه‌ها تمرکز کنم.",
                    "من اهل تنش بی‌دلیل نیستم {$relationTone}؛ با رقابت سالم هر دو سود بیشتری می‌سازیم.",
                ];
        } elseif (preg_match('/قیمت|ارزون|گران|بلیط|سوخت|نفت|سود/u', $text)) {
            $lfBit = $avgLf !== null ? " الان میانگین ضریب اشغال پروازهامون حدود {$avgLf}% هست." : '';
            $routeBit = $topRoute !== '' ? " مخصوصاً روی خط {$topRoute}." : '';
            $pool = [
                "در حال حاضر {$fuelComment}؛ قیمت‌گذاری {$ai->name} دقیقاً طبق تقاضا و اشغال واقعی کابینه.{$lfBit}",
                "بازار پویاست {$playerName}؛ هرجا تقاضا بالای ۸۸٪ بره نرخ رو بالا می‌بریم و تو رقابت تنگاتنگ تعدیل می‌کنیم.{$routeBit}",
                "اگه نرخ‌هامون رو معقول نگه داریم {$fuelComment} و روی کریدورهای مشترک هر دو حاشیه سود خوبی می‌گیریم.",
            ];
        } elseif (preg_match('/رتبه|اول|برنده|میبرم|می‌برم|قهرمان/u', $text)) {
            $pool = $aiRank < $playerRank
                ? [
                    "فعلاً رتبه #{$aiRank} دست {$ai->name} هست {$playerName}، ببینیم تا پایان مسابقه می‌تونی اختلاف رو جبران کنی یا نه!",
                    "بازی هنوز ادامه داره ولی از جایگاه #{$aiRank} به این راحتی پایین نمی‌آم؛ برنامه‌ریزی ناوگانمون تازه شروع شده!",
                ]
                : [
                    "تبریک بابت رتبه #{$playerRank} {$playerName}، ولی با توسعه هاب {$homeCity} و مدیریت دقیق سوخت به‌زودی از #{$aiRank} بالا می‌آییم!",
                    "اختلاف Net Worth جبران‌پذیره {$playerName}؛ تازه داریم روی خطوط پرسودتر سرمایه‌گذاری می‌کنیم!",
                ];
        } elseif (preg_match('/سلام|درود|چطور|خوبی|موفق|صبح|شب/u', $text)) {
            $pool = [
                "سلام {$playerName} عزیز! فعلاً تو رتبه #{$aiRank} هستیم و {$fuelComment}. موفق باشی!",
                "درود {$relationTone}! عملیات در {$homeCity} روی رواله؛ برات آرزوی پروازهای ایمن و پرسود دارم.",
                "سلام! رقابت جذابی شده، مخصوصاً الان که شاخص سوخت روی {$fuel}x هست.",
            ];
        } else {
            $routeNote = $topRoute !== '' ? " روی مسیر {$topRoute}" : '';
            $pool = match ($persona) {
                AiPersonaEnum::LCC_SHARK => [
                    "پیامت رسید {$playerName}؛ الان تمرکزم روی بالا بردن ضریب اشغال اکونومی{$routeNote} هست ({$fuelComment}).",
                    "حواسم به بازار هست {$relationTone}؛ هر خط پرحجمی که باز بشه ناوگان LCC ما سریع واردش می‌شه.",
                ],
                AiPersonaEnum::LUXURY_FLAGSHIP => [
                    "سپاس از پیامت {$playerName}؛ در {$ai->name} داریم تجربه بیزنس، VIP و چارتر خصوصی رو{$routeNote} ارتقا می‌دیم.",
                    "ممنون {$relationTone}؛ امیدوارم در کنار رقابت سالم، همکاری‌های تجاری خوبی با {$homeCity} داشته باشیم.",
                ],
                AiPersonaEnum::CARGO_BARON => [
                    "پیامت رو دیدم {$playerName}! چشمم به تابلوی بار و محموله‌های اکسپرسه؛ با سوخت {$fuel}x مدیریت ناوگان باری حیاتی شده.",
                    "ممنون {$relationTone}؛ پایانه باری {$homeCity} با تمام ظرفیت داره کار می‌کنه.",
                ],
                AiPersonaEnum::HUB_MASTER => [
                    "ممنون از پیام {$playerName}؛ الان درگیر هماهنگی شبکه ترانزیت {$homeCity}{$routeNote} هستم.",
                    "حواسم هست {$relationTone}؛ اتصال هاب‌ها و تعرفه ترانزیت هوشمند کلید صدر جدول تو این مسابقه‌ست.",
                ],
                AiPersonaEnum::SHREWD_DIPLOMAT => [
                    "پیامت رو خوندم {$playerName}؛ فعلاً تراز مالی، رتبه #{$aiRank} و شاخص سوخت ({$fuel}x) رو رصد می‌کنم.",
                    "بسیار خوب {$relationTone}! هر زمان برای مذاکره قرارداد، تخفیف تعرفه یا اتحاد آماده بودی خبر بده.",
                ],
            };
        }

        $finalReply = $this->selectFreshLine($pool, $memory);
        $ai->update(['ai_memory' => $memory]);

        $recipientId = $isPrivate ? $player->id : null;
        $this->sendAiMessage($match, $ai, $finalReply, $recipientId);
    }

    /**
     * Emits rate-limited telemetry-grounded event chatter and atomically updates both
     * `recent_lines` and `last_public_chat_at` (fixes stale $memory overwrite bug!).
     *
     * @param  array<string, mixed>  $ctx
     */
    public function maybeEmitEventChatter(GameMatch $match, Airline $ai, string $eventKind, array $ctx = []): void
    {
        $memory = is_array($ai->ai_memory) ? $ai->ai_memory : [];
        $lastChat = ! empty($memory['last_public_chat_at']) ? Carbon::parse($memory['last_public_chat_at']) : null;
        $speedScale = max(1.0, (float) $match->speed_multiplier);
        $cooldownSec = max(75, (int) round(210 / $speedScale));

        $isPrivate = isset($ctx['private_to_airline_id']) && $ctx['private_to_airline_id'] !== null;
        if (! $isPrivate && $lastChat && $lastChat->diffInSeconds(now(), false) < $cooldownSec) {
            return;
        }

        $persona = $ai->ai_persona ?? AiPersonaEnum::SHREWD_DIPLOMAT;
        $targetName = (string) ($ctx['target_name'] ?? 'رقیب');
        $route = (string) ($ctx['route'] ?? '');
        $fuel = number_format((float) $match->global_fuel_index, 2);
        $netFmt = isset($ctx['net_profit']) ? number_format((int) $ctx['net_profit']) : null;
        $lfPct = isset($ctx['load_factor']) ? (int) round(((float) $ctx['load_factor']) * 100) : null;

        $pool = match ($eventKind) {
            'contract_accepted' => [
                "قرارداد {$route} با {$targetName} امضا شد؛ امیدوارم کریدور پرسودی برای هر دو هاب باشه!",
                "ممنون {$targetName} بابت تایید خط {$route}؛ برنامه پروازی {$ai->name} به‌زودی روی این مسیر فعال می‌شه.",
                "توافق روی کریدور {$route} با {$targetName} نهایی شد؛ ناوگان {$ai->name} آماده شروع عملیات منظم روی این خطه.",
                "همکاری جدید با {$targetName} در مسیر {$route} استارت خورد؛ تعرفه‌ها منطقی بود و هر دو فرودگاه سود می‌برن.",
                "اسلات خط {$route} با {$targetName} قطعی شد؛ با شاخص سوخت {$fuel}x زمان‌بندی پروازها رو دقیق می‌چینیم.",
            ],
            'freight_sniped' => ($ctx['is_vip'] ?? false)
                ? [
                    "چارتِر اختصاصی VIP مسیر {$route} توسط جت‌های {$ai->name} رزرو شد".($netFmt ? " (برآورد سود خالص \${$netFmt})." : '!'),
                    "پرواز VIP فوری {$route} به ناوگان لوکس {$ai->name} رسید؛ سرعت عمل حرف اول رو می‌زنه.",
                    "هیئت ویژه مسیر {$route} کابین اختصاصی {$ai->name} رو انتخاب کرد؛ آماده تیک‌آف بدون معطلی هستیم.",
                    "چارتِر VIP {$route} روی تابلو معطل نموند؛ ناوگان خصوصی {$ai->name} سریع قرارداد رو بست.",
                    "مأموریت VIP مسیر {$route} با استاندارد ۵ ستاره {$ai->name} کلید خورد".($netFmt ? " (حاشیه سود حدود \${$netFmt})." : '.'),
                ]
                : [
                    "محموله باری {$route} رو با ناوگان کارگو {$ai->name} شکار کردیم".($netFmt ? " (سود خالص حدود \${$netFmt})!" : '!'),
                    "بار فوری {$route} سوار هواپیمای باری {$ai->name} شد؛ تابلوی کارگو الان فرصت‌های طلایی داره.",
                    "سفارش لجستیکی {$route} به ناوگان تمام‌باری {$ai->name} واگذار شد؛ محموله در حال بارگیریه.",
                    "کریدور باری {$route} محموله ارزشمندی داشت؛ فرِیتر {$ai->name} سریع‌تر از رقبا عمل کرد.",
                    "حمل بار اکسپرس {$route} توسط {$ai->name} قطعی شد".($netFmt ? "؛ برآورد سود خالص \${$netFmt} خیلی جذابه." : '؛ رقیب‌ها باید سریع‌تر عمل کنن!'),
                ],
            'price_war' => $this->buildPriceAdjustmentPool(
                $ai,
                $persona,
                (string) ($ctx['direction'] ?? 'down'),
                $route,
                $fuel,
                $lfPct
            ),
            'alliance_invite' => [
                "{$targetName} عزیز، دعوتنامه عضویت در اتحاد {$ai->name} رو فرستادم؛ با کدشیر و تخفیف فرودگاهی هر دو سود بزرگی می‌بریم.",
                "سلام {$targetName}؛ برای ساخت یک شبکه ترانزیتی قدرتمند، دعوتنامه اتحاد {$ai->name} رو ارسال کردم.",
                "{$targetName}، هم‌افزایی خطوطمون می‌تونه هر دومون رو جلو بندازه؛ دعوتنامه اتحاد {$ai->name} منتظر تاییدته.",
            ],
            'sanction_imposed' => [
                "متأسفانه {$targetName} فضای همکاری رو خراب کرد؛ مجبور شدیم حریم فرودگاهمون رو موقتاً ببندیم.",
                "رقابت مخرب {$targetName} قابل تحمل نبود؛ تحریم حریم هوایی از طرف {$ai->name} اجرایی شد.",
                "برای دفاع از کریدورهای کلیدی {$ai->name}، دسترسی {$targetName} به حریم هوایی ما مسدود شد.",
                "پاسخ {$ai->name} به تنش‌های {$targetName} قاطعه؛ حریم هوایی و اسلات‌های ما به روی این ایرلاین بسته شد.",
                "تا وقتی {$targetName} قواعد رقابت منصفانه رو رعایت نکنه، تحریم هوایی {$ai->name} پابرجا می‌مونه.",
            ],
            'sanction_lifted' => [
                "تحریم علیه {$targetName} رو لغو کردیم؛ وقت بازگشت به مذاکره و تجارت منطقیه.",
                "درهای همکاری {$ai->name} دوباره به روی {$targetName} باز شد؛ امیدوارم رقابت سالم‌تر پیش بره.",
                "تنش با {$targetName} رو کنار گذاشتیم و تحریم هوایی لغو شد تا ترافیک منطقه دوباره روان بشه.",
            ],
            'notam_issued' => [
                'اطلاعیه فوری: نوتام '.($ctx['notam_code'] ?? '').' برای حریم هوایی '.($ctx['country'] ?? 'کشور ما').' صادر شد؛ تمام پروازها فوراً مسیرشان را تغییر دهند.',
                'هشدار هوانوردی (NOTAM '.($ctx['notam_code'] ?? '').'): حریم هوایی '.($ctx['country'] ?? 'کشور ما').' موقتاً بسته شد؛ پروازهای عبوری مسیر جایگزین بگیرند.',
                'دستورالعمل اضطراری برج: نوتام '.($ctx['notam_code'] ?? '').' روی آسمان '.($ctx['country'] ?? 'کشور ما').' فعال گردید؛ رعایت فاصله ایمن الزامی است.',
            ],
            'notam_cancelled' => [
                'وضعیت حریم هوایی '.($ctx['country'] ?? 'کشور ما').' به حالت عادی برگشت؛ نوتام '.($ctx['notam_code'] ?? '').' زودتر لغو شد تا پروازها از سر گرفته شوند.',
                'آسمان '.($ctx['country'] ?? 'کشور ما').' مجدداً بازگشایی شد؛ نوتام '.($ctx['notam_code'] ?? '').' پایان یافت و عملیات عادی برقرار است.',
            ],
            'runway_expanded' => [
                'پروژه توسعه باند و سیستم ILS فرودگاه '.($ctx['city'] ?? 'ما').' تکمیل شد (ظرفیت '.($ctx['slots'] ?? '').' اسلات)؛ آماده پذیرش خطوط جدید هستیم!',
                'باند و تجهیزات ناوبری '.($ctx['city'] ?? 'هاب ما').' ارتقا یافت ('.($ctx['slots'] ?? '').' اسلات فعال)؛ ظرفیت پذیرش پروازها دوچندان شد.',
                'خبر خوش برای همکاران: توسعه باند '.($ctx['city'] ?? 'فرودگاه ما').' به بهره‌برداری رسید و اسلات‌های جدید برای قرارداد باز هستند.',
            ],
            'fuel_shock' => [
                "شاخص سوخت به {$fuel}x رسید؛ الان وقت درخشش ناوگان کم‌مصرف و قیمت‌گذاری دقیق‌تره!",
                "جهش قیمت سوخت ({$fuel}x) هزینه عملیاتی کل بازار رو تکون داد؛ مدیریت مصرف الان برگ برنده‌ست.",
                "با سوخت {$fuel}x هر مایل اضافه هزینه سنگینی داره؛ برنامه‌ریزی مسیر و ناوگان مدرن حیاتی‌تر از همیشه‌ست.",
            ],
            'emergency_diversion' => [
                'پرواز '.($ctx['callsign'] ?? $ai->name).' پس از فرود اضطراری ایمن در '.($ctx['airport'] ?? 'فرودگاه جایگزین').'، با پرواز Ferry در حال بازگشت به شبکه است.',
                'عملیات بازیابی '.($ctx['callsign'] ?? $ai->name).' از '.($ctx['airport'] ?? 'فرودگاه جایگزین').' آغاز شد؛ هواپیما به‌زودی به هاب اصلی برمی‌گردد.',
            ],
            'mayday_approved' => [
                "برج مراقبت {$ai->name} طبق مقررات ICAO مسیر فرود اضطراری MAYDAY رو برای پرواز {$targetName} باز کرد؛ اولویت اول ایمنی جان انسان‌هاست.",
            ],
            'mayday_denied' => [
                "به دلیل محدودیت شدید و تنش دیپلماتیک، برج {$ai->name} مجوز فرود اضطراری {$targetName} را رد کرد.",
            ],
            'p2f_completed' => [
                "تبدیل P2F هواپیمای {$ai->name} در آشیانه MRO شروع شد؛ ناوگان باری ما در حال قدرتمندتر شدن است!",
                "خط تبدیل ساختاری P2F در آشیانه {$ai->name} فعال شد؛ به‌زودی یک فروند باری خالص دیگر وارد سرویس می‌شود.",
                "به‌جای زمین‌گیر کردن هواپیمای مسافری، آشیانه MRO {$ai->name} آن را به فرِیتر تمام‌باری (P2F) تبدیل می‌کند!",
            ],
            'route_paused_loss' => [
                "خط {$route} با شاخص سوخت {$fuel}x سودآوری لازم را نداشت؛ هواپیما را برای مسیر پربازده‌تر آزاد کردیم.",
                "پروازهای {$ai->name} در مسیر {$route} متوقف شد تا سرمایه و ناوگان به کریدورهای پرسودتر منتقل شود.",
                "بازنگری مالی {$ai->name}: مسیر {$route} به نقطه سر‌به‌سر نرسید و موقتاً از برنامه حذف شد.",
            ],
            'bankruptcy_restructure' => [
                "{$ai->name} طرح بازسازی مالی و سبک‌سازی خطوط زیان‌ده را اجرا کرد تا سریع به سوددهی برگردیم.",
                "تعدیل ناوگان و کنترل نقدینگی در {$ai->name} انجام شد؛ با ساختار سبک‌تر به رقابت برمی‌گردیم.",
            ],
            default => [],
        };

        if (empty($pool)) {
            return;
        }

        // Single atomic memory update: updates BOTH recent_lines AND last_public_chat_at without overwriting!
        $line = $this->selectFreshLine($pool, $memory);
        if (! $isPrivate) {
            $memory['last_public_chat_at'] = now()->toIso8601String();
        }
        $ai->update(['ai_memory' => $memory]);

        $recipientId = $isPrivate ? (int) $ctx['private_to_airline_id'] : null;
        $this->sendAiMessage($match, $ai, $line, $recipientId);
    }

    public function sendAiMessage(GameMatch $match, Airline $ai, string $body, ?int $recipientAirlineId = null): MatchMessage
    {
        $msg = MatchMessage::create([
            'game_match_id' => $match->id,
            'sender_airline_id' => $ai->id,
            'recipient_airline_id' => $recipientAirlineId,
            'body' => mb_substr(trim($body), 0, 500),
        ]);

        try {
            event(new MatchMessageSent($msg));
        } catch (\Throwable $e) {
            Log::warning('AI action skipped', [
                'match_id' => $match->id,
                'airline_id' => $ai->id,
                'action' => 'broadcast_ai_message',
                'error' => $e->getMessage(),
            ]);
        }

        return $msg;
    }

    /**
     * Generates 6 natural, persona-distinct Persian market/price-adjustment messages per persona & direction
     * so multi-AI chat rooms never repeat identical robotic announcements.
     *
     * @return array<int, string>
     */
    private function buildPriceAdjustmentPool(
        Airline $ai,
        AiPersonaEnum $persona,
        string $direction,
        string $route,
        string $fuel,
        ?int $lfPct,
    ): array {
        $lfStr = $lfPct !== null ? "{$lfPct}%" : 'بالای ۸۸٪';

        if ($direction === 'up') {
            return match ($persona) {
                AiPersonaEnum::LCC_SHARK => [
                    "صندلی‌های اکونومی {$ai->name} روی خط {$route} با اشغال {$lfStr} پر شدن؛ نرخ بلیت رو کمی بالا کشیدیم.",
                    "حجم تقاضا تو کریدور {$route} عالیه؛ حتی با نرخ جدید هم {$ai->name} به‌صرفه‌ترین گزینه بازاره!",
                    "با سوخت {$fuel}x و تکمیل ظرفیت {$route}، بلیت‌های ارزان‌قیمت {$ai->name} یک پله اصلاح قیمتی خورد.",
                    "وقتی پروازهای {$route} تقریباً کامل پر می‌شن وقت برداشتن حاشیه سوده؛ جدول نرخی {$ai->name} آپدیت شد.",
                    "فشار هزینه سوخت ({$fuel}x) و تقاضای سنگین {$route} باعث شد نرخ اکونومی رو منطقی‌تر کنیم.",
                    "کوسه بازار بیکار نمی‌شینه؛ با ضریب اشغال {$lfStr} روی {$route}، بازده هر صندلی {$ai->name} بالاتر رفت.",
                ],
                AiPersonaEnum::LUXURY_FLAGSHIP => [
                    "کابین بیزنس و VIP خط {$route} با اشغال {$lfStr} تقاضای بالایی داره؛ نرخ پریمیوم {$ai->name} متناسب با کیفیت خدمات ارتقا یافت.",
                    "مسافران لوکس {$route} ارزش تجربه ۵ ستاره {$ai->name} رو می‌دونن؛ تعرفه کلاس‌های برتر به‌روزرسانی شد.",
                    "با توجه به استقبال کم‌نظیر از پروازهای {$route} و شاخص سوخت {$fuel}x، نرخ‌گذاری {$ai->name} مجدداً تنظیم شد.",
                    "کیفیت لانژ و سرویس اختصاصی هزینه داره؛ روی کریدور پرمتقاضی {$route} نرخ بلیت‌های {$ai->name} افزایش یافت.",
                    "تقاضای کلاس VIP در مسیر {$route} از ظرفیت ما جلو زده؛ {$ai->name} روی بهینه‌سازی درآمد هر پرواز تمرکز کرده.",
                    "برندهای پیشرو ارزان‌فروشی نمی‌کنن؛ تعرفه پروازهای {$route} در {$ai->name} با استاندارد جدید بازار هماهنگ شد.",
                ],
                AiPersonaEnum::CARGO_BARON => [
                    "ظرفیت بار فرِیترهای {$ai->name} روی کریدور {$route} به {$lfStr} رسید؛ نرخ حمل هر کیلو بار اکسپرس و عادی افزایش یافت.",
                    "ترافیک تجاری مسیر {$route} داغه و سوخت روی {$fuel}x ایستاده؛ تعرفه کارگو {$ai->name} اصلاح شد.",
                    "صف محموله‌های فوری روی خط {$route} طولانی شده؛ نرخ حمل بار در ناوگان تمام‌باری {$ai->name} بالا رفت.",
                    "با اشغال بالای فضای باری در {$route}، تعرفه زنجیره سرد و اکسپرس {$ai->name} به‌روزرسانی شد.",
                    "تقاضای لجستیک روی {$route} فراتر از انتظار بود؛ {$ai->name} نرخ حمل تناژی رو با بازار هماهنگ کرد.",
                    "هزینه سوخت {$fuel}x و کشش بالای بازار کارگو {$route}؛ نرخ جدید باربری {$ai->name} از همین پرواز اعمال می‌شه.",
                ],
                AiPersonaEnum::HUB_MASTER => [
                    "ترافیک مستقیم و اتصالی روی شاخه {$route} به اشغال {$lfStr} رسیده؛ تعرفه {$ai->name} متناسب با کشش شبکه تنظیم شد.",
                    "اتصال موفق هاب ما به {$route} تقاضا رو دوچندان کرده؛ نرخ پروازهای {$ai->name} در این کریدور افزایش یافت.",
                    "با شاخص سوخت {$fuel}x و ترافیک پایدار خط {$route}، بازبینی تعرفه برای حفظ پایداری شبکه {$ai->name} انجام شد.",
                    "شاخه {$route} یکی از پرتقاضاترین خطوط هاب ماست؛ قیمت‌گذاری جدید {$ai->name} بر اساس اشغال واقعی اعمال گردید.",
                    "جریان مسافران ترانزیتی در {$route} ظرفیت رو پر کرده؛ نرخ بلیت‌های {$ai->name} به سطح تعادلی جدید رفت.",
                    "مدیریت هوشمند ظرفیت در {$route}: با اشغال {$lfStr}، حاشیه سود {$ai->name} روی این کریدور تقویت شد.",
                ],
                AiPersonaEnum::SHREWD_DIPLOMAT => [
                    "طبق تحلیل تراز مالی و اشغال {$lfStr} در خط {$route}، نرخ پروازهای {$ai->name} با شاخص سوخت {$fuel}x تعدیل صعودی شد.",
                    "بازار {$route} کشش قیمتی خوبی نشان داد؛ تعرفه کلاس‌های {$ai->name} به نقطه بهینه اقتصادی نزدیک‌تر شد.",
                    "با رشد هزینه‌های عملیاتی ({$fuel}x) و تقاضای قوی در {$route}، {$ai->name} قیمت بلیت‌ها را به‌روز کرد.",
                    "داده‌های پروازهای اخیر در {$route} فضای رشد نرخ رو تایید کرد؛ استراتژی درآمدی {$ai->name} اجرایی شد.",
                    "توازن عرضه و تقاضا روی کریدور {$route} به نفع ایرلاین‌هاست؛ نرخ جدید {$ai->name} روی سیستم نشست.",
                    "در مسیر {$route} تمرکز {$ai->name} روی سود خالص هر پروازه؛ تعرفه‌ها متناسب با تقاضای واقعی اصلاح شدند.",
                ],
            };
        }

        return match ($persona) {
            AiPersonaEnum::LCC_SHARK => [
                "جنگ قیمتی روی {$route} رو جدی گرفتیم؛ {$ai->name} نرخ اکونومی رو شکست تا هیچ صندلی خالی نمونه!",
                "رقبا روی خط {$route} قیمت رو پایین آوردن؟ {$ai->name} پیشنهاد جذاب‌تری برای مسافران اقتصادی روی میز گذاشت!",
                "پرواز خالی برای ما معنی نداره؛ تعرفه اکونومی {$ai->name} در مسیر {$route} با تخفیف رقابتی تازه فعال شد.",
                "برای جذب حداکثری مسافر روی {$route}، {$ai->name} قیمت‌ها رو رقابتی‌تر کرد؛ ببینیم کی دوام میاره!",
                "سهم بازار {$route} برامون مهمه؛ بلیت‌های اقتصادی {$ai->name} با نرخ تازه آماده رزروه.",
                "استراتژی حجم بالای {$ai->name} در {$route}: نرخ پایین‌تر، ضریب اشغال بالاتر و تسلط روی کریدور!",
            ],
            AiPersonaEnum::LUXURY_FLAGSHIP => [
                "برای تحریک تقاضای کلاس بیزنس و VIP روی خط {$route}، {$ai->name} بسته نرخی ویژه فصل رو فعال کرد.",
                "تعدیل هوشمندانه تعرفه در {$route}: همچنان بالاترین کیفیت کابین، اما با دسترسی بهتر برای مسافران {$ai->name}.",
                "رقابت در کریدور {$route} تنگاتنگ شده؛ {$ai->name} نرخ پروازها را بدون افت کیفیت سرویس متعادل‌تر کرد.",
                "کمپین جذب مسافران تجاری روی خط {$route} توسط {$ai->name} آغاز شد؛ نرخ‌های جدید روی تابلو نشستند.",
                "برای بالا بردن ضریب اشغال در {$route}، نرخ کلاس‌های پروازی {$ai->name} بازبینی شد.",
                "توازن بین پرستیژ و سهم بازار در {$route}؛ {$ai->name} قیمت بلیت‌ها را با شرایط رقابت تنظیم کرد.",
            ],
            AiPersonaEnum::CARGO_BARON => [
                "برای جذب محموله‌های تجاری بیشتر در کریدور {$route}، نرخ هر کیلو بار در {$ai->name} رقابتی‌تر شد.",
                "رقابت روی حمل بار {$route} بالا گرفته؛ فرِیترهای {$ai->name} با تعرفه تازه آماده بارگیری حداکثری هستن.",
                "ظرفیت خالی در انبار بار قابل قبول نیست؛ {$ai->name} تعرفه کارگو عادی و اکسپرس {$route} را کاهش داد.",
                "تخفیف لجستیکی جدید {$ai->name} روی مسیر {$route} فعال شد تا سهم بازار باری رو پس بگیریم.",
                "بازار کارگو {$route} حساس به قیمته؛ نرخ حمل بار {$ai->name} برای پر کردن کامل ناوگان اصلاح شد.",
                "فرستندگان بار روی {$route} حالا پیشنهاد بهتری از ناوگان تمام‌باری {$ai->name} می‌گیرن!",
            ],
            AiPersonaEnum::HUB_MASTER => [
                "برای رونق گرفتن ترافیک اتصالی در مسیر {$route}، {$ai->name} تعرفه پروازها را جذاب‌تر کرد.",
                "تغذیه هاب از شاخه {$route} اولویت داره؛ کاهش هدفمند نرخ {$ai->name} برای بالا بردن جریان مسافر انجام شد.",
                "رقابت در کریدور {$route} فشرده شده؛ {$ai->name} نرخ‌ها را تعدیل کرد تا سهم شبکه ترانزیتی حفظ بشه.",
                "قیمت‌های جدید {$ai->name} روی خط {$route} برای جذب مسافران مستقیم و یک‌توقفه به‌روزرسانی شدند.",
                "برای بازگرداندن ضریب اشغال {$route} به محدوده مطلوب، تعرفه {$ai->name} انعطاف‌پذیرتر تنظیم شد.",
                "بازتنظیم نرخی شبکه {$ai->name} در {$route}: ترافیک بیشتر یعنی درآمد پایدارتر برای کل هاب.",
            ],
            AiPersonaEnum::SHREWD_DIPLOMAT => [
                "رقابت روی مسیر {$route} جدی شده؛ نرخ جدید {$ai->name} رو برای حفظ سهم بازار و تراز سالم تعدیل کردیم.",
                "تحلیل بازار {$route} نشون داد کاهش حساب‌شده قیمت می‌تونه اشغال پروازهای {$ai->name} رو به سرعت بالا ببره.",
                "مسافرهای {$route} این روزها دنبال بهترین نسبت کیفیت به قیمتن؛ تعرفه {$ai->name} دقیقاً روی نقطه تعادل نشست.",
                "پاسخ منطقی {$ai->name} به رقابت کریدور {$route}: اصلاح قیمت بدون وارد شدن به ضرر عملیاتی.",
                "برای بهبود گردش نقدینگی و ضریب اشغال در خط {$route}، نرخ پروازهای {$ai->name} بازتنظیم شد.",
                "تعرفه جدید {$ai->name} در مسیر {$route} فعال شد؛ ترجیح می‌دیم با رقابت هوشمندانه سهم بازار رو نگه داریم.",
            ],
        };
    }

    /**
     * Picks a line not recently used by this AI and mutates $memory['recent_lines'] in place
     * so callers perform a single clean DB update with zero stale-memory overwrites.
     *
     * @param  array<int, string>  $pool
     * @param  array<string, mixed>  $memory
     */
    private function selectFreshLine(array $pool, array &$memory): string
    {
        $recent = is_array($memory['recent_lines'] ?? null) ? $memory['recent_lines'] : [];

        $fresh = array_values(array_filter(
            $pool,
            static fn (string $line): bool => ! in_array(md5($line), $recent, true)
        ));

        $chosen = ! empty($fresh)
            ? $fresh[array_rand($fresh)]
            : $pool[array_rand($pool)];

        $recent[] = md5($chosen);
        $memory['recent_lines'] = array_slice($recent, -12);

        return $chosen;
    }
}
