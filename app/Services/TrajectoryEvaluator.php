<?php

namespace App\Services;

use App\Enums\FlightStatusEnum;
use App\Models\Flight;
use Carbon\CarbonInterface;

class TrajectoryEvaluator
{
    public const EARTH_RADIUS_KM = 6371.0;

    public const KTS_TO_MS = 0.5144444;

    public const GRAVITY_MS2 = 9.80665;

    /**
     * Evaluates the deterministic 4D state of a Flight at timestamp $at (defaults to now()).
     * Identical mathematical model to resources/js/radar/flightradar-map.js.
     * Gracefully falls back to legacy waypoints_json if trajectory_json is absent.
     *
     * @return array{
     *     lat: float,
     *     lng: float,
     *     heading_deg: float,
     *     alt_ft: int,
     *     vs_fpm: int,
     *     gs_kts: int,
     *     ias_kts: int,
     *     tas_kts: int,
     *     mach: float,
     *     bank_deg: float,
     *     phase: string,
     *     phase_key: string,
     *     progress: float,
     *     flown_km: float,
     *     remaining_km: float,
     *     segment_index: int,
     *     seg_dist_km: float,
     *     wind_kts: float,
     *     on_ground: bool,
     *     is_airborne: bool,
     *     remaining_waypoints: array<int, array{0: float, 1: float}>
     * }
     */
    public static function evaluate(Flight $flight, ?CarbonInterface $at = null): array
    {
        $now = $at ?? now();
        $nowMs = (int) $now->getTimestampMs();

        $traj = $flight->trajectory_json;
        if (is_array($traj) && ! empty($traj['segments'])) {
            $tcasOffset = (int) ($flight->tcas_altitude_offset_ft ?? 0);

            return self::evaluateTrajectory($traj, $nowMs, $tcasOffset);
        }

        return self::evaluateLegacyFallback($flight, $now);
    }

    /**
     * Evaluates a raw trajectory_json array directly at millisecond epoch $nowMs.
     *
     * @param  array<string, mixed>  $traj
     * @return array{
     *     lat: float,
     *     lng: float,
     *     heading_deg: float,
     *     alt_ft: int,
     *     vs_fpm: int,
     *     gs_kts: int,
     *     ias_kts: int,
     *     tas_kts: int,
     *     mach: float,
     *     bank_deg: float,
     *     phase: string,
     *     phase_key: string,
     *     progress: float,
     *     flown_km: float,
     *     remaining_km: float,
     *     segment_index: int,
     *     seg_dist_km: float,
     *     wind_kts: float,
     *     on_ground: bool,
     *     is_airborne: bool,
     *     remaining_waypoints: array<int, array{0: float, 1: float}>
     * }
     */
    public static function evaluateTrajectory(array $traj, int $nowMs, int $tcasAltOffsetFt = 0): array
    {
        $segments = $traj['segments'] ?? [];
        $segCount = count($segments);
        if ($segCount === 0) {
            return self::zeroState();
        }

        $timeScale = max(0.01, (float) ($traj['time_scale'] ?? 60.0));
        $totalDistKm = max(0.001, (float) ($traj['total_distance_km'] ?? 1.0));
        $maxBank = (float) ($traj['max_bank_deg'] ?? 25.0);

        // Locate active segment
        $segIdx = $segCount - 1;
        if ($nowMs <= (int) ($segments[0]['start_ms'] ?? 0)) {
            $segIdx = 0;
        } else {
            for ($i = 0; $i < $segCount; $i++) {
                $sStart = (int) ($segments[$i]['start_ms'] ?? 0);
                $sEnd = (int) ($segments[$i]['end_ms'] ?? $sStart);
                if ($nowMs <= $sEnd || $i === $segCount - 1) {
                    $segIdx = $i;
                    break;
                }
            }
        }

        $seg = $segments[$segIdx];
        $sStart = (int) ($seg['start_ms'] ?? 0);
        $sEnd = max($sStart + 1, (int) ($seg['end_ms'] ?? ($sStart + 1)));
        $durRealMs = $sEnd - $sStart;
        $u = self::clamp(($nowMs - $sStart) / $durRealMs, 0.0, 1.0);

        $phase = (string) ($seg['phase'] ?? 'ENROUTE_CRUISE');
        $kind = (string) ($seg['kind'] ?? 'geodesic');
        $v0 = (float) ($seg['v_start_kts'] ?? 0.0);
        $v1 = (float) ($seg['v_end_kts'] ?? $v0);
        $profile = (string) ($seg['accel_profile'] ?? 'constant');
        $alt0 = (float) ($seg['start_alt_ft'] ?? 0.0);
        $alt1 = (float) ($seg['end_alt_ft'] ?? $alt0);
        $altProfile = (string) ($seg['alt_profile'] ?? 'linear');
        $w0 = isset($seg['wind_start_kts']) ? (float) $seg['wind_start_kts'] : (float) ($seg['wind_kts'] ?? ($traj['wind_component_kts'] ?? 0.0));
        $w1 = isset($seg['wind_end_kts']) ? (float) $seg['wind_end_kts'] : $w0;
        $windKts = $w0 + ($w1 - $w0) * $u;
        $segLenKm = max(0.0, (float) ($seg['length_km'] ?? 0.0));
        $cumStartKm = max(0.0, (float) ($seg['cum_dist_start_km'] ?? 0.0));

        // 1. Speed & arc-length fraction f(u) = integral_0^u v(tau) dtau / integral_0^1 v(tau) dtau
        [$gsKts, $distFrac] = self::speedAndDistanceFraction($v0, $v1, $profile, $u);

        // 2. Altitude & analytical C1 Vertical Speed (fpm in game time)
        $durGameMin = max(0.001, ($durRealMs / 1000.0) * $timeScale / 60.0);
        $dAlt = $alt1 - $alt0;
        if ($altProfile === 'takeoff_rotation') {
            if ($u < 0.85) {
                $altFt = $alt0;
                $vsFpm = 0.0;
            } else {
                $tRot = ($u - 0.85) / 0.15;
                $altFt = $alt0 + ($dAlt * ($tRot * $tRot));
                $vsFpm = ($dAlt * (2.0 * $tRot / 0.15)) / $durGameMin;
            }
        } elseif ($altProfile === 'ils_flare') {
            // Steady 3° glideslope transitioning smoothly into landing flare over final 6%
            $flareStart = 0.94;
            if ($u <= $flareStart) {
                // Slight slope adjustment so altitude hits alt1 seamlessly at u=1 with flared end slope
                $linearSpan = $flareStart + 0.55 * (1.0 - $flareStart);
                $rate = $dAlt / max(0.001, $linearSpan);
                $altFt = $alt0 + $rate * $u;
                $vsFpm = $rate / $durGameMin;
            } else {
                $linearSpan = $flareStart + 0.55 * (1.0 - $flareStart);
                $rate = $dAlt / max(0.001, $linearSpan);
                $tF = ($u - $flareStart) / (1.0 - $flareStart);
                // Slope tapers linearly from $rate down to 0.10 * $rate at touchdown
                $integral = ($tF - 0.45 * $tF * $tF) * (1.0 - $flareStart);
                $altFt = $alt0 + $rate * ($flareStart + $integral);
                $vsFpm = ($rate * (1.0 - 0.90 * $tF)) / $durGameMin;
            }
        } elseif ($altProfile === 'hermite') {
            $m0Raw = isset($seg['vs_start_fpm']) ? ((float) $seg['vs_start_fpm']) * $durGameMin : $dAlt;
            $m1Raw = isset($seg['vs_end_fpm']) ? ((float) $seg['vs_end_fpm']) * $durGameMin : $dAlt;
            if (abs($dAlt) < 1e-3) {
                $altFt = $alt0;
                $vsFpm = 0.0;
            } else {
                // Fritsch-Carlson monotonic clamping prevents any overshoot/undershoot
                $sign = $dAlt > 0.0 ? 1.0 : -1.0;
                $maxSlope = 2.4 * abs($dAlt);
                $m0 = $sign * self::clamp($m0Raw * $sign, 0.0, $maxSlope);
                $m1 = $sign * self::clamp($m1Raw * $sign, 0.0, $maxSlope);
                $u2 = $u * $u;
                $u3 = $u2 * $u;
                $h00 = (2.0 * $u3) - (3.0 * $u2) + 1.0;
                $h10 = $u3 - (2.0 * $u2) + $u;
                $h01 = (-2.0 * $u3) + (3.0 * $u2);
                $h11 = $u3 - $u2;
                $altFt = ($h00 * $alt0) + ($h10 * $m0) + ($h01 * $alt1) + ($h11 * $m1);
                $dh00 = (6.0 * $u2) - (6.0 * $u);
                $dh10 = (3.0 * $u2) - (4.0 * $u) + 1.0;
                $dh01 = (-6.0 * $u2) + (6.0 * $u);
                $dh11 = (3.0 * $u2) - (2.0 * $u);
                $dAltDu = ($dh00 * $alt0) + ($dh10 * $m0) + ($dh01 * $alt1) + ($dh11 * $m1);
                $vsFpm = $dAltDu / $durGameMin;
            }
        } elseif ($altProfile === 'scurve') {
            $sAlt = $u * $u * (3.0 - 2.0 * $u);
            $altFt = $alt0 + ($dAlt * $sAlt);
            $dsDu = 6.0 * $u * (1.0 - $u);
            $vsFpm = ($dAlt * $dsDu) / $durGameMin;
        } else {
            $altFt = $alt0 + ($dAlt * $u);
            $vsFpm = $dAlt / $durGameMin;
        }

        // Apply TCAS vertical offset smoothly when airborne
        $isGround = self::isGroundPhase($phase);
        if (! $isGround && $tcasAltOffsetFt !== 0) {
            $altFt = max(1500.0, $altFt + $tcasAltOffsetFt);
        }

        // 3. Position, Analytical Heading, and Bank Angle
        $lng = 0.0;
        $lat = 0.0;
        $headingDeg = (float) ($seg['heading_start'] ?? 0.0);
        $bankDeg = 0.0;
        $segFlownKm = $segLenKm * $distFrac;

        if ($kind === 'stationary') {
            $pt = $seg['points'][0] ?? [0.0, 0.0];
            $lng = (float) $pt[0];
            $lat = (float) $pt[1];
            $hStart = (float) ($seg['heading_start'] ?? 0.0);
            $hEnd = (float) ($seg['heading_end'] ?? $hStart);
            $headingDeg = self::wrapDeg($hStart + self::shortestAngleDelta($hStart, $hEnd) * self::smoothstep($u));
            $gsKts = 0.0;
            $vsFpm = 0.0;
            $bankDeg = 0.0;
            $segFlownKm = 0.0;
        } elseif ($kind === 'holding' && is_array($seg['hold'] ?? null)) {
            $hold = $seg['hold'];
            $evalHold = self::evaluateHolding($hold, $nowMs - $sStart);
            $lng = $evalHold['lng'];
            $lat = $evalHold['lat'];
            $headingDeg = $evalHold['heading_deg'];
            $bankDeg = $evalHold['bank_deg'];
            $segFlownKm = $segLenKm * $u;
        } else {
            $points = $seg['points'] ?? [];
            $cumPts = $seg['cum_pts_km'] ?? null;
            $evalLine = self::evaluatePolyline($points, $cumPts, $segFlownKm, $segLenKm, $seg, $u, $gsKts, $isGround, $maxBank);
            $lng = $evalLine['lng'];
            $lat = $evalLine['lat'];
            $headingDeg = $evalLine['heading_deg'];
            $bankDeg = $evalLine['bank_deg'];
        }

        // 4. ISA Atmospheric Airspeeds (TAS, IAS, Mach)
        if ($isGround) {
            $tasKts = $gsKts;
            $iasKts = $gsKts;
            $mach = 0.0;
            $bankDeg = 0.0;
        } else {
            $tasKts = max(55.0, $gsKts - $windKts);
            [$iasKts, $mach] = self::isaAirspeeds($tasKts, $altFt);
        }

        // 5. Cumulative distance & overall progress
        $flownKm = $cumStartKm + $segFlownKm;
        $remainingKm = max(0.0, $totalDistKm - $flownKm);

        $trajStartMs = (int) ($traj['start_ms'] ?? ($segments[0]['start_ms'] ?? $sStart));
        $trajEndMs = max($trajStartMs + 1, (int) ($traj['end_ms'] ?? ($segments[$segCount - 1]['end_ms'] ?? $sEnd)));
        $progress = $totalDistKm > 0.5
            ? self::clamp($flownKm / $totalDistKm, 0.0, 1.0)
            : self::clamp(($nowMs - $trajStartMs) / ($trajEndMs - $trajStartMs), 0.0, 1.0);

        $remainingWaypoints = self::extractRemainingWaypointsFromSegments($segments, $segIdx, $segFlownKm, [$lng, $lat]);

        return [
            'lat' => round($lat, 6),
            'lng' => round($lng, 6),
            'heading_deg' => round(self::wrapDeg($headingDeg), 3),
            'alt_ft' => max(0, (int) round($altFt)),
            'vs_fpm' => (int) round(self::clamp($vsFpm, -6000.0, 6000.0)),
            'gs_kts' => max(0, (int) round($gsKts)),
            'ias_kts' => max(0, (int) round($iasKts)),
            'tas_kts' => max(0, (int) round($tasKts)),
            'mach' => round(max(0.0, $mach), 3),
            'bank_deg' => round(self::clamp($bankDeg, -$maxBank, $maxBank), 1),
            'phase' => $phase,
            'phase_key' => self::phaseToLegacyKey($phase),
            'progress' => round($progress, 6),
            'flown_km' => round($flownKm, 2),
            'remaining_km' => round($remainingKm, 2),
            'segment_index' => $segIdx,
            'seg_dist_km' => round($segFlownKm, 4),
            'wind_kts' => round($windKts, 1),
            'on_ground' => $isGround,
            'is_airborne' => ! $isGround,
            'remaining_waypoints' => $remainingWaypoints,
        ];
    }

    /**
     * Exact analytical speed v(u) and normalized arc-length fraction f(u) = ∫v(τ)dτ / ∫v dτ.
     *
     * @return array{0: float, 1: float} [speed_kts, distance_fraction]
     */
    public static function speedAndDistanceFraction(float $v0, float $v1, string $profile, float $u): array
    {
        $u = self::clamp($u, 0.0, 1.0);

        if ($profile === 'linear') {
            $v = $v0 + ($v1 - $v0) * $u;
            $avg = 0.5 * ($v0 + $v1);
            $f = $avg > 1e-6 ? (($v0 * $u) + (0.5 * ($v1 - $v0) * $u * $u)) / $avg : $u;

            return [$v, self::clamp($f, 0.0, 1.0)];
        }

        if ($profile === 'scurve') {
            $s = $u * $u * (3.0 - 2.0 * $u);
            $v = $v0 + ($v1 - $v0) * $s;
            $avg = 0.5 * ($v0 + $v1);
            $f = $avg > 1e-6 ? (($v0 * $u) + (($v1 - $v0) * (($u ** 3) - (0.5 * ($u ** 4))))) / $avg : $u;

            return [$v, self::clamp($f, 0.0, 1.0)];
        }

        // Default: constant speed
        return [$v0, $u];
    }

    /**
     * Exact ISA atmospheric conversion from TAS (kts) & altitude (ft) to IAS (kts) and Mach number.
     *
     * @return array{0: float, 1: float} [ias_kts, mach]
     */
    public static function isaAirspeeds(float $tasKts, float $altFt): array
    {
        $h = max(0.0, $altFt);
        if ($h <= 36089.0) {
            $tempK = max(216.65, 288.15 - (0.0019812 * $h));
            $sigma = ($tempK / 288.15) ** 4.25588;
        } else {
            $tempK = 216.65;
            $sigma = 0.297076 * exp(-0.0000480634 * ($h - 36089.0));
        }

        $soundKts = 38.967854 * sqrt($tempK);
        $iasKts = $tasKts * sqrt(max(0.02, $sigma));
        $mach = $soundKts > 1.0 ? ($tasKts / $soundKts) : 0.0;

        return [$iasKts, $mach];
    }

    /**
     * Evaluates a 4-piece analytical standard aviation holding racetrack at elapsedMs.
     *
     * @param  array<string, mixed>  $hold
     * @return array{lng: float, lat: float, heading_deg: float, bank_deg: float}
     */
    public static function evaluateHolding(array $hold, int $elapsedMs): array
    {
        $fixLng = (float) ($hold['fix_lng'] ?? 0.0);
        $fixLat = (float) ($hold['fix_lat'] ?? 0.0);
        $inboundHdg = (float) ($hold['inbound_hdg'] ?? 0.0);
        $turnDir = (int) ($hold['turn_dir'] ?? 1) >= 0 ? 1 : -1;
        $rKm = max(0.8, (float) ($hold['turn_radius_km'] ?? 3.5));
        $legKm = max(2.0, (float) ($hold['leg_length_km'] ?? 7.0));
        $lapMs = max(2000.0, (float) ($hold['lap_duration_ms'] ?? 24000.0));

        $elapsed = max(0.0, (float) $elapsedMs);
        $lapFrac = fmod($elapsed, $lapMs) / $lapMs;
        $perimeter = (2.0 * $legKm) + (2.0 * M_PI * $rKm);
        $s = $lapFrac * $perimeter;

        $inRad = deg2rad($inboundHdg);
        $fx = sin($inRad);
        $fy = cos($inRad);
        $rx = $turnDir * cos($inRad);
        $ry = -$turnDir * sin($inRad);

        $halfCircle = M_PI * $rKm;
        $rampRad = deg2rad(15.0);
        if ($s < $halfCircle) {
            $theta = $s / $rKm;
            $eastKm = ($rKm * $rx) + $rKm * (sin($theta) * $fx - cos($theta) * $rx);
            $northKm = ($rKm * $ry) + $rKm * (sin($theta) * $fy - cos($theta) * $ry);
            $hdg = self::wrapDeg($inboundHdg + ($turnDir * rad2deg($theta)));
            $rampIn = self::smoothstep(self::clamp($theta / $rampRad, 0.0, 1.0));
            $rampOut = self::smoothstep(self::clamp((M_PI - $theta) / $rampRad, 0.0, 1.0));
            $bank = $turnDir * 25.0 * min($rampIn, $rampOut);
        } elseif ($s < ($halfCircle + $legKm)) {
            $d = $s - $halfCircle;
            $eastKm = (-$d * $fx) + (2.0 * $rKm * $rx);
            $northKm = (-$d * $fy) + (2.0 * $rKm * $ry);
            $hdg = self::wrapDeg($inboundHdg + 180.0);
            $bank = 0.0;
        } elseif ($s < ((2.0 * $halfCircle) + $legKm)) {
            $theta = ($s - $halfCircle - $legKm) / $rKm;
            $c2x = (-$legKm * $fx) + ($rKm * $rx);
            $c2y = (-$legKm * $fy) + ($rKm * $ry);
            $eastKm = $c2x + $rKm * (-sin($theta) * $fx + cos($theta) * $rx);
            $northKm = $c2y + $rKm * (-sin($theta) * $fy + cos($theta) * $ry);
            $hdg = self::wrapDeg($inboundHdg + 180.0 + ($turnDir * rad2deg($theta)));
            $rampIn = self::smoothstep(self::clamp($theta / $rampRad, 0.0, 1.0));
            $rampOut = self::smoothstep(self::clamp((M_PI - $theta) / $rampRad, 0.0, 1.0));
            $bank = $turnDir * 25.0 * min($rampIn, $rampOut);
        } else {
            $d = $s - ((2.0 * $halfCircle) + $legKm);
            $eastKm = (-$legKm + $d) * $fx;
            $northKm = (-$legKm + $d) * $fy;
            $hdg = self::wrapDeg($inboundHdg);
            $bank = 0.0;
        }

        $lat = $fixLat + ($northKm / 111.32);
        $cosLat = max(0.15, cos(deg2rad($fixLat)));
        $lng = $fixLng + ($eastKm / (111.32 * $cosLat));

        return [
            'lng' => $lng,
            'lat' => $lat,
            'heading_deg' => $hdg,
            'bank_deg' => $bank,
        ];
    }

    /**
     * Evaluates position, analytical C1-continuous heading, and physical bank angle along a polyline/geodesic segment.
     *
     * @param  array<int, array{0: float, 1: float}>  $points
     * @param  array<int, float>|null  $cumPts
     * @param  array<string, mixed>  $seg
     * @return array{lng: float, lat: float, heading_deg: float, bank_deg: float}
     */
    private static function evaluatePolyline(
        array $points,
        ?array $cumPts,
        float $targetKm,
        float $segLenKm,
        array $seg,
        float $u,
        float $gsKts,
        bool $isGround,
        float $maxBank,
    ): array {
        $n = count($points);
        if ($n === 0) {
            return ['lng' => 0.0, 'lat' => 0.0, 'heading_deg' => (float) ($seg['heading_start'] ?? 0.0), 'bank_deg' => 0.0];
        }
        if ($n === 1 || $segLenKm < 1e-6) {
            $hStart = (float) ($seg['heading_start'] ?? 0.0);
            $hEnd = (float) ($seg['heading_end'] ?? $hStart);

            return [
                'lng' => (float) $points[0][0],
                'lat' => (float) $points[0][1],
                'heading_deg' => self::wrapDeg($hStart + self::shortestAngleDelta($hStart, $hEnd) * self::smoothstep($u)),
                'bank_deg' => 0.0,
            ];
        }

        // Ensure cumulative distances array exists
        if (! is_array($cumPts) || count($cumPts) !== $n) {
            $cumPts = [0.0];
            $acc = 0.0;
            for ($i = 0; $i < $n - 1; $i++) {
                $acc += self::haversineKm((float) $points[$i][1], (float) $points[$i][0], (float) $points[$i + 1][1], (float) $points[$i + 1][0]);
                $cumPts[] = $acc;
            }
            $segLenKm = max(1e-6, $acc);
        }

        $d = self::clamp($targetKm, 0.0, (float) $cumPts[$n - 1]);

        // Binary search for sub-leg index $i
        $lo = 0;
        $hi = $n - 2;
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ((float) $cumPts[$mid + 1] < $d) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        $i = $lo;

        $d0 = (float) $cumPts[$i];
        $d1 = (float) $cumPts[$i + 1];
        $legLen = max(1e-6, $d1 - $d0);
        $alpha = self::clamp(($d - $d0) / $legLen, 0.0, 1.0);

        $pA = $points[$i];
        $pB = $points[$i + 1];
        [$lng, $lat] = self::slerp((float) $pA[1], (float) $pA[0], (float) $pB[1], (float) $pB[0], $alpha);

        // Pushback: 2-stage J-curve (hold gate heading straight back for 55%, then curved tail swing 45% to taxi heading)
        if (! empty($seg['reverse_heading'])) {
            $hStart = (float) ($seg['heading_start'] ?? 0.0);
            $hEnd = (float) ($seg['heading_end'] ?? $hStart);
            $straightFrac = self::clamp((float) ($seg['pushback_straight_frac'] ?? 0.55), 0.0, 0.9);
            if ($u <= $straightFrac) {
                $hdg = self::wrapDeg($hStart);
            } else {
                $tSwing = ($u - $straightFrac) / max(0.01, 1.0 - $straightFrac);
                $hdg = self::wrapDeg($hStart + self::shortestAngleDelta($hStart, $hEnd) * self::smoothstep($tSwing));
            }

            return ['lng' => $lng, 'lat' => $lat, 'heading_deg' => $hdg, 'bank_deg' => 0.0];
        }

        // Exact analytical geodesic tangent bearing on current sub-leg (singularity-free near endpoints)
        $hStartLeg = self::bearing((float) $pA[1], (float) $pA[0], (float) $pB[1], (float) $pB[0]);
        $hEndLeg = self::finalBearing((float) $pA[1], (float) $pA[0], (float) $pB[1], (float) $pB[0]);
        if ($legLen < 5.0) {
            $geoTangent = self::wrapDeg($hStartLeg + self::shortestAngleDelta($hStartLeg, $hEndLeg) * $alpha);
        } elseif ($alpha <= 0.005) {
            $geoTangent = $hStartLeg;
        } elseif ($alpha >= 0.995) {
            $geoTangent = $hEndLeg;
        } else {
            $geoTangent = self::bearing($lat, $lng, (float) $pB[1], (float) $pB[0]);
        }

        // Compute C1-continuous vertex tangents (including explicit cross-segment heading_start / heading_end blending!)
        $turnAtA = 0.0;
        $vHdgA = $hStartLeg;
        if ($i > 0) {
            $pPrev = $points[$i - 1];
            $prevEndHdg = self::finalBearing((float) $pPrev[1], (float) $pPrev[0], (float) $pA[1], (float) $pA[0]);
            $turnAtA = self::shortestAngleDelta($prevEndHdg, $hStartLeg);
            $vHdgA = self::wrapDeg($prevEndHdg + 0.5 * $turnAtA);
        } elseif (isset($seg['heading_start'])) {
            $segHStart = self::wrapDeg((float) $seg['heading_start']);
            $diffStart = self::shortestAngleDelta($segHStart, $hStartLeg);
            if (abs($diffStart) <= 75.0) {
                $vHdgA = $segHStart;
                $turnAtA = $diffStart;
            }
        }

        $turnAtB = 0.0;
        $vHdgB = $hEndLeg;
        if ($i < $n - 2) {
            $pNext = $points[$i + 2];
            $nextStartHdg = self::bearing((float) $pB[1], (float) $pB[0], (float) $pNext[1], (float) $pNext[0]);
            $turnAtB = self::shortestAngleDelta($hEndLeg, $nextStartHdg);
            $vHdgB = self::wrapDeg($hEndLeg + 0.5 * $turnAtB);
        } elseif (isset($seg['heading_end'])) {
            $segHEnd = self::wrapDeg((float) $seg['heading_end']);
            $diffEnd = self::shortestAngleDelta($hEndLeg, $segHEnd);
            if (abs($diffEnd) <= 75.0) {
                $vHdgB = $segHEnd;
                $turnAtB = $diffEnd;
            }
        }

        // Treat consecutive short sub-legs as a smooth circular arc ONLY when legLen <= maxArcChordKm && |turnAngle| <= 18°!
        // Straight taxiways and the 11 km ILS final stay 100% nose-aligned (0° crab), while corners blend smoothly over blendKm.
        $maxArcChordKm = $isGround ? 0.025 : 2.5;
        $isSmoothArc = ($legLen <= $maxArcChordKm)
            && (abs($turnAtA) <= 18.0)
            && (abs($turnAtB) <= 18.0)
            && ((abs($turnAtA) > 0.4) || (abs($turnAtB) > 0.4));

        $deltaLegHdg = self::shortestAngleDelta($vHdgA, $vHdgB);
        if ($isSmoothArc) {
            $hdg = self::wrapDeg($vHdgA + $deltaLegHdg * $alpha);
            $dPsiRad = deg2rad($deltaLegHdg);
            $arcLenM = max(10.0, $legLen * 1000.0);
            $curvature = $dPsiRad / $arcLenM;
            // Smoothly taper bank into/out of arc endpoints adjacent to straight legs
            $entryStraight = ($i === 0 || abs($turnAtA) < 1.2);
            $exitStraight = ($i === $n - 2 || abs($turnAtB) < 1.2);
            if ($entryStraight && $exitStraight) {
                $curvature *= sin(M_PI * $alpha);
            } elseif ($entryStraight) {
                $curvature *= sin(M_PI * 0.5 * $alpha);
            } elseif ($exitStraight) {
                $curvature *= cos(M_PI * 0.5 * $alpha);
            }
        } else {
            $blendKm = min($legLen * 0.35, $isGround ? 0.035 : 4.0);
            $localD = $alpha * $legLen;
            $deltaStart = self::shortestAngleDelta($vHdgA, $hStartLeg);
            $deltaEnd = self::shortestAngleDelta($hEndLeg, $vHdgB);

            if ($blendKm > 1e-5 && abs($deltaStart) > 0.05 && $localD < $blendKm) {
                $t = $localD / $blendKm;
                $w = sin(M_PI * 0.5 * $t);
                $hdg = self::wrapDeg($vHdgA + self::shortestAngleDelta($vHdgA, $geoTangent) * $w);
                // Continuous sine-bell bank profile peaking smoothly at corner and leveling to 0° at blendKm
                $curvature = (deg2rad($deltaStart) * (M_PI * 0.5) * cos(M_PI * 0.5 * $t)) / ($blendKm * 1000.0);
            } elseif ($blendKm > 1e-5 && abs($deltaEnd) > 0.05 && ($legLen - $localD) < $blendKm) {
                $t = ($legLen - $localD) / $blendKm;
                $w = sin(M_PI * 0.5 * $t);
                $hdg = self::wrapDeg($vHdgB + self::shortestAngleDelta($vHdgB, $geoTangent) * $w);
                $curvature = (deg2rad($deltaEnd) * (M_PI * 0.5) * cos(M_PI * 0.5 * $t)) / ($blendKm * 1000.0);
            } else {
                $hdg = $geoTangent;
                $curvature = 0.0;
            }
        }

        // Physical bank angle: tan(phi) = V^2 * curvature / g
        $bankDeg = 0.0;
        if (! $isGround && abs($curvature) > 1e-8 && $gsKts > 40.0) {
            $vMs = $gsKts * self::KTS_TO_MS;
            $tanPhi = ($vMs * $vMs * $curvature) / self::GRAVITY_MS2;
            $bankDeg = self::clamp(rad2deg(atan($tanPhi)), -$maxBank, $maxBank);
        }

        return [
            'lng' => $lng,
            'lat' => $lat,
            'heading_deg' => $hdg,
            'bank_deg' => $bankDeg,
        ];
    }

    /**
     * Graceful legacy fallback when flights.trajectory_json is null.
     *
     * @return array{
     *     lat: float,
     *     lng: float,
     *     heading_deg: float,
     *     alt_ft: int,
     *     vs_fpm: int,
     *     gs_kts: int,
     *     ias_kts: int,
     *     tas_kts: int,
     *     mach: float,
     *     bank_deg: float,
     *     phase: string,
     *     phase_key: string,
     *     progress: float,
     *     flown_km: float,
     *     remaining_km: float,
     *     segment_index: int
     * }
     */
    private static function evaluateLegacyFallback(Flight $flight, CarbonInterface $now): array
    {
        $flight->loadMissing(['originAirport.airport', 'destinationAirport.airport', 'airlineAirplane.airplane']);
        $orig = $flight->originAirport?->airport;
        $dest = $flight->destinationAirport?->airport;
        $plane = $flight->airlineAirplane?->airplane;

        $waypoints = is_array($flight->waypoints_json) && count($flight->waypoints_json) >= 2
            ? $flight->waypoints_json
            : [
                [(float) ($orig?->longitude ?? 0.0), (float) ($orig?->latitude ?? 0.0)],
                [(float) ($dest?->longitude ?? 0.0), (float) ($dest?->latitude ?? 0.0)],
            ];

        $depMs = $flight->departed_at ? (int) $flight->departed_at->getTimestampMs() : (int) $now->getTimestampMs();
        $landMs = $flight->landed_at ? max($depMs + 1000, (int) $flight->landed_at->getTimestampMs()) : ($depMs + 60000);
        $nowMs = (int) $now->getTimestampMs();

        $progress = self::clamp(($nowMs - $depMs) / max(1, $landMs - $depMs), 0.0, 1.0);
        if (in_array($flight->status, [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED], true)) {
            $progress = 0.0;
        } elseif ($flight->status === FlightStatusEnum::OFFBOARDING || $flight->status === FlightStatusEnum::LANDED) {
            $progress = 1.0;
        }

        $cum = [0.0];
        $totalKm = 0.0;
        for ($i = 0; $i < count($waypoints) - 1; $i++) {
            $totalKm += self::haversineKm((float) $waypoints[$i][1], (float) $waypoints[$i][0], (float) $waypoints[$i + 1][1], (float) $waypoints[$i + 1][0]);
            $cum[] = $totalKm;
        }

        $flownKm = $totalKm * $progress;
        $remainingKm = max(0.0, $totalKm - $flownKm);
        $cruiseAlt = (int) ($flight->cleared_cruise_alt_ft ?: $flight->assigned_cruise_alt_ft ?: ($plane?->cruise_altitude_ft ?? 36000));
        $cruiseKts = (float) round(($plane?->speed_kmh ?? 820) * 0.539957);
        $windKts = (float) ($flight->wind_component_kts ?? 0.0);

        $isGround = in_array($flight->status, [FlightStatusEnum::BOARDING, FlightStatusEnum::DELAYED, FlightStatusEnum::OFFBOARDING], true);
        $line = self::evaluatePolyline($waypoints, $cum, $flownKm, max(0.001, $totalKm), ['heading_start' => 0.0], $progress, $cruiseKts, $isGround, 25.0);

        if ($flight->status === FlightStatusEnum::BOARDING || $flight->status === FlightStatusEnum::DELAYED) {
            $phase = 'GATE_BOARDING';
            $altFt = (int) ($orig?->elevation_ft ?? 0);
            $gsKts = 0.0;
            $vsFpm = 0;
        } elseif ($flight->status === FlightStatusEnum::OFFBOARDING || $flight->status === FlightStatusEnum::LANDED) {
            $phase = 'OFFBOARDING';
            $altFt = (int) ($dest?->elevation_ft ?? 0);
            $gsKts = 0.0;
            $vsFpm = 0;
        } elseif ($progress < 0.14) {
            $c = $progress / 0.14;
            $phase = 'SID_CLIMB';
            $altFt = (int) round($cruiseAlt * self::smoothstep($c));
            $gsKts = 160.0 + ($cruiseKts - 160.0) * self::smoothstep($c);
            $vsFpm = (int) ($plane?->climb_fpm ?? 2200);
        } elseif ($progress > 0.86) {
            $d = ($progress - 0.86) / 0.14;
            $phase = 'STAR_APPROACH';
            $altFt = (int) round($cruiseAlt * (1.0 - self::smoothstep($d)));
            $gsKts = $cruiseKts + (145.0 - $cruiseKts) * self::smoothstep($d);
            $vsFpm = -(int) ($plane?->descent_fpm ?? 1800);
        } else {
            $phase = 'ENROUTE_CRUISE';
            $altFt = max(1500, $cruiseAlt + (int) ($flight->tcas_altitude_offset_ft ?? 0));
            $gsKts = max(110.0, $cruiseKts + $windKts);
            $vsFpm = 0;
        }

        if ($isGround) {
            $tasKts = 0.0;
            $iasKts = 0.0;
            $mach = 0.0;
        } else {
            $tasKts = max(60.0, $gsKts - $windKts);
            [$iasKts, $mach] = self::isaAirspeeds($tasKts, (float) $altFt);
        }

        // Build remaining_waypoints ahead of live position from legacy waypoints array
        $remLegacy = [[round((float) $line['lng'], 5), round((float) $line['lat'], 5)]];
        $wpN = count($waypoints);
        for ($wi = 1; $wi < $wpN; $wi++) {
            if ((float) ($cum[$wi] ?? 0.0) > ($flownKm + 1.0) || $wi === $wpN - 1) {
                $remLegacy[] = [round((float) $waypoints[$wi][0], 5), round((float) $waypoints[$wi][1], 5)];
            }
        }

        return [
            'lat' => round($line['lat'], 6),
            'lng' => round($line['lng'], 6),
            'heading_deg' => round(self::wrapDeg($line['heading_deg']), 3),
            'alt_ft' => max(0, $altFt),
            'vs_fpm' => $vsFpm,
            'gs_kts' => max(0, (int) round($gsKts)),
            'ias_kts' => max(0, (int) round($iasKts)),
            'tas_kts' => max(0, (int) round($tasKts)),
            'mach' => round(max(0.0, $mach), 3),
            'bank_deg' => round($line['bank_deg'], 1),
            'phase' => $phase,
            'phase_key' => self::phaseToLegacyKey($phase),
            'progress' => round($progress, 6),
            'flown_km' => round($flownKm, 2),
            'remaining_km' => round($remainingKm, 2),
            'segment_index' => 0,
            'seg_dist_km' => round($flownKm, 4),
            'wind_kts' => round($windKts, 1),
            'on_ground' => $isGround,
            'is_airborne' => ! $isGround,
            'remaining_waypoints' => $remLegacy,
        ];
    }

    public static function isGroundPhase(string $phase): bool
    {
        return in_array(strtoupper($phase), [
            'GATE_BOARDING',
            'PUSHBACK',
            'TAXI_OUT',
            'LINEUP_WAIT',
            'TAKEOFF_ROLL',
            'FLARE_ROLLOUT',
            'TAXI_IN',
            'OFFBOARDING',
        ], true);
    }

    public static function phaseToLegacyKey(string $phase): string
    {
        return match (strtoupper($phase)) {
            'GATE_BOARDING' => 'onboarding',
            'PUSHBACK' => 'pushback',
            'TAXI_OUT' => 'taxi_out',
            'LINEUP_WAIT' => 'lineup',
            'TAKEOFF_ROLL' => 'takeoff',
            'SID_CLIMB' => 'climb',
            'ENROUTE_CRUISE' => 'cruise',
            'HOLDING' => 'holding',
            'STAR_APPROACH' => 'approach',
            'FLARE_ROLLOUT' => 'landing',
            'TAXI_IN' => 'taxi_in',
            'OFFBOARDING' => 'offboarding',
            default => strtolower($phase),
        };
    }

    public static function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $dLat = $p2 - $p1;
        $dLon = deg2rad($lng2 - $lng1);
        $h = sin($dLat / 2.0) ** 2 + cos($p1) * cos($p2) * (sin($dLon / 2.0) ** 2);

        return self::EARTH_RADIUS_KM * 2.0 * atan2(sqrt($h), sqrt(max(0.0, 1.0 - $h)));
    }

    public static function bearing(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $dLon = deg2rad($lng2 - $lng1);
        $y = sin($dLon) * cos($p2);
        $x = cos($p1) * sin($p2) - sin($p1) * cos($p2) * cos($dLon);

        return self::wrapDeg(rad2deg(atan2($y, $x)));
    }

    /**
     * Exact arrival (final) bearing at ($lat2, $lng2) along the great-circle arc from ($lat1, $lng1).
     */
    public static function finalBearing(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        return self::wrapDeg(self::bearing($lat2, $lng2, $lat1, $lng1) + 180.0);
    }

    /**
     * @return array{0: float, 1: float} [lng, lat]
     */
    public static function slerp(float $lat1, float $lng1, float $lat2, float $lng2, float $f): array
    {
        $f = self::clamp($f, 0.0, 1.0);
        if ($f <= 0.0) {
            return [$lng1, $lat1];
        }
        if ($f >= 1.0) {
            return [$lng2, $lat2];
        }

        $p1 = deg2rad($lat1);
        $l1 = deg2rad($lng1);
        $p2 = deg2rad($lat2);
        $l2 = deg2rad($lng2);

        $a = [cos($p1) * cos($l1), cos($p1) * sin($l1), sin($p1)];
        $b = [cos($p2) * cos($l2), cos($p2) * sin($l2), sin($p2)];
        $dot = self::clamp($a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2], -1.0, 1.0);
        $omega = acos($dot);

        if ($omega < 1e-6) {
            return [$lng1 + ($lng2 - $lng1) * $f, $lat1 + ($lat2 - $lat1) * $f];
        }

        $sinO = sin($omega);
        $w1 = sin((1.0 - $f) * $omega) / $sinO;
        $w2 = sin($f * $omega) / $sinO;

        $x = $a[0] * $w1 + $b[0] * $w2;
        $y = $a[1] * $w1 + $b[1] * $w2;
        $z = $a[2] * $w1 + $b[2] * $w2;
        $len = max(1e-12, sqrt($x * $x + $y * $y + $z * $z));

        return [
            rad2deg(atan2($y / $len, $x / $len)),
            rad2deg(asin(self::clamp($z / $len, -1.0, 1.0))),
        ];
    }

    public static function shortestAngleDelta(float $fromDeg, float $toDeg): float
    {
        $diff = fmod($toDeg - $fromDeg + 540.0, 360.0) - 180.0;

        return $diff < -180.0 ? $diff + 360.0 : $diff;
    }

    public static function wrapDeg(float $deg): float
    {
        $w = fmod($deg, 360.0);

        return $w < 0.0 ? $w + 360.0 : $w;
    }

    public static function clamp(float $v, float $lo, float $hi): float
    {
        return max($lo, min($hi, $v));
    }

    public static function smoothstep(float $t): float
    {
        $x = self::clamp($t, 0.0, 1.0);

        return $x * $x * (3.0 - 2.0 * $x);
    }

    /**
     * Extracts clean remaining airborne waypoints ahead of the aircraft's current position
     * (preserving en-route detour bends while collapsing terminal SID/STAR micro-arcs cleanly to destination).
     *
     * @param  array<int, array<string, mixed>>  $segments
     * @param  array{0: float, 1: float}  $livePt
     * @return array<int, array{0: float, 1: float}>
     */
    private static function extractRemainingWaypointsFromSegments(array $segments, int $segIdx, float $segFlownKm, array $livePt): array
    {
        $startPt = [round((float) $livePt[0], 5), round((float) $livePt[1], 5)];
        $segCount = count($segments);

        // Identify destination endpoint from the last airborne segment (touchdown/threshold)
        $destPt = null;
        for ($k = $segCount - 1; $k >= $segIdx; $k--) {
            $seg = $segments[$k];
            $phase = (string) ($seg['phase'] ?? '');
            if (! self::isGroundPhase($phase) && ! empty($seg['points'])) {
                $pts = $seg['points'];
                $last = $pts[count($pts) - 1];
                $destPt = [round((float) $last[0], 5), round((float) $last[1], 5)];
                break;
            }
        }

        if ($destPt === null) {
            return [$startPt];
        }

        // Collect all remaining en-route points ahead (excluding terminal STAR Dubins/ILS micro-arcs within 32 km of dest)
        $raw = [$startPt];
        for ($k = $segIdx; $k < $segCount; $k++) {
            $seg = $segments[$k];
            $phase = (string) ($seg['phase'] ?? '');
            $kind = (string) ($seg['kind'] ?? 'geodesic');
            if (self::isGroundPhase($phase) || $kind === 'stationary' || $kind === 'holding') {
                continue;
            }
            if (! empty($seg['is_terminal_star']) || ! empty($seg['is_ils_final'])) {
                continue;
            }

            $pts = $seg['points'] ?? [];
            $cum = $seg['cum_pts_km'] ?? [];
            $n = count($pts);
            for ($i = 0; $i < $n; $i++) {
                if ($k === $segIdx && isset($cum[$i]) && (float) $cum[$i] <= ($segFlownKm + 2.0)) {
                    continue;
                }
                $cand = [round((float) $pts[$i][0], 5), round((float) $pts[$i][1], 5)];
                $distFromStart = self::haversineKm($startPt[1], $startPt[0], $cand[1], $cand[0]);
                $distToDest = self::haversineKm($cand[1], $cand[0], $destPt[1], $destPt[0]);
                if ($distFromStart < 15.0 || $distToDest < 32.0) {
                    continue;
                }
                $prev = $raw[count($raw) - 1];
                if (self::haversineKm($prev[1], $prev[0], $cand[1], $cand[0]) >= 12.0) {
                    $raw[] = $cand;
                }
            }
        }

        if (self::haversineKm($raw[count($raw) - 1][1], $raw[count($raw) - 1][0], $destPt[1], $destPt[0]) >= 0.5) {
            $raw[] = $destPt;
        }

        if (count($raw) <= 2) {
            return $raw;
        }

        // Douglas-Peucker simplification (10 km tolerance) removes gentle climb/curve noise while keeping real detours!
        return self::simplifyWaypointsDp($raw, 10.0);
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $pts
     * @return array<int, array{0: float, 1: float}>
     */
    private static function simplifyWaypointsDp(array $pts, float $tolKm): array
    {
        $n = count($pts);
        if ($n <= 2) {
            return $pts;
        }

        $a = $pts[0];
        $b = $pts[$n - 1];
        $maxDist = 0.0;
        $maxIdx = 0;

        $abKm = max(0.001, self::haversineKm($a[1], $a[0], $b[1], $b[0]));
        for ($i = 1; $i < $n - 1; $i++) {
            $p = $pts[$i];
            $apKm = self::haversineKm($a[1], $a[0], $p[1], $p[0]);
            $frac = self::clamp($apKm / $abKm, 0.0, 1.0);
            [$projLng, $projLat] = self::slerp($a[1], $a[0], $b[1], $b[0], $frac);
            $d = self::haversineKm($p[1], $p[0], $projLat, $projLng);
            if ($d > $maxDist) {
                $maxDist = $d;
                $maxIdx = $i;
            }
        }

        if ($maxDist > $tolKm) {
            $left = self::simplifyWaypointsDp(array_slice($pts, 0, $maxIdx + 1), $tolKm);
            $right = self::simplifyWaypointsDp(array_slice($pts, $maxIdx), $tolKm);

            return array_merge(array_slice($left, 0, -1), $right);
        }

        return [$a, $b];
    }

    /**
     * @return array<string, mixed>
     */
    private static function zeroState(): array
    {
        return [
            'lat' => 0.0,
            'lng' => 0.0,
            'heading_deg' => 0.0,
            'alt_ft' => 0,
            'vs_fpm' => 0,
            'gs_kts' => 0,
            'ias_kts' => 0,
            'tas_kts' => 0,
            'mach' => 0.0,
            'bank_deg' => 0.0,
            'phase' => 'GATE_BOARDING',
            'phase_key' => 'onboarding',
            'progress' => 0.0,
            'flown_km' => 0.0,
            'remaining_km' => 0.0,
            'segment_index' => 0,
            'seg_dist_km' => 0.0,
            'wind_kts' => 0.0,
            'on_ground' => true,
            'is_airborne' => false,
            'remaining_waypoints' => [],
        ];
    }
}
