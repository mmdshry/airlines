<?php

namespace App\Services;

use App\Enums\AirlineAirplaneStatusEnum;
use App\Enums\RouteContractStatusEnum;
use App\Models\AircraftLease;
use App\Models\Airline;
use App\Models\AtcRequest;
use App\Models\FreightOrder;
use App\Models\GameMatch;
use App\Models\Notam;
use App\Models\RouteContract;
use App\Models\Sanction;
use App\Models\User;

class OnboardingMissionService
{
    /**
     * Canonical 10-mission Flight Academy onboarding blueprint.
     *
     * @return array<int, array{
     *     key: string,
     *     step: int,
     *     title_fa: string,
     *     short_fa: string,
     *     coach_tip_fa: string,
     *     route_name: string,
     *     data_tour_target: string,
     *     academy_chapter: string
     * }>
     */
    public function definitions(): array
    {
        return [
            [
                'key' => 'enter_match',
                'step' => 1,
                'title_fa' => 'ورود به مسابقه و ایجاد ایرلاین',
                'short_fa' => 'تأسیس ایرلاین در یک مسابقه آنلاین یا تک‌نفره با شرایط ۱۰۰٪ برابر (قانون شطرنج).',
                'coach_tip_fa' => 'همه فرماندهان با سرمایه و ناوگان برابر شروع می‌کنند؛ از نوار بالای صفحه می‌توانید سرعت شبیه‌سازی (1x–240x)، ارزش خالص و رویدادها را رصد کنید.',
                'route_name' => 'match.dashboard',
                'data_tour_target' => 'radar-map',
                'academy_chapter' => 'chess-start',
            ],
            [
                'key' => 'explore_radar',
                'step' => 2,
                'title_fa' => 'بررسی رادار ۶۰fps و هواشناسی METAR',
                'short_fa' => 'روی یک فرودگاه یا پرواز روی رادار زنده کلیک کنید تا تله‌متری ۴بعدی و گزارش METAR را ببینید.',
                'coach_tip_fa' => 'کلیک روی پین هر فرودگاه گزارش زنده METAR (باد، دید افقی، سطح باند DRY/WET) و اسلات‌های عملیاتی را نمایش می‌دهد و با زوم روی باند عملیات زمینی دیده می‌شود.',
                'route_name' => 'match.dashboard',
                'data_tour_target' => 'radar-map',
                'academy_chapter' => 'weather-metar',
            ],
            [
                'key' => 'sign_contract',
                'step' => 3,
                'title_fa' => 'امضای اولین قرارداد مسیر',
                'short_fa' => 'در صفحه قراردادها، حق پرواز مسافری یا باری به یک فرودگاه مقصد (دولتی یا رقیب) بگیرید.',
                'coach_tip_fa' => 'فرودگاه‌های بی‌طرف دولتی فوراً قرارداد را تأیید می‌کنند. به تفکیک تیک «حق پرواز مسافری/VIP» و «حق پرواز باری CARGO» دقت کنید؛ در مدل واقعی Revenue Share صفر است.',
                'route_name' => 'match.contracts',
                'data_tour_target' => 'contract-propose-form',
                'academy_chapter' => 'diplomacy-notam',
            ],
            [
                'key' => 'create_schedule',
                'step' => 4,
                'title_fa' => 'راه‌اندازی اولین خط پروازی مسافری یا باری',
                'short_fa' => 'یک هواپیمای آماده را به قرارداد فعال متصل کنید و نرخ بلیط یا بار و ذخیره سوخت ICAO را تعیین کنید.',
                'coach_tip_fa' => 'انتخاب هواپیما حالت خط را خودکار روی «مسافری/VIP» یا «باری CARGO» قفل می‌کند. حتماً پیش‌بینی Payload-Range و سود خالص را قبل از ثبت بررسی کنید.',
                'route_name' => 'match.operations',
                'data_tour_target' => 'schedule-builder',
                'academy_chapter' => 'pax-cargo-separation',
            ],
            [
                'key' => 'atc_interaction',
                'step' => 5,
                'title_fa' => 'ارسال فرمان خلبان یا پاسخ برج مراقبت ATC',
                'short_fa' => 'روی یکی از پروازهای در حال پرواز خود کلیک کرده فرمان خلبان بفرستید یا در صف برج مراقبت پاسخ دهید.',
                'coach_tip_fa' => 'در حالت پرواز (Airborne) می‌توانید صعود/نزول FL، تغییر حالت سرعت (ECON / عادی / سریع)، مسیر مستقیم DCT، انحراف طوفان یا اولویت فرود را به برج مراقبت ارسال کنید.',
                'route_name' => 'match.dashboard',
                'data_tour_target' => 'atc-tower-box',
                'academy_chapter' => 'radar-atc',
            ],
            [
                'key' => 'grow_fleet',
                'step' => 6,
                'title_fa' => 'توسعه ناوگان یا پیکربندی کابین',
                'short_fa' => 'هواپیمای جدید بخرید، از بازار LRF اجاره (Dry/Wet) بگیرید یا چیدمان کابین هواپیما را تغییر دهید.',
                'coach_tip_fa' => 'اجاره Dry تنها ۰٫۸۵٪ ماهانه (با ۲ ماه ودیعه قابل استرداد) سرمایه نقدی شما را حفظ می‌کند؛ تغییر چیدمان کابین به LCC یا لوکس سودآوری هر سگمنت را متحول می‌کند.',
                'route_name' => 'match.fleet',
                'data_tour_target' => 'fleet-market',
                'academy_chapter' => 'aircraft-catalog',
            ],
            [
                'key' => 'claim_charter',
                'step' => 7,
                'title_fa' => 'انجام مأموریت تابلوی چارتر بار یا VIP',
                'short_fa' => 'یک سفارش سودآور از تابلوی زنده چارتر باری (CARGO/P2F) یا چارتر VIP اختصاصی قبول کنید.',
                'coach_tip_fa' => 'سفارش‌های باری منحصراً با هواپیمای باری/P2F و سفارش‌های VIP منحصراً با جت شخصی یا کابین تمام-VIP انجام می‌شوند و پاداش نقدی فوری دارند.',
                'route_name' => 'match.board',
                'data_tour_target' => 'freight-board',
                'academy_chapter' => 'payload-fuel-mro',
            ],
            [
                'key' => 'upgrade_airport',
                'step' => 8,
                'title_fa' => 'ارتقای یکی از ۴ ماژول فرودگاه',
                'short_fa' => 'یکی از ماژول‌های باند/ILS، ترمینال مسافر، پایانه بار یا آشیانه MRO هاب خود را به سطح ۲ برسانید.',
                'coach_tip_fa' => 'باند سطح ۲ (ILS CAT II) اسلات‌های شما را از ۶ به ۱۲ دو برابر می‌کند؛ آشیانه MRO سطح ۲ مجوز تبدیل هواپیما به باری (P2F) و ۱۵٪ تخفیف تعمیرات را باز می‌کند.',
                'route_name' => 'match.airport',
                'data_tour_target' => 'airport-modules',
                'academy_chapter' => 'airports-ils',
            ],
            [
                'key' => 'maintenance_or_p2f',
                'step' => 9,
                'title_fa' => 'تعمیر MRO (Check A/C) یا تبدیل باری P2F',
                'short_fa' => 'در آشیانه ناوگان یک چک دوره‌ای MRO (Check A/C) اجرا کنید یا هواپیمای مسافری را به باری P2F تبدیل نمایید.',
                'coach_tip_fa' => 'سلامت زیر ۵۵٪ احتمال خرابی اضطراری موتور/هیدرولیک را تا ۱۸ برابر افزایش می‌دهد! سرویس Check A پیشگیرانه ارزان‌تر از یک فرود اضطراری یا سقوط است.',
                'route_name' => 'match.fleet',
                'data_tour_target' => 'fleet-market',
                'academy_chapter' => 'payload-fuel-mro',
            ],
            [
                'key' => 'diplomacy_finance',
                'step' => 10,
                'title_fa' => 'دیپلماسی (اتحاد/NOTAM) یا بررسی دفتر کل مالی',
                'short_fa' => 'دفتر کل مالی و رتبه‌بندی Net Worth را بررسی کنید یا یک اتحاد (Alliance) / نوتام (NOTAM) ثبت کنید.',
                'coach_tip_fa' => 'برنده مسابقه با بالاترین ارزش خالص (Net Worth) تعیین می‌شود. اتحاد ۲۰٪ تخفیف عوارض فرودگاهی می‌دهد و بررسی ریز هزینه‌ها در دفتر کل، نشتی سود را آشکار می‌کند.',
                'route_name' => 'match.finance',
                'data_tour_target' => 'finance-ledger',
                'academy_chapter' => 'economy-fees-lrf',
            ],
        ];
    }

    /**
     * Evaluates all 10 real-DB onboarding milestones for the user and persists
     * newly completed ISO-8601 timestamps inside `$user->tutorial_progress`.
     *
     * @return array{
     *     missions: array<int, array<string, mixed>>,
     *     completed_count: int,
     *     total_count: int,
     *     percent: int,
     *     is_complete: bool,
     *     is_dismissed: bool,
     *     next_mission: ?array<string, mixed>
     * }
     */
    public function evaluate(User $user, ?GameMatch $match = null, ?Airline $airline = null): array
    {
        if ($airline === null && $match !== null) {
            $airline = $user->airlineForMatch($match);
        }

        if ($airline === null && $match === null) {
            $airline = $user->airlines()
                ->with(['homeAirport', 'gameMatch'])
                ->latest('id')
                ->first();
        }

        $progress = is_array($user->tutorial_progress) ? $user->tutorial_progress : [];
        $changed = false;
        $nowIso = now()->toIso8601String();

        $checks = $this->computeLiveChecks($user, $airline, $progress);

        $missions = [];
        $completedCount = 0;
        $nextMission = null;

        foreach ($this->definitions() as $def) {
            $key = $def['key'];
            $alreadyDone = ! empty($progress[$key]);
            $isNowDone = $alreadyDone || ($checks[$key] ?? false);

            if ($isNowDone && ! $alreadyDone) {
                $progress[$key] = $nowIso;
                $changed = true;
            }

            $item = [
                ...$def,
                'completed' => $isNowDone,
                'completed_at' => $isNowDone ? (string) ($progress[$key] ?? $nowIso) : null,
            ];

            if ($isNowDone) {
                $completedCount++;
            } elseif ($nextMission === null) {
                $nextMission = $item;
            }

            $missions[] = $item;
        }

        if ($changed) {
            $user->forceFill(['tutorial_progress' => $progress])->save();
        }

        $totalCount = count($missions);
        $percent = $totalCount > 0 ? (int) round(($completedCount / $totalCount) * 100) : 0;

        return [
            'missions' => $missions,
            'completed_count' => $completedCount,
            'total_count' => $totalCount,
            'percent' => $percent,
            'is_complete' => $completedCount >= $totalCount,
            'is_dismissed' => $user->tutorial_dismissed_at !== null,
            'next_mission' => $nextMission,
        ];
    }

    public function markStepVisited(User $user, string $key): void
    {
        $validKeys = array_column($this->definitions(), 'key');
        if (! in_array($key, $validKeys, true)) {
            return;
        }

        $progress = is_array($user->tutorial_progress) ? $user->tutorial_progress : [];
        if (! empty($progress[$key])) {
            return;
        }

        $progress[$key] = now()->toIso8601String();
        $user->forceFill(['tutorial_progress' => $progress])->save();
    }

    public function dismiss(User $user): void
    {
        $user->forceFill(['tutorial_dismissed_at' => now()])->save();
    }

    public function reset(User $user): void
    {
        $user->forceFill([
            'tutorial_progress' => [],
            'tutorial_dismissed_at' => null,
        ])->save();
    }

    /**
     * Runs real database queries only for steps not already recorded in `$progress`.
     *
     * @param  array<string, mixed>  $progress
     * @return array<string, bool>
     */
    protected function computeLiveChecks(User $user, ?Airline $airline, array $progress): array
    {
        $results = [];

        // 1. Enter match & create airline
        if (empty($progress['enter_match'])) {
            $results['enter_match'] = $airline !== null || $user->airlines()->exists();
        }

        if ($airline === null) {
            return $results;
        }

        $airlineId = (int) $airline->id;

        // 2. Explore radar & METAR (also satisfied if player already dispatched flights)
        if (empty($progress['explore_radar'])) {
            $results['explore_radar'] = $airline->flights()->exists();
        }

        // 3. Sign first active route contract
        if (empty($progress['sign_contract'])) {
            $results['sign_contract'] = RouteContract::query()
                ->where('status', RouteContractStatusEnum::ACTIVE)
                ->where(function ($q) use ($airlineId): void {
                    $q->where('proposer_airline_id', $airlineId)
                        ->orWhere('target_airline_id', $airlineId);
                })
                ->exists();
        }

        // 4. Launch first passenger or cargo schedule
        if (empty($progress['create_schedule'])) {
            $results['create_schedule'] = $airline->flightSchedules()->exists();
        }

        // 5. Pilot ATC request or Tower ATC response
        if (empty($progress['atc_interaction'])) {
            $results['atc_interaction'] = AtcRequest::query()
                ->where(function ($q) use ($airlineId): void {
                    $q->where('airline_id', $airlineId)
                        ->orWhere('responder_airline_id', $airlineId);
                })
                ->exists();
        }

        // 6. Grow fleet (buy/lease >=2 aircraft, non-starter aircraft, or cabin retrofit)
        if (empty($progress['grow_fleet'])) {
            $operatedCount = $airline->operatedAirplanes()->count();
            $hasNonStarter = $operatedCount >= 2
                || $airline->ownedAirplanes()->where('is_starter', false)->exists()
                || $airline->operatedAirplanes()
                    ->whereNotIn('cabin_layout', ['balanced', 'cargo_only'])
                    ->exists()
                || AircraftLease::query()
                    ->where(function ($q) use ($airlineId): void {
                        $q->where('lessee_airline_id', $airlineId)
                            ->orWhere('lessor_airline_id', $airlineId);
                    })
                    ->exists();
            $results['grow_fleet'] = $hasNonStarter;
        }

        // 7. Claim cargo or VIP charter mission
        if (empty($progress['claim_charter'])) {
            $results['claim_charter'] = FreightOrder::query()
                ->where('claimed_by_airline_id', $airlineId)
                ->exists();
        }

        // 8. Upgrade any of the 4 airport modules to level >= 2
        if (empty($progress['upgrade_airport'])) {
            $home = $airline->relationLoaded('homeAirport')
                ? $airline->homeAirport
                : $airline->homeAirport()->first();

            $results['upgrade_airport'] = $home !== null && (
                (int) $home->runway_level >= 2
                || (int) $home->passenger_terminal_level >= 2
                || (int) $home->cargo_terminal_level >= 2
                || $home->effectiveMroLevel() >= 2
                || (int) $home->total_upgrade_invested > 0
            );
        }

        // 9. Perform MRO maintenance (Check A/C/D) or P2F freighter conversion
        if (empty($progress['maintenance_or_p2f'])) {
            $hasAircraftMro = $airline->operatedAirplanes()
                ->where(function ($q): void {
                    $q->whereIn('status', [
                        AirlineAirplaneStatusEnum::MAINTENANCE->value,
                        AirlineAirplaneStatusEnum::P2F_CONVERTING->value,
                    ])
                        ->orWhereNotNull('maintenance_ends_at')
                        ->orWhereNotNull('p2f_converted_at')
                        ->orWhereNotNull('p2f_completes_at');
                })
                ->exists();

            if (! $hasAircraftMro) {
                $hasAircraftMro = $airline->transactions()
                    ->where('type', 'withdraw')
                    ->where(function ($q): void {
                        $q->where('meta', 'like', '%maintenance%')
                            ->orWhere('meta', 'like', '%p2f%');
                    })
                    ->exists();
            }

            $results['maintenance_or_p2f'] = $hasAircraftMro;
        }

        // 10. Diplomacy (Alliance / NOTAM / Sanction) or Finance Ledger visit
        if (empty($progress['diplomacy_finance'])) {
            $results['diplomacy_finance'] = $airline->alliance_id !== null
                || Notam::query()->where('issuer_airline_id', $airlineId)->exists()
                || Sanction::query()->where('imposer_airline_id', $airlineId)->exists();
        }

        return $results;
    }
}
