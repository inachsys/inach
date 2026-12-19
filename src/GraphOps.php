<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Hourly posting statistics and PHP GD PNG graph renderer.
 * Mirrors /graphs.js and /graphs/<YYYY-MM-DD>.png.
 */
final class GraphOps
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly array $config
    ) {
    }

    /**
     * Increments the current UTC hourly bucket in `post_stats`.
     */
    public function incrementCurrentHour(): void
    {
        try {
            $hour = gmdate('Y-m-d H:00:00');
            $this->db->execute(
                'INSERT INTO post_stats (stat_hour, post_count) VALUES (?, 1)
                 ON DUPLICATE KEY UPDATE post_count = post_count + 1',
                [$hour]
            );
        } catch (\Throwable) {
            // Non-fatal if post_stats table not migrated yet
        }
    }

    /**
     * Lists distinct YYYY-MM-DD dates with recorded posting stats (optional YYYY year filter).
     *
     * @return list<array{date: string, total: int}>
     */
    public function listGraphDates(?string $year = null): array
    {
        $cleanYear = trim((string) $year);
        if ($cleanYear !== '' && preg_match('/^\d{4}$/', $cleanYear)) {
            $rows = $this->db->fetchAll(
                'SELECT DATE(stat_hour) AS d, SUM(post_count) AS total
                 FROM post_stats
                 WHERE YEAR(stat_hour) = ?
                 GROUP BY DATE(stat_hour)
                 ORDER BY d DESC
                 LIMIT 366',
                [(int) $cleanYear]
            );
        } else {
            $rows = $this->db->fetchAll(
                'SELECT DATE(stat_hour) AS d, SUM(post_count) AS total
                 FROM post_stats
                 GROUP BY DATE(stat_hour)
                 ORDER BY d DESC
                 LIMIT 90'
            );
        }

        $out = [];
        foreach ($rows as $r) {
            $out[] = ['date' => (string) $r['d'], 'total' => (int) $r['total']];
        }
        return $out;
    }

    /**
     * Renders a 24-hour posting graph PNG for YYYY-MM-DD using PHP GD.
     */
    public function renderDailyGraphPng(string $dateYmd): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateYmd)) {
            throw new \InvalidArgumentException('Invalid date format (expected YYYY-MM-DD).');
        }

        $rows = $this->db->fetchAll(
            'SELECT HOUR(stat_hour) AS h, post_count FROM post_stats WHERE DATE(stat_hour) = ?',
            [$dateYmd]
        );
        $hours = array_fill(0, 24, 0);
        foreach ($rows as $r) {
            $h = (int) $r['h'];
            if ($h >= 0 && $h < 24) {
                $hours[$h] = (int) $r['post_count'];
            }
        }

        $width = 760;
        $height = 320;
        $padLeft = 56;
        $padRight = 24;
        $padTop = 40;
        $padBottom = 42;
        $plotW = $width - $padLeft - $padRight;
        $plotH = $height - $padTop - $padBottom;

        $img = imagecreatetruecolor($width, $height);
        if ($img === false) {
            throw new \RuntimeException('Failed to initialize GD image.');
        }

        $bg = imagecolorallocate($img, 248, 249, 252);
        $grid = imagecolorallocate($img, 224, 228, 236);
        $axis = imagecolorallocate($img, 90, 100, 118);
        $text = imagecolorallocate($img, 36, 42, 54);
        $bar = imagecolorallocate($img, 64, 114, 212);
        $barBorder = imagecolorallocate($img, 38, 82, 170);

        imagefill($img, 0, 0, $bg);

        $total = array_sum($hours);
        $maxVal = max(5, max($hours));
        $title = sprintf('Posts per hour on %s UTC (Total: %d)', $dateYmd, $total);
        imagestring($img, 4, $padLeft, 12, $title, $text);

        // Horizontal gridlines (5 steps)
        for ($i = 0; $i <= 5; $i++) {
            $y = (int) round($padTop + $plotH - ($plotH * ($i / 5)));
            imageline($img, $padLeft, $y, $padLeft + $plotW, $y, $grid);
            $tickVal = (int) round($maxVal * ($i / 5));
            imagestring($img, 2, 8, $y - 6, str_pad((string) $tickVal, 5, ' ', STR_PAD_LEFT), $axis);
        }

        // Axes
        imageline($img, $padLeft, $padTop, $padLeft, $padTop + $plotH, $axis);
        imageline($img, $padLeft, $padTop + $plotH, $padLeft + $plotW, $padTop + $plotH, $axis);

        // Bars for hours 0..23
        $slotW = $plotW / 24;
        for ($h = 0; $h < 24; $h++) {
            $cnt = $hours[$h];
            $x1 = (int) round($padLeft + $h * $slotW + 4);
            $x2 = (int) round($padLeft + ($h + 1) * $slotW - 4);
            $barH = (int) round(($cnt / $maxVal) * $plotH);
            $y1 = $padTop + $plotH - $barH;
            $y2 = $padTop + $plotH;

            if ($cnt > 0) {
                imagefilledrectangle($img, $x1, $y1, $x2, $y2, $bar);
                imagerectangle($img, $x1, $y1, $x2, $y2, $barBorder);
            }

            if ($h % 2 === 0) {
                imagestring($img, 2, $x1, $padTop + $plotH + 8, sprintf('%02d', $h), $axis);
            }
        }

        imagestring($img, 2, (int) ($padLeft + $plotW / 2 - 35), $height - 18, 'Hour (UTC)', $text);

        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        // Cache to storage/graphs/
        $graphDir = rtrim((string) $this->config['storage_dir'], '/') . '/graphs';
        if (!is_dir($graphDir)) {
            @mkdir($graphDir, 0775, true);
        }
        @file_put_contents($graphDir . '/' . $dateYmd . '.png', $png);

        return $png;
    }
}
