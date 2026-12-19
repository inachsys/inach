<?php

declare(strict_types=1);

/**
 * Single Front Controller for LynxChan PHP (Phase 1 + Phase 2 + Phase 3).
 */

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
if (in_array('themes', (array) ($config['enabled_addons'] ?? []), true) && is_file($rootDir . '/addons/themes/prehook.php')) { require $rootDir . '/addons/themes/prehook.php'; }

$db = new LynxChan\Db(
    (string) $config['db']['dsn'],
    (string) $config['db']['user'],
    (string) $config['db']['pass']
);

$dom = new LynxChan\DomManipulator((string) $config['frontend_dir']);
$markdown = new LynxChan\Markdown($db, (string) $config['tripcode_secret']);
$mediaOps = new LynxChan\MediaOps($db, $config);
$captchaOps = new LynxChan\CaptchaOps($db, $config);
$accountOps = new LynxChan\AccountOps($db, $config);
$boardOps = new LynxChan\BoardOps($db, $markdown, $config);
$logOps = new LynxChan\LogOps($db);
$bypassOps = new LynxChan\BypassOps($db, $captchaOps, $config);

// Phase 3 services
$offenseOps = new LynxChan\OffenseOps($db);
$graphOps = new LynxChan\GraphOps($db, $config);
$addonOps = new LynxChan\AddonOps($config);
$archiveOps = new LynxChan\ArchiveOps($db, $boardOps, $logOps);

$banOps = new LynxChan\BanOps($db, $logOps, $bypassOps, $offenseOps);
$postingOps = new LynxChan\PostingOps(
    $db,
    $markdown,
    $mediaOps,
    $boardOps,
    $captchaOps,
    $config,
    $banOps,
    $graphOps,
    $addonOps,
    $archiveOps
);
$modOps = new LynxChan\ModOps($db, $boardOps, $postingOps, $mediaOps, $markdown, $banOps, $logOps, $config);
$reportOps = new LynxChan\ReportOps($db, $boardOps, $postingOps, $banOps, $logOps);
$globalOps = new LynxChan\GlobalOps($db, $accountOps, $boardOps, $logOps, $config);
$boardCustomOps = new LynxChan\BoardCustomOps($db, $boardOps, $logOps, $config);

$overboardOps = new LynxChan\OverboardOps($db, $mediaOps, $config);
$mediaAdminOps = new LynxChan\MediaAdminOps($db, $mediaOps, $boardOps, $logOps, $config);
$accountLifecycleOps = new LynxChan\AccountLifecycleOps($db, $dom, $captchaOps, $config);
$languageOps = new LynxChan\LanguageOps($db, $logOps);

$renderer = new LynxChan\Renderer($db, $dom, $mediaOps, $boardOps, $config);
$phase2Renderer = new LynxChan\Phase2Renderer($dom, $config);
$phase3Renderer = new LynxChan\Phase3Renderer($dom, $config);

$router = new LynxChan\Router(
    $db,
    $dom,
    $renderer,
    $phase2Renderer,
    $accountOps,
    $boardOps,
    $postingOps,
    $mediaOps,
    $captchaOps,
    $logOps,
    $bypassOps,
    $banOps,
    $modOps,
    $reportOps,
    $globalOps,
    $boardCustomOps,
    $config,
    $phase3Renderer,
    $overboardOps,
    $archiveOps,
    $mediaAdminOps,
    $offenseOps,
    $graphOps,
    $accountLifecycleOps,
    $languageOps,
    $addonOps
);

$router->dispatch();
