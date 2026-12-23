<?php

namespace App\Enums;

enum MatchEventTypeEnum: string
{
    case SEASON_CHANGE = 'season_change';
    case FUEL_SHOCK = 'fuel_shock';
    case TOURISM_EXPO = 'tourism_expo';
    case CARGO_SURGE = 'cargo_surge';
    case AIRPORT_STORM = 'airport_storm';
    case TECHNICAL_DELAY = 'technical_delay';
    case INCIDENT = 'incident';
    case CONTRACT = 'contract';
    case DIPLOMACY = 'diplomacy';
    case BANKRUPTCY_SHIELD = 'bankruptcy_shield';
    case MATCH_STATUS = 'match_status';
    case AIRSPACE_RTB = 'airspace_rtb';
    case NOTAM = 'notam';
    case TCAS_ALERT = 'tcas_alert';
    case CRASH = 'crash';
    case EMERGENCY_MAYDAY = 'emergency_mayday';
    case EMERGENCY_DIVERSION = 'emergency_diversion';
    case ATC_REQUEST = 'atc_request';
    case P2F_CONVERSION = 'p2f_conversion';
    case WEATHER_ALERT = 'weather_alert';

    public function labelFa(): string
    {
        return match ($this) {
            self::SEASON_CHANGE => 'تغییر فصل اقتصادی',
            self::FUEL_SHOCK => 'نوسان جهانی سوخت',
            self::TOURISM_EXPO => 'رویداد گردشگری / اکسپو',
            self::CARGO_SURGE => 'موج تقاضای بار',
            self::AIRPORT_STORM => 'طوفان فرودگاهی',
            self::TECHNICAL_DELAY => 'تأخیر فنی',
            self::INCIDENT => 'سانحه فنی / خروج از باند',
            self::CONTRACT => 'قرارداد خط هوایی',
            self::DIPLOMACY => 'دیپلماسی و تحریم',
            self::BANKRUPTCY_SHIELD => 'سپر ضدورشکستگی',
            self::MATCH_STATUS => 'وضعیت مسابقه',
            self::AIRSPACE_RTB => 'تغییر مسیر / بازگشت هوایی',
            self::NOTAM => 'اطلاعیه هوانوردی (NOTAM)',
            self::TCAS_ALERT => 'هشدار ضدبرخورد (TCAS)',
            self::CRASH => 'سقوط هواپیما',
            self::EMERGENCY_MAYDAY => 'وضعیت اضطراری MAYDAY / PAN-PAN',
            self::EMERGENCY_DIVERSION => 'فرود اضطراری در فرودگاه جایگزین',
            self::ATC_REQUEST => 'درخواست تعاملی برج مراقبت (ATC)',
            self::P2F_CONVERSION => 'تبدیل هواپیما به باری (P2F)',
            self::WEATHER_ALERT => 'هشدار هواشناسی و سلول طوفان',
        };
    }
}
