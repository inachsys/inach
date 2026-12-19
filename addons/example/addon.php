<?php

declare(strict_types=1);

/**
 * Example LynxChan PHP Addon (disabled by default; enable via ENABLED_ADDONS=example in .env).
 *
 * Supported hooks:
 *   - beforePost(array $context): array     — inspect or mutate post parameters before DB insert
 *   - afterPost(array $context): void       — react after a thread or reply is created
 *   - beforeRender(string $pageKey, string $html): string — transform rendered HTML before output
 *   - registerRoutes(array $config): array<string, callable> — register handlers under /addon.js/<route>
 */

return [
    'name' => 'example',
    'version' => '1.0.0',

    'beforePost' => static function (array $context): array {
        // Example: inspect $context['boardUri'], $context['params'], $context['ip']
        return $context;
    },

    'afterPost' => static function (array $context): void {
        // Example: trigger webhook or audit log for $context['boardUri'] / $context['postId']
    },

    'beforeRender' => static function (string $pageKey, string $html): string {
        return $html;
    },

    'registerRoutes' => static function (array $config): array {
        return [
            'ping' => static function (array $request): array {
                return [
                    'status' => 200,
                    'contentType' => 'application/json; charset=UTF-8',
                    'body' => json_encode([
                        'status' => 'ok',
                        'addon' => 'example',
                        'time' => gmdate('c'),
                    ]),
                ];
            },
        ];
    },
];
