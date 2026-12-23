<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class CropGearDownAirplanesCommand extends Command
{
    protected $signature = 'airplanes:crop-gear-down {--only= : Optional single slug to process}';

    protected $description = 'Extracts ONLY the bottom gear-extended aircraft silhouette from Norebbo stacked templates using connected-components masking.';

    public function handle(): int
    {
        if (! extension_loaded('gd')) {
            $this->error('PHP GD extension is required.');

            return self::FAILURE;
        }

        $specsPath = database_path('data/aircraft_specs.json');
        $specs = json_decode(File::get($specsPath), true);
        if (! is_array($specs)) {
            $this->error('Unable to parse aircraft_specs.json');

            return self::FAILURE;
        }

        $backupDir = storage_path('app/norebbo_originals');
        File::ensureDirectoryExists($backupDir);

        $only = $this->option('only');
        $processed = 0;
        $multiDetected = 0;
        $singleKept = 0;
        $failed = 0;

        $seenFiles = [];

        foreach ($specs as $spec) {
            $slug = (string) ($spec['slug'] ?? '');
            if ($only && $slug !== $only) {
                continue;
            }

            $rel = ltrim((string) ($spec['image'] ?? "img/airplanes/{$slug}.jpg"), '/');
            if (isset($seenFiles[$rel])) {
                continue;
            }
            $seenFiles[$rel] = true;

            $publicPath = public_path($rel);
            $backupPath = $backupDir.DIRECTORY_SEPARATOR.basename($rel);

            // Always backup untouched original first, and read from backup so re-runs are idempotent
            if (! File::exists($backupPath) && File::exists($publicPath)) {
                File::copy($publicPath, $backupPath);
            }

            $sourcePath = File::exists($backupPath) ? $backupPath : $publicPath;
            if (! File::exists($sourcePath)) {
                $this->warn("Missing image: {$rel}");
                $failed++;

                continue;
            }

            $res = $this->extractBottomAircraft($sourcePath, $publicPath);
            if ($res === null) {
                $this->warn("Failed processing: {$rel}");
                $failed++;

                continue;
            }

            $processed++;
            if ($res['components'] >= 2) {
                $multiDetected++;
            } else {
                $singleKept++;
            }
        }

        $this->info("Done! Processed: {$processed} | Multi-plane cropped to gear-down: {$multiDetected} | Single-plane normalized: {$singleKept} | Failed: {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Uses 2x-downscaled connected components with mild dilation to cleanly isolate ONLY
     * the bottom-most (landing gear extended) aircraft even when upper engine pods overlap
     * vertically with the lower aircraft's tail fin.
     *
     * @return array{components: int}|null
     */
    private function extractBottomAircraft(string $sourcePath, string $destPath): ?array
    {
        $raw = @file_get_contents($sourcePath);
        if ($raw === false) {
            return null;
        }

        $src = @imagecreatefromstring($raw);
        if (! $src) {
            return null;
        }

        $w = imagesx($src);
        $h = imagesy($src);

        // Downscale factor 2 for fast, exact BFS labeling
        $scale = 2;
        $mw = (int) ceil($w / $scale);
        $mh = (int) ceil($h / $scale);
        $totalCells = $mw * $mh;

        // 1. Threshold non-white pixels (white background is ~255; aircraft lines/shading < 246)
        $mask = array_fill(0, $totalCells, 0);
        for ($y = 0; $y < $h; $y++) {
            $my = intdiv($y, $scale);
            $rowOffset = $my * $mw;
            for ($x = 0; $x < $w; $x++) {
                $rgb = imagecolorat($src, $x, $y);
                $r = ($rgb >> 16) & 255;
                $g = ($rgb >> 8) & 255;
                $b = $rgb & 255;
                if ($r < 246 || $g < 246 || $b < 246) {
                    $mask[$rowOffset + intdiv($x, $scale)] = 1;
                }
            }
        }

        // 2. Mild 1-cell dilation (2px) to seal fine pale outlines & tiny antennas without bridging aircraft gap
        $dilated = $mask;
        for ($my = 1; $my < $mh - 1; $my++) {
            $row = $my * $mw;
            for ($mx = 1; $mx < $mw - 1; $mx++) {
                if ($mask[$row + $mx] === 1) {
                    $dilated[$row - $mw + $mx] = 1;
                    $dilated[$row + $mw + $mx] = 1;
                    $dilated[$row + $mx - 1] = 1;
                    $dilated[$row + $mx + 1] = 1;
                }
            }
        }

        // 3. 8-connected BFS labeling
        $labels = array_fill(0, $totalCells, 0);
        $compStats = []; // label => [count, minX, maxX, minY, maxY, sumY]
        $nextLabel = 0;
        $dirs = [[-1, 0], [1, 0], [0, -1], [0, 1], [-1, -1], [1, -1], [-1, 1], [1, 1]];

        for ($my = 0; $my < $mh; $my++) {
            for ($mx = 0; $mx < $mw; $mx++) {
                $idx = $my * $mw + $mx;
                if ($dilated[$idx] !== 1 || $labels[$idx] !== 0) {
                    continue;
                }

                $nextLabel++;
                $labels[$idx] = $nextLabel;
                $queue = [$idx];
                $head = 0;

                $count = 0;
                $minX = $mx;
                $maxX = $mx;
                $minY = $my;
                $maxY = $my;
                $sumY = 0;

                while ($head < count($queue)) {
                    $cur = $queue[$head++];
                    $cy = intdiv($cur, $mw);
                    $cx = $cur - ($cy * $mw);

                    $count++;
                    if ($cx < $minX) {
                        $minX = $cx;
                    }
                    if ($cx > $maxX) {
                        $maxX = $cx;
                    }
                    if ($cy < $minY) {
                        $minY = $cy;
                    }
                    if ($cy > $maxY) {
                        $maxY = $cy;
                    }
                    $sumY += $cy;

                    foreach ($dirs as [$dx, $dy]) {
                        $nx = $cx + $dx;
                        $ny = $cy + $dy;
                        if ($nx >= 0 && $nx < $mw && $ny >= 0 && $ny < $mh) {
                            $nIdx = $ny * $mw + $nx;
                            if ($dilated[$nIdx] === 1 && $labels[$nIdx] === 0) {
                                $labels[$nIdx] = $nextLabel;
                                $queue[] = $nIdx;
                            }
                        }
                    }
                }

                $compStats[$nextLabel] = [
                    'label' => $nextLabel,
                    'count' => $count,
                    'minX' => $minX,
                    'maxX' => $maxX,
                    'minY' => $minY,
                    'maxY' => $maxY,
                    'avgY' => $sumY / max(1, $count),
                    'width' => $maxX - $minX + 1,
                ];
            }
        }

        // 4. Identify major aircraft body components (wide silhouettes >= 30% of image width)
        $major = array_values(array_filter($compStats, fn (array $c) => $c['width'] >= ($mw * 0.30) && $c['count'] >= ($totalCells * 0.015)));

        if (empty($major)) {
            // Fallback: take largest component
            usort($compStats, fn ($a, $b) => $b['count'] <=> $a['count']);
            $major = array_slice($compStats, 0, 1);
        }

        if (empty($major)) {
            imagedestroy($src);

            return null;
        }

        // Pick the bottom-most major aircraft silhouette (gear extended!)
        usort($major, fn ($a, $b) => $b['maxY'] <=> $a['maxY']);
        $bottom = $major[0];
        $keepLabels = [$bottom['label'] => true];

        $bMinX = $bottom['minX'];
        $bMaxX = $bottom['maxX'];
        $bMinY = $bottom['minY'];
        $bMaxY = $bottom['maxY'];

        // Absorb any tiny detached pieces belonging to the bottom aircraft (e.g. detached tire/antenna/shadow)
        $majorLabels = array_flip(array_column($major, 'label'));
        foreach ($compStats as $c) {
            if (isset($majorLabels[$c['label']])) {
                continue;
            }
            // Small fragment horizontally within bottom plane & vertically near/below fuselage (not near upper plane)
            $horzOverlap = $c['maxX'] >= ($bMinX - 4) && $c['minX'] <= ($bMaxX + 4);
            $nearBottom = $c['minY'] >= ($bMinY - 4) && $c['minY'] <= ($bMaxY + 14);
            if ($horzOverlap && $nearBottom && $c['count'] < ($bottom['count'] * 0.15)) {
                $keepLabels[$c['label']] = true;
                $bMinX = min($bMinX, $c['minX']);
                $bMaxX = max($bMaxX, $c['maxX']);
                $bMinY = min($bMinY, $c['minY']);
                $bMaxY = max($bMaxY, $c['maxY']);
            }
        }

        // 5. Build masked white cutout of ONLY the bottom gear-down aircraft (erasing any upper engine overlap!)
        $cropX1 = max(0, ($bMinX * $scale) - 4);
        $cropY1 = max(0, ($bMinY * $scale) - 4);
        $cropX2 = min($w - 1, (($bMaxX + 1) * $scale) + 4);
        $cropY2 = min($h - 1, (($bMaxY + 1) * $scale) + 4);
        $cw = max(1, $cropX2 - $cropX1 + 1);
        $ch = max(1, $cropY2 - $cropY1 + 1);

        $cutout = imagecreatetruecolor($cw, $ch);
        $white = imagecolorallocate($cutout, 255, 255, 255);
        imagefill($cutout, 0, 0, $white);

        $multiPlane = count($major) >= 2;

        for ($y = $cropY1; $y <= $cropY2; $y++) {
            $my = intdiv($y, $scale);
            for ($x = $cropX1; $x <= $cropX2; $x++) {
                $mx = intdiv($x, $scale);
                $keep = ! $multiPlane;

                if (! $keep) {
                    // Keep pixel if its cell or immediate 1-cell neighbor belongs to our bottom plane
                    for ($dy = -1; $dy <= 1 && ! $keep; $dy++) {
                        $ny = $my + $dy;
                        if ($ny < 0 || $ny >= $mh) {
                            continue;
                        }
                        for ($dx = -1; $dx <= 1; $dx++) {
                            $nx = $mx + $dx;
                            if ($nx >= 0 && $nx < $mw && isset($keepLabels[$labels[$ny * $mw + $nx]])) {
                                $keep = true;
                                break;
                            }
                        }
                    }
                }

                if ($keep) {
                    imagesetpixel($cutout, $x - $cropX1, $y - $cropY1, imagecolorat($src, $x, $y));
                }
            }
        }

        // 6. Place centered onto a crisp, uniform 1024x340 widescreen white canvas
        $outW = 1024;
        $outH = 340;
        $padX = 44;
        $padY = 26;
        $availW = $outW - (2 * $padX);
        $availH = $outH - (2 * $padY);

        $ratio = min($availW / $cw, $availH / $ch);
        $dstW = max(1, (int) round($cw * $ratio));
        $dstH = max(1, (int) round($ch * $ratio));
        $dstX = (int) round(($outW - $dstW) / 2);
        $dstY = (int) round(($outH - $dstH) / 2);

        $final = imagecreatetruecolor($outW, $outH);
        $finalWhite = imagecolorallocate($final, 255, 255, 255);
        imagefill($final, 0, 0, $finalWhite);
        imagecopyresampled($final, $cutout, $dstX, $dstY, 0, 0, $dstW, $dstH, $cw, $ch);

        imagejpeg($final, $destPath, 92);

        imagedestroy($src);
        imagedestroy($cutout);
        imagedestroy($final);

        return ['components' => count($major)];
    }
}
