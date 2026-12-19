<?php

declare(strict_types=1);

/**
 * Loads optional .env file from project root into environment defaults
 * and returns the unified application configuration array.
 */
return (static function (): array {
    $root = __DIR__;
    $envFile = $root . '/.env';

    $env = [];
    if (is_file($envFile) && is_readable($envFile)) {
        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines !== false) {
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }
                $eqPos = strpos($trimmed, '=');
                if ($eqPos === false) {
                    continue;
                }
                $key = trim(substr($trimmed, 0, $eqPos));
                $val = trim(substr($trimmed, $eqPos + 1));
                if (
                    (str_starts_with($val, '"') && str_ends_with($val, '"')) ||
                    (str_starts_with($val, "'") && str_ends_with($val, "'"))
                ) {
                    $val = substr($val, 1, -1);
                }
                $env[$key] = $val;
            }
        }
    }

    $get = static function (string $key, string $default = '') use ($env): string {
        $sys = getenv($key);
        if ($sys !== false) {
            return $sys;
        }
        return $env[$key] ?? $default;
    };

    $maxFileSizeMb = max(1.0, (float) $get('MAX_FILE_SIZE_MB', '10'));
    $threadsPerPage = max(1, (int) $get('THREADS_PER_PAGE', '10'));
    $maxPages = max(1, (int) $get('MAX_PAGES', '5'));

    return [
        'root_dir' => $root,
        'frontend_dir' => $root . '/frontend',
        'storage_dir' => $root . '/storage',
        'media_dir' => $root . '/storage/media',

        'db' => [
            'dsn' => $get('DB_DSN', 'mysql:host=127.0.0.1;port=3306;dbname=lynxchan;charset=utf8mb4'),
            'user' => $get('DB_USER', 'root'),
            'pass' => $get('DB_PASS', ''),
        ],

        'site_title' => $get('SITE_TITLE', 'LynxChan PHP'),
        'site_url' => rtrim($get('SITE_URL', 'http://127.0.0.1:8080'), '/'),
        'engine_version' => 'LynxChan-PHP 2.11',
        'default_anonymous' => $get('DEFAULT_ANONYMOUS', 'Anonymous'),

        'max_file_size_mb' => $maxFileSizeMb,
        'max_file_size_bytes' => (int) ($maxFileSizeMb * 1024 * 1024),
        'max_files_per_post' => max(1, (int) $get('MAX_FILES_PER_POST', '5')),
        'max_message_length' => max(128, (int) $get('MAX_MESSAGE_LENGTH', '4096')),
        'max_board_message_length' => max(128, (int) $get('MAX_BOARD_MESSAGE_LENGTH', '1024')),
        'threads_per_page' => $threadsPerPage,
        'max_pages' => $maxPages,
        'default_thread_limit' => $threadsPerPage * $maxPages,
        'preview_posts_per_thread' => max(1, (int) $get('PREVIEW_POSTS_PER_THREAD', '5')),
        'default_bump_limit' => max(10, (int) $get('DEFAULT_BUMP_LIMIT', '250')),
        'thumb_max_size' => max(64, (int) $get('THUMB_MAX_SIZE', '256')),

        'accepted_mimes' => [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'video/webm',
            'video/mp4',
            'audio/mpeg',
            'audio/ogg',
            'audio/webm',
        ],

        'default_captcha_mode' => (int) $get('DEFAULT_CAPTCHA_MODE', '0'),
        'captcha_expiration' => max(60, (int) $get('CAPTCHA_EXPIRATION_SECONDS', '300')),
        'tripcode_secret' => $get('TRIPCODE_SECRET', 'lynxchan-php-default-tripcode-secret'),
        'session_days' => max(1, (int) $get('SESSION_DAYS', '30')),
        'allow_account_creation' => $get('ALLOW_ACCOUNT_CREATION', '1') === '1',
        'allow_board_creation' => $get('ALLOW_BOARD_CREATION', '1') === '1',
        'overboard_uri' => $get('OVERBOARD_URI', 'overboard'),
        'sfw_overboard_uri' => $get('SFW_OVERBOARD_URI', 'sfw'),
        'mail_from' => $get('MAIL_FROM', 'noreply@localhost'),
        'mail_enabled' => $get('MAIL_ENABLED', '0') === '1',
        'addons_dir' => $root . '/addons',
        'enabled_addons' => array_values(array_filter(array_map('trim', explode(',', $get('ENABLED_ADDONS', ''))))),

        'seed' => [
            'admin_login' => $get('ADMIN_LOGIN', 'admin'),
            'admin_password' => $get('ADMIN_PASSWORD', 'changeme'),
            'admin_email' => $get('ADMIN_EMAIL', 'admin@localhost'),
        ],
    ];
})();
