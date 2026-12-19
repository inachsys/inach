#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * CLI Setup, Migration & Seed Script for LynxChan PHP (Phase 1 + Phase 2).
 *
 * - Applies sql/schema.sql to the configured MySQL database
 * - Idempotently migrates existing Phase 1 tables by adding missing Phase 2 columns
 * - Creates initial global admin account (global_role = 0)
 * - Seeds default /b/ board with an initial welcome thread
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "bin/setup.php must be run from the command line.\n");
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

// Ensure storage directories exist
foreach (['media', 'banners', 'flags', 'spoilers', 'mime_thumbs', 'graphs'] as $sub) {
    $dir = rtrim((string) $config['storage_dir'], '/') . '/' . $sub;
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
        echo "[ok] Created storage directory: {$dir}\n";
    }
}

try {
    $db = new LynxChan\Db(
        (string) $config['db']['dsn'],
        (string) $config['db']['user'],
        (string) $config['db']['pass']
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "[error] Could not connect to MySQL: {$e->getMessage()}\n");
    fwrite(STDERR, "Make sure MySQL is running and DB_DSN / DB_USER / DB_PASS are set in .env.\n");
    exit(1);
}

// 1. Apply sql/schema.sql
$schemaPath = $rootDir . '/sql/schema.sql';
$sql = file_get_contents($schemaPath);
if ($sql === false) {
    fwrite(STDERR, "[error] Could not read {$schemaPath}\n");
    exit(1);
}

$cleanSql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
$statements = array_filter(array_map('trim', explode(';', $cleanSql)));

foreach ($statements as $stmt) {
    if ($stmt !== '') {
        $db->pdo()->exec($stmt);
    }
}
echo "[ok] Applied MySQL schema from sql/schema.sql (" . count($statements) . " statements).\n";

// 2. Idempotent column migrations for existing Phase 1 databases
$columnMigrations = [
    ['users', 'last_seen', 'DATETIME NULL DEFAULT NULL AFTER `email_confirmed`'],
    ['boards', 'locked', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_inactive`'],
    ['boards', 'custom_css', 'MEDIUMTEXT NULL AFTER `locked`'],
    ['boards', 'custom_spoiler', 'VARCHAR(255) NULL DEFAULT NULL AFTER `custom_css`'],
    ['threads', 'ip_hash', 'VARCHAR(64) NULL DEFAULT NULL AFTER `ip`'],
    ['threads', 'archived_at', 'DATETIME NULL DEFAULT NULL AFTER `archived`'],
    ['threads', 'trash', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `archived_at`'],
    ['posts', 'ip_hash', 'VARCHAR(64) NULL DEFAULT NULL AFTER `ip`'],
    ['posts', 'trash', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `ban_message`'],
    ['bans', 'warning', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `applied_by`'],
    ['bans', 'non_bypassable', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `warning`'],
];

$migratedCols = 0;
foreach ($columnMigrations as [$table, $col, $definition]) {
    $exists = (int) $db->fetchColumn(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$table, $col]
    );
    if ($exists === 0) {
        $db->pdo()->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$definition}");
        $migratedCols++;
    }
}
if ($migratedCols > 0) {
    echo "[ok] Added {$migratedCols} Phase 2 column(s) to existing tables.\n";
}

// 3. Seed default global settings
$db->execute(
    'INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (?, ?), (?, ?)',
    ['site_title', (string) $config['site_title'], 'default_captcha_mode', (string) $config['default_captcha_mode']]
);

// 4. Seed initial global admin (global_role = 0)
$adminLogin = (string) ($config['seed']['admin_login'] ?? 'admin');
$adminPassword = (string) ($config['seed']['admin_password'] ?? 'changeme');
$adminEmail = (string) ($config['seed']['admin_email'] ?? 'admin@localhost');

$existingAdmin = $db->fetchOne('SELECT login FROM users WHERE login = ?', [$adminLogin]);
if ($existingAdmin === null) {
    $accountOps = new LynxChan\AccountOps($db, $config);
    $accountOps->register($adminLogin, $adminPassword, $adminEmail, '127.0.0.1', LynxChan\AccountOps::ROLE_ROOT);
    echo "[ok] Created global admin account (role = 0): login='{$adminLogin}' password='{$adminPassword}'\n";
} else {
    echo "[skip] Admin account '{$adminLogin}' already exists.\n";
}

// 5. Seed default /b/ board
$markdown = new LynxChan\Markdown($db, (string) $config['tripcode_secret']);
$boardOps = new LynxChan\BoardOps($db, $markdown, $config);

$boardB = $boardOps->getBoard('b');
if ($boardB === null) {
    $boardB = $boardOps->createBoard('b', 'Random', 'Random discussion and testing', $adminLogin);
    echo "[ok] Seeded default board /b/ - Random.\n";
} else {
    echo "[skip] Board /b/ already exists.\n";
}

// 6. Seed initial welcome thread on /b/ if empty
$threadCount = (int) $db->fetchColumn('SELECT COUNT(*) FROM threads WHERE board_uri = ?', ['b']);
if ($threadCount === 0) {
    $mediaOps = new LynxChan\MediaOps($db, $config);
    $captchaOps = new LynxChan\CaptchaOps($db, $config);
    $postingOps = new LynxChan\PostingOps($db, $markdown, $mediaOps, $boardOps, $captchaOps, $config);

    $welcomeMsg = "Welcome to LynxChan PHP!\n>greentext works\n'''bold''', ''italic'', ==redtext==, [spoiler]spoilers[/spoiler], and [code]code tags[/code].";
    $tid = $postingOps->createThread(
        $boardB,
        [
            'subject' => 'Welcome to /b/',
            'name' => 'Admin#rs',
            'message' => $welcomeMsg,
            'password' => 'admin123',
        ],
        [],
        [],
        ['login' => $adminLogin, 'global_role' => LynxChan\AccountOps::ROLE_ROOT, 'settings' => ['alwaysSignRole']],
        '127.0.0.1',
        null
    );
    echo "[ok] Seeded welcome thread /b/res/{$tid}.html.\n";
}

echo "\nSetup complete! Start the local server with:\n";
echo "  php -S 127.0.0.1:8080 router.php\n";
