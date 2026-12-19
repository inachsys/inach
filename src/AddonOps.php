<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Lightweight PHP Addon Loader mirroring src/be/engine/addonOps.js.
 * Scans addons/<name>/addon.php for enabled addons and dispatches lifecycle hooks:
 *   - beforePost(array $context): array
 *   - afterPost(array $context): void
 *   - beforeRender(string $pageKey, string $html): string
 *   - registerRoutes(): array<string, callable>
 */
final class AddonOps
{
    /** @var array<string, array<string, mixed>> */
    private array $loadedAddons = [];

    /** @var array<string, callable> */
    private array $routes = [];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config
    ) {
        $this->loadEnabledAddons();
    }

    private function loadEnabledAddons(): void
    {
        $addonsDir = rtrim((string) ($this->config['addons_dir'] ?? ''), '/');
        $enabled = (array) ($this->config['enabled_addons'] ?? []);
        if ($addonsDir === '' || !is_dir($addonsDir) || $enabled === []) {
            return;
        }

        foreach ($enabled as $name) {
            $clean = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $name);
            if ($clean === '') {
                continue;
            }
            $entryFile = $addonsDir . '/' . $clean . '/addon.php';
            if (!is_file($entryFile)) {
                continue;
            }
            $addon = require $entryFile;
            if (!is_array($addon)) {
                continue;
            }
            $this->loadedAddons[$clean] = $addon;

            if (isset($addon['registerRoutes']) && is_callable($addon['registerRoutes'])) {
                $registered = ($addon['registerRoutes'])($this->config);
                if (is_array($registered)) {
                    foreach ($registered as $routeKey => $handler) {
                        if (is_string($routeKey) && is_callable($handler)) {
                            $this->routes[$clean . '/' . ltrim($routeKey, '/')] = $handler;
                            $this->routes[ltrim($routeKey, '/')] = $handler;
                        }
                    }
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    public function getLoadedAddonNames(): array
    {
        return array_keys($this->loadedAddons);
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function runBeforePost(array $context): array
    {
        foreach ($this->loadedAddons as $addon) {
            if (isset($addon['beforePost']) && is_callable($addon['beforePost'])) {
                $res = ($addon['beforePost'])($context);
                if (is_array($res)) {
                    $context = $res;
                }
            }
        }
        return $context;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function runAfterPost(array $context): void
    {
        foreach ($this->loadedAddons as $addon) {
            if (isset($addon['afterPost']) && is_callable($addon['afterPost'])) {
                ($addon['afterPost'])($context);
            }
        }
    }

    public function runBeforeRender(string $pageKey, string $html): string
    {
        foreach ($this->loadedAddons as $addon) {
            if (isset($addon['beforeRender']) && is_callable($addon['beforeRender'])) {
                $res = ($addon['beforeRender'])($pageKey, $html);
                if (is_string($res)) {
                    $html = $res;
                }
            }
        }
        return $html;
    }

    /**
     * Dispatches /addon.js?addon=<name>&route=<route> or /addon.js/<name>/<route>.
     *
     * @param array<string, mixed> $request
     * @return array{status: int, contentType: string, body: string}|null
     */
    public function dispatchRoute(string $routeKey, array $request): ?array
    {
        $clean = ltrim($routeKey, '/');
        if (!isset($this->routes[$clean])) {
            return null;
        }
        $result = ($this->routes[$clean])($request);
        if (is_string($result)) {
            return ['status' => 200, 'contentType' => 'text/html; charset=UTF-8', 'body' => $result];
        }
        if (is_array($result)) {
            return [
                'status' => (int) ($result['status'] ?? 200),
                'contentType' => (string) ($result['contentType'] ?? 'application/json; charset=UTF-8'),
                'body' => is_string($result['body'] ?? null)
                    ? $result['body']
                    : (string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ];
        }
        return null;
    }
}
