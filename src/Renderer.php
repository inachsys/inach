<?php

declare(strict_types=1);

namespace LynxChan;

use DOMDocument;
use DOMElement;

/**
 * Renders HTML pages (via DomManipulator + unmodified frontend), JSON API views, and RSS feeds.
 * Mirrors src/be/engine/generator/, jsonBuilder.js, and rssBuilder.js.
 */
final class Renderer
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly DomManipulator $dom,
        private readonly MediaOps $mediaOps,
        private readonly BoardOps $boardOps,
        private readonly array $config
    ) {
    }

    /**
     * Renders the site front page (/).
     */
    public function renderIndex(): string
    {
        $doc = $this->dom->loadPage('index');
        $this->dom->setTitle($doc, (string) $this->config['site_title']);

        // Latest posts
        $divLatestPosts = $this->dom->byId($doc, 'divLatestPosts');
        if ($divLatestPosts !== null) {
            $latestPosts = $this->db->fetchAll(
                'SELECT board_uri, thread_id, post_id, message, created_at FROM (
                    SELECT board_uri, thread_id, thread_id AS post_id, message, created_at FROM threads WHERE trash = 0
                    UNION ALL
                    SELECT board_uri, thread_id, post_id, message, created_at FROM posts WHERE trash = 0
                 ) combined
                 ORDER BY created_at DESC
                 LIMIT 5'
            );

            if ($latestPosts === []) {
                $this->dom->remove($divLatestPosts);
            } else {
                foreach ($latestPosts as $lp) {
                    $cell = $this->dom->createCellElement($doc, 'latestPostCell', 'div', 'latestPostCell');
                    $link = $this->dom->firstByClass($cell, 'linkPost');
                    $bUri = (string) $lp['board_uri'];
                    $tid = (int) $lp['thread_id'];
                    $pid = (int) $lp['post_id'];
                    $this->dom->setAttr($link, 'href', '/' . $bUri . '/res/' . $tid . '.html#' . $pid);
                    $this->dom->setText($link, '/' . $bUri . '/ #' . $pid);

                    $preview = $this->dom->firstByClass($cell, 'labelPreview');
                    $msg = trim((string) $lp['message']);
                    $this->dom->setText($preview, mb_strlen($msg, 'UTF-8') > 80 ? mb_substr($msg, 0, 80, 'UTF-8') . '...' : $msg);
                    $divLatestPosts->appendChild($cell);
                }
            }
        }

        // Latest images
        $divLatestImages = $this->dom->byId($doc, 'divLatestImages');
        if ($divLatestImages !== null) {
            $latestImgs = $this->db->fetchAll(
                'SELECT pf.board_uri, pf.thread_id, pf.post_id, pf.spoiler, f.thumb_path
                 FROM post_files pf
                 INNER JOIN files f ON f.sha256 = pf.sha256
                 WHERE f.mime LIKE "image/%"
                 ORDER BY pf.id DESC
                 LIMIT 4'
            );
            if ($latestImgs === []) {
                $this->dom->remove($divLatestImages);
            } else {
                foreach ($latestImgs as $li) {
                    $a = $doc->createElement('a');
                    $a->setAttribute('href', '/' . $li['board_uri'] . '/res/' . $li['thread_id'] . '.html#' . $li['post_id']);
                    $img = $doc->createElement('img');
                    $img->setAttribute('src', (int) $li['spoiler'] === 1 ? '/spoiler.png' : (string) $li['thumb_path']);
                    $a->appendChild($img);
                    $divLatestImages->appendChild($a);
                }
            }
        }

        // Top boards
        $divBoards = $this->dom->byId($doc, 'divBoards');
        if ($divBoards !== null) {
            $topBoards = $this->boardOps->getTopBoards(10);
            foreach ($topBoards as $board) {
                $a = $doc->createElement('a');
                $a->setAttribute('href', '/' . $board['board_uri'] . '/');
                $a->textContent = '/' . $board['board_uri'] . '/ - ' . $board['board_name'];
                $divBoards->appendChild($a);
            }
        }

        // Global stats
        $totalPosts = (int) $this->db->fetchColumn('SELECT COALESCE(SUM(post_count), 0) FROM boards');
        $totalBoards = (int) $this->db->fetchColumn('SELECT COUNT(*) FROM boards');
        $totalFiles = (int) $this->db->fetchColumn('SELECT COUNT(*) FROM files');
        $totalSize = (int) $this->db->fetchColumn('SELECT COALESCE(SUM(size), 0) FROM files');
        $totalPph = (int) $this->db->fetchColumn('SELECT COALESCE(SUM(posts_per_hour), 0) FROM boards');
        $totalIps = (int) $this->db->fetchColumn(
            'SELECT COUNT(DISTINCT ip) FROM (
                SELECT ip FROM threads WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
                UNION
                SELECT ip FROM posts WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
             ) u WHERE ip IS NOT NULL'
        );

        $this->dom->setText($this->dom->byId($doc, 'labelTotalPosts'), (string) $totalPosts);
        $this->dom->setText($this->dom->byId($doc, 'labelTotalIps'), (string) $totalIps);
        $this->dom->setText($this->dom->byId($doc, 'labelTotalPPH'), (string) $totalPph);
        $this->dom->setText($this->dom->byId($doc, 'labelTotalBoards'), (string) $totalBoards);
        $this->dom->setText($this->dom->byId($doc, 'labelTotalFiles'), (string) $totalFiles);
        $this->dom->setText($this->dom->byId($doc, 'labelTotalSize'), DomManipulator::formatFileSize($totalSize));

        $linkEngine = $this->dom->byId($doc, 'linkEngine');
        if ($linkEngine !== null) {
            $linkEngine->setAttribute('href', '/');
            $linkEngine->textContent = (string) $this->config['engine_version'];
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /boards.js directory page.
     *
     * @param array<string, mixed> $query
     */
    public function renderBoardsPage(array $query): string
    {
        $doc = $this->dom->loadPage('boardsPage');
        $this->dom->setTitle($doc, 'Boards - ' . $this->config['site_title']);

        $this->dom->remove($this->dom->byId($doc, 'linkOverboard'));
        $this->dom->remove($this->dom->byId($doc, 'linkSfwOver'));

        $listing = $this->boardOps->listBoards($query);
        $divBoards = $this->dom->byId($doc, 'divBoards');

        if ($divBoards !== null) {
            foreach ($listing['boards'] as $b) {
                $cell = $this->dom->createCellElement($doc, 'boardsCell', 'div', 'boardsCell');

                $link = $this->dom->firstByClass($cell, 'linkBoard');
                $this->dom->setAttr($link, 'href', '/' . $b['board_uri'] . '/');
                $this->dom->setText($link, '/' . $b['board_uri'] . '/ - ' . $b['board_name']);

                if ((int) $b['is_sfw'] !== 1) {
                    $this->dom->remove($this->dom->firstByClass($cell, 'indicatorSfw'));
                }
                if ((int) $b['is_inactive'] !== 1) {
                    $this->dom->remove($this->dom->firstByClass($cell, 'indicatorInactive'));
                }

                $this->dom->setText($this->dom->firstByClass($cell, 'divDescription'), (string) $b['board_description']);
                $this->dom->setText($this->dom->firstByClass($cell, 'labelUniqueIps'), (string) $b['unique_ips']);
                $this->dom->setText($this->dom->firstByClass($cell, 'labelPostsPerHour'), (string) $b['posts_per_hour']);
                $this->dom->setText($this->dom->firstByClass($cell, 'labelPostCount'), (string) $b['post_count']);

                $tagsLabel = $this->dom->firstByClass($cell, 'labelTags');
                if (!empty($b['tags'])) {
                    $this->dom->setText($tagsLabel, implode(', ', $b['tags']));
                } else {
                    $this->dom->remove($tagsLabel);
                }

                $divBoards->appendChild($cell);
            }
        }

        $divPages = $this->dom->byId($doc, 'divPages');
        if ($divPages !== null) {
            for ($p = 1; $p <= $listing['pageCount']; $p++) {
                $a = $doc->createElement('a');
                $qs = $query;
                $qs['page'] = $p;
                $a->setAttribute('href', '/boards.js?' . http_build_query($qs));
                $a->textContent = (string) $p;
                $divPages->appendChild($a);
                $divPages->appendChild($doc->createTextNode(' '));
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /<board>/ or /<board>/<page>.html.
     *
     * @param array<string, mixed> $board
     * @param array<string, mixed>|null $user
     */
    public function renderBoardPage(array $board, int $page, ?array $user = null): string
    {
        $boardUri = (string) $board['board_uri'];
        $doc = $this->dom->loadPage('boardPage');
        $this->dom->setTitle($doc, '/' . $boardUri . '/ - ' . $board['board_name']);

        $this->populateBoardHeaderAndForm($doc, $board, false);

        // Management links
        $linkMgmt = $this->dom->byId($doc, 'linkManagement');
        $this->dom->setAttr($linkMgmt, 'href', '/boardManagement.js?boardUri=' . urlencode($boardUri));

        $linkMod = $this->dom->byId($doc, 'linkModeration');
        if ($user === null || (int) $user['global_role'] > AccountOps::ROLE_ADMIN) {
            $this->dom->remove($linkMod);
        } else {
            $this->dom->setAttr($linkMod, 'href', '/boardModeration.js?boardUri=' . urlencode($boardUri));
        }

        $perPage = (int) $this->config['threads_per_page'];
        $previewLimit = (int) $this->config['preview_posts_per_thread'];
        $totalThreads = (int) $this->db->fetchColumn(
            'SELECT COUNT(*) FROM threads WHERE board_uri = ? AND archived = 0 AND trash = 0',
            [$boardUri]
        );
        $pageCount = max(1, (int) ceil($totalThreads / $perPage));
        $page = max(1, min($page, $pageCount));
        $offset = ($page - 1) * $perPage;

        $threads = $this->db->fetchAll(
            "SELECT * FROM threads
             WHERE board_uri = ? AND archived = 0 AND trash = 0
             ORDER BY pinned DESC, last_bump DESC
             LIMIT $perPage OFFSET $offset",
            [$boardUri]
        );

        $divThreads = $this->dom->byId($doc, 'divThreads');
        if ($divThreads !== null) {
            foreach ($threads as $thread) {
                $tid = (int) $thread['thread_id'];

                // Fetch latest N replies for preview
                $replies = array_reverse($this->db->fetchAll(
                    "SELECT * FROM posts
                     WHERE board_uri = ? AND thread_id = ? AND trash = 0
                     ORDER BY post_id DESC
                     LIMIT $previewLimit",
                    [$boardUri, $tid]
                ));

                $postIds = [$tid];
                foreach ($replies as $r) {
                    $postIds[] = (int) $r['post_id'];
                }
                $filesByPost = $this->mediaOps->getFilesForPosts($boardUri, $postIds);

                $opCell = $this->buildOpCell($doc, $thread, $replies, $filesByPost, $boardUri, false, false);
                $divThreads->appendChild($opCell);
            }
        }

        // Pagination links
        $linkPrev = $this->dom->byId($doc, 'linkPrevious');
        if ($page > 1) {
            $this->dom->setAttr($linkPrev, 'href', $page === 2 ? 'index.html' : ($page - 1) . '.html');
        } else {
            $this->dom->remove($linkPrev);
        }

        $linkNext = $this->dom->byId($doc, 'linkNext');
        if ($page < $pageCount) {
            $this->dom->setAttr($linkNext, 'href', ($page + 1) . '.html');
        } else {
            $this->dom->remove($linkNext);
        }

        $divPages = $this->dom->byId($doc, 'divPages');
        if ($divPages !== null) {
            for ($p = 1; $p <= $pageCount; $p++) {
                $a = $doc->createElement('a');
                $a->setAttribute('href', $p === 1 ? 'index.html' : $p . '.html');
                $a->textContent = (string) $p;
                $divPages->appendChild($a);
                if ($p < $pageCount) {
                    $divPages->appendChild($doc->createTextNode(' '));
                }
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /<board>/res/<threadId>.html.
     *
     * @param array<string, mixed> $board
     * @param array<string, mixed>|null $user
     */
    public function renderThreadPage(array $board, int $threadId, ?array $user = null, bool $forceModView = false): ?string
    {
        $boardUri = (string) $board['board_uri'];
        $thread = $this->db->fetchOne(
            'SELECT * FROM threads WHERE board_uri = ? AND thread_id = ?',
            [$boardUri, $threadId]
        );
        if ($thread === null) {
            return null;
        }

        $doc = $this->dom->loadPage('threadPage');
        $titleSuffix = !empty($thread['subject'])
            ? (string) $thread['subject']
            : mb_substr(trim((string) $thread['message']), 0, 50, 'UTF-8');
        $this->dom->setTitle($doc, '/' . $boardUri . '/ - ' . ($titleSuffix !== '' ? $titleSuffix : '#' . $threadId));

        $this->populateBoardHeaderAndForm($doc, $board, true);
        $this->dom->setAttr($this->dom->byId($doc, 'threadIdentifier'), 'value', (string) $threadId);

        $isStaff = $this->boardOps->canManageBoard($board, $user);
        $isModView = $isStaff && $forceModView;

        $linkMgmt = $this->dom->byId($doc, 'linkManagement');
        $this->dom->setAttr($linkMgmt, 'href', '/boardManagement.js?boardUri=' . urlencode($boardUri));

        $linkMod = $this->dom->byId($doc, 'linkMod');
        if (!$isStaff) {
            $this->dom->remove($linkMod);
            $this->dom->remove($this->dom->byId($doc, 'divControls'));
            $this->dom->remove($this->dom->byId($doc, 'divArchive'));
            $this->dom->remove($this->dom->byId($doc, 'divMod'));
            $this->dom->remove($this->dom->byId($doc, 'formTransfer'));
            $this->dom->remove($this->dom->byId($doc, 'ipDeletionForm'));
        } elseif (!$isModView) {
            $this->dom->setAttr($linkMod, 'href', '/mod.js?boardUri=' . urlencode($boardUri) . '&threadId=' . $threadId);
            $this->dom->remove($this->dom->byId($doc, 'divControls'));
            $this->dom->remove($this->dom->byId($doc, 'divArchive'));
            $this->dom->remove($this->dom->byId($doc, 'divMod'));
            $this->dom->remove($this->dom->byId($doc, 'formTransfer'));
            $this->dom->remove($this->dom->byId($doc, 'ipDeletionForm'));
        } else {
            $this->dom->setAttr($linkMod, 'href', '/' . $boardUri . '/res/' . $threadId . '.html');
            $this->dom->setAttr($this->dom->byId($doc, 'controlBoardIdentifier'), 'value', $boardUri);
            $this->dom->setAttr($this->dom->byId($doc, 'controlThreadIdentifier'), 'value', (string) $threadId);
            $this->dom->setAttr($this->dom->byId($doc, 'transferBoardIdentifier'), 'value', $boardUri);
            $this->dom->setAttr($this->dom->byId($doc, 'transferThreadIdentifier'), 'value', (string) $threadId);
            $this->dom->setAttr($this->dom->byId($doc, 'ipDeletionBoardIdentifier'), 'value', $boardUri);
            $this->dom->setAttr($this->dom->byId($doc, 'ipDeletionThreadIdentifier'), 'value', (string) $threadId);
            if ((int) $thread['locked'] === 1) {
                $this->dom->setAttr($this->dom->byId($doc, 'checkboxLock'), 'checked', 'checked');
            }
            if ((int) $thread['pinned'] === 1) {
                $this->dom->setAttr($this->dom->byId($doc, 'checkboxPin'), 'checked', 'checked');
            }
            if ((int) $thread['cyclic'] === 1) {
                $this->dom->setAttr($this->dom->byId($doc, 'checkboxCyclic'), 'checked', 'checked');
            }
            if ((int) $thread['auto_sage'] === 1) {
                $this->dom->setAttr($this->dom->byId($doc, 'checkboxAutoSage'), 'checked', 'checked');
            }
            $this->dom->remove($this->dom->byId($doc, 'divArchive'));
        }

        $replies = $this->db->fetchAll(
            'SELECT * FROM posts WHERE board_uri = ? AND thread_id = ? AND trash = 0 ORDER BY post_id ASC',
            [$boardUri, $threadId]
        );

        $postIds = [$threadId];
        foreach ($replies as $r) {
            $postIds[] = (int) $r['post_id'];
        }
        $filesByPost = $this->mediaOps->getFilesForPosts($boardUri, $postIds);

        $divThreads = $this->dom->byId($doc, 'divThreads');
        if ($divThreads !== null) {
            $opCell = $this->buildOpCell($doc, $thread, $replies, $filesByPost, $boardUri, true, $isModView);
            $divThreads->appendChild($opCell);
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /<board>/catalog.html.
     *
     * @param array<string, mixed> $board
     */
    public function renderCatalogPage(array $board): string
    {
        $boardUri = (string) $board['board_uri'];
        $doc = $this->dom->loadPage('catalogPage');
        $this->dom->setTitle($doc, '/' . $boardUri . '/ - Catalog');

        $this->dom->setText($this->dom->byId($doc, 'labelBoard'), '/' . $boardUri . '/ - ' . $board['board_name']);
        $this->populateBoardHeaderAndForm($doc, $board, false);

        $threads = $this->db->fetchAll(
            'SELECT * FROM threads WHERE board_uri = ? AND archived = 0 AND trash = 0 ORDER BY pinned DESC, last_bump DESC',
            [$boardUri]
        );

        $tids = array_map(static fn (array $t): int => (int) $t['thread_id'], $threads);
        $filesByPost = $this->mediaOps->getFilesForPosts($boardUri, $tids);
        $perPage = (int) $this->config['threads_per_page'];

        $divThreads = $this->dom->byId($doc, 'divThreads');
        if ($divThreads !== null) {
            foreach ($threads as $idx => $thread) {
                $tid = (int) $thread['thread_id'];
                $pageNum = (int) floor($idx / $perPage) + 1;
                $cell = $this->dom->createCellElement($doc, 'catalogCell', 'div', 'catalogCell');

                $linkThumb = $this->dom->firstByClass($cell, 'linkThumb');
                if ($linkThumb !== null) {
                    $linkThumb->setAttribute('href', '/' . $boardUri . '/res/' . $tid . '.html');
                    $opFiles = $filesByPost[$tid] ?? [];
                    if ($opFiles !== []) {
                        $img = $doc->createElement('img');
                        $img->setAttribute('src', (string) $opFiles[0]['thumb']);
                        $linkThumb->appendChild($img);
                    } else {
                        $linkThumb->textContent = 'Open';
                    }
                }

                $this->dom->setText($this->dom->firstByClass($cell, 'labelReplies'), (string) $thread['post_count']);
                $this->dom->setText($this->dom->firstByClass($cell, 'labelImages'), (string) $thread['file_count']);
                $this->dom->setText($this->dom->firstByClass($cell, 'labelPage'), (string) $pageNum);

                if ((int) $thread['locked'] !== 1) {
                    $this->dom->remove($this->dom->firstByClass($cell, 'lockIndicator'));
                }
                if ((int) $thread['pinned'] !== 1) {
                    $this->dom->remove($this->dom->firstByClass($cell, 'pinIndicator'));
                }
                if ((int) $thread['cyclic'] !== 1) {
                    $this->dom->remove($this->dom->firstByClass($cell, 'cyclicIndicator'));
                }
                if ((int) $thread['auto_sage'] !== 1) {
                    $this->dom->remove($this->dom->firstByClass($cell, 'bumpLockIndicator'));
                }

                $subj = $this->dom->firstByClass($cell, 'labelSubject');
                if (!empty($thread['subject'])) {
                    $this->dom->setText($subj, (string) $thread['subject']);
                } else {
                    $this->dom->remove($subj);
                }

                $this->dom->setHtml($this->dom->firstByClass($cell, 'divMessage'), (string) $thread['markdown']);
                $divThreads->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /<board>/rules.html.
     *
     * @param array<string, mixed> $board
     */
    public function renderRulesPage(array $board): string
    {
        $boardUri = (string) $board['board_uri'];
        $doc = $this->dom->loadPage('rulesPage');
        $this->dom->setTitle($doc, '/' . $boardUri . '/ - Rules');
        $this->dom->setText($this->dom->byId($doc, 'boardLabel'), '/' . $boardUri . '/ - ' . $board['board_name']);

        $divRules = $this->dom->byId($doc, 'divRules');
        if ($divRules !== null) {
            $rules = $this->boardOps->getRules($boardUri);
            foreach ($rules as $idx => $rule) {
                $cell = $this->dom->createCellElement($doc, 'ruleCell', 'div', 'ruleCell');
                $this->dom->setText($this->dom->firstByClass($cell, 'indexLabel'), (string) ($idx + 1));
                $this->dom->setText($this->dom->firstByClass($cell, 'textLabel'), (string) $rule['text']);
                $divRules->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    public function renderLoginPage(): string
    {
        $doc = $this->dom->loadPage('loginPage');
        $this->dom->setTitle($doc, 'Login - ' . $this->config['site_title']);
        if (empty($this->config['allow_account_creation'])) {
            $this->dom->remove($this->dom->byId($doc, 'divCreation'));
        }
        return $this->dom->savePage($doc);
    }

    /**
     * Renders /account.js dashboard.
     *
     * @param array<string, mixed> $user
     */
    public function renderAccountPage(array $user): string
    {
        $doc = $this->dom->loadPage('accountPage');
        $this->dom->setTitle($doc, 'Account - ' . $user['login']);

        $this->dom->setText($this->dom->byId($doc, 'labelLogin'), (string) $user['login']);
        $this->dom->setText($this->dom->byId($doc, 'labelGlobalRole'), AccountOps::getRoleLabel((int) $user['global_role']));

        if ((int) $user['global_role'] > AccountOps::ROLE_GLOBAL_JANITOR) {
            $this->dom->remove($this->dom->byId($doc, 'globalManagementLink'));
            $this->dom->remove($this->dom->byId($doc, 'latestPostingsLink'));
        }

        if ((int) ($user['email_confirmed'] ?? 1) === 1) {
            $this->dom->remove($this->dom->byId($doc, 'confirmationForm'));
        }

        $this->dom->setAttr($this->dom->byId($doc, 'emailField'), 'value', (string) ($user['email'] ?? ''));

        $settings = $user['settings'] ?? [];
        if (in_array('alwaysSignRole', $settings, true)) {
            $this->dom->setAttr($this->dom->byId($doc, 'checkboxAlwaysSign'), 'checked', 'checked');
        }
        if (in_array('reportNotify', $settings, true)) {
            $this->dom->setAttr($this->dom->byId($doc, 'checkboxReportNotify'), 'checked', 'checked');
        }

        if (empty($this->config['allow_board_creation']) && (int) $user['global_role'] > AccountOps::ROLE_ADMIN) {
            $this->dom->remove($this->dom->byId($doc, 'boardCreationDiv'));
        }

        $ownedDiv = $this->dom->byId($doc, 'ownedDiv');
        if ($ownedDiv !== null) {
            foreach ($this->boardOps->getOwnedBoards((string) $user['login']) as $bUri) {
                $a = $doc->createElement('a');
                $a->setAttribute('href', '/boardManagement.js?boardUri=' . urlencode($bUri));
                $a->textContent = '/' . $bUri . '/';
                $ownedDiv->appendChild($a);
                $ownedDiv->appendChild($doc->createElement('br'));
            }
        }

        $volDiv = $this->dom->byId($doc, 'volunteeredDiv');
        if ($volDiv !== null) {
            foreach ($this->boardOps->getVolunteeredBoards((string) $user['login']) as $bUri) {
                $a = $doc->createElement('a');
                $a->setAttribute('href', '/boardManagement.js?boardUri=' . urlencode($bUri));
                $a->textContent = '/' . $bUri . '/';
                $volDiv->appendChild($a);
                $volDiv->appendChild($doc->createElement('br'));
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /boardManagement.js?boardUri=<board>.
     *
     * @param array<string, mixed> $board
     * @param array<string, mixed> $user
     */
    public function renderBoardManagementPage(array $board, array $user): string
    {
        $boardUri = (string) $board['board_uri'];
        $doc = $this->dom->loadPage('bManagement');
        $this->dom->setTitle($doc, 'Manage /' . $boardUri . '/');

        $this->dom->setText($this->dom->byId($doc, 'boardLabel'), '/' . $boardUri . '/ - ' . $board['board_name']);
        $this->dom->setAttr($this->dom->byId($doc, 'linkSelf'), 'href', '/' . $boardUri . '/');
        $qsB = '?boardUri=' . urlencode($boardUri);
        $this->dom->setAttr($this->dom->byId($doc, 'bansLink'), 'href', '/bans.js' . $qsB);
        $this->dom->setAttr($this->dom->byId($doc, 'appealedBansLink'), 'href', '/appealedBans.js' . $qsB);
        $this->dom->setAttr($this->dom->byId($doc, 'rangeBansLink'), 'href', '/rangeBans.js' . $qsB);
        $this->dom->setAttr($this->dom->byId($doc, 'asnBansLink'), 'href', '/asnBans.js' . $qsB);
        $this->dom->setAttr($this->dom->byId($doc, 'hashBansLink'), 'href', '/hashBans.js' . $qsB);
        $this->dom->setAttr($this->dom->byId($doc, 'closedReportsLink'), 'href', '/closedReports.js' . $qsB);
        $this->dom->setAttr($this->dom->byId($doc, 'openReportsLink'), 'href', '/openReports.js' . $qsB);
        $this->dom->setAttr($this->dom->byId($doc, 'filterManagementLink'), 'href', '/filterManagement.js' . $qsB);
        $this->dom->setAttr($this->dom->byId($doc, 'ruleManagementLink'), 'href', '/ruleManagement.js' . $qsB);
        $this->dom->setAttr($this->dom->byId($doc, 'bannerManagementLink'), 'href', '/bannerManagement.js' . $qsB);
        $this->dom->setAttr($this->dom->byId($doc, 'flagManagementLink'), 'href', '/flags.js' . $qsB);
        $this->dom->setAttr($this->dom->byId($doc, 'trashLink'), 'href', '/trashBin.js' . $qsB);
        $this->dom->setText($this->dom->byId($doc, 'messageLengthLabel'), (string) $this->config['max_board_message_length']);

        $isOwnerOrAdmin = $this->boardOps->isOwnerOrAdmin($board, $user);
        if (!$isOwnerOrAdmin) {
            $this->dom->remove($this->dom->byId($doc, 'ownerControlDiv'));
        } else {
            $this->dom->setAttr($this->dom->byId($doc, 'addVolunteerBoardIdentifier'), 'value', $boardUri);
            $this->dom->setAttr($this->dom->byId($doc, 'transferBoardIdentifier'), 'value', $boardUri);
            $this->dom->setAttr($this->dom->byId($doc, 'deletionIdentifier'), 'value', $boardUri);
            $this->dom->setAttr($this->dom->byId($doc, 'customCssIdentifier'), 'value', $boardUri);
            $this->dom->setAttr($this->dom->byId($doc, 'customJsIdentifier'), 'value', $boardUri);
            $this->dom->setAttr($this->dom->byId($doc, 'customSpoilerIdentifier'), 'value', $boardUri);
            $this->dom->remove($this->dom->byId($doc, 'customSpoilerIndicator'));

            $volDiv = $this->dom->byId($doc, 'volunteersDiv');
            if ($volDiv !== null) {
                foreach ($board['volunteers'] ?? [] as $volLogin) {
                    $form = $this->dom->createCellElement($doc, 'volunteerCell', 'form', 'volunteerCell');
                    $form->setAttribute('action', '/setVolunteer.js');
                    $form->setAttribute('method', 'post');
                    $form->setAttribute('enctype', 'multipart/form-data');

                    $this->dom->setText($this->dom->firstByClass($form, 'userLabel'), (string) $volLogin);
                    $this->dom->setAttr($this->dom->firstByClass($form, 'userIdentifier'), 'value', (string) $volLogin);
                    $this->dom->setAttr($this->dom->firstByClass($form, 'boardIdentifier'), 'value', $boardUri);
                    $volDiv->appendChild($form);
                }
            }
        }

        // Settings form values
        $this->dom->setAttr($this->dom->byId($doc, 'boardSettingsIdentifier'), 'value', $boardUri);
        $this->dom->setAttr($this->dom->byId($doc, 'maxFilesField'), 'value', (string) $board['max_files']);
        $this->dom->setAttr($this->dom->byId($doc, 'maxFileSizeField'), 'value', (string) $board['max_file_size_mb']);
        $this->dom->setAttr($this->dom->byId($doc, 'maxThreadsField'), 'value', (string) $board['max_thread_count']);
        $this->dom->setAttr($this->dom->byId($doc, 'maxBumpAgeField'), 'value', (string) $board['max_bump_age']);
        $this->dom->setAttr($this->dom->byId($doc, 'autoSageLimitField'), 'value', (string) $board['auto_sage_limit']);
        $this->dom->setAttr($this->dom->byId($doc, 'validMimesField'), 'value', implode(', ', $board['accepted_mimes'] ?? []));
        $this->dom->setAttr($this->dom->byId($doc, 'boardNameField'), 'value', (string) $board['board_name']);
        $this->dom->setAttr($this->dom->byId($doc, 'boardDescriptionField'), 'value', (string) $board['board_description']);
        $this->dom->setAttr($this->dom->byId($doc, 'anonymousNameField'), 'value', (string) $board['anonymous_name']);
        $this->dom->setAttr($this->dom->byId($doc, 'hourlyThreadLimitField'), 'value', (string) $board['hourly_thread_limit']);
        $this->dom->setAttr($this->dom->byId($doc, 'autoCaptchaThresholdField'), 'value', (string) $board['auto_captcha_limit']);
        $this->dom->setAttr($this->dom->byId($doc, 'tagsField'), 'value', implode(', ', $board['tags'] ?? []));
        $this->dom->setText($this->dom->byId($doc, 'boardMessageField'), (string) ($board['board_message'] ?? ''));

        // Captcha mode select
        $captchaSelect = $this->dom->byId($doc, 'captchaModeComboBox');
        if ($captchaSelect !== null) {
            $modes = [0 => 'No captcha', 1 => 'Only for threads', 2 => 'For all posts'];
            foreach ($modes as $val => $label) {
                $opt = $doc->createElement('option', $label);
                $opt->setAttribute('value', (string) $val);
                if ((int) $board['captcha_mode'] === $val) {
                    $opt->setAttribute('selected', 'selected');
                }
                $captchaSelect->appendChild($opt);
            }
        }

        // Location flag mode select
        $locSelect = $this->dom->byId($doc, 'locationComboBox');
        if ($locSelect !== null) {
            $locModes = [0 => 'Disabled', 1 => 'Enabled (opt-out)', 2 => 'Enabled (forced)'];
            foreach ($locModes as $val => $label) {
                $opt = $doc->createElement('option', $label);
                $opt->setAttribute('value', (string) $val);
                if ((int) $board['location_flag_mode'] === $val) {
                    $opt->setAttribute('selected', 'selected');
                }
                $locSelect->appendChild($opt);
            }
        }

        // Settings checkboxes
        $checkboxMap = [
            'textBoard' => 'textBoardCheckbox',
            'uniqueFiles' => 'uniqueFilesCheckbox',
            'uniquePosts' => 'uniquePostsCheckbox',
            'disableIds' => 'disableIdsCheckbox',
            'requireThreadFile' => 'requireFileCheckbox',
            'blockDeletion' => 'blockDeletionCheckbox',
            'allowCode' => 'allowCodeCheckbox',
            'unindex' => 'unindexCheckbox',
            'forceAnonymity' => 'forceAnonymityCheckbox',
            'early404' => 'early404Checkbox',
        ];
        $activeFlags = $board['settings'] ?? [];
        foreach ($checkboxMap as $flag => $elId) {
            if (in_array($flag, $activeFlags, true)) {
                $this->dom->setAttr($this->dom->byId($doc, $elId), 'checked', 'checked');
            }
        }

        // Open reports
        $reportDiv = $this->dom->byId($doc, 'reportDiv');
        if ($reportDiv !== null) {
            $reports = $this->boardOps->getOpenReports($boardUri);
            foreach ($reports as $rep) {
                $cell = $this->dom->createCellElement($doc, 'reportCell', 'div', 'reportCell');
                $cb = $this->dom->firstByClass($cell, 'closureCheckbox');
                $this->dom->setAttr($cb, 'name', 'report-' . $rep['id']);
                $this->dom->setAttr($cb, 'value', (string) $rep['id']);
                $this->dom->setText($this->dom->firstByClass($cell, 'reasonLabel'), (string) ($rep['reason'] ?: 'No reason given'));

                $targetPid = $rep['post_id'] !== null ? (int) $rep['post_id'] : (int) $rep['thread_id'];
                $link = $this->dom->firstByClass($cell, 'link');
                $this->dom->setAttr($link, 'href', '/' . $boardUri . '/res/' . $rep['thread_id'] . '.html#' . $targetPid);
                $reportDiv->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    public function renderMessagePage(string $message, string $redirectUrl): string
    {
        $doc = $this->dom->loadPage('messagePage');
        $this->dom->setTitle($doc, $message);
        $this->dom->setText($this->dom->byId($doc, 'labelMessage'), $message);
        $this->dom->setAttr($this->dom->byId($doc, 'linkRedirect'), 'href', $redirectUrl);
        return $this->dom->savePage($doc);
    }

    public function renderErrorPage(int $code, string $message): string
    {
        $doc = $this->dom->loadPage('errorPage');
        $this->dom->setTitle($doc, 'Error ' . $code);
        $this->dom->setText($this->dom->byId($doc, 'codeLabel'), (string) $code);
        $this->dom->setText($this->dom->byId($doc, 'errorLabel'), $message);
        return $this->dom->savePage($doc);
    }

    public function renderNotFoundPage(): string
    {
        $doc = $this->dom->loadPage('notFoundPage');
        $this->dom->setTitle($doc, '404 Not Found');
        return $this->dom->savePage($doc);
    }

    /**
     * Builds LynxChan-compatible JSON for /<board>/<page>.json.
     *
     * @param array<string, mixed> $board
     * @return array<string, mixed>
     */
    public function buildBoardJson(array $board, int $page): array
    {
        $boardUri = (string) $board['board_uri'];
        $perPage = (int) $this->config['threads_per_page'];
        $previewLimit = (int) $this->config['preview_posts_per_thread'];

        $totalThreads = (int) $this->db->fetchColumn(
            'SELECT COUNT(*) FROM threads WHERE board_uri = ? AND archived = 0 AND trash = 0',
            [$boardUri]
        );
        $pageCount = max(1, (int) ceil($totalThreads / $perPage));
        $page = max(1, min($page, $pageCount));
        $offset = ($page - 1) * $perPage;

        $threads = $this->db->fetchAll(
            "SELECT * FROM threads WHERE board_uri = ? AND archived = 0 AND trash = 0 ORDER BY pinned DESC, last_bump DESC LIMIT $perPage OFFSET $offset",
            [$boardUri]
        );

        $threadList = [];
        foreach ($threads as $t) {
            $tid = (int) $t['thread_id'];
            $replies = array_reverse($this->db->fetchAll(
                "SELECT * FROM posts WHERE board_uri = ? AND thread_id = ? ORDER BY post_id DESC LIMIT $previewLimit",
                [$boardUri, $tid]
            ));
            $postIds = [$tid];
            foreach ($replies as $r) {
                $postIds[] = (int) $r['post_id'];
            }
            $filesByPost = $this->mediaOps->getFilesForPosts($boardUri, $postIds);
            $omitted = max(0, (int) $t['post_count'] - count($replies));

            $threadObj = $this->formatThreadJsonObject($t, $replies, $filesByPost, $board);
            $threadObj['ommitedPosts'] = $omitted;
            $threadList[] = $threadObj;
        }

        return [
            'pageCount' => $pageCount,
            'boardName' => (string) $board['board_name'],
            'boardDescription' => (string) $board['board_description'],
            'boardMarkdown' => (string) ($board['board_markdown'] ?? ''),
            'settings' => $board['settings'] ?? [],
            'maxMessageLength' => (int) $this->config['max_message_length'],
            'maxFileCount' => (int) $board['max_files'],
            'maxFileSize' => DomManipulator::formatFileSize((int) (((float) $board['max_file_size_mb']) * 1024 * 1024)),
            'captcha' => (int) $board['captcha_mode'] >= 1,
            'threads' => $threadList,
        ];
    }

    /**
     * Builds LynxChan-compatible JSON for /<board>/res/<threadId>.json.
     *
     * @param array<string, mixed> $board
     * @return array<string, mixed>|null
     */
    public function buildThreadJson(array $board, int $threadId): ?array
    {
        $boardUri = (string) $board['board_uri'];
        $thread = $this->db->fetchOne(
            'SELECT * FROM threads WHERE board_uri = ? AND thread_id = ?',
            [$boardUri, $threadId]
        );
        if ($thread === null) {
            return null;
        }

        $replies = $this->db->fetchAll(
            'SELECT * FROM posts WHERE board_uri = ? AND thread_id = ? AND trash = 0 ORDER BY post_id ASC',
            [$boardUri, $threadId]
        );

        $postIds = [$threadId];
        foreach ($replies as $r) {
            $postIds[] = (int) $r['post_id'];
        }
        $filesByPost = $this->mediaOps->getFilesForPosts($boardUri, $postIds);

        return $this->formatThreadJsonObject($thread, $replies, $filesByPost, $board);
    }

    /**
     * Builds LynxChan-compatible JSON for /<board>/catalog.json.
     *
     * @param array<string, mixed> $board
     * @return list<array<string, mixed>>
     */
    public function buildCatalogJson(array $board): array
    {
        $boardUri = (string) $board['board_uri'];
        $threads = $this->db->fetchAll(
            'SELECT * FROM threads WHERE board_uri = ? AND archived = 0 AND trash = 0 ORDER BY pinned DESC, last_bump DESC',
            [$boardUri]
        );

        $tids = array_map(static fn (array $t): int => (int) $t['thread_id'], $threads);
        $filesByPost = $this->mediaOps->getFilesForPosts($boardUri, $tids);
        $perPage = (int) $this->config['threads_per_page'];

        $catalog = [];
        foreach ($threads as $idx => $t) {
            $tid = (int) $t['thread_id'];
            $files = $filesByPost[$tid] ?? [];
            $catalog[] = [
                'message' => (string) $t['message'],
                'markdown' => (string) $t['markdown'],
                'threadId' => $tid,
                'postCount' => (int) $t['post_count'],
                'fileCount' => (int) $t['file_count'],
                'page' => (int) floor($idx / $perPage) + 1,
                'subject' => $t['subject'],
                'locked' => (int) $t['locked'] === 1,
                'pinned' => (int) $t['pinned'] === 1,
                'cyclic' => (int) $t['cyclic'] === 1,
                'autoSage' => (int) $t['auto_sage'] === 1,
                'lastBump' => $this->toIso8601((string) $t['last_bump']),
                'creation' => $this->toIso8601((string) $t['created_at']),
                'thumb' => $files !== [] ? (string) $files[0]['thumb'] : null,
            ];
        }
        return $catalog;
    }

    /**
     * Builds RSS 2.0 XML for /<board>/index.rss (mirrors src/be/engine/rssBuilder.js).
     *
     * @param array<string, mixed> $board
     */
    public function renderBoardRss(array $board): string
    {
        $boardUri = (string) $board['board_uri'];
        $domain = (string) $this->config['site_url'];
        $threads = $this->db->fetchAll(
            'SELECT * FROM threads WHERE board_uri = ? AND archived = 0 AND trash = 0 ORDER BY pinned DESC, last_bump DESC LIMIT 50',
            [$boardUri]
        );

        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_COMPAT, 'UTF-8');

        $xml = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml .= '<rss version="2.0"><channel>';
        $xml .= '<title>/' . $esc($boardUri) . '/ - ' . $esc((string) $board['board_name']) . '</title>';
        $xml .= '<link>' . $esc($domain . '/' . $boardUri . '/') . '</link>';
        $xml .= '<description>' . $esc((string) $board['board_description']) . '</description>';

        foreach ($threads as $t) {
            $title = !empty($t['subject'])
                ? $esc((string) $t['subject'])
                : '<![CDATA[ ' . str_replace(']]>', ']]]]><![CDATA[>', mb_substr((string) $t['message'], 0, 256, 'UTF-8')) . ' ]]>';
            $link = $domain . '/' . $boardUri . '/res/' . $t['thread_id'] . '.html';
            $ts = strtotime((string) $t['created_at'] . ' UTC') ?: time();
            $pubDate = gmdate('D, d M Y H:i:s', $ts) . ' GMT';
            $desc = str_replace(']]>', ']]]]><![CDATA[>', (string) $t['markdown']);

            $xml .= '<item>';
            $xml .= '<title>' . $title . '</title>';
            $xml .= '<link>' . $esc($link) . '</link>';
            $xml .= '<description><![CDATA[ ' . $desc . ' ]]></description>';
            $xml .= '<pubDate>' . $pubDate . '</pubDate>';
            $xml .= '</item>';
        }

        $xml .= '</channel></rss>';
        return $xml;
    }

    /**
     * @param array<string, mixed> $board
     */
    private function populateBoardHeaderAndForm(DOMDocument $doc, array $board, bool $isThread): void
    {
        $boardUri = (string) $board['board_uri'];
        $settings = $board['settings'] ?? [];

        $this->dom->setText($this->dom->byId($doc, 'labelName'), '/' . $boardUri . '/ - ' . $board['board_name']);
        $this->dom->setText($this->dom->byId($doc, 'labelDescription'), (string) $board['board_description']);
        $this->dom->setAttr($this->dom->byId($doc, 'bannerImage'), 'src', '/randomBanner.js?boardUri=' . urlencode($boardUri));

        $panelMessage = $this->dom->byId($doc, 'panelMessage');
        $divMessage = $this->dom->byId($doc, 'divMessage');
        if (!empty($board['board_markdown'])) {
            $this->dom->setHtml($divMessage, (string) $board['board_markdown']);
        } else {
            $this->dom->remove($panelMessage);
        }

        $this->dom->setAttr($this->dom->byId($doc, 'boardIdentifier'), 'value', $boardUri);
        $this->dom->setText($this->dom->byId($doc, 'labelMessageLength'), (string) $this->config['max_message_length']);

        $maxSizeBytes = (int) (((float) $board['max_file_size_mb']) * 1024 * 1024);
        $this->dom->setText($this->dom->byId($doc, 'labelMaxFileSize'), DomManipulator::formatFileSize($maxSizeBytes));
        $this->dom->setText($this->dom->byId($doc, 'labelMaxFiles'), (string) $board['max_files']);

        if (in_array('forceAnonymity', $settings, true)) {
            $this->dom->remove($this->dom->byId($doc, 'divName'));
        }
        if (in_array('textBoard', $settings, true)) {
            $this->dom->remove($this->dom->byId($doc, 'divUpload'));
        }

        // Inject board custom CSS link if configured
        if (!empty($board['custom_css'])) {
            $head = $doc->getElementsByTagName('head')->item(0);
            if ($head instanceof DOMElement) {
                $cssLink = $doc->createElement('link');
                $cssLink->setAttribute('rel', 'stylesheet');
                $cssLink->setAttribute('type', 'text/css');
                $cssLink->setAttribute('href', '/' . $boardUri . '/custom.css');
                $head->appendChild($cssLink);
            }
        }

        // Populate custom board flags if configured
        $boardFlags = $this->db->fetchAll('SELECT id, name FROM flags WHERE board_uri = ? ORDER BY name ASC', [$boardUri]);
        if ($boardFlags === []) {
            $this->dom->remove($this->dom->byId($doc, 'flagsDiv'));
        } else {
            $flagCombo = $this->dom->byId($doc, 'flagCombobox');
            if ($flagCombo !== null) {
                $noneOpt = $doc->createElement('option', 'No flag');
                $noneOpt->setAttribute('value', '');
                $flagCombo->appendChild($noneOpt);
                foreach ($boardFlags as $bf) {
                    $opt = $doc->createElement('option', (string) $bf['name']);
                    $opt->setAttribute('value', (string) $bf['id']);
                    $flagCombo->appendChild($opt);
                }
            }
        }
        if ((int) $board['location_flag_mode'] !== 1) {
            $this->dom->remove($this->dom->byId($doc, 'noFlagDiv'));
        }

        // Captcha visibility: board page needs mode >= 1, thread page needs mode >= 2
        $captchaMode = (int) $board['captcha_mode'];
        $needCaptcha = $isThread ? ($captchaMode >= 2) : ($captchaMode >= 1);
        if (!$needCaptcha) {
            $this->dom->remove($this->dom->byId($doc, 'captchaDiv'));
        }
    }

    /**
     * @param array<string, mixed> $thread
     * @param list<array<string, mixed>> $replies
     * @param array<int, list<array<string, mixed>>> $filesByPost
     */
    private function buildOpCell(
        DOMDocument $doc,
        array $thread,
        array $replies,
        array $filesByPost,
        string $boardUri,
        bool $isThreadPage,
        bool $isModView
    ): DOMElement {
        $tid = (int) $thread['thread_id'];
        $opCell = $this->dom->createCellElement($doc, 'opCell', 'div', 'opCell');

        $this->dom->populatePostingCommon(
            $doc,
            $opCell,
            $thread,
            $boardUri,
            $tid,
            $tid,
            $filesByPost[$tid] ?? [],
            true,
            $isModView
        );

        // Thread status indicators
        if ((int) $thread['archived'] !== 1) {
            $this->dom->remove($this->dom->firstByClass($opCell, 'archiveIndicator'));
        }
        if ((int) $thread['locked'] !== 1) {
            $this->dom->remove($this->dom->firstByClass($opCell, 'lockIndicator'));
        }
        if ((int) $thread['pinned'] !== 1) {
            $this->dom->remove($this->dom->firstByClass($opCell, 'pinIndicator'));
        }
        if ((int) $thread['cyclic'] !== 1) {
            $this->dom->remove($this->dom->firstByClass($opCell, 'cyclicIndicator'));
        }
        if ((int) $thread['auto_sage'] !== 1) {
            $this->dom->remove($this->dom->firstByClass($opCell, 'bumpLockIndicator'));
        }

        $linkReply = $this->dom->firstByClass($opCell, 'linkReply');
        if ($isThreadPage) {
            $this->dom->remove($linkReply);
        } else {
            $this->dom->setAttr($linkReply, 'href', '/' . $boardUri . '/res/' . $tid . '.html');
        }

        // Omission label on board pages
        $labelOmission = $this->dom->firstByClass($opCell, 'labelOmission');
        $omitted = max(0, (int) $thread['post_count'] - count($replies));
        if (!$isThreadPage && $omitted > 0) {
            $this->dom->setText($labelOmission, $omitted . ' post(s) omitted. Click Reply to view.');
        } else {
            $this->dom->remove($labelOmission);
        }

        // Replies
        $divPosts = $this->dom->firstByClass($opCell, 'divPosts');
        if ($divPosts !== null) {
            foreach ($replies as $reply) {
                $pid = (int) $reply['post_id'];
                $postCell = $this->dom->createCellElement($doc, 'postCell', 'div', 'postCell');
                $this->dom->populatePostingCommon(
                    $doc,
                    $postCell,
                    $reply,
                    $boardUri,
                    $tid,
                    $pid,
                    $filesByPost[$pid] ?? [],
                    false,
                    $isModView
                );
                $divPosts->appendChild($postCell);
            }
        }

        return $opCell;
    }

    /**
     * @param array<string, mixed> $thread
     * @param list<array<string, mixed>> $replies
     * @param array<int, list<array<string, mixed>>> $filesByPost
     * @param array<string, mixed> $board
     * @return array<string, mixed>
     */
    private function formatThreadJsonObject(array $thread, array $replies, array $filesByPost, array $board): array
    {
        $tid = (int) $thread['thread_id'];
        $postsJson = [];
        foreach ($replies as $r) {
            $pid = (int) $r['post_id'];
            $postsJson[] = [
                'name' => (string) $r['name'],
                'signedRole' => $r['signed_role'],
                'email' => $r['email'],
                'id' => $r['poster_id'],
                'subject' => $r['subject'],
                'lastEditTime' => $r['last_edit_time'] ? $this->toIso8601((string) $r['last_edit_time']) : null,
                'lastEditLogin' => $r['last_edit_login'],
                'markdown' => (string) $r['markdown'],
                'message' => (string) $r['message'],
                'banMessage' => $r['ban_message'],
                'postId' => $pid,
                'creation' => $this->toIso8601((string) $r['created_at']),
                'files' => $this->formatFilesJson($filesByPost[$pid] ?? []),
            ];
        }

        return [
            'boardName' => (string) $board['board_name'],
            'boardDescription' => (string) $board['board_description'],
            'boardMarkdown' => (string) ($board['board_markdown'] ?? ''),
            'maxMessageLength' => (int) $this->config['max_message_length'],
            'maxFileCount' => (int) $board['max_files'],
            'maxFileSize' => DomManipulator::formatFileSize((int) (((float) $board['max_file_size_mb']) * 1024 * 1024)),
            'signedRole' => $thread['signed_role'],
            'banMessage' => $thread['ban_message'],
            'id' => $thread['poster_id'],
            'name' => (string) $thread['name'],
            'email' => $thread['email'],
            'subject' => $thread['subject'],
            'markdown' => (string) $thread['markdown'],
            'message' => (string) $thread['message'],
            'threadId' => $tid,
            'creation' => $this->toIso8601((string) $thread['created_at']),
            'lastBump' => $this->toIso8601((string) $thread['last_bump']),
            'locked' => (int) $thread['locked'] === 1,
            'pinned' => (int) $thread['pinned'] === 1,
            'cyclic' => (int) $thread['cyclic'] === 1,
            'autoSage' => (int) $thread['auto_sage'] === 1,
            'archived' => (int) $thread['archived'] === 1,
            'files' => $this->formatFilesJson($filesByPost[$tid] ?? []),
            'posts' => $postsJson,
        ];
    }

    /**
     * @param list<array<string, mixed>> $files
     * @return list<array<string, mixed>>
     */
    private function formatFilesJson(array $files): array
    {
        $out = [];
        foreach ($files as $f) {
            $out[] = [
                'originalName' => (string) $f['originalName'],
                'path' => (string) $f['path'],
                'thumb' => (string) $f['thumb'],
                'mime' => (string) $f['mime'],
                'size' => (int) $f['size'],
                'width' => $f['width'],
                'height' => $f['height'],
            ];
        }
        return $out;
    }

    private function toIso8601(string $sqlUtcDatetime): string
    {
        $ts = strtotime($sqlUtcDatetime . ' UTC');
        return $ts !== false ? gmdate('Y-m-d\TH:i:s.000\Z', $ts) : $sqlUtcDatetime;
    }
}
