<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Core Match & Time Scale Configuration
    |--------------------------------------------------------------------------
    | Base time_scale = 60 (at speed_multiplier = 1.0000 -> 60x game speed).
    | Supports 1x real-time (multiplier 0.0167) through 240x (multiplier 4.0).
    */
    'time_scale' => 60,
    'game_speed_options' => [
        ['label' => '1x (واقعی)', 'speed_x' => 1, 'multiplier' => 0.0167],
        ['label' => '10x', 'speed_x' => 10, 'multiplier' => 0.1667],
        ['label' => '30x', 'speed_x' => 30, 'multiplier' => 0.5000],
        ['label' => '60x', 'speed_x' => 60, 'multiplier' => 1.0000],
        ['label' => '120x', 'speed_x' => 120, 'multiplier' => 2.0000],
        ['label' => '240x', 'speed_x' => 240, 'multiplier' => 4.0000],
    ],
    'allowed_durations_days' => [2, 4, 7],
    'starting_cash' => 50_000_000,
    'starter_airplane_slug' => 'boeing-737-700',
    'default_max_players' => 20,
    'min_players_to_start' => 2,

    /*
    |--------------------------------------------------------------------------
    | Neutral Government Airport Tariffs (Real-World Aviation Fees, Zero RevShare)
    |--------------------------------------------------------------------------
    */
    'neutral_airport' => [
        'contract_price' => 350_000,
        'landing_fee_per_ton' => 14,
        'pax_terminal_fee_per_pax' => 28,
        'cargo_handling_fee_per_ton' => 95,
        'gate_parking_fee_per_hour' => 380,
        'revenue_share_pct' => 0.0, // Eliminated in real-world aviation model
        'transit_fee_per_pax' => 28,
        'transit_fee_per_ton' => 95,
        'home_hub_fee_discount_pct' => 50.0,
        'default_duration_game_days' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Real-World Airport, Navigation, Catering & Emergency Fees
    |--------------------------------------------------------------------------
    */
    'airport_fees' => [
        'landing_fee_per_ton' => [
            'default' => 14,
            'min' => 8,
            'max' => 32,
        ],
        'pax_terminal_fee_per_pax' => [
            'default' => 28,
            'min' => 12,
            'max' => 65,
            'vip_multiplier' => 2.0,
        ],
        'cargo_handling_fee_per_ton' => [
            'default' => 95,
            'min' => 50,
            'max' => 190,
            'express_multiplier' => 1.35,
        ],
        'gate_parking_fee_per_hour' => [
            'regional' => 220,
            'narrowbody' => 380,
            'private' => 320,
            'widebody' => 750,
            'cargo' => 620,
            'supersonic' => 950,
        ],
        // Eurocontrol / ICAO formula: sqrt(MTOW / 50) * (distance_km / 100) * unit_rate
        'overflight_nav_unit_rate' => 65.0,
        'catering_handling_per_pax' => [
            'economy' => 14,
            'business' => 48,
            'vip' => 125,
        ],
        'home_hub_discount_ratio' => 0.50,
        'emergency_diversion_base_fee' => 18_500,
        'emergency_pax_care_per_pax' => 260,
        'emergency_cargo_rehandle_per_ton' => 140,
    ],

    /*
    |--------------------------------------------------------------------------
    | Anti-Collusion & Fair Market Guardrails
    |--------------------------------------------------------------------------
    */
    'guardrails' => [
        'contract_price_min' => 0,
        'contract_price_max' => 5_000_000,
        'revenue_share_min_pct' => 0.0,
        'revenue_share_max_pct' => 0.0,
        'landing_fee_min_per_ton' => 8,
        'landing_fee_max_per_ton' => 32,
        'pax_terminal_fee_min' => 12,
        'pax_terminal_fee_max' => 65,
        'cargo_handling_fee_min' => 50,
        'cargo_handling_fee_max' => 190,
        'transit_fee_min_per_pax' => 12,
        'transit_fee_max_per_pax' => 65,
        'fee_discount_max_pct' => 50.0,
        'contract_offer_ttl_real_hours' => 6,
        'contract_min_game_days' => 15,
        'contract_max_game_days' => 180,
        'used_sale_min_ratio' => 0.55,
        'used_sale_max_ratio' => 1.35,
        'market_instant_sell_ratio' => 0.72,
        'lease_hourly_min_ratio' => 0.70,
        'lease_hourly_max_ratio' => 1.40,
    ],

    /*
    |--------------------------------------------------------------------------
    | Real-World Aircraft Leasing (LRF Dry & Wet/ACMI)
    |--------------------------------------------------------------------------
    */
    'lease' => [
        'monthly_lrf_dry' => 0.0085,   // 0.85%/month of market value (~0.0000118/game-hour)
        'monthly_lrf_wet' => 0.0135,   // 1.35%/month (lessor covers crew, scheduled maintenance & insurance)
        'deposit_months' => 2,         // Refundable upon healthy return
        'hours_per_month' => 720,
        'wet_lessor_covers' => ['crew', 'maintenance', 'insurance'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Diplomacy, Breach & Sanctions
    |--------------------------------------------------------------------------
    */
    'diplomacy' => [
        'breach_penalty_pct' => 0.25,
        'breach_penalty_min' => 750_000,
        'breach_diplomatic_hit' => 15,
        'sanction_base_cost' => 600_000,
        'sanction_net_worth_pct' => 0.025,
        'sanction_net_worth_cap' => 6_000_000,
        'sanction_per_contract_cost' => 450_000,
        'sanction_contract_value_pct' => 0.15,
        'sanction_per_hub_level_cost' => 180_000,
        'sanction_alliance_multiplier' => 1.35,
        'sanction_repeat_step_multiplier' => 0.35,
        'sanction_low_diplomacy_max_surcharge' => 0.30,
        'sanction_diplomatic_hit' => 15,
        'sanction_duration_real_hours' => 6,
        'sanction_cooldown_real_hours' => 2,
        'sanction_lift_base_ratio' => 0.55,
        'sanction_lift_min_cost' => 250_000,
        'sanction_lift_diplomatic_recovery' => 5,
        'alliance_creation_cost' => 2_500_000,
        'alliance_max_members' => 4,
        'alliance_default_discount_pct' => 20.0,
    ],

    /*
    |--------------------------------------------------------------------------
    | Airspace No-Fly Zones, Detour Routing & Live Slot RTB Configuration
    |--------------------------------------------------------------------------
    */
    'airspace' => [
        'default_radius_km' => 450,
        'detour_clearance_km' => 95,
        'max_detour_passes' => 4,
        'slot_approach_check_progress' => 0.72,
        'slot_turnaround_grace_seconds' => 60,
        'rtb_slot_full_reputation_hit' => 0.6,
        'rtb_sanction_reputation_hit' => 0.0,
        'country_radius_km' => [
            'SVO' => 950, // روسیه
            'CAN' => 900, // چین
            'YYZ' => 880, // کانادا
            'JFK' => 850, // آمریکا (شرق)
            'LAX' => 850, // آمریکا (غرب)
            'GRU' => 850, // برزیل
            'SYD' => 820, // استرالیا
            'DEL' => 720, // هند
            'IKA' => 620, // ایران
            'IST' => 520, // ترکیه
            'CAI' => 520, // مصر
            'CDG' => 460, // فرانسه
            'HND' => 450, // ژاپن
            'FRA' => 430, // آلمان
            'LHR' => 390, // بریتانیا
            'AMS' => 280, // هلند
            'DXB' => 280, // امارات
            'DOH' => 260, // قطر
            'SIN' => 250, // سنگاپور
            'HKG' => 240, // هنگ‌کنگ
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | NOTAM (Notice to Air Missions) Blanket Airspace Closure Configuration
    |--------------------------------------------------------------------------
    */
    'notam' => [
        'allowed_durations_minutes' => [15, 30, 60],
        'base_cost_by_duration' => [
            15 => 400_000,
            30 => 750_000,
            60 => 1_400_000,
        ],
        'per_hub_level_cost' => 140_000,
        'per_disrupted_flight_cost' => 95_000,
        'per_active_contract_cost' => 160_000,
        'net_worth_pct' => 0.012,
        'net_worth_cap' => 3_500_000,
        'cancel_fee_ratio' => 0.10,
        'cancel_min_cost' => 90_000,
        'cooldown_multiplier' => 2.0,
        'min_cancel_cooldown_minutes' => 15,
        'min_full_cooldown_minutes' => 30,
        'reputation_hit' => [
            15 => 1.0,
            30 => 2.0,
            60 => 3.5,
        ],
        'diplomatic_hit' => [
            15 => 3,
            30 => 6,
            60 => 10,
        ],
        'reason_presets' => [
            'military_exercise' => [
                'label_fa' => 'رزمایش و عملیات هوایی سراسری',
                'icao_code_text' => 'MILITARY AIRSPACE EXERCISE — ALL CIVIL TRAFFIC PROHIBITED',
            ],
            'atc_outage' => [
                'label_fa' => 'بروزرسانی اضطراری رادار و سیستم کنترل ترافیک (ATC)',
                'icao_code_text' => 'ATC RADAR SYSTEM MAINTENANCE — FIR CLOSED',
            ],
            'security_emergency' => [
                'label_fa' => 'وضعیت اضطراری امنیتی و بستن کامل آسمان کشور',
                'icao_code_text' => 'SECURITY EMERGENCY — TOTAL AIRSPACE CLOSURE',
            ],
            'volcanic_weather' => [
                'label_fa' => 'شرایط خطرناک جوی / ابر خاکستر آتشفشانی',
                'icao_code_text' => 'SEVERE WEATHER / VOLCANIC ASH HAZARD — AIRSPACE CLOSED',
            ],
            'vip_corridor' => [
                'label_fa' => 'کریدور حفاظتی ویژه و اجلاس عالی بین‌المللی',
                'icao_code_text' => 'RESTRICTED VIP SECURITY CORRIDOR — AIRSPACE CLOSED',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Realistic Ground Phases (Game-Time Seconds), Interactive ATC & Emergency
    |--------------------------------------------------------------------------
    */
    'atc_ground_phases' => [
        // Real-world game-time durations
        'pushback_game_sec' => 180,
        'taxi_speed_kts' => 18,
        'lineup_wait_game_sec' => 45,
        'takeoff_roll_game_sec' => 42,
        'landing_roll_game_sec' => 36,
        'onboarding_game_min_base' => 15,
        'offboarding_game_min_base' => 10,
        // Backward-compatible legacy keys for Wave 1 transition
        'onboarding_sec' => 8,
        'taxi_out_sec' => 6,
        'takeoff_roll_sec' => 5,
        'landing_roll_sec' => 5,
        'taxi_in_sec' => 6,
        'offboarding_sec' => 6,
    ],

    'atc_requests' => [
        'human_tower_timeout_normal_sec' => 20,
        'human_tower_timeout_emergency_sec' => 15,
        'mayday_denial_diplomatic_hit' => 25,
        'mayday_denial_reputation_hit' => 15.0,
        'holding_pattern_game_minutes' => 10,
        'max_pending_per_flight' => 2,
    ],

    'emergency' => [
        'fire_deadline_game_minutes' => 22,
        'engine_failure_speed_factor' => 0.78,
        'engine_failure_fuel_factor' => 1.24,
        'engine_failure_max_fl_ft' => 26000,
        'hydraulic_landing_runway_factor' => 1.30,
        'depressurization_target_alt_ft' => 10000,
        'depressurization_fuel_factor' => 1.35,
        'wet_runway_factor' => 1.15,
        'contaminated_runway_factor' => 1.35,
        'excursion_margin_ratio' => 0.88,
        'base_fault_prob_per_flight_hour' => 0.0008,
        'low_condition_fault_multiplier' => 18.0,
    ],

    /*
    |--------------------------------------------------------------------------
    | ICAO Fuel Reserve Formula & Montreal Convention Crash Liability
    |--------------------------------------------------------------------------
    */
    'fuel' => [
        'contingency_pct' => 5.0,
        'alternate_default_km' => 350,
        'final_reserve_minutes_jet' => 30,
        'final_reserve_minutes_prop' => 45,
        'holding_burn_ratio' => 0.68,
        'allowed_reserve_pcts' => [10, 15, 25],
        'default_reserve_pct' => 15,
        'minimum_fuel_margin_minutes' => 45,
        'mayday_fuel_margin_minutes' => 30,
        'mayday_threshold_pct' => 8.0,
        // Montreal Convention: zero crash insurance exploit!
        'crash_pax_liability_usd' => 220_000,
        'crash_cargo_liability_per_kg' => 30,
        'crash_regulatory_fine_ratio' => 0.35,
        'crash_regulatory_fine_min' => 2_500_000,
        'crash_hull_insurance_ratio' => 0.85,
        'crash_insurance_deductible_ratio' => 0.30,
        'crash_liability_ratio' => 0.35,
        'crash_insurance_ratio' => 0.55,
        'crash_reputation_hit' => 25.0,
        'neglect_leak_condition_threshold' => 25.0,
    ],

    /*
    |--------------------------------------------------------------------------
    | Realistic ICAO/FAA TCAS II Separation Envelope
    |--------------------------------------------------------------------------
    */
    'tcas' => [
        'ta_horizontal_nm' => 7.5,
        'ta_vertical_ft' => 1200,
        'ra_horizontal_nm' => 5.0,
        'ra_vertical_ft' => 1000,
        'collision_horizontal_nm' => 0.35,
        'collision_vertical_ft' => 200,
        'ra_climb_descent_fpm' => 2000,
        'clear_of_conflict_recovery_fpm' => 1000,
        'ra_altitude_delta_ft' => 1000,
        'avionics_fail_condition' => 30.0,
        'alert_visual_seconds' => 25,
    ],

    /*
    |--------------------------------------------------------------------------
    | Bankruptcy Shield, Loans (7.5% APR), Fuel & Hull Insurance
    |--------------------------------------------------------------------------
    */
    'finance' => [
        'grace_period_game_hours' => 24,
        'emergency_loan_max_equity_ratio' => 0.40,
        'emergency_loan_annual_interest_rate' => 0.075,
        'emergency_loan_monthly_interest_rate' => 0.00625, // 7.5% APR / 12
        'base_fuel_price_per_kg' => 0.85,
        'fuel_index_min' => 0.70,
        'fuel_index_max' => 1.80,
        'crew_cost_per_hour_base' => 1050,
        'insurance_monthly_hull_rate' => 0.0018, // ~2.16%/yr hull + passenger liability
        'fixed_overhead_per_aircraft_hourly' => 180,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cabin Layout Multipliers (Real Seat-Footprint Physics)
    |--------------------------------------------------------------------------
    | Business seat footprint = 2.2x economy; First/VIP suite = 4.0x economy.
    | LCC scales up to strict certified max_exit_seats.
    */
    'cabin_layouts' => [
        'lcc' => [
            'label_fa' => 'تمام‌اکونومی (LCC)',
            'eco_ratio' => 1.00,
            'use_max_exit_seats' => true,
            'biz_ratio' => 0.0,
            'vip_ratio' => 0.0,
            'seat_footprint' => ['eco' => 1.0, 'biz' => 2.2, 'vip' => 4.0],
            'comfort_delta' => -12,
            'turnaround_multiplier' => 0.88,
            'opex_multiplier' => 0.93,
        ],
        'balanced' => [
            'label_fa' => 'متعادل (Standard)',
            'eco_ratio' => 0.68,
            'biz_ratio' => 0.14,
            'vip_ratio' => 0.02,
            'seat_footprint' => ['eco' => 1.0, 'biz' => 2.2, 'vip' => 4.0],
            'comfort_delta' => 0,
            'turnaround_multiplier' => 1.00,
            'opex_multiplier' => 1.00,
        ],
        'luxury' => [
            'label_fa' => 'لوکس و بیزنس (Premium)',
            'eco_ratio' => 0.25,
            'biz_ratio' => 0.24,
            'vip_ratio' => 0.07,
            'seat_footprint' => ['eco' => 1.0, 'biz' => 2.2, 'vip' => 4.0],
            'comfort_delta' => 18,
            'turnaround_multiplier' => 1.12,
            'opex_multiplier' => 1.14,
        ],
        'all_vip' => [
            'label_fa' => 'تمام VIP تجاری (All-VIP)',
            'eco_ratio' => 0.0,
            'biz_ratio' => 0.0,
            'vip_ratio' => 0.28,
            'seat_footprint' => ['eco' => 1.0, 'biz' => 2.2, 'vip' => 4.0],
            'comfort_delta' => 28,
            'turnaround_multiplier' => 1.10,
            'opex_multiplier' => 1.22,
        ],
        'vip_private' => [
            'label_fa' => 'کابین اختصاصی جت شخصی',
            'eco_ratio' => 0.0,
            'biz_ratio' => 0.0,
            'vip_ratio' => 1.00,
            'seat_footprint' => ['eco' => 1.0, 'biz' => 2.2, 'vip' => 4.0],
            'comfort_delta' => 15,
            'turnaround_multiplier' => 0.90,
            'opex_multiplier' => 1.00,
        ],
        'cargo_only' => [
            'label_fa' => 'فضای باری خالص (Cargo Only)',
            'eco_ratio' => 0.0,
            'biz_ratio' => 0.0,
            'vip_ratio' => 0.0,
            'comfort_delta' => 0,
            'turnaround_multiplier' => 1.00,
            'opex_multiplier' => 1.00,
        ],
        'retrofit_cost_ratio' => 0.035,
        'retrofit_game_minutes' => 180,
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance (FH + FC Wear, Check A / C / D & P2F Conversion)
    |--------------------------------------------------------------------------
    */
    'maintenance' => [
        'wear_per_flight_hour_modern' => 0.08,
        'wear_per_flight_hour_classic' => 0.12,
        'wear_per_flight_hour_vintage' => 0.16,
        'wear_per_flight_hour_supersonic' => 0.22,
        'wear_per_flight_cycle_modern' => 0.12,
        'wear_per_flight_cycle_classic' => 0.18,
        'wear_per_flight_cycle_vintage' => 0.25,
        'wear_per_flight_cycle_supersonic' => 0.35,
        'check_a_interval_fh_default' => 500,
        'check_c_interval_fh_default' => 6000,
        'check_a_restore' => 35.0,
        'check_a_game_minutes' => 360,
        'check_a_cost_ratio' => 0.0045,
        'check_c_restore' => 100.0,
        'check_c_game_minutes' => 1440,
        'check_c_cost_ratio' => 0.022,
        'check_d_restore' => 100.0,
        'check_d_game_minutes' => 2880,
        'check_d_cost_ratio' => 0.048,
        'safe_threshold' => 70.0,
        'warning_threshold' => 55.0,
        'danger_threshold' => 35.0,
        'p2f_mro_discount_per_level' => 0.08,
        'p2f_mro_speed_bonus_per_level' => 0.12,
    ],

    /*
    |--------------------------------------------------------------------------
    | Real-World Airport 4-Module Upgrade Tables (Levels 1..4)
    |--------------------------------------------------------------------------
    */
    'airport_modules' => [
        'runway_atc' => [
            1 => [
                'cost' => 0,
                'max_slots' => 6,
                'pax_slots' => 4,
                'cargo_slots' => 2,
                'ils_category' => 'CAT_I',
                'min_visibility_m' => 800,
                'parallel_runway' => false,
                'label_fa' => 'تک‌بانده + سیستم ILS CAT I',
            ],
            2 => [
                'cost' => 12_000_000,
                'max_slots' => 12,
                'pax_slots' => 8,
                'cargo_slots' => 4,
                'ils_category' => 'CAT_II',
                'min_visibility_m' => 350,
                'parallel_runway' => true,
                'label_fa' => 'باند موازی + سیستم ILS CAT II',
            ],
            3 => [
                'cost' => 28_000_000,
                'max_slots' => 20,
                'pax_slots' => 14,
                'cargo_slots' => 6,
                'ils_category' => 'CAT_IIIa',
                'min_visibility_m' => 200,
                'parallel_runway' => true,
                'label_fa' => 'باند سنگین موازی + ILS CAT IIIa',
            ],
            4 => [
                'cost' => 55_000_000,
                'max_slots' => 32,
                'pax_slots' => 22,
                'cargo_slots' => 10,
                'ils_category' => 'CAT_IIIc',
                'min_visibility_m' => 0,
                'parallel_runway' => true,
                'label_fa' => 'سوپرهاب تمام‌جوی + ILS CAT IIIc',
            ],
        ],
        'passenger_terminal' => [
            1 => [
                'cost' => 0,
                'pax_multiplier' => 1.00,
                'vip_multiplier' => 1.00,
                'score_bonus' => 0.00,
                'pax_gates' => 6,
                'label_fa' => 'ترمینال مسافری استاندارد',
            ],
            2 => [
                'cost' => 10_000_000,
                'pax_multiplier' => 1.30,
                'vip_multiplier' => 1.45,
                'score_bonus' => 0.12,
                'pax_gates' => 10,
                'label_fa' => 'ترمینال بین‌المللی + لانژ بیزنس',
            ],
            3 => [
                'cost' => 24_000_000,
                'pax_multiplier' => 1.70,
                'vip_multiplier' => 2.00,
                'score_bonus' => 0.25,
                'pax_gates' => 16,
                'label_fa' => 'ترمینال مدرن + لانژ اختصاصی VIP',
            ],
            4 => [
                'cost' => 48_000_000,
                'pax_multiplier' => 2.20,
                'vip_multiplier' => 2.80,
                'score_bonus' => 0.40,
                'pax_gates' => 24,
                'label_fa' => 'مگاترمینال ۵ ستاره مسافری',
            ],
        ],
        'cargo_terminal' => [
            1 => [
                'cost' => 0,
                'cargo_multiplier' => 1.00,
                'express_multiplier' => 1.00,
                'cold_score' => 0.25,
                'cargo_gates' => 2,
                'label_fa' => 'پایانه باری پایه',
            ],
            2 => [
                'cost' => 9_000_000,
                'cargo_multiplier' => 1.40,
                'express_multiplier' => 1.55,
                'cold_score' => 0.55,
                'cargo_gates' => 4,
                'label_fa' => 'پایانه بار مکانیزه + انبار سرد',
            ],
            3 => [
                'cost' => 22_000_000,
                'cargo_multiplier' => 1.90,
                'express_multiplier' => 2.25,
                'cold_score' => 0.82,
                'cargo_gates' => 6,
                'label_fa' => 'هاب باری اکسپرس + زنجیره سرد',
            ],
            4 => [
                'cost' => 44_000_000,
                'cargo_multiplier' => 2.60,
                'express_multiplier' => 3.10,
                'cold_score' => 1.00,
                'cargo_gates' => 10,
                'label_fa' => 'سوپرهاب هوشمند بار و دارو',
            ],
        ],
        'mro_hangar' => [
            1 => [
                'cost' => 0,
                'maintenance_cost_discount' => 0.00,
                'maintenance_speed_bonus' => 0.00,
                'p2f_enabled' => false,
                'p2f_discount' => 0.00,
                'label_fa' => 'آشیانه خط پرواز (Line Maintenance)',
            ],
            2 => [
                'cost' => 8_500_000,
                'maintenance_cost_discount' => 0.15,
                'maintenance_speed_bonus' => 0.20,
                'p2f_enabled' => true,
                'p2f_discount' => 0.00,
                'label_fa' => 'آشیانه Check A/C + مجوز تبدیل P2F',
            ],
            3 => [
                'cost' => 20_000_000,
                'maintenance_cost_discount' => 0.28,
                'maintenance_speed_bonus' => 0.35,
                'p2f_enabled' => true,
                'p2f_discount' => 0.12,
                'label_fa' => 'مرکز تخصصی MRO و تبدیل P2F',
            ],
            4 => [
                'cost' => 42_000_000,
                'maintenance_cost_discount' => 0.40,
                'maintenance_speed_bonus' => 0.50,
                'p2f_enabled' => true,
                'p2f_discount' => 0.24,
                'label_fa' => 'ابرآشیانه MRO تمام‌عیار و Check D',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Segment Competition Weights & Price Tolerances
    |--------------------------------------------------------------------------
    */
    'competition' => [
        'softmax_lambda' => 4.6,
        'walk_away_utility' => 0.72,
        'segments' => [
            'economy' => [
                'max_price_ratio' => 1.35,
                'beta' => 2.4,
                'weights' => ['price' => 0.55, 'quality' => 0.05, 'reputation' => 0.10, 'speed' => 0.10, 'frequency' => 0.15, 'airport' => 0.05],
            ],
            'business' => [
                'max_price_ratio' => 1.60,
                'beta' => 1.6,
                'weights' => ['price' => 0.25, 'quality' => 0.15, 'reputation' => 0.20, 'speed' => 0.25, 'frequency' => 0.10, 'airport' => 0.05],
            ],
            'vip' => [
                'max_price_ratio' => 2.20,
                'beta' => 0.95,
                'weights' => ['price' => 0.10, 'quality' => 0.35, 'reputation' => 0.25, 'speed' => 0.20, 'frequency' => 0.00, 'airport' => 0.10],
            ],
            'general_cargo' => [
                'max_price_ratio' => 1.30,
                'beta' => 2.3,
                'weights' => ['price' => 0.60, 'quality' => 0.10, 'reputation' => 0.10, 'speed' => 0.10, 'frequency' => 0.00, 'airport' => 0.10],
            ],
            'express_cargo' => [
                'max_price_ratio' => 1.85,
                'beta' => 1.15,
                'weights' => ['price' => 0.20, 'quality' => 0.25, 'reputation' => 0.20, 'speed' => 0.35, 'frequency' => 0.00, 'airport' => 0.00],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Seasonal Multipliers (Hemisphere-Aware in Demand Engine)
    |--------------------------------------------------------------------------
    */
    'seasons' => [
        'spring' => ['label_fa' => 'بهار (معتدل)', 'pax' => 1.05, 'vip' => 1.00, 'cargo' => 1.00],
        'summer' => ['label_fa' => 'تابستان (اوج سفر)', 'pax' => 1.35, 'vip' => 1.15, 'cargo' => 0.95],
        'autumn' => ['label_fa' => 'پاییز (اوج بار و تجارت)', 'pax' => 0.95, 'vip' => 1.10, 'cargo' => 1.38],
        'winter' => ['label_fa' => 'زمستان (طوفان و VIP)', 'pax' => 0.88, 'vip' => 1.32, 'cargo' => 1.15],
    ],

    /*
    |--------------------------------------------------------------------------
    | Singleplayer Starting Presets & Fleet Profiles
    |--------------------------------------------------------------------------
    */
    'singleplayer' => [
        'duration_presets_minutes' => [15, 30, 60, 120, 240],
        'allowed_speed_multipliers' => [0.0167, 0.1667, 0.5, 1.0, 2.0, 4.0],
        'presets' => [
            'hardcore' => [
                'label_fa' => 'استارتاپ سخت',
                'desc_fa' => 'سرمایه محدود ۳۰ میلیون دلار، یک Embraer E190 و فرودگاه سطح ۱ — چالش مدیریت واقعی.',
                'starting_cash' => 30_000_000,
                'fleet_profile' => 'regional_starter',
                'airport_level' => 1,
            ],
            'standard' => [
                'label_fa' => 'استاندارد متقارن',
                'desc_fa' => '۵۵ میلیون دلار سرمایه، یک Boeing 737-700 و فرودگاه سطح ۱ — استاندارد کلاسیک.',
                'starting_cash' => 55_000_000,
                'fleet_profile' => 'standard_737',
                'airport_level' => 1,
            ],
            'fast_tycoon' => [
                'label_fa' => 'سرمایه‌دار سریع',
                'desc_fa' => '۱۰۰ میلیون دلار سرمایه، ناوگان دوحالته (مسافری 737-800 + باری 767-300F) و فرودگاه سطح ۲.',
                'starting_cash' => 100_000_000,
                'fleet_profile' => 'dual_pax_cargo',
                'airport_level' => 2,
            ],
            'aviation_giant' => [
                'label_fa' => 'غول هوانوردی',
                'desc_fa' => '۱۵۰ میلیون دلار، ۳ فروند ناوگان قاره‌پیما (A320neo + A330-900neo + B777F) و فرودگاه سطح ۲.',
                'starting_cash' => 150_000_000,
                'fleet_profile' => 'global_trio',
                'airport_level' => 2,
            ],
        ],
        'fleet_profiles' => [
            'regional_starter' => [
                'label_fa' => '۱ فروند منطقه‌ای (Embraer E190)',
                'slugs' => ['embraer-e190'],
            ],
            'standard_737' => [
                'label_fa' => '۱ فروند مسافری (Boeing 737-700)',
                'slugs' => ['boeing-737-700'],
            ],
            'dual_pax_cargo' => [
                'label_fa' => '۲ فروند مجزا (Boeing 737-800 مسافری + Boeing 767-300F باری)',
                'slugs' => ['boeing-737-800', 'boeing-767-300f'],
            ],
            'global_trio' => [
                'label_fa' => '۳ فروند جهانی (A320neo + A330-900neo + Boeing 777F باری)',
                'slugs' => ['airbus-a320neo', 'airbus-a330-900-neo', 'boeing-777f'],
            ],
        ],
    ],
];
