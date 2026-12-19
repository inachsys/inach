<?php

declare(strict_types=1);

/* Runs before the router: maps /, /bans.html, /recent.html, /sitemap.xml to the themes addon. */
(static function (): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { return; }
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $c = json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/storage/layouts/_config.json'), true);
    if (!is_array($c)) { return; }
    $action = null;
    if (($path === '/' || $path === '/index.html') && ($c['layout'] ?? 'default') !== 'default' && empty($_GET['json'])) {
        $action = ['action' => 'front'];
    }
    foreach (['bans' => '/bans.html', 'recent' => '/recent.html', 'sitemap' => '/sitemap.xml'] as $name => $p) {
        if ($path === $p && !empty($c['pages'][$name])) { $action = ['action' => 'page', 'name' => $name]; }
    }
    if ($action === null) { return; }
    $_GET = array_merge($_GET, ['addon' => 'themes'], $action);
    $_SERVER['REQUEST_URI'] = '/addon.js?' . http_build_query($_GET);
})();
