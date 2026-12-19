#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Scheduled Maintenance CLI Script for LynxChan PHP (Phase 3).
 *
 * Prunes:
 *  - Expired captchas
 *  - Expired block bypasses
 *  - Expired account recovery / email confirmation tokens
 *  - Expired sessions
 *  - Orphaned unreferenced media files in storage/media/
 * Refreshes:
 *  - Per-board posts_per_hour & unique_ips counters
 *  - Cached posting graph PNG for today (UTC)
 *
 * Example crontab (every 15 minutes):
 *   0,15,30,45 * * * * /usr/bin/php /path/to/lynxchan-php/bin/cron.php >> /var/log/lynxchan-cron.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "bin/cron.php must be run from the command line.\n");
    exit(1);
}

$rootDir = dirname(__DIR__);

spl_autoload_register(static function (string $class) use ($rootDir): void {
    $prefix = 'LynxChan\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = $rootDir . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

$config = require $rootDir . '/config.php';

$db = new LynxChan\Db(
    (string) $config['db']['dsn'],
    (string) $config['db']['user'],
    (string) $config['db']['pass']
);

$start = microtime(true);
$now = gmdate('Y-m-d H:i:s');

// 1. Prune expired captchas
$captchasDeleted = $db->execute('DELETE FROM captchas WHERE expires_at <= UTC_TIMESTAMP()');

// 2. Prune expired or exhausted bypasses
$bypassesDeleted = $db->execute('DELETE FROM bypasses WHERE expires_at <= UTC_TIMESTAMP() OR uses_left <= 0');

// 3. Prune expired account recovery / email confirmation tokens
$tokensDeleted = $db->execute('DELETE FROM account_tokens WHERE expires_at <= UTC_TIMESTAMP()');

// 4. Prune expired sessions
$sessionsDeleted = $db->execute('DELETE FROM sessions WHERE expires_at <= UTC_TIMESTAMP()');

// 5. Recompute file ref_counts and prune orphaned unreferenced files (both DB & disk)
$db->execute(
    'UPDATE files f
     SET f.ref_count = (SELECT COUNT(*) FROM post_files pf WHERE pf.file_sha256 = f.sha256)'
);

$orphanedRows = $db->fetchAll('SELECT sha256, ext, thumb_path FROM files WHERE ref_count <= 0');
$mediaDir = rtrim((string) ($config['media_dir'] ?? ($rootDir . '/storage/media')), '/');
$orphansPruned = 0;

foreach ($orphanedRows as $row) {
    $sha = (string) $row['sha256'];
    $ext = (string) $row['ext'];
    $mainFile = $mediaDir . '/' . $sha . '.' . $ext;
    if (is_file($mainFile)) {
        @unlink($mainFile);
    }
    $thumbPath = (string) ($row['thumb_path'] ?? '');
    if (str_starts_with($thumbPath, '/.media/t_')) {
        $thumbFile = $mediaDir . '/' . basename($thumbPath);
        if (is_file($thumbFile)) {
            @unlink($thumbFile);
        }
    }
    $db->execute('DELETE FROM files WHERE sha256 = ?', [$sha]);
    $orphansPruned++;
}

// Also clean stray files on disk in storage/media/ not tracked in `files`
$strayDeleted = 0;
if (is_dir($mediaDir)) {
    $tracked = [];
    foreach ($db->fetchAll('SELECT sha256, ext, thumb_path FROM files') as $f) {
        $tracked[(string) $f['sha256'] . '.' . (string) $f['ext']] = true;
        $tp = (string) ($f['thumb_path'] ?? '');
        if (str_starts_with($tp, '/.media/')) {
            $tracked[basename($tp)] = true;
        }
    }
    $entries = scandir($mediaDir) ?: [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
            continue;
        }
        $full = $mediaDir . '/' . $entry;
        if (!is_file($full)) {
            continue;
        }
        // Only remove stray files older than 1 hour so in-flight uploads are never touched
        if (!isset($tracked[$entry]) && (time() - (int) @filemtime($full)) > 3600) {
            @unlink($full);
            $strayDeleted++;
        }
    }
}

// 6. Refresh board posts_per_hour and unique_ips stats
$boards = $db->fetchAll('SELECT board_uri FROM boards');
foreach ($boards as $b) {
    $uri = (string) $b['board_uri'];
    $pph = (int) $db->fetchColumn(
        'SELECT (
            (SELECT COUNT(*) FROM threads WHERE board_uri = ? AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 HOUR) +
            (SELECT COUNT(*) FROM posts WHERE board_uri = ? AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 HOUR)
        )',
        [$uri, $uri]
    );
    $uniqueIps = (int) $db->fetchColumn(
        'SELECT COUNT(DISTINCT ip) FROM (
            SELECT ip FROM threads WHERE board_uri = ? AND created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
            UNION
            SELECT ip FROM posts WHERE board_uri = ? AND created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
        ) t WHERE ip IS NOT NULL',
        [$uri, $uri]
    );
    $db->execute(
        'UPDATE boards SET posts_per_hour = ?, unique_ips = ? WHERE board_uri = ?',
        [$pph, $uniqueIps, $uri]
    );
}

// 7. Refresh today's cached posting graph PNG
$graphOps = new LynxChan\GraphOps($db, $config);
$today = gmdate('Y-m-d');
$graphsDir = rtrim((string) ($config['graphs_dir'] ?? ($rootDir . '/storage/graphs')), '/');
if (!is_dir($graphsDir)) {
    @mkdir($graphsDir, 0775, true);
}
$graphPng = $graphOps->renderDailyGraphPng($today);
if ($graphPng !== '') {
    @file_put_contents($graphsDir . '/' . $today . '.png', $graphPng);
}

$elapsed = number_format(microtime(true) - $start, 3);
echo sprintf(
    "[%s UTC] cron complete in %ss: captchas=%d bypasses=%d tokens=%d sessions=%d orphan_files=%d stray_disk=%d boards=%d\n",
    $now,
    $elapsed,
    $captchasDeleted,
    $bypassesDeleted,
    $tokensDeleted,
    $sessionsDeleted,
    $orphansPruned,
    $strayDeleted,
    count($boards)
);
