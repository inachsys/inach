<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Single front-controller router implementing LynxChan's exact URL, form (/*.js),
 * and JSON API (/.api/*) contract for Phase 1 + Phase 2.
 */
final class Router
{
    private const STATIC_MIMES = [
        'css' => 'text/css; charset=UTF-8',
        'js' => 'application/javascript; charset=UTF-8',
        'html' => 'text/html; charset=UTF-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'svg' => 'image/svg+xml',
        'webm' => 'video/webm',
        'mp4' => 'video/mp4',
        'ogv' => 'video/ogg',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
        'weba' => 'audio/webm',
        'json' => 'application/json; charset=UTF-8',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'eot' => 'application/vnd.ms-fontobject',
    ];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly DomManipulator $dom,
        private readonly Renderer $renderer,
        private readonly Phase2Renderer $phase2Renderer,
        private readonly AccountOps $accountOps,
        private readonly BoardOps $boardOps,
        private readonly PostingOps $postingOps,
        private readonly MediaOps $mediaOps,
        private readonly CaptchaOps $captchaOps,
        private readonly LogOps $logOps,
        private readonly BypassOps $bypassOps,
        private readonly BanOps $banOps,
        private readonly ModOps $modOps,
        private readonly ReportOps $reportOps,
        private readonly GlobalOps $globalOps,
        private readonly BoardCustomOps $boardCustomOps,
        private readonly array $config,
        private readonly ?Phase3Renderer $phase3Renderer = null,
        private readonly ?OverboardOps $overboardOps = null,
        private readonly ?ArchiveOps $archiveOps = null,
        private readonly ?MediaAdminOps $mediaAdminOps = null,
        private readonly ?OffenseOps $offenseOps = null,
        private readonly ?GraphOps $graphOps = null,
        private readonly ?AccountLifecycleOps $accountLifecycleOps = null,
        private readonly ?LanguageOps $languageOps = null,
        private readonly ?AddonOps $addonOps = null
    ) {
    }

    public function dispatch(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $rawUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = rawurldecode((string) parse_url($rawUri, PHP_URL_PATH));
        if ($path === '') {
            $path = '/';
        }

        // 1. Static frontend assets (/.static/*)
        if (str_starts_with($path, '/.static/')) {
            $this->serveStatic(substr($path, strlen('/.static/')));
            return;
        }
        if ($path === '/favicon.ico') {
            $this->serveStatic('favicon.ico');
            return;
        }

        // 2. Local media, banners & flags storage
        if (str_starts_with($path, '/.media/')) {
            $this->serveStorageSubdir('media', substr($path, strlen('/.media/')));
            return;
        }
        if (str_starts_with($path, '/.banners/')) {
            $this->serveStorageSubdir('banners', substr($path, strlen('/.banners/')));
            return;
        }
        if (str_starts_with($path, '/.flags/')) {
            $this->serveStorageSubdir('flags', substr($path, strlen('/.flags/')));
            return;
        }
        if (str_starts_with($path, '/.mime_thumbs/')) {
            $this->serveStorageSubdir('mime_thumbs', substr($path, strlen('/.mime_thumbs/')));
            return;
        }

        // 3. Template default images (banner, spoiler, audio thumb)
        if ($path === '/randomBanner.js') {
            $this->serveBanner(isset($_GET['boardUri']) ? (string) $_GET['boardUri'] : null);
            return;
        }
        if ($path === '/spoiler.png' || $path === '/custom.spoiler') {
            $this->serveFile($this->dom->getTemplatePath('spoiler'), 'image/png');
            return;
        }
        if ($path === '/audioGenericThumb.png') {
            $this->serveFile($this->dom->getTemplatePath('audioThumb'), 'image/png');
            return;
        }
        if ($path === '/maintenanceImage.png') {
            $this->serveFile($this->dom->getTemplatePath('maintenanceImage'), 'image/png');
            return;
        }

        // Maintenance mode gate: allow login, captcha, static assets, and global admins
        if ($this->shouldBlockForMaintenance($path)) {
            if (str_starts_with($path, '/.api/') || !empty($_GET['json'])) {
                $this->sendJson(['status' => 'maintenance', 'data' => 'Site is under maintenance.'], 503);
            } elseif ($this->phase3Renderer !== null) {
                $this->sendHtml($this->phase3Renderer->renderMaintenancePage(), 503, 'maintenance');
            } else {
                $this->sendHtml($this->renderer->renderErrorPage(503, 'Site is under maintenance.'), 503);
            }
            return;
        }

        // 4. Captcha & helper endpoints
        if ($path === '/captcha.js') {
            $this->handleCaptcha();
            return;
        }
        if ($path === '/checkFileIdentifier.js') {
            $id = (string) ($_POST['identifier'] ?? ($_GET['identifier'] ?? ''));
            $exists = $this->mediaOps->identifierExists($id);
            if (!empty($_GET['json'])) {
                $this->sendJson(['status' => 'ok', 'data' => $exists]);
            } else {
                $this->sendJson($exists);
            }
            return;
        }

        // 5. JSON API endpoints (/.api/<action>)
        if (str_starts_with($path, '/.api/')) {
            $action = trim(substr($path, strlen('/.api/')), '/');
            $this->handleApiAction($action);
            return;
        }

        // 6. Standard LynxChan GET dynamic pages & POST form endpoints
        switch ($path) {
            case '/':
            case '/index.html':
                $this->sendHtml($this->renderer->renderIndex());
                return;

            case '/login.html':
                $this->sendHtml($this->renderer->renderLoginPage());
                return;

            case '/boards.js':
                if (!empty($_GET['json'])) {
                    $listing = $this->boardOps->listBoards($_GET);
                    $this->sendJson(['status' => 'ok', 'data' => ['pageCount' => $listing['pageCount'], 'boards' => $listing['boards']]]);
                    return;
                }
                $this->sendHtml($this->renderer->renderBoardsPage($_GET));
                return;

            case '/account.js':
                $user = $this->requireLoginOrRedirect();
                if ($user === null) {
                    return;
                }
                if (!empty($_GET['json'])) { // account.js JSON for the posting menu (mod tools)
                    $this->sendJson(['status' => 'ok', 'data' => ['login' => (string) $user['login'], 'email' => (string) ($user['email'] ?? ''), 'globalRole' => (int) ($user['global_role'] ?? 4), 'ownedBoards' => $this->boardOps->getOwnedBoards((string) $user['login']), 'volunteeredBoards' => $this->boardOps->getVolunteeredBoards((string) $user['login']), 'noCaptchaBan' => false, 'settings' => $user['settings'] ?? []]]);
                    return;
                }
                $this->sendHtml($this->renderer->renderAccountPage($user));
                return;

            case '/boardManagement.js':
                $user = $this->requireLoginOrRedirect();
                if ($user === null) {
                    return;
                }
                $board = $this->boardOps->getBoard(trim((string) ($_GET['boardUri'] ?? '')));
                if ($board === null) {
                    $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
                    return;
                }
                if (!RoleOps::canModerateBoard($board, $user)) {
                    $this->sendHtml($this->renderer->renderErrorPage(403, 'You are not allowed to manage this board.'), 403);
                    return;
                }
                if (!empty($_GET['json'])) {
                    $this->sendJson(['status' => 'ok', 'data' => $board], 200);
                    return;
                }
                $this->sendHtml($this->renderer->renderBoardManagementPage($board, $user));
                return;

            // --- Phase 2 GET Pages ---
            case '/mod.js':
                $this->handleModView();
                return;

            case '/edit.js':
                $this->handleEditPage();
                return;

            case '/trashBin.js':
                $this->handleTrashBinPage();
                return;

            case '/bans.js':
                $this->handleBansPage(false);
                return;

            case '/appealedBans.js':
                $this->handleBansPage(true);
                return;

            case '/rangeBans.js':
                $this->handleRangeBansPage(false);
                return;

            case '/asnBans.js':
                $this->handleRangeBansPage(true);
                return;

            case '/hashBans.js':
                $this->handleHashBansPage();
                return;

            case '/openReports.js':
                $this->handleReportsPage(false);
                return;

            case '/closedReports.js':
                $this->handleReportsPage(true);
                return;

            case '/boardModeration.js':
                $this->handleBoardModerationPage();
                return;

            case '/globalManagement.js':
                $this->handleGlobalManagementPage();
                return;

            case '/globalSettings.js':
                $this->handleGlobalSettingsPage();
                return;

            case '/accounts.js':
                $this->handleAccountsPage();
                return;

            case '/accountManagement.js':
                $this->handleAccountManagementPage();
                return;

            case '/latestPostings.js':
                $this->handleLatestPostingsPage();
                return;

            case '/filterManagement.js':
                $this->handleFilterManagementPage();
                return;

            case '/rules.js':
                $board = $this->boardOps->getBoard(trim((string) ($_GET['boardUri'] ?? '')));
                if ($board === null) {
                    $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
                    return;
                }
                if (!empty($_GET['json'])) {
                    $this->sendJson(['status' => 'ok', 'data' => $this->boardCustomOps->listRules((string) $board['board_uri'])]);
                    return;
                }
                $this->sendHtml($this->renderer->renderRulesPage($board));
                return;

            case '/ruleManagement.js':
                $this->handleRuleManagementPage();
                return;

            case '/bannerManagement.js':
                $this->handleBannerManagementPage();
                return;

            case '/flags.js':
                $this->handleFlagsPage();
                return;

            case '/logs.js':
                $this->handleLogsPage();
                return;

            case '/blockBypass.js':
                $this->handleBlockBypassPage();
                return;

            // --- Phase 3 GET Pages ---
            case '/archives.js':
                $this->handleArchivesPage();
                return;

            case '/mediaManagement.js':
                $this->handleMediaManagementPage();
                return;

            case '/mediaDetails.js':
                $this->handleMediaDetailsPage();
                return;

            case '/customThumbs.js':
                $this->handleCustomThumbsPage();
                return;

            case '/offenseRecord.js':
                $this->handleOffenseRecordPage();
                return;

            case '/graphs.js':
                $this->handleGraphsIndexPage();
                return;

            case '/noCookieCaptcha.js':
                $this->handleNoCookieCaptchaPage();
                return;

            case '/languages.js':
                $this->handleLanguagesPage();
                return;

            case '/recoverAccount.js':
                $this->handleRecoverAccountRoute($method);
                return;

            case '/confirmEmail.js':
                $this->handleConfirmEmailRoute($method);
                return;

            case '/addon.js':
                $this->handleAddonRoute($method);
                return;

            case '/logout.js':
                $this->handleFormAction('logout');
                return;

            // --- Phase 1 + Phase 2 POST Form Endpoints ---
            case '/login.js':
            case '/registerAccount.js':
            case '/changeAccountSettings.js':
            case '/changeAccountPassword.js':
            case '/createBoard.js':
            case '/setBoardSettings.js':
            case '/saveBoardSettings.js':
            case '/setVolunteer.js':
            case '/transferBoardOwnership.js':
            case '/deleteBoard.js':
            case '/newThread.js':
            case '/replyThread.js':
            case '/contentActions.js':
            case '/changeThreadSettings.js':
            case '/solveCaptcha.js':
            case '/closeReports.js':
            case '/saveEdit.js':
            case '/transferThread.js':
            case '/mergeThread.js':
            case '/spoilFiles.js':
            case '/deleteFromIp.js':
            case '/deleteFromIpOnBoard.js':
            case '/banUsers.js':
            case '/massBan.js':
            case '/appealBan.js':
            case '/denyAppeal.js':
            case '/liftBan.js':
            case '/placeRangeBan.js':
            case '/placeAsnBan.js':
            case '/placeHashBan.js':
            case '/liftHashBan.js':
            case '/setSpecialBoardSettings.js':
            case '/setGlobalRole.js':
            case '/addAccount.js':
            case '/deleteAccount.js':
            case '/saveGlobalSettings.js':
            case '/createFilter.js':
            case '/deleteFilter.js':
            case '/createRule.js':
            case '/ruleAction.js':
            case '/createBanner.js':
            case '/createBanners.js':
            case '/deleteBanner.js':
            case '/createFlag.js':
            case '/deleteFlag.js':
            case '/setCustomCss.js':
            case '/setCustomSpoiler.js':
            case '/renewBypass.js':
            case '/validateBypass.js':
            case '/archiveThread.js':
            case '/resetBoardLock.js':
            case '/setCustomJs.js':
            case '/deleteMedia.js':
            case '/purgeBypasses.js':
            case '/disableNewBypasses.js':
            case '/requestEmailConfirmation.js':
            case '/requestAccountRecovery.js':
            case '/removeFiles.js':
            case '/unlinkSingle.js':
            case '/createMimeThumb.js':
            case '/deleteMimeThumb.js':
            case '/addLanguage.js':
            case '/deleteLanguage.js':
                if ($method === 'POST') {
                    $action = substr($path, 1, -3);
                    if ($action === 'solveCaptcha' && empty($_GET['json']) && !empty($_POST['captchaId']) && $this->phase3Renderer !== null) {
                        $this->handleNoCookieCaptchaSolve();
                        return;
                    }
                    $this->handleFormAction($action);
                    return;
                }
                $this->sendHtml($this->renderer->renderErrorPage(405, 'Method not allowed.'), 405);
                return;
        }

        // 6b. Phase 3 Posting Graphs PNG: /graphs/YYYY-MM-DD.png
        if (preg_match('#^/graphs/(\d{4}-\d{2}-\d{2})\.png$#', $path, $m)) {
            $this->serveGraphPng($m[1]);
            return;
        }

        // 6c. Phase 3 Overboard & SFW Overboard routes
        if ($this->tryServeOverboard($path)) {
            return;
        }

        // 7. Board routes: /<board>/...
        if (preg_match('#^/([A-Za-z0-9]+)/?$#', $path, $m)) {
            if (!str_ends_with($path, '/')) {
                $this->redirect('/' . $m[1] . '/');
                return;
            }
            $this->serveBoardPage($m[1], 1);
            return;
        }
        if (preg_match('#^/([A-Za-z0-9]+)/index\.html$#', $path, $m)) {
            $this->serveBoardPage($m[1], 1);
            return;
        }
        if (preg_match('#^/([A-Za-z0-9]+)/(\d+)\.html$#', $path, $m)) {
            $this->serveBoardPage($m[1], max(1, (int) $m[2]));
            return;
        }
        if (preg_match('#^/([A-Za-z0-9]+)/(\d+)\.json$#', $path, $m)) {
            $board = $this->boardOps->getBoard($m[1]);
            if ($board === null) {
                $this->sendJson(['status' => 'error', 'data' => 'Board not found'], 404);
                return;
            }
            $this->sendJson($this->renderer->buildBoardJson($board, max(1, (int) $m[2])));
            return;
        }
        if (preg_match('#^/([A-Za-z0-9]+)/res/(\d+)\.html$#', $path, $m)) {
            $board = $this->boardOps->getBoard($m[1]);
            if ($board === null) {
                $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
                return;
            }
            $html = $this->renderer->renderThreadPage($board, (int) $m[2], $this->currentUser(), false);
            if ($html === null) {
                $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
                return;
            }
            $this->sendHtml($html);
            return;
        }
        if (preg_match('#^/([A-Za-z0-9]+)/res/(\d+)\.json$#', $path, $m)) {
            $board = $this->boardOps->getBoard($m[1]);
            if ($board === null) {
                $this->sendJson(['status' => 'error', 'data' => 'Board not found'], 404);
                return;
            }
            $data = $this->renderer->buildThreadJson($board, (int) $m[2]);
            if ($data === null) {
                $this->sendJson(['status' => 'error', 'data' => 'Thread not found'], 404);
                return;
            }
            $this->sendJson($data);
            return;
        }
        if (preg_match('#^/([A-Za-z0-9]+)/catalog\.html$#', $path, $m)) {
            $board = $this->boardOps->getBoard($m[1]);
            if ($board === null) {
                $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
                return;
            }
            $this->sendHtml($this->renderer->renderCatalogPage($board));
            return;
        }
        if (preg_match('#^/([A-Za-z0-9]+)/catalog\.json$#', $path, $m)) {
            $board = $this->boardOps->getBoard($m[1]);
            if ($board === null) {
                $this->sendJson(['status' => 'error', 'data' => 'Board not found'], 404);
                return;
            }
            $this->sendJson($this->renderer->buildCatalogJson($board));
            return;
        }
        if (preg_match('#^/([A-Za-z0-9]+)/index\.rss$#', $path, $m)) {
            $board = $this->boardOps->getBoard($m[1]);
            if ($board === null) {
                $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
                return;
            }
            header('Content-Type: application/rss+xml; charset=UTF-8');
            echo $this->renderer->renderBoardRss($board);
            return;
        }
        if (preg_match('#^/([A-Za-z0-9]+)/rules\.html$#', $path, $m)) {
            $board = $this->boardOps->getBoard($m[1]);
            if ($board === null) {
                $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
                return;
            }
            $this->sendHtml($this->renderer->renderRulesPage($board));
            return;
        }
        if (preg_match('#^/([A-Za-z0-9]+)/custom\.css$#', $path, $m)) {
            $board = $this->boardOps->getBoard($m[1]);
            if ($board === null || empty($board['custom_css'])) {
                http_response_code(404);
                return;
            }
            header('Content-Type: text/css; charset=UTF-8');
            echo (string) $board['custom_css'];
            return;
        }
        if (preg_match('#^/([A-Za-z0-9]+)/custom\.spoiler$#', $path, $m)) {
            $board = $this->boardOps->getBoard($m[1]);
            if ($board !== null && !empty($board['custom_spoiler'])) {
                $spPath = rtrim((string) $this->config['storage_dir'], '/') . '/spoilers/' . basename((string) $board['custom_spoiler']);
                if (is_file($spPath)) {
                    $this->serveFile($spPath);
                    return;
                }
            }
            $this->serveFile($this->dom->getTemplatePath('spoiler'), 'image/png');
            return;
        }

        // 8. 404 fallback
        $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
    }

    // =========================================================================
    // Phase 2 GET Page Handlers
    // =========================================================================

    private function handleModView(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        $threadId = (int) ($_GET['threadId'] ?? 0);
        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        if (!RoleOps::canModerateBoard($board, $user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return;
        }
        if (!empty($_GET['json'])) {
            $data = $this->renderer->buildThreadJson($board, $threadId);
            $this->sendJson($data !== null ? ['status' => 'ok', 'data' => $data] : ['status' => 'error', 'data' => 'Thread not found'], 200);
            return;
        }
        $html = $this->renderer->renderThreadPage($board, $threadId, $user, true);
        if ($html === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        $this->sendHtml($html);
    }

    private function handleEditPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        try {
            $posting = $this->modOps->getPostingForEdit(
                trim((string) ($_GET['boardUri'] ?? '')),
                isset($_GET['threadId']) ? (int) $_GET['threadId'] : null,
                isset($_GET['postId']) ? (int) $_GET['postId'] : null,
                $user
            );
            if (!empty($_GET['json'])) {
                $this->sendJson(['status' => 'ok', 'data' => $posting]);
                return;
            }
            $this->sendHtml($this->phase2Renderer->renderEditPage($posting));
        } catch (\Throwable $e) {
            $code = $e->getMessage() === 'denied' ? 403 : 404;
            $this->sendHtml($this->renderer->renderErrorPage($code, $e->getMessage()), $code);
        }
    }

    private function handleTrashBinPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        if (!$this->authorizeBoardOrGlobal($boardUri !== '' ? $boardUri : null, $user, RoleOps::ROLE_GLOBAL_JANITOR)) {
            return;
        }
        $items = $this->modOps->listTrash($boardUri !== '' ? $boardUri : null);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $items]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderTrashBinPage($items, $boardUri !== '' ? $boardUri : null));
    }

    private function handleBansPage(bool $appealedOnly): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        if (!$this->authorizeBoardOrGlobal($boardUri !== '' ? $boardUri : null, $user, RoleOps::ROLE_GLOBAL_VOLUNTEER)) {
            return;
        }
        $bans = $this->banOps->listBans($boardUri !== '' ? $boardUri : null, $appealedOnly);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $bans]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderBansPage($bans, $boardUri !== '' ? $boardUri : null, $appealedOnly));
    }

    private function handleRangeBansPage(bool $isAsn): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        if (!$this->authorizeBoardOrGlobal($boardUri !== '' ? $boardUri : null, $user, RoleOps::ROLE_GLOBAL_VOLUNTEER)) {
            return;
        }
        $rows = $this->banOps->listRangeBans($boardUri !== '' ? $boardUri : null, $isAsn);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $rows]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderRangeBansPage($rows, $boardUri !== '' ? $boardUri : null, $isAsn));
    }

    private function handleHashBansPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        if (!$this->authorizeBoardOrGlobal($boardUri !== '' ? $boardUri : null, $user, RoleOps::ROLE_GLOBAL_VOLUNTEER)) {
            return;
        }
        $rows = $this->banOps->listHashBans($boardUri !== '' ? $boardUri : null);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $rows]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderHashBansPage($rows, $boardUri !== '' ? $boardUri : null));
    }

    private function handleReportsPage(bool $closed): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        if (!$this->authorizeBoardOrGlobal($boardUri !== '' ? $boardUri : null, $user, RoleOps::ROLE_GLOBAL_JANITOR)) {
            return;
        }
        $scope = $boardUri !== '' ? $boardUri : null;
        $reports = $closed ? $this->reportOps->listClosedReports($scope) : $this->reportOps->listOpenReports($scope);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $reports]);
            return;
        }
        $html = $closed
            ? $this->phase2Renderer->renderClosedReportsPage($reports, $scope)
            : $this->phase2Renderer->renderOpenReportsPage($reports, $scope);
        $this->sendHtml($html);
    }

    private function handleBoardModerationPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        if (!RoleOps::isGlobalVolunteer($user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return;
        }
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        $ownerRow = $this->db->fetchOne('SELECT login, last_seen FROM users WHERE login = ?', [(string) $board['owner']]);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => ['board' => $board, 'owner' => $ownerRow]]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderBoardModerationPage($board, $ownerRow));
    }

    private function handleGlobalManagementPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        if (!RoleOps::isGlobalStaff($user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return;
        }
        $staff = $this->globalOps->listGlobalStaff();
        $reports = $this->reportOps->listOpenReports(null);
        $appealed = $this->banOps->listBans(null, true);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => ['staff' => $staff, 'openReports' => $reports, 'appealedBans' => $appealed]]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderGlobalManagementPage($user, $staff, $reports, $appealed));
    }

    private function handleGlobalSettingsPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        if (!RoleOps::isAdmin($user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return;
        }
        $settings = $this->globalOps->getGlobalSettings();
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $settings]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderGlobalSettingsPage($settings));
    }

    private function handleAccountsPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        if (!RoleOps::isAdmin($user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return;
        }
        $accounts = $this->globalOps->listAccounts($user);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $accounts]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderAccountsPage($accounts));
    }

    private function handleAccountManagementPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        try {
            $details = $this->globalOps->getAccountDetails(trim((string) ($_GET['account'] ?? '')), $user);
            if (!empty($_GET['json'])) {
                $this->sendJson(['status' => 'ok', 'data' => $details]);
                return;
            }
            $this->sendHtml($this->phase2Renderer->renderAccountManagementPage($details));
        } catch (\Throwable $e) {
            $code = $e->getMessage() === 'denied' ? 403 : 404;
            $this->sendHtml($this->renderer->renderErrorPage($code, $e->getMessage()), $code);
        }
    }

    private function handleLatestPostingsPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        if (!RoleOps::isGlobalStaff($user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return;
        }
        $res = $this->globalOps->getLatestPostings($_GET, $user);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $res]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderLatestPostingsPage($res, $_GET));
    }

    private function handleFilterManagementPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        $scope = $boardUri !== '' ? $boardUri : null;
        if (!$this->authorizeCustomize($scope, $user)) {
            return;
        }
        $filters = $this->boardCustomOps->listFilters($scope);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $filters]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderFilterManagementPage($filters, $scope));
    }

    private function handleRuleManagementPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        if ($boardUri === '' || !$this->authorizeCustomize($boardUri, $user)) {
            return;
        }
        $rules = $this->boardCustomOps->listRules($boardUri);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $rules]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderRuleManagementPage($rules, $boardUri));
    }

    private function handleBannerManagementPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        $scope = $boardUri !== '' ? $boardUri : null;
        if (!$this->authorizeCustomize($scope, $user)) {
            return;
        }
        $banners = $this->boardCustomOps->listBanners($scope);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $banners]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderBannerManagementPage($banners, $scope));
    }

    private function handleFlagsPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        if ($boardUri === '' || !$this->authorizeCustomize($boardUri, $user)) {
            return;
        }
        $flags = $this->boardCustomOps->listFlags($boardUri);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $flags]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderFlagsPage($flags, $boardUri));
    }

    private function handleLogsPage(): void
    {
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        $scope = $boardUri !== '' ? $boardUri : null;
        $date = trim((string) ($_GET['date'] ?? ''));

        if ($date !== '') {
            $logs = $this->logOps->getLogsForDate($date, $scope);
            if (!empty($_GET['json'])) {
                $this->sendJson(['status' => 'ok', 'data' => $logs]);
                return;
            }
            $this->sendHtml($this->phase2Renderer->renderLogsPage($logs, $date, $scope));
            return;
        }

        $dates = $this->logOps->listLogDates($scope);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $dates]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderLogsIndexPage($dates, $scope));
    }

    private function handleBlockBypassPage(): void
    {
        $status = $this->bypassOps->validateBypass($_COOKIE['bypass'] ?? null);
        $settings = $this->globalOps->getGlobalSettings();
        if (!empty($_GET['json'])) {
            $this->sendJson([
                'status' => 'ok',
                'data' => [
                    'valid' => $status['valid'],
                    'validated' => $status['valid'],
                    'usesLeft' => $status['usesLeft'],
                    'expiration' => $status['expiration'],
                    'mode' => (int) ($settings['bypassMode'] ?? 0),
                ],
            ]);
            return;
        }
        $this->sendHtml($this->phase2Renderer->renderBypassPage(
            $status['valid'],
            $status['expiration'],
            $status['usesLeft']
        ));
    }

    // =========================================================================
    // API & Form Action Dispatchers
    // =========================================================================

    private function serveBoardPage(string $boardUri, int $page): void
    {
        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        $this->sendHtml($this->renderer->renderBoardPage($board, $page, $this->currentUser()));
    }

    private function handleApiAction(string $action): void
    {
        $raw = (string) file_get_contents('php://input');
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            $payload = [];
        }

        $params = is_array($payload['parameters'] ?? null) ? $payload['parameters'] : $payload;
        $auth = is_array($payload['auth'] ?? null) ? $payload['auth'] : [];
        $cookieCaptchaId = (string) ($payload['captchaId'] ?? ($_COOKIE['captchaid'] ?? ''));
        $bypassToken = (string) ($payload['bypassId'] ?? ($_COOKIE['bypass'] ?? ''));

        $user = $this->accountOps->authenticate(
            (string) ($auth['login'] ?? ($_COOKIE['login'] ?? '')),
            (string) ($auth['hash'] ?? ($_COOKIE['hash'] ?? ''))
        );

        try {
            $result = $this->executeAction($action, $params, [], $user, $cookieCaptchaId, $bypassToken, true);
            $response = [
                'status' => $result['status'] ?? 'ok',
                'data' => $result['data'] ?? null,
            ];
            if (isset($result['auth'])) {
                $response['auth'] = $result['auth'];
            }
            $this->sendJson($response);
        } catch (BanException $e) {
            $this->sendJson(['status' => 'banned', 'data' => $e->banData]);
        } catch (HashBanException $e) {
            $this->sendJson(['status' => 'hashBan', 'data' => $e->matches]);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $knownStatuses = ['fileTooLarge', 'formatNotAllowed', 'denied', 'blank', 'bypassable', 'maintenance'];
            if (in_array($msg, $knownStatuses, true)) {
                $this->sendJson(['status' => $msg, 'data' => null]);
                return;
            }
            $this->sendJson(['status' => 'error', 'data' => $msg]);
        }
    }

    private function handleFormAction(string $action): void
    {
        $params = $_POST;
        $user = $this->currentUser();
        $cookieCaptchaId = (string) ($_COOKIE['captchaid'] ?? '');
        $bypassToken = (string) ($_COOKIE['bypass'] ?? '');
        $wantsJson = !empty($_GET['json']);

        try {
            $result = $this->executeAction($action, $params, $_FILES, $user, $cookieCaptchaId, $bypassToken, $wantsJson);
            if ($wantsJson) {
                $response = [
                    'status' => $result['status'] ?? 'ok',
                    'data' => $result['data'] ?? null,
                ];
                if (isset($result['auth'])) {
                    $response['auth'] = $result['auth'];
                }
                $this->sendJson($response, 200);
                return;
            }
            $redirect = (string) ($result['redirect'] ?? '/');
            $message = (string) ($result['message'] ?? 'Operation completed.');
            if (!empty($result['directRedirect'])) {
                $this->redirect($redirect);
                return;
            }
            $this->sendHtml($this->renderer->renderMessagePage($message, $redirect));
        } catch (BanException $e) {
            if ($wantsJson) {
                $this->sendJson(['status' => 'banned', 'data' => $e->banData], 200);
                return;
            }
            $this->sendHtml($this->phase2Renderer->renderBanPage($e->banData), 403);
        } catch (HashBanException $e) {
            if ($wantsJson) {
                $this->sendJson(['status' => 'hashBan', 'data' => $e->matches], 200);
                return;
            }
            $this->sendHtml($this->renderer->renderErrorPage(403, $e->getMessage()), 403);
        } catch (\Throwable $e) {
            if ($wantsJson) {
                $msg = $e->getMessage();
                $knownStatuses = ['fileTooLarge', 'formatNotAllowed', 'denied', 'blank', 'bypassable', 'maintenance'];
                if (in_array($msg, $knownStatuses, true)) {
                    $this->sendJson(['status' => $msg, 'data' => null], 200);
                    return;
                }
                $this->sendJson(['status' => 'error', 'data' => $msg], 200);
                return;
            }
            $code = $e->getMessage() === 'denied' ? 403 : 400;
            $this->sendHtml($this->renderer->renderErrorPage($code, $e->getMessage()), $code);
        }
    }

    /**
     * Unified action dispatcher shared by both /.api/<action> and /<action>.js.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $phpFiles
     * @param array<string, mixed>|null $user
     * @return array<string, mixed>
     */
    private function executeAction(
        string $action,
        array $params,
        array $phpFiles,
        ?array $user,
        string $cookieCaptchaId,
        string $bypassToken,
        bool $isJson
    ): array {
        $ip = $this->clientIp();

        switch ($action) {
            case 'solveCaptcha': {
                $cid = (string) ($params['captchaId'] ?? $cookieCaptchaId);
                $ans = (string) ($params['answer'] ?? '');
                if (!$this->captchaOps->solve($cid, $ans)) {
                    throw new \RuntimeException('Incorrect or expired captcha.');
                }
                return ['status' => 'ok', 'data' => null, 'message' => 'Captcha solved.', 'redirect' => '/'];
            }

            case 'newThread': {
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $board = $this->boardOps->getBoard($boardUri);
                if ($board === null) {
                    throw new \RuntimeException('Board not found.');
                }
                $apiFiles = is_array($params['files'] ?? null) ? $params['files'] : [];
                $threadId = $this->postingOps->createThread(
                    $board,
                    $params,
                    $apiFiles,
                    $phpFiles,
                    $user,
                    $ip,
                    $cookieCaptchaId,
                    $bypassToken
                );
                return [
                    'status' => 'ok',
                    'data' => $threadId,
                    'message' => 'Thread created.',
                    'redirect' => '/' . $boardUri . '/res/' . $threadId . '.html',
                    'directRedirect' => true,
                ];
            }

            case 'replyThread': {
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $threadId = (int) ($params['threadId'] ?? 0);
                $board = $this->boardOps->getBoard($boardUri);
                if ($board === null) {
                    throw new \RuntimeException('Board not found.');
                }
                $apiFiles = is_array($params['files'] ?? null) ? $params['files'] : [];
                $postId = $this->postingOps->createReply(
                    $board,
                    $threadId,
                    $params,
                    $apiFiles,
                    $phpFiles,
                    $user,
                    $ip,
                    $cookieCaptchaId,
                    $bypassToken
                );
                return [
                    'status' => 'ok',
                    'data' => $postId,
                    'message' => 'Reply posted.',
                    'redirect' => '/' . $boardUri . '/res/' . $threadId . '.html#' . $postId,
                    'directRedirect' => true,
                ];
            }

            case 'deleteContent': {
                $postings = is_array($params['postings'] ?? null) ? $params['postings'] : $this->extractFormPostings($params);
                if (!empty($params['trash']) && $user !== null) {
                    $res = $this->modOps->setTrashState($postings, true, $user);
                    $firstBoard = $postings[0]['board'] ?? '';
                    return [
                        'status' => 'ok',
                        'data' => $res,
                        'message' => $res['threads'] . ' thread(s) and ' . $res['posts'] . ' post(s) moved to trash.',
                        'redirect' => $firstBoard !== '' ? '/' . $firstBoard . '/' : '/trashBin.js',
                    ];
                }
                $res = $this->postingOps->deleteContent(
                    $postings,
                    (string) ($params['password'] ?? ''),
                    !empty($params['deleteUploads']),
                    !empty($params['deleteMedia']),
                    $user
                );
                if ($user !== null && ($res['removedThreads'] > 0 || $res['removedPosts'] > 0)) {
                    $firstBoard = (string) ($postings[0]['board'] ?? '');
                    $this->logOps->record(
                        (string) $user['login'],
                        false,
                        $firstBoard !== '' ? $firstBoard : null,
                        'deletion',
                        sprintf('User %s deleted %d thread(s) and %d post(s).', $user['login'], $res['removedThreads'], $res['removedPosts'])
                    );
                }
                $firstBoard = $postings[0]['board'] ?? '';
                return [
                    'status' => 'ok',
                    'data' => $res,
                    'message' => $res['removedThreads'] . ' thread(s) and ' . $res['removedPosts'] . ' post(s) deleted.',
                    'redirect' => $firstBoard !== '' ? '/' . $firstBoard . '/' : '/',
                ];
            }

            case 'reportContent': {
                $postings = is_array($params['postings'] ?? null) ? $params['postings'] : $this->extractFormPostings($params);
                $count = $this->postingOps->reportContent(
                    $postings,
                    (string) ($params['reason'] ?? ''),
                    !empty($params['global']),
                    $ip,
                    $cookieCaptchaId,
                    (string) ($params['captcha'] ?? '')
                );
                $firstBoard = $postings[0]['board'] ?? '';
                return [
                    'status' => 'ok',
                    'data' => $count,
                    'message' => 'Content reported (' . $count . ' item(s)).',
                    'redirect' => $firstBoard !== '' ? '/' . $firstBoard . '/' : '/',
                ];
            }

            case 'spoilFiles': {
                RoleOps::requireLoggedIn($user);
                $postings = is_array($params['postings'] ?? null) ? $params['postings'] : $this->extractFormPostings($params);
                $count = $this->modOps->spoilFiles($postings, $user);
                $firstBoard = $postings[0]['board'] ?? '';
                return [
                    'status' => 'ok',
                    'data' => $count,
                    'message' => $count . ' file(s) spoilered.',
                    'redirect' => $firstBoard !== '' ? '/' . $firstBoard . '/' : '/',
                ];
            }

            case 'banUsers': {
                RoleOps::requireLoggedIn($user);
                $postings = is_array($params['postings'] ?? null) ? $params['postings'] : $this->extractFormPostings($params);
                $alsoDelete = !empty($params['delete']);
                $res = $this->modOps->banFromPostings($postings, $params, $user, $alsoDelete);
                $firstBoard = $postings[0]['board'] ?? '';
                return [
                    'status' => 'ok',
                    'data' => $res,
                    'message' => $res['banned'] . ' ban(s) applied.',
                    'redirect' => $firstBoard !== '' ? '/' . $firstBoard . '/' : '/',
                ];
            }

            case 'contentActions': {
                $subAction = strtolower(trim((string) ($params['action'] ?? 'delete')));
                $postings = is_array($params['postings'] ?? null) ? $params['postings'] : $this->extractFormPostings($params);

                if ($subAction === 'report') {
                    return $this->executeAction('reportContent', $params, $phpFiles, $user, $cookieCaptchaId, $bypassToken, $isJson);
                }
                if ($subAction === 'spoil') {
                    return $this->executeAction('spoilFiles', $params, $phpFiles, $user, $cookieCaptchaId, $bypassToken, $isJson);
                }
                if ($subAction === 'ban' || $subAction === 'ban-delete') {
                    RoleOps::requireLoggedIn($user);
                    $res = $this->modOps->banFromPostings($postings, $params, $user, $subAction === 'ban-delete');
                    $firstBoard = $postings[0]['board'] ?? '';
                    return [
                        'status' => 'ok',
                        'data' => $res,
                        'message' => $res['banned'] . ' ban(s) applied' . ($subAction === 'ban-delete' ? ' and content deleted.' : '.'),
                        'redirect' => $firstBoard !== '' ? '/' . $firstBoard . '/' : '/',
                    ];
                }
                if ($subAction === 'ip-deletion') {
                    RoleOps::requireLoggedIn($user);
                    $res = $this->modOps->deleteByIpFromPostings($postings, !empty($params['global']), $user);
                    $firstBoard = $postings[0]['board'] ?? '';
                    return [
                        'status' => 'ok',
                        'data' => $res,
                        'message' => $res['removedThreads'] . ' thread(s) and ' . $res['removedPosts'] . ' post(s) deleted by IP.',
                        'redirect' => $firstBoard !== '' ? '/' . $firstBoard . '/' : '/',
                    ];
                }
                if ($subAction === 'trash') {
                    RoleOps::requireLoggedIn($user);
                    $res = $this->modOps->setTrashState($postings, true, $user);
                    return [
                        'status' => 'ok',
                        'data' => $res,
                        'message' => $res['threads'] . ' thread(s) and ' . $res['posts'] . ' post(s) moved to trash.',
                        'redirect' => '/trashBin.js',
                    ];
                }
                if ($subAction === 'restore') {
                    RoleOps::requireLoggedIn($user);
                    $res = $this->modOps->setTrashState($postings, false, $user);
                    return [
                        'status' => 'ok',
                        'data' => $res,
                        'message' => $res['threads'] . ' thread(s) and ' . $res['posts'] . ' post(s) restored.',
                        'redirect' => '/trashBin.js',
                    ];
                }
                return $this->executeAction('deleteContent', $params, $phpFiles, $user, $cookieCaptchaId, $bypassToken, $isJson);
            }

            case 'deleteFromIp':
            case 'deleteFromIpOnBoard': {
                RoleOps::requireLoggedIn($user);
                $targetIp = trim((string) ($params['ip'] ?? ''));
                $boardUri = ($action === 'deleteFromIpOnBoard' || !empty($params['boardUri']))
                    ? trim((string) ($params['boardUri'] ?? ''))
                    : null;
                $res = $this->modOps->deleteFromIp($targetIp, $boardUri !== '' ? $boardUri : null, $user, !empty($params['deleteMedia']));
                return [
                    'status' => 'ok',
                    'data' => $res,
                    'message' => $res['removedThreads'] . ' thread(s) and ' . $res['removedPosts'] . ' post(s) deleted.',
                    'redirect' => $boardUri ? '/' . $boardUri . '/' : '/globalManagement.js',
                ];
            }

            case 'changeThreadSettings': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $threadId = (int) ($params['threadId'] ?? 0);
                $autoSage = array_key_exists('autoSage', $params) ? !empty($params['autoSage']) : null;
                $this->modOps->changeThreadSettings(
                    $boardUri,
                    $threadId,
                    !empty($params['pin']),
                    !empty($params['lock']),
                    !empty($params['cyclic']),
                    $autoSage,
                    $user
                );
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Thread settings saved.',
                    'redirect' => '/mod.js?boardUri=' . urlencode($boardUri) . '&threadId=' . $threadId,
                ];
            }

            case 'saveEdit': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $tid = $this->modOps->saveEdit(
                    $boardUri,
                    isset($params['threadId']) && $params['threadId'] !== '' ? (int) $params['threadId'] : null,
                    isset($params['postId']) && $params['postId'] !== '' ? (int) $params['postId'] : null,
                    (string) ($params['subject'] ?? ''),
                    (string) ($params['message'] ?? ''),
                    $user
                );
                return [
                    'status' => 'ok',
                    'data' => $tid,
                    'message' => 'Posting edited.',
                    'redirect' => '/' . $boardUri . '/res/' . $tid . '.html',
                ];
            }

            case 'transferThread': {
                RoleOps::requireLoggedIn($user);
                $srcBoard = trim((string) ($params['boardUri'] ?? ''));
                $threadId = (int) ($params['threadId'] ?? 0);
                $dstBoard = trim((string) ($params['boardUriDestination'] ?? ''));
                $newTid = $this->modOps->transferThread($srcBoard, $threadId, $dstBoard, $user);
                return [
                    'status' => 'ok',
                    'data' => $newTid,
                    'message' => "Thread transferred to /{$dstBoard}/res/{$newTid}.html.",
                    'redirect' => '/' . $dstBoard . '/res/' . $newTid . '.html',
                ];
            }

            case 'mergeThread': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $srcTid = (int) ($params['threadSource'] ?? ($params['threadId'] ?? 0));
                $dstTid = (int) ($params['threadDestination'] ?? 0);
                $this->modOps->mergeThread($boardUri, $srcTid, $dstTid, $user);
                return [
                    'status' => 'ok',
                    'data' => $dstTid,
                    'message' => 'Threads merged.',
                    'redirect' => '/' . $boardUri . '/res/' . $dstTid . '.html',
                ];
            }

            // --- Bans, Range/ASN Bans, Hash Bans, Appeals ---
            case 'massBan': {
                RoleOps::requireLoggedIn($user);
                $count = $this->banOps->massBan(
                    (string) ($params['ips'] ?? ''),
                    (string) ($params['duration'] ?? '1d'),
                    (string) ($params['reason'] ?? ''),
                    !empty($params['nonBypassable']),
                    $user
                );
                return [
                    'status' => 'ok',
                    'data' => $count,
                    'message' => $count . ' IP(s) banned.',
                    'redirect' => '/bans.js',
                ];
            }

            case 'appealBan': {
                $this->banOps->appealBan(
                    (int) ($params['banId'] ?? 0),
                    (string) ($params['appeal'] ?? '')
                );
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Appeal submitted.',
                    'redirect' => '/',
                ];
            }

            case 'denyAppeal': {
                RoleOps::requireLoggedIn($user);
                $this->banOps->denyAppeal((int) ($params['banId'] ?? 0), $user, $this->boardOps);
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Appeal denied.',
                    'redirect' => '/appealedBans.js',
                ];
            }

            case 'liftBan': {
                RoleOps::requireLoggedIn($user);
                $this->banOps->liftBan((int) ($params['banId'] ?? 0), $user, $this->boardOps, false);
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Ban lifted.',
                    'redirect' => '/bans.js',
                ];
            }

            case 'placeRangeBan':
            case 'placeAsnBan': {
                RoleOps::requireLoggedIn($user);
                $isAsn = ($action === 'placeAsnBan');
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $rangeVal = (string) ($params['range'] ?? ($params['asn'] ?? ''));
                $id = $this->banOps->placeRangeBan(
                    $rangeVal,
                    $boardUri !== '' ? $boardUri : null,
                    (string) ($params['reason'] ?? ''),
                    $isAsn,
                    !empty($params['nonBypassable']),
                    $user,
                    $this->boardOps
                );
                $targetPage = $isAsn ? '/asnBans.js' : '/rangeBans.js';
                if ($boardUri !== '') {
                    $targetPage .= '?boardUri=' . urlencode($boardUri);
                }
                return [
                    'status' => 'ok',
                    'data' => $id,
                    'message' => ($isAsn ? 'ASN' : 'Range') . ' ban placed.',
                    'redirect' => $targetPage,
                ];
            }

            case 'placeHashBan': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $id = $this->banOps->placeHashBan(
                    (string) ($params['hash'] ?? ($params['sha256'] ?? '')),
                    $boardUri !== '' ? $boardUri : null,
                    (string) ($params['reason'] ?? ''),
                    $user,
                    $this->boardOps
                );
                return [
                    'status' => 'ok',
                    'data' => $id,
                    'message' => 'Hash ban placed.',
                    'redirect' => '/hashBans.js' . ($boardUri !== '' ? '?boardUri=' . urlencode($boardUri) : ''),
                ];
            }

            case 'liftHashBan': {
                RoleOps::requireLoggedIn($user);
                $this->banOps->liftHashBan((int) ($params['hashBanId'] ?? ($params['id'] ?? 0)), $user, $this->boardOps);
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Hash ban lifted.',
                    'redirect' => '/hashBans.js',
                ];
            }

            // --- Reports ---
            case 'closeReports': {
                RoleOps::requireLoggedIn($user);
                $reportIds = [];
                if (isset($params['reports']) && is_array($params['reports'])) {
                    foreach ($params['reports'] as $rid) {
                        $reportIds[] = (int) $rid;
                    }
                } else {
                    foreach ($params as $k => $v) {
                        if (is_string($k) && str_starts_with($k, 'report-')) {
                            $reportIds[] = (int) substr($k, 7);
                        }
                    }
                }
                $closed = $this->reportOps->closeReports(
                    $reportIds,
                    !empty($params['deleteContent']) || !empty($params['delete']),
                    !empty($params['ban']),
                    (string) ($params['reason'] ?? ''),
                    (string) ($params['duration'] ?? '1d'),
                    $user
                );
                return [
                    'status' => 'ok',
                    'data' => $closed,
                    'message' => $closed . ' report(s) closed.',
                    'redirect' => '/globalManagement.js',
                ];
            }

            // --- Global Management, Settings & Accounts ---
            case 'setSpecialBoardSettings': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $this->globalOps->setSpecialBoardSettings(
                    $boardUri,
                    !empty($params['sfw']),
                    !empty($params['locked']),
                    $user
                );
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Special board settings updated.',
                    'redirect' => '/boardModeration.js?boardUri=' . urlencode($boardUri),
                ];
            }

            case 'setGlobalRole': {
                RoleOps::requireLoggedIn($user);
                $this->globalOps->setGlobalRole(
                    (string) ($params['login'] ?? ''),
                    (int) ($params['role'] ?? RoleOps::ROLE_USER),
                    $user
                );
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Global role updated.',
                    'redirect' => '/globalManagement.js',
                ];
            }

            case 'addAccount': {
                RoleOps::requireLoggedIn($user);
                $this->globalOps->addAccount(
                    (string) ($params['login'] ?? ''),
                    (string) ($params['password'] ?? ''),
                    isset($params['email']) ? (string) $params['email'] : null,
                    (int) ($params['role'] ?? RoleOps::ROLE_USER),
                    $user,
                    $ip
                );
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Account created.',
                    'redirect' => '/accounts.js',
                ];
            }

            case 'deleteAccount': {
                RoleOps::requireLoggedIn($user);
                $this->globalOps->deleteAccount((string) ($params['account'] ?? ($params['login'] ?? '')), $user);
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Account deleted.',
                    'redirect' => '/accounts.js',
                ];
            }

            case 'saveGlobalSettings': {
                RoleOps::requireLoggedIn($user);
                $this->globalOps->saveGlobalSettings($params, $user);
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Global settings saved.',
                    'redirect' => '/globalSettings.js',
                ];
            }

            // --- Board Customization: Filters, Rules, Banners, Flags, CSS/Spoiler ---
            case 'createFilter': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $id = $this->boardCustomOps->createFilter(
                    $boardUri !== '' ? $boardUri : null,
                    (string) ($params['originalTerm'] ?? ''),
                    (string) ($params['replacementTerm'] ?? ''),
                    !empty($params['caseInsensitive']),
                    $user
                );
                return [
                    'status' => 'ok',
                    'data' => $id,
                    'message' => 'Filter created.',
                    'redirect' => '/filterManagement.js' . ($boardUri !== '' ? '?boardUri=' . urlencode($boardUri) : ''),
                ];
            }

            case 'deleteFilter': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $this->boardCustomOps->deleteFilter(
                    $boardUri !== '' ? $boardUri : null,
                    (string) ($params['filterIdentifier'] ?? ''),
                    $user
                );
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Filter deleted.',
                    'redirect' => '/filterManagement.js' . ($boardUri !== '' ? '?boardUri=' . urlencode($boardUri) : ''),
                ];
            }

            case 'createRule': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $id = $this->boardCustomOps->createRule($boardUri, (string) ($params['rule'] ?? ''), $user);
                return [
                    'status' => 'ok',
                    'data' => $id,
                    'message' => 'Rule added.',
                    'redirect' => '/ruleManagement.js?boardUri=' . urlencode($boardUri),
                ];
            }

            case 'ruleAction': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $this->boardCustomOps->ruleAction(
                    $boardUri,
                    (int) ($params['ruleIndex'] ?? 0),
                    (string) ($params['action'] ?? 'delete'),
                    $user
                );
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Rule updated.',
                    'redirect' => '/ruleManagement.js?boardUri=' . urlencode($boardUri),
                ];
            }

            case 'createBanner':
            case 'createBanners': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $apiFiles = is_array($params['files'] ?? null) ? $params['files'] : [];
                $ids = $this->boardCustomOps->createBanners($boardUri !== '' ? $boardUri : null, $phpFiles, $apiFiles, $user);
                return [
                    'status' => 'ok',
                    'data' => $ids,
                    'message' => count($ids) . ' banner(s) uploaded.',
                    'redirect' => '/bannerManagement.js' . ($boardUri !== '' ? '?boardUri=' . urlencode($boardUri) : ''),
                ];
            }

            case 'deleteBanner': {
                RoleOps::requireLoggedIn($user);
                $this->boardCustomOps->deleteBanner((int) ($params['bannerId'] ?? 0), $user);
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Banner deleted.',
                    'redirect' => '/bannerManagement.js',
                ];
            }

            case 'createFlag': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $apiFiles = is_array($params['files'] ?? null) ? $params['files'] : [];
                $id = $this->boardCustomOps->createFlag($boardUri, (string) ($params['flagName'] ?? ''), $phpFiles, $apiFiles, $user);
                return [
                    'status' => 'ok',
                    'data' => $id,
                    'message' => 'Flag created.',
                    'redirect' => '/flags.js?boardUri=' . urlencode($boardUri),
                ];
            }

            case 'deleteFlag': {
                RoleOps::requireLoggedIn($user);
                $this->boardCustomOps->deleteFlag((int) ($params['flagId'] ?? 0), $user);
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Flag deleted.',
                    'redirect' => '/account.js',
                ];
            }

            case 'setCustomCss': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $apiFiles = is_array($params['files'] ?? null) ? $params['files'] : [];
                $this->boardCustomOps->setCustomCss($boardUri, $phpFiles, $apiFiles, $user);
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Custom CSS updated.',
                    'redirect' => '/boardManagement.js?boardUri=' . urlencode($boardUri),
                ];
            }

            case 'setCustomSpoiler': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $apiFiles = is_array($params['files'] ?? null) ? $params['files'] : [];
                $this->boardCustomOps->setCustomSpoiler($boardUri, $phpFiles, $apiFiles, $user);
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Custom spoiler updated.',
                    'redirect' => '/boardManagement.js?boardUri=' . urlencode($boardUri),
                ];
            }

            // --- Block Bypass ---
            case 'renewBypass': {
                $settings = $this->globalOps->getGlobalSettings();
                $issued = $this->bypassOps->renewBypass(
                    $cookieCaptchaId,
                    (string) ($params['captcha'] ?? ''),
                    (int) ($settings['bypassMaxPosts'] ?? 20),
                    (int) ($settings['bypassDurationHours'] ?? 24)
                );
                setcookie('bypass', $issued['token'], [
                    'expires' => $issued['expiresTs'],
                    'path' => '/',
                    'samesite' => 'Lax',
                ]);
                return [
                    'status' => 'ok',
                    'data' => $issued['token'],
                    'message' => 'Block bypass renewed.',
                    'redirect' => '/blockBypass.js',
                ];
            }

            case 'validateBypass': {
                $token = (string) ($params['bypass'] ?? $bypassToken);
                $status = $this->bypassOps->validateBypass($token);
                return [
                    'status' => 'ok',
                    'data' => $status,
                    'message' => $status['valid'] ? 'Bypass is valid.' : 'Bypass is invalid or expired.',
                    'redirect' => '/blockBypass.js',
                ];
            }

            // --- Phase 1 Account & Board Actions ---
            case 'registerAccount': {
                $gSettings = $this->globalOps->getGlobalSettings();
                if (!empty($gSettings['disableAccountCreation'])) {
                    throw new \RuntimeException('Account registration is disabled.');
                }
                if ((int) ($this->config['default_captcha_mode'] ?? 0) > 0) {
                    if (!$this->captchaOps->verify($cookieCaptchaId, (string) ($params['captcha'] ?? ''))) {
                        throw new \RuntimeException('Invalid or expired captcha.');
                    }
                }
                $session = $this->accountOps->register(
                    (string) ($params['login'] ?? ''),
                    (string) ($params['password'] ?? ''),
                    isset($params['email']) ? (string) $params['email'] : null,
                    $ip
                );
                $this->setAuthCookies($session['login'], $session['hash'], $session['expiresTs']);
                return [
                    'status' => 'ok',
                    'data' => null,
                    'auth' => [
                        'authStatus' => 'expired',
                        'newHash' => $session['hash'],
                        'expiration' => $session['expiresAtUtc'],
                    ],
                    'message' => 'Account registered.',
                    'redirect' => '/account.js',
                    'directRedirect' => true,
                ];
            }

            case 'login': {
                $session = $this->accountOps->login(
                    (string) ($params['login'] ?? ''),
                    (string) ($params['password'] ?? ''),
                    !empty($params['remember']),
                    $ip
                );
                $this->setAuthCookies($session['login'], $session['hash'], $session['expiresTs']);
                return [
                    'status' => 'ok',
                    'data' => null,
                    'auth' => [
                        'authStatus' => 'expired',
                        'newHash' => $session['hash'],
                        'expiration' => $session['expiresAtUtc'],
                    ],
                    'message' => 'Login successful.',
                    'redirect' => '/account.js',
                    'directRedirect' => true,
                ];
            }

            case 'logout': {
                $this->accountOps->logout((string) ($_COOKIE['hash'] ?? ''));
                $this->clearAuthCookies();
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Logged out.',
                    'redirect' => '/login.html',
                    'directRedirect' => true,
                ];
            }

            case 'changeAccountSettings': {
                RoleOps::requireLoggedIn($user);
                $settings = [];
                if (isset($params['settings']) && is_array($params['settings'])) {
                    $settings = $params['settings'];
                } else {
                    if (!empty($params['alwaysSignRole'])) {
                        $settings[] = 'alwaysSignRole';
                    }
                    if (!empty($params['reportNotify'])) {
                        $settings[] = 'reportNotify';
                    }
                }
                $this->accountOps->changeSettings(
                    (string) $user['login'],
                    isset($params['email']) ? (string) $params['email'] : null,
                    $settings
                );
                return ['status' => 'ok', 'data' => null, 'message' => 'Settings saved.', 'redirect' => '/account.js'];
            }

            case 'changeAccountPassword': {
                RoleOps::requireLoggedIn($user);
                $this->accountOps->changePassword(
                    (string) $user['login'],
                    (string) ($params['password'] ?? ''),
                    (string) ($params['newPassword'] ?? ''),
                    (string) ($params['confirmation'] ?? '')
                );
                return ['status' => 'ok', 'data' => null, 'message' => 'Password changed.', 'redirect' => '/account.js'];
            }

            case 'createBoard': {
                RoleOps::requireLoggedIn($user);
                if (empty($this->config['allow_board_creation']) && !RoleOps::isAdmin($user)) {
                    throw new \RuntimeException('Board creation is disabled.');
                }
                if ((int) ($this->config['default_captcha_mode'] ?? 0) > 0) {
                    if (!$this->captchaOps->verify($cookieCaptchaId, (string) ($params['captcha'] ?? ''))) {
                        throw new \RuntimeException('Invalid or expired captcha.');
                    }
                }
                $board = $this->boardOps->createBoard(
                    (string) ($params['boardUri'] ?? ''),
                    (string) ($params['boardName'] ?? ''),
                    (string) ($params['boardDescription'] ?? ''),
                    (string) $user['login']
                );
                return [
                    'status' => 'ok',
                    'data' => $board['board_uri'],
                    'message' => 'Board /' . $board['board_uri'] . '/ created.',
                    'redirect' => '/' . $board['board_uri'] . '/',
                ];
            }

            case 'setBoardSettings':
            case 'saveBoardSettings': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $this->boardOps->saveSettings($boardUri, $params, $user);
                $this->logOps->record((string) $user['login'], false, $boardUri, 'boardSettings', "User {$user['login']} updated /{$boardUri}/ settings.");
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Board settings saved.',
                    'redirect' => '/boardManagement.js?boardUri=' . urlencode($boardUri),
                ];
            }

            case 'setVolunteer': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $add = filter_var($params['add'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $targetLogin = (string) ($params['login'] ?? '');
                $this->boardOps->setVolunteer($boardUri, $targetLogin, $add, $user);
                $this->logOps->record((string) $user['login'], false, $boardUri, 'volunteer', sprintf('User %s %s volunteer %s on /%s/.', $user['login'], $add ? 'added' : 'removed', $targetLogin, $boardUri));
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => $add ? 'Volunteer added.' : 'Volunteer removed.',
                    'redirect' => '/boardManagement.js?boardUri=' . urlencode($boardUri),
                ];
            }

            case 'transferBoardOwnership': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $targetLogin = (string) ($params['login'] ?? '');
                $this->boardOps->transferOwnership($boardUri, $targetLogin, $user);
                $this->logOps->record((string) $user['login'], RoleOps::isGlobalStaff($user), $boardUri, 'boardTransfer', "User {$user['login']} transferred /{$boardUri}/ ownership to {$targetLogin}.");
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Board ownership transferred.',
                    'redirect' => '/' . $boardUri . '/',
                ];
            }

            case 'deleteBoard': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $confirmed = !empty($params['confirmDeletion']);
                $this->boardOps->deleteBoard($boardUri, $confirmed, $user);
                $this->logOps->record((string) $user['login'], true, $boardUri, 'boardDeletion', "User {$user['login']} deleted board /{$boardUri}/.");
                return [
                    'status' => 'ok',
                    'data' => null,
                    'message' => 'Board deleted.',
                    'redirect' => '/',
                ];
            }

            case 'archiveThread': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $threadId = (int) ($params['threadId'] ?? 0);
                if ($this->archiveOps !== null) {
                    $this->archiveOps->archiveThread($boardUri, $threadId, $user);
                } else {
                    $board = $this->boardOps->getBoard($boardUri);
                    if ($board === null) {
                        throw new \RuntimeException('Board not found.');
                    }
                    RoleOps::requireBoardMod($board, $user);
                    $this->db->execute(
                        'UPDATE threads SET archived = 1, locked = 1 WHERE board_uri = ? AND thread_id = ?',
                        [$boardUri, $threadId]
                    );
                }
                return ['status' => 'ok', 'data' => null, 'message' => 'Thread archived.', 'redirect' => '/' . $boardUri . '/res/' . $threadId . '.html'];
            }

            case 'resetBoardLock': {
                RoleOps::requireLoggedIn($user);
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $board = $this->boardOps->getBoard($boardUri);
                if ($board === null) {
                    throw new \RuntimeException('Board not found.');
                }
                RoleOps::requireBoardOwnerOrAdmin($board, $user);
                $this->db->execute('UPDATE boards SET locked = 0 WHERE board_uri = ?', [$boardUri]);
                return ['status' => 'ok', 'data' => null, 'message' => 'Board lock reset.', 'redirect' => '/boardManagement.js?boardUri=' . urlencode($boardUri)];
            }

            case 'purgeBypasses': {
                RoleOps::requireGlobalRole($user, RoleOps::ROLE_ADMIN);
                $this->db->execute('DELETE FROM bypasses');
                return ['status' => 'ok', 'data' => null, 'message' => 'All bypasses purged.', 'redirect' => '/globalManagement.js'];
            }

            case 'deleteMedia': {
                RoleOps::requireGlobalRole($user, RoleOps::ROLE_GLOBAL_VOLUNTEER);
                if ($this->mediaAdminOps === null) {
                    throw new \RuntimeException('Media management not configured.');
                }
                $identifiers = [];
                if (is_array($params['identifiers'] ?? null)) {
                    $identifiers = $params['identifiers'];
                } elseif (is_string($params['identifier'] ?? null) && $params['identifier'] !== '') {
                    $identifiers = [$params['identifier']];
                } else {
                    foreach ($params as $k => $v) {
                        if (is_string($k) && preg_match('/^[a-f0-9]{64}$/i', $k)) {
                            $identifiers[] = $k;
                        }
                    }
                }
                $deleted = $this->mediaAdminOps->deleteMedia($identifiers, $user);
                return ['status' => 'ok', 'data' => $deleted, 'message' => "Deleted {$deleted} media file(s).", 'redirect' => '/mediaManagement.js'];
            }

            case 'removeFiles': {
                $postings = $this->parsePostingSelections($params);
                $password = (string) ($params['password'] ?? '');
                $res = $this->postingOps->deleteContent($postings, true, false, $password, $user);
                return ['status' => 'ok', 'data' => $res, 'message' => 'Files removed.', 'redirect' => '/'];
            }

            case 'unlinkSingle': {
                RoleOps::requireLoggedIn($user);
                if ($this->mediaAdminOps === null) {
                    throw new \RuntimeException('Media management not configured.');
                }
                $boardUri = trim((string) ($params['boardUri'] ?? ''));
                $postId = (int) ($params['postId'] ?? ($params['threadId'] ?? 0));
                $board = $this->boardOps->getBoard($boardUri);
                if ($board === null) {
                    throw new \RuntimeException('Board not found.');
                }
                RoleOps::requireBoardMod($board, $user);
                $index = isset($params['index']) && $params['index'] !== '' ? (int) $params['index'] : null;
                $sha256 = isset($params['identifier']) ? trim((string) $params['identifier']) : null;
                $ok = $this->mediaAdminOps->unlinkSingle($boardUri, $postId, $index, $sha256 ?: null, $user);
                return ['status' => 'ok', 'data' => $ok, 'message' => $ok ? 'File unlinked.' : 'File not found.', 'redirect' => '/' . $boardUri . '/'];
            }

            case 'createMimeThumb': {
                RoleOps::requireGlobalRole($user, RoleOps::ROLE_ADMIN);
                if ($this->mediaAdminOps === null) {
                    throw new \RuntimeException('Media management not configured.');
                }
                $mime = trim((string) ($params['mime'] ?? ''));
                $apiFiles = is_array($params['files'] ?? null) ? $params['files'] : [];
                $id = $this->mediaAdminOps->createMimeThumb($mime, $phpFiles, $apiFiles, $user);
                return ['status' => 'ok', 'data' => $id, 'message' => 'Custom MIME thumbnail saved.', 'redirect' => '/customThumbs.js'];
            }

            case 'deleteMimeThumb': {
                RoleOps::requireGlobalRole($user, RoleOps::ROLE_ADMIN);
                if ($this->mediaAdminOps === null) {
                    throw new \RuntimeException('Media management not configured.');
                }
                $thumbId = (int) ($params['thumbId'] ?? ($params['id'] ?? 0));
                $this->mediaAdminOps->deleteMimeThumb($thumbId, $user);
                return ['status' => 'ok', 'data' => null, 'message' => 'Custom MIME thumbnail deleted.', 'redirect' => '/customThumbs.js'];
            }

            case 'requestAccountRecovery': {
                if ($this->accountLifecycleOps === null) {
                    throw new \RuntimeException('Account recovery not configured.');
                }
                $login = trim((string) ($params['login'] ?? ''));
                $captcha = isset($params['captcha']) ? (string) $params['captcha'] : null;
                $this->accountLifecycleOps->requestAccountRecovery($login, $cookieCaptchaId ?: null, $captcha);
                return ['status' => 'ok', 'data' => null, 'message' => 'If an account with a confirmed email matches, recovery instructions have been sent.', 'redirect' => '/login.html'];
            }

            case 'recoverAccount': {
                if ($this->accountLifecycleOps === null) {
                    throw new \RuntimeException('Account recovery not configured.');
                }
                $login = trim((string) ($params['login'] ?? ''));
                $hash = trim((string) ($params['hash'] ?? ''));
                $this->accountLifecycleOps->recoverAccount($login, $hash);
                return ['status' => 'ok', 'data' => null, 'message' => 'Password has been reset and emailed to you.', 'redirect' => '/login.html'];
            }

            case 'requestEmailConfirmation': {
                RoleOps::requireLoggedIn($user);
                if ($this->accountLifecycleOps === null) {
                    throw new \RuntimeException('Email confirmation not configured.');
                }
                $this->accountLifecycleOps->requestEmailConfirmation($user);
                return ['status' => 'ok', 'data' => null, 'message' => 'Confirmation email sent.', 'redirect' => '/account.js'];
            }

            case 'confirmEmail': {
                if ($this->accountLifecycleOps === null) {
                    throw new \RuntimeException('Email confirmation not configured.');
                }
                $login = trim((string) ($params['login'] ?? ''));
                $hash = trim((string) ($params['hash'] ?? ''));
                $this->accountLifecycleOps->confirmEmail($login, $hash);
                return ['status' => 'ok', 'data' => null, 'message' => 'Email address confirmed.', 'redirect' => '/account.js'];
            }

            case 'addLanguage': {
                RoleOps::requireGlobalRole($user, RoleOps::ROLE_ADMIN);
                if ($this->languageOps === null) {
                    throw new \RuntimeException('Language management not configured.');
                }
                $id = $this->languageOps->addLanguage(
                    (string) ($params['headerValues'] ?? ''),
                    (string) ($params['frontEnd'] ?? ''),
                    (string) ($params['languagePack'] ?? ''),
                    $user
                );
                return ['status' => 'ok', 'data' => $id, 'message' => 'Language added.', 'redirect' => '/languages.js'];
            }

            case 'deleteLanguage': {
                RoleOps::requireGlobalRole($user, RoleOps::ROLE_ADMIN);
                if ($this->languageOps === null) {
                    throw new \RuntimeException('Language management not configured.');
                }
                $id = (int) ($params['languageId'] ?? ($params['id'] ?? 0));
                $this->languageOps->deleteLanguage($id, $user);
                return ['status' => 'ok', 'data' => null, 'message' => 'Language deleted.', 'redirect' => '/languages.js'];
            }

            case 'setCustomJs':
            case 'disableNewBypasses': {
                return ['status' => 'ok', 'data' => null, 'message' => 'Operation completed.', 'redirect' => '/account.js'];
            }

            default:
                throw new \RuntimeException('Unknown action: ' . $action);
        }
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * @return array<string, mixed>|null
     */
    private function requireLoginOrRedirect(): ?array
    {
        $user = $this->currentUser();
        if ($user === null) {
            if (!empty($_GET['json'])) {
                $this->sendJson(['status' => 'denied', 'data' => null], 200);
            } else {
                $this->redirect('/login.html');
            }
            return null;
        }
        return $user;
    }

    /**
     * @param array<string, mixed> $user
     */
    private function authorizeBoardOrGlobal(?string $boardUri, array $user, int $globalMaxRole): bool
    {
        if ($boardUri === null || $boardUri === '') {
            if (RoleOps::globalRole($user) > $globalMaxRole) {
                $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
                return false;
            }
            return true;
        }
        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return false;
        }
        if (!RoleOps::canModerateBoard($board, $user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return false;
        }
        return true;
    }

    /**
     * @param array<string, mixed> $user
     */
    private function authorizeCustomize(?string $boardUri, array $user): bool
    {
        if ($boardUri === null || $boardUri === '') {
            if (!RoleOps::isAdmin($user)) {
                $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
                return false;
            }
            return true;
        }
        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return false;
        }
        if (!RoleOps::canOwnOrAdminBoard($board, $user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return false;
        }
        return true;
    }

    /**
     * Parses HTML checkbox names like "b-12" or "b-12-15" from multipart form submissions.
     *
     * @param array<string, mixed> $params
     * @return list<array{board: string, thread: string, post?: string}>
     */
    private function extractFormPostings(array $params): array
    {
        $postings = [];
        foreach ($params as $key => $val) {
            if (!is_string($key)) {
                continue;
            }
            if (preg_match('/^([A-Za-z0-9]+)-(\d+)(?:-(\d+))?$/', $key, $m)) {
                $entry = ['board' => $m[1], 'thread' => $m[2]];
                if (!empty($m[3])) {
                    $entry['post'] = $m[3];
                }
                $postings[] = $entry;
            }
        }
        return $postings;
    }

    private function handleCaptcha(): void
    {
        $requestedId = isset($_GET['captchaId']) ? trim((string) $_GET['captchaId']) : '';
        if ($requestedId !== '') {
            $png = $this->captchaOps->renderExisting($requestedId);
            if ($png === null) {
                http_response_code(404);
                return;
            }
            header('Content-Type: image/png');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            echo $png;
            return;
        }
        $cap = $this->captchaOps->generate();
        $ttl = (int) ($this->config['captcha_expiration'] ?? 300);
        setcookie('captchaid', $cap['captchaId'], ['expires' => time() + $ttl, 'path' => '/', 'samesite' => 'Lax']);
        setcookie('captchaexpiration', $cap['expiresAtUtc'], ['expires' => time() + $ttl, 'path' => '/', 'samesite' => 'Lax']);
        header('Content-Type: image/png');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo $cap['png'];
    }

    private function serveStatic(string $relativePath): void
    {
        $clean = ltrim($relativePath, '/');
        if ($clean === '' || str_contains($clean, '..')) {
            http_response_code(404);
            return;
        }

        $staticRoot = realpath($this->config['frontend_dir'] . '/static');
        if ($staticRoot === false) {
            http_response_code(404);
            return;
        }

        if ($clean === 'js/settings.js' && !is_file($staticRoot . '/js/settings.js')) {
            $example = $this->config['frontend_dir'] . '/settings.js.example';
            if (is_file($example)) {
                $this->serveFile($example, 'application/javascript; charset=UTF-8');
                return;
            }
        }

        $target = realpath($staticRoot . '/' . $clean);
        if ($target === false || !str_starts_with($target, $staticRoot) || !is_file($target)) {
            http_response_code(404);
            return;
        }

        $this->serveFile($target);
    }

    private function serveStorageSubdir(string $subdir, string $relativePath): void
    {
        $clean = basename($relativePath);
        if ($clean === '' || str_contains($relativePath, '..')) {
            http_response_code(404);
            return;
        }

        $dir = rtrim((string) $this->config['storage_dir'], '/') . '/' . $subdir;
        $root = realpath($dir);
        if ($root === false) {
            http_response_code(404);
            return;
        }

        $target = realpath($root . '/' . $clean);
        if ($target === false || !str_starts_with($target, $root) || !is_file($target)) {
            http_response_code(404);
            return;
        }

        $this->serveFile($target);
    }

    private function serveBanner(?string $boardUri): void
    {
        $custom = $this->boardCustomOps->getRandomBanner($boardUri);
        if ($custom !== null) {
            header('Cache-Control: no-store'); // random banner: never cache, so it rotates
            header('Content-Type: ' . $custom['mime']);
            readfile($custom['path']);
            return;
        }
        $this->serveFile($this->dom->getTemplatePath('defaultBanner'), 'image/png');
    }

    private function serveFile(string $path, ?string $mimeOverride = null): void
    {
        if (!is_file($path)) {
            http_response_code(404);
            return;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = $mimeOverride ?? (self::STATIC_MIMES[$ext] ?? 'application/octet-stream');
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: public, max-age=3600');
        readfile($path);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function currentUser(): ?array
    {
        return $this->accountOps->authenticate(
            isset($_COOKIE['login']) ? (string) $_COOKIE['login'] : null,
            isset($_COOKIE['hash']) ? (string) $_COOKIE['hash'] : null
        );
    }

    private function setAuthCookies(string $login, string $hash, int $expiresTs): void
    {
        $loginExp = time() + (365 * 86400);
        setcookie('login', $login, ['expires' => $loginExp, 'path' => '/', 'samesite' => 'Lax']);
        setcookie('hash', $hash, ['expires' => $expiresTs, 'path' => '/', 'samesite' => 'Lax']);
    }

    private function clearAuthCookies(): void
    {
        setcookie('login', '', ['expires' => time() - 3600, 'path' => '/', 'samesite' => 'Lax']);
        setcookie('hash', '', ['expires' => time() - 3600, 'path' => '/', 'samesite' => 'Lax']);
    }

    private function clientIp(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    }

    private function shouldBlockForMaintenance(string $path): bool
    {
        $settings = $this->globalOps->getGlobalSettings();
        if (empty($settings['maintenance'])) {
            return false;
        }
        $allowed = [
            '/login.html',
            '/login.js',
            '/.api/login',
            '/logout.js',
            '/.api/logout',
            '/captcha.js',
            '/noCookieCaptcha.js',
            '/solveCaptcha.js',
        ];
        if (in_array($path, $allowed, true)) {
            return false;
        }
        $user = $this->currentUser();
        return $user === null || !RoleOps::isAdmin($user);
    }

    private function tryServeOverboard(string $path): bool
    {
        if ($this->overboardOps === null || $this->phase3Renderer === null) {
            return false;
        }
        $settings = $this->globalOps->getGlobalSettings();
        $overUri = trim((string) ($settings['overboard'] ?? ($this->config['overboard_uri'] ?? 'overboard')), '/');
        $sfwUri = trim((string) ($settings['sfwOverboard'] ?? ($this->config['sfw_overboard_uri'] ?? 'sfw')), '/');

        $targets = [];
        if ($overUri !== '') {
            $targets[$overUri] = false;
        }
        if ($sfwUri !== '' && $sfwUri !== $overUri) {
            $targets[$sfwUri] = true;
        }

        foreach ($targets as $uri => $sfwOnly) {
            $quoted = preg_quote($uri, '#');
            if (preg_match('#^/' . $quoted . '/?$#', $path)) {
                if (!str_ends_with($path, '/')) {
                    $this->redirect('/' . $uri . '/');
                    return true;
                }
                $threads = $this->overboardOps->getThreads($sfwOnly);
                $this->sendHtml($this->phase3Renderer->renderOverboardPage($threads, $uri, $sfwOnly), 200, 'overboard');
                return true;
            }
            if (preg_match('#^/' . $quoted . '/(?:index|1)\.html$#', $path)) {
                $threads = $this->overboardOps->getThreads($sfwOnly);
                $this->sendHtml($this->phase3Renderer->renderOverboardPage($threads, $uri, $sfwOnly), 200, 'overboard');
                return true;
            }
            if (preg_match('#^/' . $quoted . '/1\.json$#', $path)) {
                $this->sendJson($this->overboardOps->buildOverboardJson($sfwOnly));
                return true;
            }
            if (preg_match('#^/' . $quoted . '/catalog\.html$#', $path)) {
                $threads = $this->overboardOps->getThreads($sfwOnly, 60);
                $this->sendHtml($this->phase3Renderer->renderOverboardCatalogPage($threads, $uri, $sfwOnly), 200, 'overboardCatalog');
                return true;
            }
            if (preg_match('#^/' . $quoted . '/catalog\.json$#', $path)) {
                $this->sendJson($this->overboardOps->buildCatalogJson($sfwOnly, 60));
                return true;
            }
        }

        return false;
    }

    private function handleArchivesPage(): void
    {
        if ($this->archiveOps === null || $this->phase3Renderer === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        $res = $this->archiveOps->listArchives($_GET);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $res]);
            return;
        }
        $this->sendHtml($this->phase3Renderer->renderArchivesPage($res, $_GET), 200, 'archives');
    }

    private function handleMediaManagementPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        if (!RoleOps::isGlobalStaff($user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return;
        }
        if ($this->mediaAdminOps === null || $this->phase3Renderer === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        $res = $this->mediaAdminOps->listMedia($_GET);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $res]);
            return;
        }
        $this->sendHtml($this->phase3Renderer->renderMediaManagementPage($res, $_GET), 200, 'mediaManagement');
    }

    private function handleMediaDetailsPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        if (!RoleOps::isGlobalStaff($user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return;
        }
        if ($this->mediaAdminOps === null || $this->phase3Renderer === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        $id = trim((string) ($_GET['identifier'] ?? ''));
        $details = $this->mediaAdminOps->getMediaDetails($id);
        if ($details === null) {
            if (!empty($_GET['json'])) {
                $this->sendJson(['status' => 'error', 'data' => 'Media file not found.'], 404);
            } else {
                $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            }
            return;
        }
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $details]);
            return;
        }
        $this->sendHtml($this->phase3Renderer->renderMediaDetailsPage($details), 200, 'mediaDetails');
    }

    private function handleCustomThumbsPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        if (!RoleOps::isAdmin($user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return;
        }
        if ($this->mediaAdminOps === null || $this->phase3Renderer === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        $thumbs = $this->mediaAdminOps->listMimeThumbs();
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $thumbs]);
            return;
        }
        $this->sendHtml($this->phase3Renderer->renderCustomThumbsPage($thumbs), 200, 'customThumbs');
    }

    private function handleOffenseRecordPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        $boardUri = trim((string) ($_GET['boardUri'] ?? ''));
        if ($boardUri !== '') {
            $board = $this->boardOps->getBoard($boardUri);
            if ($board === null || !RoleOps::canModerateBoard($board, $user)) {
                $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
                return;
            }
        } elseif (!RoleOps::isGlobalStaff($user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return;
        }
        if ($this->offenseOps === null || $this->phase3Renderer === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        $ip = isset($_GET['ip']) ? trim((string) $_GET['ip']) : null;
        $postId = isset($_GET['postId']) && $_GET['postId'] !== '' ? (int) $_GET['postId'] : null;
        $threadId = isset($_GET['threadId']) && $_GET['threadId'] !== '' ? (int) $_GET['threadId'] : null;

        $offenses = $this->offenseOps->getOffenses($ip ?: null, $boardUri ?: null, $postId, $threadId);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $offenses]);
            return;
        }
        $label = $ip ?: ($boardUri !== '' ? "/{$boardUri}/ #" . ($postId ?? $threadId ?? 0) : 'Unknown');
        $this->sendHtml($this->phase3Renderer->renderOffenseRecordPage($offenses, $label), 200, 'offenseRecord');
    }

    private function handleGraphsIndexPage(): void
    {
        if ($this->graphOps === null || $this->phase3Renderer === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        $year = isset($_GET['year']) && trim((string) $_GET['year']) !== '' ? trim((string) $_GET['year']) : null;
        $dates = $this->graphOps->listGraphDates($year);
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $dates]);
            return;
        }
        $this->sendHtml($this->phase3Renderer->renderGraphsIndexPage($dates, $year), 200, 'graphsIndex');
    }

    private function serveGraphPng(string $dateYmd): void
    {
        if ($this->graphOps === null) {
            http_response_code(404);
            return;
        }
        $png = $this->graphOps->renderDailyGraphPng($dateYmd);
        if ($png === '') {
            http_response_code(500);
            return;
        }
        header('Content-Type: image/png');
        header('Content-Length: ' . (string) strlen($png));
        header('Cache-Control: public, max-age=300');
        echo $png;
    }

    private function handleNoCookieCaptchaPage(): void
    {
        if ($this->phase3Renderer === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        $captcha = $this->captchaOps->generate();
        $solvedId = isset($_GET['solvedCaptcha']) ? trim((string) $_GET['solvedCaptcha']) : null;
        $this->sendHtml($this->phase3Renderer->renderNoCookieCaptchaPage($captcha, $solvedId ?: null), 200, 'noCookieCaptcha');
    }

    private function handleNoCookieCaptchaSolve(): void
    {
        $cid = trim((string) ($_POST['captchaId'] ?? ''));
        $ans = (string) ($_POST['answer'] ?? '');
        if (!$this->captchaOps->solve($cid, $ans)) {
            $this->sendHtml($this->renderer->renderErrorPage(400, 'Incorrect or expired captcha.'), 400);
            return;
        }
        $nextCaptcha = $this->captchaOps->generate();
        $this->sendHtml($this->phase3Renderer->renderNoCookieCaptchaPage($nextCaptcha, $cid), 200, 'noCookieCaptcha');
    }

    private function handleLanguagesPage(): void
    {
        $user = $this->requireLoginOrRedirect();
        if ($user === null) {
            return;
        }
        if (!RoleOps::isAdmin($user)) {
            $this->sendHtml($this->renderer->renderErrorPage(403, 'denied'), 403);
            return;
        }
        if ($this->languageOps === null || $this->phase3Renderer === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        $langs = $this->languageOps->listLanguages();
        if (!empty($_GET['json'])) {
            $this->sendJson(['status' => 'ok', 'data' => $langs]);
            return;
        }
        $this->sendHtml($this->phase3Renderer->renderLanguagesPage($langs), 200, 'languages');
    }

    private function handleRecoverAccountRoute(string $method): void
    {
        if ($method === 'POST') {
            $this->handleFormAction('recoverAccount');
            return;
        }
        if ($this->accountLifecycleOps === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        try {
            $login = trim((string) ($_GET['login'] ?? ''));
            $hash = trim((string) ($_GET['hash'] ?? ''));
            $this->accountLifecycleOps->recoverAccount($login, $hash);
            if (!empty($_GET['json'])) {
                $this->sendJson(['status' => 'ok', 'data' => null]);
                return;
            }
            $this->sendHtml($this->renderer->renderMessagePage('Your password has been reset and emailed to you.', '/login.html'));
        } catch (\Throwable $e) {
            if (!empty($_GET['json'])) {
                $this->sendJson(['status' => 'error', 'data' => $e->getMessage()], 200);
                return;
            }
            $this->sendHtml($this->renderer->renderErrorPage(400, $e->getMessage()), 400);
        }
    }

    private function handleConfirmEmailRoute(string $method): void
    {
        if ($method === 'POST') {
            $this->handleFormAction('confirmEmail');
            return;
        }
        if ($this->accountLifecycleOps === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        try {
            $login = trim((string) ($_GET['login'] ?? ''));
            $hash = trim((string) ($_GET['hash'] ?? ''));
            $this->accountLifecycleOps->confirmEmail($login, $hash);
            if (!empty($_GET['json'])) {
                $this->sendJson(['status' => 'ok', 'data' => null]);
                return;
            }
            $this->sendHtml($this->renderer->renderMessagePage('Your email address has been confirmed.', '/account.js'));
        } catch (\Throwable $e) {
            if (!empty($_GET['json'])) {
                $this->sendJson(['status' => 'error', 'data' => $e->getMessage()], 200);
                return;
            }
            $this->sendHtml($this->renderer->renderErrorPage(400, $e->getMessage()), 400);
        }
    }

    private function handleAddonRoute(string $method): void
    {
        if ($this->addonOps === null) {
            $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            return;
        }
        $addon = trim((string) ($_GET['addon'] ?? ($_POST['addon'] ?? '')));
        $action = trim((string) ($_GET['action'] ?? ($_POST['action'] ?? 'index')));
        $routeKey = $addon !== '' ? ($addon . '/' . $action) : $action;

        $res = $this->addonOps->dispatchRoute($routeKey, [
            'method' => $method,
            'get' => $_GET,
            'post' => $_POST,
            'user' => $this->currentUser(),
            'ip' => $this->clientIp(),
        ]);

        if ($res === null) {
            if (!empty($_GET['json'])) {
                $this->sendJson(['status' => 'error', 'data' => 'Addon route not found.'], 404);
            } else {
                $this->sendHtml($this->renderer->renderNotFoundPage(), 404);
            }
            return;
        }

        $status = (int) ($res['status'] ?? 200);
        if (array_key_exists('json', $res)) {
            $this->sendJson($res['json'], $status);
            return;
        }
        $contentType = (string) ($res['contentType'] ?? 'text/html; charset=UTF-8');
        http_response_code($status);
        header('Content-Type: ' . $contentType);
        echo (string) ($res['body'] ?? '');
    }

    private function sendHtml(string $html, int $status = 200, string $pageKey = 'page'): void
    {
        if ($this->addonOps !== null) {
            $html = $this->addonOps->runBeforeRender($pageKey, $html);
        }
        http_response_code($status);
        header('Content-Type: text/html; charset=UTF-8');
        echo $html;
    }

    private function sendJson(mixed $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function redirect(string $url): void
    {
        http_response_code(302);
        header('Location: ' . $url);
    }
}
