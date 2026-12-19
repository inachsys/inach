<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Thread creation, replying, auto-bump/sage, thread pruning, deletion, and reporting.
 * Mirrors src/be/engine/postingOps/ and src/be/engine/deletionOps/.
 */
final class PostingOps
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly Markdown $markdown,
        private readonly MediaOps $mediaOps,
        private readonly BoardOps $boardOps,
        private readonly CaptchaOps $captchaOps,
        private readonly array $config,
        private readonly ?BanOps $banOps = null,
        private readonly ?GraphOps $graphOps = null,
        private readonly ?AddonOps $addonOps = null,
        private readonly ?ArchiveOps $archiveOps = null
    ) {
    }

    /**
     * Creates a new thread on a board and prunes excess threads past max_thread_count.
     *
     * @param array<string, mixed> $board
     * @param array<string, mixed> $params
     * @param list<array<string, mixed>> $apiFiles
     * @param array<string, mixed> $phpFiles
     * @param array<string, mixed>|null $user
     */
    public function createThread(
        array $board,
        array $params,
        array $apiFiles,
        array $phpFiles,
        ?array $user,
        string $ip,
        ?string $cookieCaptchaId,
        ?string $bypassToken = null
    ): int {
        $boardUri = (string) $board['board_uri'];
        $settings = $board['settings'] ?? [];

        if ((int) ($board['locked'] ?? 0) === 1 && !RoleOps::canModerateBoard($board, $user)) {
            throw new \RuntimeException('This board is locked.');
        }

        if ($this->banOps !== null) {
            $this->banOps->enforcePostingBans($boardUri, $ip, $bypassToken);
        } else {
            $this->checkBan($boardUri, $ip);
        }

        // Captcha check if board captcha_mode >= 1 (1 = threads only, 2 = all posts)
        if ((int) $board['captcha_mode'] >= 1) {
            if (!$this->captchaOps->verify($cookieCaptchaId, (string) ($params['captcha'] ?? ''))) {
                throw new \RuntimeException('Invalid or expired captcha.');
            }
        }

        if ($this->addonOps !== null) {
            $params = $this->addonOps->runBeforePost(array_merge($params, [
                'type' => 'thread',
                'boardUri' => $boardUri,
                'ip' => $ip,
                'user' => $user,
            ]));
        }

        if ($this->addonOps !== null) {
            $params = $this->addonOps->runBeforePost(array_merge($params, [
                'type' => 'reply',
                'boardUri' => $boardUri,
                'threadId' => $threadId,
                'ip' => $ip,
                'user' => $user,
            ]));
        }

        $maxMsgLen = (int) ($this->config['max_message_length'] ?? 4096);
        $rawMessage = trim((string) ($params['message'] ?? ''));
        if ($rawMessage === '') {
            throw new \InvalidArgumentException('A message is mandatory.');
        }
        if (mb_strlen($rawMessage, 'UTF-8') > $maxMsgLen) {
            throw new \InvalidArgumentException('Message exceeds maximum length.');
        }

        $isTextBoard = in_array('textBoard', $settings, true);
        $globalSpoiler = !empty($params['spoiler']);
        $uploadedFiles = $isTextBoard ? [] : $this->mediaOps->processUploads($board, $apiFiles, $phpFiles, $globalSpoiler);
        if ($this->banOps !== null && $uploadedFiles !== []) {
            $this->banOps->enforceHashBans($boardUri, $uploadedFiles);
        }

        if (!$isTextBoard && in_array('requireThreadFile', $settings, true) && $uploadedFiles === []) {
            throw new \InvalidArgumentException('At least one file is required to create a thread on this board.');
        }

        $forceAnon = in_array('forceAnonymity', $settings, true);
        $rawName = $forceAnon ? '' : mb_substr(trim((string) ($params['name'] ?? '')), 0, 32, 'UTF-8');
        $defaultAnon = (string) ($board['anonymous_name'] ?: ($this->config['default_anonymous'] ?? 'Anonymous'));
        $nameInfo = $this->markdown->processNameAndTripcode($rawName, $defaultAnon);

        $signedRole = $this->resolveSignedRole($board, $user, $nameInfo['wishesToSign'] || !empty($params['roleSignature']));

        $subject = mb_substr(trim((string) ($params['subject'] ?? '')), 0, 128, 'UTF-8');
        $email = mb_substr(trim((string) ($params['email'] ?? '')), 0, 64, 'UTF-8');
        $password = mb_substr(trim((string) ($params['password'] ?? '')), 0, 8, 'UTF-8');

        $filteredMessage = $this->markdown->applyFilters($boardUri, $rawMessage, $maxMsgLen);
        $allowCode = in_array('allowCode', $settings, true);
        $renderedMarkdown = $this->markdown->render($filteredMessage, $boardUri, $allowCode, false);

        $flagInfo = $this->resolveBoardFlag($boardUri, $params['flag'] ?? null);
        $ipHash = hash('sha256', $ip . '|' . (string) ($board['ip_salt'] ?? ''));

        $threadId = $this->db->transaction(function (Db $db) use (
            $boardUri,
            $board,
            $settings,
            $subject,
            $nameInfo,
            $email,
            $signedRole,
            $filteredMessage,
            $renderedMarkdown,
            $password,
            $ip,
            $ipHash,
            $flagInfo,
            $uploadedFiles
        ): int {
            $db->execute('UPDATE boards SET last_post_id = last_post_id + 1, post_count = post_count + 1 WHERE board_uri = ?', [$boardUri]);
            $nextId = (int) $db->fetchColumn('SELECT last_post_id FROM boards WHERE board_uri = ?', [$boardUri]);

            $posterId = in_array('disableIds', $settings, true)
                ? null
                : $this->computePosterId($ip, (string) $board['ip_salt'], $nextId);

            $now = gmdate('Y-m-d H:i:s');
            $db->execute(
                'INSERT INTO threads (
                    board_uri, thread_id, subject, name, email, signed_role,
                    message, markdown, password, poster_id, ip, ip_hash,
                    flag, flag_name,
                    post_count, file_count, last_bump, created_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)',
                [
                    $boardUri,
                    $nextId,
                    $subject !== '' ? $subject : null,
                    $nameInfo['name'],
                    $email !== '' ? $email : null,
                    $signedRole,
                    $filteredMessage,
                    $renderedMarkdown,
                    $password !== '' ? $password : null,
                    $posterId,
                    $ip,
                    $ipHash,
                    $flagInfo['flag'],
                    $flagInfo['flag_name'],
                    count($uploadedFiles),
                    $now,
                    $now,
                ]
            );

            if ($uploadedFiles !== []) {
                $this->mediaOps->attachToPosting($boardUri, $nextId, $nextId, $uploadedFiles);
            }

            return $nextId;
        });

        $this->pruneOldThreads($board);
        $this->refreshBoardStats($boardUri);
        $this->graphOps?->incrementCurrentHour();
        $this->addonOps?->runAfterPost([
            'type' => 'thread',
            'boardUri' => $boardUri,
            'threadId' => $threadId,
            'postId' => $threadId,
            'message' => $filteredMessage,
            'ip' => $ip,
        ]);

        return $threadId;
    }

    /**
     * Posts a reply to an existing thread, handling sage, bump limit, and cyclic threads.
     *
     * @param array<string, mixed> $board
     * @param array<string, mixed> $params
     * @param list<array<string, mixed>> $apiFiles
     * @param array<string, mixed> $phpFiles
     * @param array<string, mixed>|null $user
     */
    public function createReply(
        array $board,
        int $threadId,
        array $params,
        array $apiFiles,
        array $phpFiles,
        ?array $user,
        string $ip,
        ?string $cookieCaptchaId,
        ?string $bypassToken = null
    ): int {
        $boardUri = (string) $board['board_uri'];
        $settings = $board['settings'] ?? [];

        if ((int) ($board['locked'] ?? 0) === 1 && !RoleOps::canModerateBoard($board, $user)) {
            throw new \RuntimeException('This board is locked.');
        }

        if ($this->banOps !== null) {
            $this->banOps->enforcePostingBans($boardUri, $ip, $bypassToken);
        } else {
            $this->checkBan($boardUri, $ip);
        }

        $thread = $this->db->fetchOne(
            'SELECT * FROM threads WHERE board_uri = ? AND thread_id = ?',
            [$boardUri, $threadId]
        );
        if ($thread === null) {
            throw new \RuntimeException('Thread not found.');
        }
        if ((int) $thread['locked'] === 1 || (int) $thread['archived'] === 1) {
            throw new \RuntimeException('This thread is locked.');
        }

        // Captcha check if board captcha_mode >= 2 (all posts)
        if ((int) $board['captcha_mode'] >= 2) {
            if (!$this->captchaOps->verify($cookieCaptchaId, (string) ($params['captcha'] ?? ''))) {
                throw new \RuntimeException('Invalid or expired captcha.');
            }
        }

        $maxMsgLen = (int) ($this->config['max_message_length'] ?? 4096);
        $rawMessage = trim((string) ($params['message'] ?? ''));
        if (mb_strlen($rawMessage, 'UTF-8') > $maxMsgLen) {
            throw new \InvalidArgumentException('Message exceeds maximum length.');
        }

        $isTextBoard = in_array('textBoard', $settings, true);
        $globalSpoiler = !empty($params['spoiler']);
        $uploadedFiles = $isTextBoard ? [] : $this->mediaOps->processUploads($board, $apiFiles, $phpFiles, $globalSpoiler);
        if ($this->banOps !== null && $uploadedFiles !== []) {
            $this->banOps->enforceHashBans($boardUri, $uploadedFiles);
        }

        if ($rawMessage === '' && $uploadedFiles === []) {
            throw new \InvalidArgumentException('A message or a file is mandatory.');
        }

        $forceAnon = in_array('forceAnonymity', $settings, true);
        $rawName = $forceAnon ? '' : mb_substr(trim((string) ($params['name'] ?? '')), 0, 32, 'UTF-8');
        $defaultAnon = (string) ($board['anonymous_name'] ?: ($this->config['default_anonymous'] ?? 'Anonymous'));
        $nameInfo = $this->markdown->processNameAndTripcode($rawName, $defaultAnon);

        $signedRole = $this->resolveSignedRole($board, $user, $nameInfo['wishesToSign'] || !empty($params['roleSignature']));

        $subject = mb_substr(trim((string) ($params['subject'] ?? '')), 0, 128, 'UTF-8');
        $email = mb_substr(trim((string) ($params['email'] ?? '')), 0, 64, 'UTF-8');
        $password = mb_substr(trim((string) ($params['password'] ?? '')), 0, 8, 'UTF-8');

        $filteredMessage = $this->markdown->applyFilters($boardUri, $rawMessage, $maxMsgLen);
        $allowCode = in_array('allowCode', $settings, true);
        $renderedMarkdown = $this->markdown->render($filteredMessage, $boardUri, $allowCode, false);

        $flagInfo = $this->resolveBoardFlag($boardUri, $params['flag'] ?? null);
        $ipHash = hash('sha256', $ip . '|' . (string) ($board['ip_salt'] ?? ''));

        $postId = $this->db->transaction(function (Db $db) use (
            $boardUri,
            $board,
            $thread,
            $threadId,
            $settings,
            $subject,
            $nameInfo,
            $email,
            $signedRole,
            $filteredMessage,
            $renderedMarkdown,
            $password,
            $ip,
            $ipHash,
            $flagInfo,
            $uploadedFiles
        ): int {
            $db->execute('UPDATE boards SET last_post_id = last_post_id + 1, post_count = post_count + 1 WHERE board_uri = ?', [$boardUri]);
            $nextId = (int) $db->fetchColumn('SELECT last_post_id FROM boards WHERE board_uri = ?', [$boardUri]);

            $posterId = in_array('disableIds', $settings, true)
                ? null
                : $this->computePosterId($ip, (string) $board['ip_salt'], $threadId);

            $now = gmdate('Y-m-d H:i:s');
            $db->execute(
                'INSERT INTO posts (
                    board_uri, thread_id, post_id, subject, name, email, signed_role,
                    message, markdown, password, poster_id, ip, ip_hash,
                    flag, flag_name, created_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $boardUri,
                    $threadId,
                    $nextId,
                    $subject !== '' ? $subject : null,
                    $nameInfo['name'],
                    $email !== '' ? $email : null,
                    $signedRole,
                    $filteredMessage,
                    $renderedMarkdown,
                    $password !== '' ? $password : null,
                    $posterId,
                    $ip,
                    $ipHash,
                    $flagInfo['flag'],
                    $flagInfo['flag_name'],
                    $now,
                ]
            );

            if ($uploadedFiles !== []) {
                $this->mediaOps->attachToPosting($boardUri, $threadId, $nextId, $uploadedFiles);
            }

            $newPostCount = (int) $thread['post_count'] + 1;
            $newFileCount = (int) $thread['file_count'] + count($uploadedFiles);
            $bumpLimit = (int) ($board['auto_sage_limit'] ?: $this->config['default_bump_limit']);
            $isSage = strtolower($email) === 'sage';
            $isCyclic = (int) $thread['cyclic'] === 1;
            $hitBumpLimit = !$isCyclic && $newPostCount >= $bumpLimit;

            $maxBumpAgeDays = (int) ($board['max_bump_age'] ?? 0);
            $tooOldToBump = false;
            if (!$isCyclic && $maxBumpAgeDays > 0) {
                $createdTs = strtotime((string) $thread['created_at'] . ' UTC') ?: time();
                if ((time() - $createdTs) > ($maxBumpAgeDays * 86400)) {
                    $tooOldToBump = true;
                }
            }

            $shouldBump = !$isSage && (int) $thread['auto_sage'] === 0 && !$hitBumpLimit && !$tooOldToBump;
            $newAutoSage = ($hitBumpLimit || (int) $thread['auto_sage'] === 1) ? 1 : 0;

            if ($shouldBump) {
                $db->execute(
                    'UPDATE threads SET post_count = ?, file_count = ?, auto_sage = ?, last_bump = ?
                     WHERE board_uri = ? AND thread_id = ?',
                    [$newPostCount, $newFileCount, $newAutoSage, $now, $boardUri, $threadId]
                );
            } else {
                $db->execute(
                    'UPDATE threads SET post_count = ?, file_count = ?, auto_sage = ?
                     WHERE board_uri = ? AND thread_id = ?',
                    [$newPostCount, $newFileCount, $newAutoSage, $boardUri, $threadId]
                );
            }

            // Cyclic thread: prune oldest reply if over bump limit
            if ($isCyclic && $newPostCount > $bumpLimit) {
                $oldest = $db->fetchOne(
                    'SELECT post_id FROM posts WHERE board_uri = ? AND thread_id = ? ORDER BY post_id ASC LIMIT 1',
                    [$boardUri, $threadId]
                );
                if ($oldest !== null) {
                    $oldPid = (int) $oldest['post_id'];
                    $this->mediaOps->removeFilesForPosting($boardUri, $oldPid, true);
                    $db->execute('DELETE FROM posts WHERE board_uri = ? AND post_id = ?', [$boardUri, $oldPid]);
                    $db->execute(
                        'UPDATE threads SET post_count = GREATEST(0, post_count - 1) WHERE board_uri = ? AND thread_id = ?',
                        [$boardUri, $threadId]
                    );
                }
            }

            return $nextId;
        });

        $this->refreshBoardStats($boardUri);
        $this->graphOps?->incrementCurrentHour();
        $this->addonOps?->runAfterPost([
            'type' => 'reply',
            'boardUri' => $boardUri,
            'threadId' => $threadId,
            'postId' => $postId,
            'message' => $filteredMessage,
            'ip' => $ip,
        ]);
        return $postId;
    }

    /**
     * Deletes selected threads/posts or only their uploaded files.
     *
     * @param list<array{board: string, thread: int|string, post?: int|string}> $postings
     * @param array<string, mixed>|null $user
     * @return array{removedThreads: int, removedPosts: int}
     */
    public function deleteContent(
        array $postings,
        ?string $password,
        bool $deleteUploadsOnly,
        bool $deleteMediaFromDisk,
        ?array $user
    ): array {
        $removedThreads = 0;
        $removedPosts = 0;
        $password = trim((string) $password);
        $touchedBoards = [];

        foreach ($postings as $item) {
            $boardUri = (string) ($item['board'] ?? '');
            $threadId = (int) ($item['thread'] ?? 0);
            $postId = isset($item['post']) && $item['post'] !== '' ? (int) $item['post'] : null;

            if ($boardUri === '' || $threadId <= 0) {
                continue;
            }

            $board = $this->boardOps->getBoard($boardUri);
            if ($board === null) {
                continue;
            }

            $isStaff = $this->boardOps->canManageBoard($board, $user);
            if (!$isStaff && in_array('blockDeletion', $board['settings'], true)) {
                continue;
            }

            $allowDiskDelete = $deleteMediaFromDisk && $isStaff;

            if ($postId === null || $postId === $threadId) {
                // Target is a thread (OP)
                $thread = $this->db->fetchOne(
                    'SELECT thread_id, password FROM threads WHERE board_uri = ? AND thread_id = ?',
                    [$boardUri, $threadId]
                );
                if ($thread === null) {
                    continue;
                }
                if (!$isStaff && ($password === '' || (string) $thread['password'] !== $password)) {
                    continue;
                }

                if ($deleteUploadsOnly) {
                    $removed = $this->mediaOps->removeFilesForPosting($boardUri, $threadId, $allowDiskDelete);
                    if ($removed > 0) {
                        $this->db->execute(
                            'UPDATE threads SET file_count = GREATEST(0, file_count - ?) WHERE board_uri = ? AND thread_id = ?',
                            [$removed, $boardUri, $threadId]
                        );
                    }
                } else {
                    $this->mediaOps->removeFilesForThread($boardUri, $threadId, true);
                    $this->db->execute(
                        'DELETE FROM threads WHERE board_uri = ? AND thread_id = ?',
                        [$boardUri, $threadId]
                    );
                    $removedThreads++;
                }
                $touchedBoards[$boardUri] = true;
            } else {
                // Target is a reply post
                $post = $this->db->fetchOne(
                    'SELECT post_id, password FROM posts WHERE board_uri = ? AND thread_id = ? AND post_id = ?',
                    [$boardUri, $threadId, $postId]
                );
                if ($post === null) {
                    continue;
                }
                if (!$isStaff && ($password === '' || (string) $post['password'] !== $password)) {
                    continue;
                }

                if ($deleteUploadsOnly) {
                    $removed = $this->mediaOps->removeFilesForPosting($boardUri, $postId, $allowDiskDelete);
                    if ($removed > 0) {
                        $this->db->execute(
                            'UPDATE threads SET file_count = GREATEST(0, file_count - ?) WHERE board_uri = ? AND thread_id = ?',
                            [$removed, $boardUri, $threadId]
                        );
                    }
                } else {
                    $removedFiles = $this->mediaOps->removeFilesForPosting($boardUri, $postId, true);
                    $this->db->execute(
                        'DELETE FROM posts WHERE board_uri = ? AND post_id = ?',
                        [$boardUri, $postId]
                    );
                    $this->db->execute(
                        'UPDATE threads SET post_count = GREATEST(0, post_count - 1), file_count = GREATEST(0, file_count - ?)
                         WHERE board_uri = ? AND thread_id = ?',
                        [$removedFiles, $boardUri, $threadId]
                    );
                    $removedPosts++;
                }
                $touchedBoards[$boardUri] = true;
            }
        }

        foreach (array_keys($touchedBoards) as $bUri) {
            $this->refreshBoardStats($bUri);
        }

        return [
            'removedThreads' => $removedThreads,
            'removedPosts' => $removedPosts,
        ];
    }

    /**
     * @param list<array{board: string, thread: int|string, post?: int|string}> $postings
     */
    public function reportContent(
        array $postings,
        string $reason,
        bool $isGlobal,
        string $ip,
        ?string $cookieCaptchaId,
        ?string $captchaInput
    ): int {
        if ((int) ($this->config['default_captcha_mode'] ?? 0) > 0) {
            if (!$this->captchaOps->verify($cookieCaptchaId, $captchaInput)) {
                throw new \RuntimeException('Invalid or expired captcha.');
            }
        }

        $reason = mb_substr(trim($reason), 0, 255, 'UTF-8');
        $count = 0;

        foreach ($postings as $item) {
            $boardUri = (string) ($item['board'] ?? '');
            $threadId = (int) ($item['thread'] ?? 0);
            $postId = isset($item['post']) && $item['post'] !== '' ? (int) $item['post'] : null;

            if ($boardUri === '' || $threadId <= 0) {
                continue;
            }

            $this->db->execute(
                'INSERT INTO reports (board_uri, thread_id, post_id, reason, is_global, reporter_ip)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$boardUri, $threadId, $postId, $reason, $isGlobal ? 1 : 0, $ip]
            );
            $count++;
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $user
     */
    public function changeThreadSettings(
        string $boardUri,
        int $threadId,
        bool $pin,
        bool $lock,
        bool $cyclic,
        array $user
    ): void {
        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        if (!$this->boardOps->canManageBoard($board, $user)) {
            throw new \RuntimeException('denied');
        }

        $this->db->execute(
            'UPDATE threads SET pinned = ?, locked = ?, cyclic = ? WHERE board_uri = ? AND thread_id = ?',
            [$pin ? 1 : 0, $lock ? 1 : 0, $cyclic ? 1 : 0, $boardUri, $threadId]
        );
    }

    /**
     * @param list<int> $reportIds
     * @param array<string, mixed> $user
     */
    public function closeReports(array $reportIds, bool $deleteContent, array $user): int
    {
        $closed = 0;
        $now = gmdate('Y-m-d H:i:s');

        foreach ($reportIds as $rid) {
            $report = $this->db->fetchOne('SELECT * FROM reports WHERE id = ? AND closed_at IS NULL', [$rid]);
            if ($report === null) {
                continue;
            }
            $board = $this->boardOps->getBoard((string) $report['board_uri']);
            if ($board === null || !$this->boardOps->canManageBoard($board, $user)) {
                continue;
            }

            if ($deleteContent) {
                $this->deleteContent([[
                    'board' => (string) $report['board_uri'],
                    'thread' => (int) $report['thread_id'],
                    'post' => $report['post_id'] !== null ? (int) $report['post_id'] : null,
                ]], null, false, false, $user);
            }

            $this->db->execute(
                'UPDATE reports SET closed_by = ?, closed_at = ? WHERE id = ?',
                [$user['login'], $now, $rid]
            );
            $closed++;
        }

        return $closed;
    }

    /**
     * @param array<string, mixed> $board
     */
    private function pruneOldThreads(array $board): void
    {
        $boardUri = (string) $board['board_uri'];
        $maxThreads = max(1, (int) ($board['max_thread_count'] ?: $this->config['default_thread_limit']));

        $excess = $this->db->fetchAll(
            'SELECT thread_id FROM threads
             WHERE board_uri = ? AND pinned = 0 AND archived = 0
             ORDER BY last_bump DESC
             LIMIT 1000 OFFSET ' . $maxThreads,
            [$boardUri]
        );

        $boardSettings = $board['settings'] ?? [];
        $autoArchive = in_array('archive', $boardSettings, true) && $this->archiveOps !== null;

        foreach ($excess as $row) {
            $tid = (int) $row['thread_id'];
            if ($autoArchive) {
                $this->archiveOps->archiveThread($boardUri, $tid, null);
                continue;
            }
            $this->mediaOps->removeFilesForThread($boardUri, $tid, true);
            $this->db->execute('DELETE FROM threads WHERE board_uri = ? AND thread_id = ?', [$boardUri, $tid]);
        }
    }

    private function refreshBoardStats(string $boardUri): void
    {
        $pph = (int) $this->db->fetchColumn(
            'SELECT (
                (SELECT COUNT(*) FROM threads WHERE board_uri = ? AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 HOUR) +
                (SELECT COUNT(*) FROM posts WHERE board_uri = ? AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 HOUR)
            )',
            [$boardUri, $boardUri]
        );

        $uniqueIps = (int) $this->db->fetchColumn(
            'SELECT COUNT(DISTINCT ip) FROM (
                SELECT ip FROM threads WHERE board_uri = ? AND created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
                UNION
                SELECT ip FROM posts WHERE board_uri = ? AND created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
            ) t WHERE ip IS NOT NULL',
            [$boardUri, $boardUri]
        );

        $this->db->execute(
            'UPDATE boards SET posts_per_hour = ?, unique_ips = ? WHERE board_uri = ?',
            [$pph, $uniqueIps, $boardUri]
        );
    }

    private function checkBan(string $boardUri, string $ip): void
    {
        $ban = $this->db->fetchOne(
            'SELECT * FROM bans
             WHERE ip = ? AND (board_uri IS NULL OR board_uri = ?) AND expires_at > UTC_TIMESTAMP()
             ORDER BY expires_at DESC LIMIT 1',
            [$ip, $boardUri]
        );
        if ($ban !== null) {
            throw new \RuntimeException('You are banned from /' . $boardUri . '/. Reason: ' . $ban['reason']);
        }
    }

    /**
     * @param array<string, mixed> $board
     * @param array<string, mixed>|null $user
     */
    private function resolveSignedRole(array $board, ?array $user, bool $wishesToSign): ?string
    {
        if ($user === null) {
            return null;
        }
        $alwaysSign = in_array('alwaysSignRole', $user['settings'] ?? [], true);
        if (!$wishesToSign && !$alwaysSign) {
            return null;
        }
        if ((string) $board['owner'] === (string) $user['login']) {
            return 'Board Owner';
        }
        if (in_array((string) $user['login'], $board['volunteers'] ?? [], true)) {
            return 'Board Volunteer';
        }
        if ((int) $user['global_role'] <= AccountOps::ROLE_GLOBAL_JANITOR) {
            return AccountOps::getRoleLabel((int) $user['global_role']);
        }
        return null;
    }

    private function computePosterId(string $ip, string $salt, int $threadId): string
    {
        return substr(hash('sha256', $ip . '|' . $salt . '|' . $threadId), 0, 6);
    }

    /**
     * @return array{flag: ?string, flag_name: ?string}
     */
    private function resolveBoardFlag(string $boardUri, mixed $flagParam): array
    {
        $fid = is_scalar($flagParam) ? (int) $flagParam : 0;
        if ($fid <= 0) {
            return ['flag' => null, 'flag_name' => null];
        }
        $row = $this->db->fetchOne(
            'SELECT name, filename FROM flags WHERE id = ? AND board_uri = ?',
            [$fid, $boardUri]
        );
        if ($row === null) {
            return ['flag' => null, 'flag_name' => null];
        }
        return [
            'flag' => '/.flags/' . basename((string) $row['filename']),
            'flag_name' => (string) $row['name'],
        ];
    }
}
