<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Thread & post moderation operations:
 * - Thread settings (lock, pin, cyclic, auto-sage)
 * - Post/thread editing (/edit.js, /saveEdit.js)
 * - Thread transfer (/transferThread.js) & merge (/mergeThread.js)
 * - Trash bin soft-delete, restore, and purge (/trashBin.js)
 * - Spoil files (/spoilFiles), Delete from IP (/deleteFromIp.js, /deleteFromIpOnBoard)
 * - Staff content actions: ban, ban-delete, ip-deletion, spoil, delete/trash
 */
final class ModOps
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly BoardOps $boardOps,
        private readonly PostingOps $postingOps,
        private readonly MediaOps $mediaOps,
        private readonly Markdown $markdown,
        private readonly BanOps $banOps,
        private readonly LogOps $logOps,
        private readonly array $config
    ) {
    }

    /**
     * Updates thread moderation flags (pin, lock, cyclic, autoSage) and logs the change.
     *
     * @param array<string, mixed> $user
     */
    public function changeThreadSettings(
        string $boardUri,
        int $threadId,
        bool $pin,
        bool $lock,
        bool $cyclic,
        ?bool $autoSage,
        array $user
    ): void {
        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        RoleOps::requireBoardMod($board, $user);

        $thread = $this->db->fetchOne(
            'SELECT thread_id, pinned, locked, cyclic, auto_sage FROM threads WHERE board_uri = ? AND thread_id = ?',
            [$boardUri, $threadId]
        );
        if ($thread === null) {
            throw new \RuntimeException('Thread not found.');
        }

        $finalAutoSage = $autoSage !== null ? ($autoSage ? 1 : 0) : (int) $thread['auto_sage'];

        $this->db->execute(
            'UPDATE threads SET pinned = ?, locked = ?, cyclic = ?, auto_sage = ?
             WHERE board_uri = ? AND thread_id = ?',
            [$pin ? 1 : 0, $lock ? 1 : 0, $cyclic ? 1 : 0, $finalAutoSage, $boardUri, $threadId]
        );

        $this->logOps->record(
            (string) $user['login'],
            false,
            $boardUri,
            'threadSettings',
            sprintf(
                'User %s updated /%s/%d settings (pin=%d, lock=%d, cyclic=%d, autoSage=%d).',
                $user['login'],
                $boardUri,
                $threadId,
                $pin ? 1 : 0,
                $lock ? 1 : 0,
                $cyclic ? 1 : 0,
                $finalAutoSage
            )
        );
    }

    /**
     * Fetches a thread or post for the staff edit page (/edit.js).
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public function getPostingForEdit(string $boardUri, ?int $threadId, ?int $postId, array $user): array
    {
        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        RoleOps::requireBoardMod($board, $user);

        if ($postId !== null && $postId > 0) {
            $post = $this->db->fetchOne(
                'SELECT * FROM posts WHERE board_uri = ? AND post_id = ?',
                [$boardUri, $postId]
            );
            if ($post !== null) {
                return [
                    'isThread' => false,
                    'boardUri' => $boardUri,
                    'threadId' => (int) $post['thread_id'],
                    'postId' => (int) $post['post_id'],
                    'subject' => (string) ($post['subject'] ?? ''),
                    'message' => (string) ($post['message'] ?? ''),
                ];
            }
        }

        $tid = $threadId ?: $postId;
        if ($tid !== null && $tid > 0) {
            $thread = $this->db->fetchOne(
                'SELECT * FROM threads WHERE board_uri = ? AND thread_id = ?',
                [$boardUri, $tid]
            );
            if ($thread !== null) {
                return [
                    'isThread' => true,
                    'boardUri' => $boardUri,
                    'threadId' => (int) $thread['thread_id'],
                    'postId' => null,
                    'subject' => (string) ($thread['subject'] ?? ''),
                    'message' => (string) ($thread['message'] ?? ''),
                ];
            }
        }

        throw new \RuntimeException('Posting not found.');
    }

    /**
     * Saves a staff edit to a thread or post (/saveEdit.js).
     *
     * @param array<string, mixed> $user
     */
    public function saveEdit(
        string $boardUri,
        ?int $threadId,
        ?int $postId,
        string $subject,
        string $message,
        array $user
    ): int {
        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        RoleOps::requireBoardMod($board, $user);

        $maxMsgLen = (int) ($this->config['max_message_length'] ?? 4096);
        $cleanMessage = mb_substr(trim($message), 0, $maxMsgLen, 'UTF-8');
        $cleanSubject = mb_substr(trim($subject), 0, 128, 'UTF-8');
        $allowCode = in_array('allowCode', $board['settings'] ?? [], true);
        $rendered = $this->markdown->render($cleanMessage, $boardUri, $allowCode, false);
        $now = gmdate('Y-m-d H:i:s');

        if ($postId !== null && $postId > 0) {
            $post = $this->db->fetchOne(
                'SELECT thread_id FROM posts WHERE board_uri = ? AND post_id = ?',
                [$boardUri, $postId]
            );
            if ($post !== null) {
                $this->db->execute(
                    'UPDATE posts SET subject = ?, message = ?, markdown = ?, last_edit_time = ?, last_edit_login = ?
                     WHERE board_uri = ? AND post_id = ?',
                    [$cleanSubject !== '' ? $cleanSubject : null, $cleanMessage, $rendered, $now, (string) $user['login'], $boardUri, $postId]
                );
                $this->logOps->record(
                    (string) $user['login'],
                    false,
                    $boardUri,
                    'edit',
                    sprintf('User %s edited post /%s/%d.', $user['login'], $boardUri, $postId)
                );
                return (int) $post['thread_id'];
            }
        }

        $tid = (int) ($threadId ?: $postId);
        $thread = $this->db->fetchOne(
            'SELECT thread_id FROM threads WHERE board_uri = ? AND thread_id = ?',
            [$boardUri, $tid]
        );
        if ($thread === null) {
            throw new \RuntimeException('Posting not found.');
        }

        $this->db->execute(
            'UPDATE threads SET subject = ?, message = ?, markdown = ?, last_edit_time = ?, last_edit_login = ?
             WHERE board_uri = ? AND thread_id = ?',
            [$cleanSubject !== '' ? $cleanSubject : null, $cleanMessage, $rendered, $now, (string) $user['login'], $boardUri, $tid]
        );
        $this->logOps->record(
            (string) $user['login'],
            false,
            $boardUri,
            'edit',
            sprintf('User %s edited thread /%s/%d.', $user['login'], $boardUri, $tid)
        );
        return $tid;
    }

    /**
     * Transfers a thread and all its replies + files from one board to another (/transferThread.js).
     *
     * @param array<string, mixed> $user
     * @return int The new thread_id on the destination board
     */
    public function transferThread(string $sourceBoardUri, int $threadId, string $destBoardUri, array $user): int
    {
        if ($sourceBoardUri === $destBoardUri) {
            throw new \InvalidArgumentException('Destination board must differ from source board.');
        }

        $srcBoard = $this->boardOps->getBoard($sourceBoardUri);
        $dstBoard = $this->boardOps->getBoard($destBoardUri);
        if ($srcBoard === null || $dstBoard === null) {
            throw new \RuntimeException('Source or destination board not found.');
        }

        RoleOps::requireBoardMod($srcBoard, $user);
        RoleOps::requireBoardMod($dstBoard, $user);

        $thread = $this->db->fetchOne(
            'SELECT * FROM threads WHERE board_uri = ? AND thread_id = ?',
            [$sourceBoardUri, $threadId]
        );
        if ($thread === null) {
            throw new \RuntimeException('Thread not found.');
        }

        $replies = $this->db->fetchAll(
            'SELECT * FROM posts WHERE board_uri = ? AND thread_id = ? ORDER BY post_id ASC',
            [$sourceBoardUri, $threadId]
        );
        $files = $this->db->fetchAll(
            'SELECT * FROM post_files WHERE board_uri = ? AND thread_id = ? ORDER BY id ASC',
            [$sourceBoardUri, $threadId]
        );

        $newThreadId = $this->db->transaction(function (Db $db) use (
            $sourceBoardUri,
            $destBoardUri,
            $threadId,
            $thread,
            $replies,
            $files
        ): int {
            $db->execute(
                'UPDATE boards SET last_post_id = last_post_id + 1, post_count = post_count + 1 WHERE board_uri = ?',
                [$destBoardUri]
            );
            $newTid = (int) $db->fetchColumn('SELECT last_post_id FROM boards WHERE board_uri = ?', [$destBoardUri]);

            $idMap = [$threadId => $newTid];

            $db->execute(
                'INSERT INTO threads (
                    board_uri, thread_id, subject, name, email, signed_role,
                    message, markdown, password, poster_id, ip, ip_hash,
                    flag, flag_name, flag_code, ban_message,
                    pinned, locked, cyclic, auto_sage, archived, trash,
                    post_count, file_count, last_bump, last_edit_time, last_edit_login, created_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $destBoardUri,
                    $newTid,
                    $thread['subject'],
                    $thread['name'],
                    $thread['email'],
                    $thread['signed_role'],
                    $thread['message'],
                    $thread['markdown'],
                    $thread['password'],
                    $thread['poster_id'],
                    $thread['ip'],
                    $thread['ip_hash'] ?? null,
                    $thread['flag'],
                    $thread['flag_name'],
                    $thread['flag_code'],
                    $thread['ban_message'],
                    (int) $thread['pinned'],
                    (int) $thread['locked'],
                    (int) $thread['cyclic'],
                    (int) $thread['auto_sage'],
                    (int) $thread['archived'],
                    (int) ($thread['trash'] ?? 0),
                    (int) $thread['post_count'],
                    (int) $thread['file_count'],
                    $thread['last_bump'],
                    $thread['last_edit_time'],
                    $thread['last_edit_login'],
                    $thread['created_at'],
                ]
            );

            foreach ($replies as $rep) {
                $db->execute(
                    'UPDATE boards SET last_post_id = last_post_id + 1, post_count = post_count + 1 WHERE board_uri = ?',
                    [$destBoardUri]
                );
                $newPid = (int) $db->fetchColumn('SELECT last_post_id FROM boards WHERE board_uri = ?', [$destBoardUri]);
                $idMap[(int) $rep['post_id']] = $newPid;

                $db->execute(
                    'INSERT INTO posts (
                        board_uri, thread_id, post_id, subject, name, email, signed_role,
                        message, markdown, password, poster_id, ip, ip_hash,
                        flag, flag_name, flag_code, ban_message, trash,
                        last_edit_time, last_edit_login, created_at
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $destBoardUri,
                        $newTid,
                        $newPid,
                        $rep['subject'],
                        $rep['name'],
                        $rep['email'],
                        $rep['signed_role'],
                        $rep['message'],
                        $rep['markdown'],
                        $rep['password'],
                        $rep['poster_id'],
                        $rep['ip'],
                        $rep['ip_hash'] ?? null,
                        $rep['flag'],
                        $rep['flag_name'],
                        $rep['flag_code'],
                        $rep['ban_message'],
                        (int) ($rep['trash'] ?? 0),
                        $rep['last_edit_time'],
                        $rep['last_edit_login'],
                        $rep['created_at'],
                    ]
                );
            }

            foreach ($files as $pf) {
                $oldPid = (int) $pf['post_id'];
                $mappedPid = $idMap[$oldPid] ?? $newTid;
                $db->execute(
                    'UPDATE post_files SET board_uri = ?, thread_id = ?, post_id = ? WHERE id = ?',
                    [$destBoardUri, $newTid, $mappedPid, (int) $pf['id']]
                );
            }

            $db->execute('DELETE FROM threads WHERE board_uri = ? AND thread_id = ?', [$sourceBoardUri, $threadId]);
            return $newTid;
        });

        $this->logOps->record(
            (string) $user['login'],
            RoleOps::isGlobalStaff($user),
            $sourceBoardUri,
            'threadTransfer',
            sprintf('User %s transferred /%s/%d to /%s/%d.', $user['login'], $sourceBoardUri, $threadId, $destBoardUri, $newThreadId)
        );

        return $newThreadId;
    }

    /**
     * Merges a source thread (OP + replies) as replies into a destination thread on the same board (/mergeThread.js).
     *
     * @param array<string, mixed> $user
     */
    public function mergeThread(string $boardUri, int $sourceThreadId, int $destThreadId, array $user): void
    {
        if ($sourceThreadId === $destThreadId) {
            throw new \InvalidArgumentException('Cannot merge a thread into itself.');
        }

        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        RoleOps::requireBoardMod($board, $user);

        $src = $this->db->fetchOne('SELECT * FROM threads WHERE board_uri = ? AND thread_id = ?', [$boardUri, $sourceThreadId]);
        $dst = $this->db->fetchOne('SELECT * FROM threads WHERE board_uri = ? AND thread_id = ?', [$boardUri, $destThreadId]);
        if ($src === null || $dst === null) {
            throw new \RuntimeException('Source or destination thread not found.');
        }

        $this->db->transaction(function (Db $db) use ($boardUri, $sourceThreadId, $destThreadId, $src): void {
            // Convert source OP into a reply in destination thread
            $db->execute(
                'INSERT INTO posts (
                    board_uri, thread_id, post_id, subject, name, email, signed_role,
                    message, markdown, password, poster_id, ip, ip_hash,
                    flag, flag_name, flag_code, ban_message, trash,
                    last_edit_time, last_edit_login, created_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $boardUri,
                    $destThreadId,
                    $sourceThreadId,
                    $src['subject'],
                    $src['name'],
                    $src['email'],
                    $src['signed_role'],
                    $src['message'],
                    $src['markdown'],
                    $src['password'],
                    $src['poster_id'],
                    $src['ip'],
                    $src['ip_hash'] ?? null,
                    $src['flag'],
                    $src['flag_name'],
                    $src['flag_code'],
                    $src['ban_message'],
                    (int) ($src['trash'] ?? 0),
                    $src['last_edit_time'],
                    $src['last_edit_login'],
                    $src['created_at'],
                ]
            );

            // Re-parent all source replies & files to destination thread
            $db->execute(
                'UPDATE posts SET thread_id = ? WHERE board_uri = ? AND thread_id = ?',
                [$destThreadId, $boardUri, $sourceThreadId]
            );
            $db->execute(
                'UPDATE post_files SET thread_id = ? WHERE board_uri = ? AND thread_id = ?',
                [$destThreadId, $boardUri, $sourceThreadId]
            );

            // Delete now-empty source thread shell
            $db->execute('DELETE FROM threads WHERE board_uri = ? AND thread_id = ?', [$boardUri, $sourceThreadId]);

            // Recompute destination thread counts
            $newPosts = (int) $db->fetchColumn(
                'SELECT COUNT(*) FROM posts WHERE board_uri = ? AND thread_id = ? AND trash = 0',
                [$boardUri, $destThreadId]
            );
            $newFiles = (int) $db->fetchColumn(
                'SELECT COUNT(*) FROM post_files WHERE board_uri = ? AND thread_id = ?',
                [$boardUri, $destThreadId]
            );
            $db->execute(
                'UPDATE threads SET post_count = ?, file_count = ? WHERE board_uri = ? AND thread_id = ?',
                [$newPosts, $newFiles, $boardUri, $destThreadId]
            );
        });

        $this->logOps->record(
            (string) $user['login'],
            false,
            $boardUri,
            'threadMerge',
            sprintf('User %s merged thread /%s/%d into /%s/%d.', $user['login'], $boardUri, $sourceThreadId, $boardUri, $destThreadId)
        );
    }

    /**
     * Marks selected postings' files as spoilered (/spoilFiles).
     *
     * @param list<array{board: string, thread: int|string, post?: int|string}> $postings
     * @param array<string, mixed> $user
     */
    public function spoilFiles(array $postings, array $user): int
    {
        $spoiled = 0;
        foreach ($postings as $item) {
            $boardUri = (string) ($item['board'] ?? '');
            $threadId = (int) ($item['thread'] ?? 0);
            $postId = isset($item['post']) && $item['post'] !== '' ? (int) $item['post'] : $threadId;
            if ($boardUri === '' || $postId <= 0) {
                continue;
            }
            $board = $this->boardOps->getBoard($boardUri);
            if ($board === null || !RoleOps::canModerateBoard($board, $user)) {
                continue;
            }
            $affected = $this->db->execute(
                'UPDATE post_files SET spoiler = 1 WHERE board_uri = ? AND post_id = ?',
                [$boardUri, $postId]
            );
            if ($affected > 0) {
                $spoiled += $affected;
                $this->logOps->record(
                    (string) $user['login'],
                    false,
                    $boardUri,
                    'spoil',
                    sprintf('User %s spoilered %d file(s) on /%s/%d.', $user['login'], $affected, $boardUri, $postId)
                );
            }
        }
        return $spoiled;
    }

    /**
     * Soft-deletes postings into the trash bin (trash = 1) or restores them (trash = 0).
     *
     * @param list<array{board: string, thread: int|string, post?: int|string}> $postings
     * @param array<string, mixed> $user
     * @return array{threads: int, posts: int}
     */
    public function setTrashState(array $postings, bool $toTrash, array $user): array
    {
        $threads = 0;
        $posts = 0;
        $val = $toTrash ? 1 : 0;

        foreach ($postings as $item) {
            $boardUri = (string) ($item['board'] ?? '');
            $threadId = (int) ($item['thread'] ?? 0);
            $postId = isset($item['post']) && $item['post'] !== '' ? (int) $item['post'] : null;
            if ($boardUri === '' || $threadId <= 0) {
                continue;
            }
            $board = $this->boardOps->getBoard($boardUri);
            if ($board === null || !RoleOps::canModerateBoard($board, $user)) {
                continue;
            }

            if ($postId === null || $postId === $threadId) {
                $affected = $this->db->execute(
                    'UPDATE threads SET trash = ? WHERE board_uri = ? AND thread_id = ?',
                    [$val, $boardUri, $threadId]
                );
                if ($affected > 0) {
                    $threads++;
                    $this->logOps->record(
                        (string) $user['login'],
                        false,
                        $boardUri,
                        $toTrash ? 'trash' : 'restore',
                        sprintf('User %s %s thread /%s/%d.', $user['login'], $toTrash ? 'trashed' : 'restored', $boardUri, $threadId)
                    );
                }
            } else {
                $affected = $this->db->execute(
                    'UPDATE posts SET trash = ? WHERE board_uri = ? AND thread_id = ? AND post_id = ?',
                    [$val, $boardUri, $threadId, $postId]
                );
                if ($affected > 0) {
                    $posts++;
                    $delta = $toTrash ? -1 : 1;
                    $this->db->execute(
                        'UPDATE threads SET post_count = GREATEST(0, post_count + ?) WHERE board_uri = ? AND thread_id = ?',
                        [$delta, $boardUri, $threadId]
                    );
                    $this->logOps->record(
                        (string) $user['login'],
                        false,
                        $boardUri,
                        $toTrash ? 'trash' : 'restore',
                        sprintf('User %s %s post /%s/%d.', $user['login'], $toTrash ? 'trashed' : 'restored', $boardUri, $postId)
                    );
                }
            }
        }

        return ['threads' => $threads, 'posts' => $posts];
    }

    /**
     * Lists soft-deleted (trashed) threads and posts for /trashBin.js.
     *
     * @return list<array<string, mixed>>
     */
    public function listTrash(?string $boardUri = null): array
    {
        $items = [];
        if ($boardUri !== null && $boardUri !== '') {
            $threads = $this->db->fetchAll(
                'SELECT *, thread_id AS post_id, 1 AS is_thread FROM threads WHERE board_uri = ? AND trash = 1 ORDER BY created_at DESC LIMIT 200',
                [$boardUri]
            );
            $posts = $this->db->fetchAll(
                'SELECT *, 0 AS is_thread FROM posts WHERE board_uri = ? AND trash = 1 ORDER BY created_at DESC LIMIT 200',
                [$boardUri]
            );
        } else {
            $threads = $this->db->fetchAll(
                'SELECT *, thread_id AS post_id, 1 AS is_thread FROM threads WHERE trash = 1 ORDER BY created_at DESC LIMIT 200'
            );
            $posts = $this->db->fetchAll(
                'SELECT *, 0 AS is_thread FROM posts WHERE trash = 1 ORDER BY created_at DESC LIMIT 200'
            );
        }

        $items = array_merge($threads, $posts);
        usort($items, static fn(array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));
        return $items;
    }

    /**
     * Bans authors of selected postings (and optionally deletes the postings / stamps ban_message).
     *
     * @param list<array{board: string, thread: int|string, post?: int|string}> $postings
     * @param array<string, mixed> $params
     * @param array<string, mixed> $user
     * @return array{banned: int, deletedThreads: int, deletedPosts: int}
     */
    public function banFromPostings(array $postings, array $params, array $user, bool $alsoDelete): array
    {
        $reason = trim((string) ($params['reasonBan'] ?? ($params['reason'] ?? '')));
        $duration = trim((string) ($params['duration'] ?? '1d'));
        $banMessage = trim((string) ($params['banMessage'] ?? ''));
        $isGlobal = !empty($params['globalBan']) || !empty($params['global']);
        $nonBypassable = !empty($params['nonBypassable']);
        $banType = (int) ($params['banType'] ?? 0); // 0=normal, 1=range(broad), 2=range(narrow), 3=warning
        $isWarning = ($banType === 3) || !empty($params['warning']);

        if ($isGlobal) {
            RoleOps::requireGlobalRole($user, RoleOps::ROLE_GLOBAL_VOLUNTEER);
        }

        $banned = 0;
        $seenIps = [];

        foreach ($postings as $item) {
            $boardUri = (string) ($item['board'] ?? '');
            $threadId = (int) ($item['thread'] ?? 0);
            $postId = isset($item['post']) && $item['post'] !== '' ? (int) $item['post'] : null;
            if ($boardUri === '' || $threadId <= 0) {
                continue;
            }

            $board = $this->boardOps->getBoard($boardUri);
            if ($board === null || !RoleOps::canModerateBoard($board, $user)) {
                continue;
            }

            $isThread = ($postId === null || $postId === $threadId);
            $row = $isThread
                ? $this->db->fetchOne('SELECT ip FROM threads WHERE board_uri = ? AND thread_id = ?', [$boardUri, $threadId])
                : $this->db->fetchOne('SELECT ip FROM posts WHERE board_uri = ? AND thread_id = ? AND post_id = ?', [$boardUri, $threadId, $postId]);

            if ($row === null || empty($row['ip'])) {
                continue;
            }

            $ip = (string) $row['ip'];
            $scopeKey = ($isGlobal ? '*' : $boardUri) . '|' . $ip;
            if (!isset($seenIps[$scopeKey])) {
                $seenIps[$scopeKey] = true;
                if ($banType === 1 || $banType === 2) {
                    // Range ban derived from IPv4 octets
                    $octets = explode('.', $ip);
                    $prefix = count($octets) === 4
                        ? ($banType === 1 ? $octets[0] . '.' . $octets[1] : $octets[0] . '.' . $octets[1] . '.' . $octets[2])
                        : $ip;
                    $this->banOps->placeRangeBan($prefix, $isGlobal ? null : $boardUri, $reason, false, $nonBypassable, $user, $this->boardOps);
                } else {
                    $this->banOps->placeIpBan($ip, $isGlobal ? null : $boardUri, $reason, $duration, $user, $isWarning, $nonBypassable);
                }
                $banned++;
            }

            if (!$alsoDelete) {
                $msgText = $banMessage !== '' ? $banMessage : (string) ($this->config['default_ban_message'] ?? '(USER WAS BANNED FOR THIS POST)');
                if ($isThread) {
                    $this->db->execute(
                        'UPDATE threads SET ban_message = ? WHERE board_uri = ? AND thread_id = ?',
                        [$msgText, $boardUri, $threadId]
                    );
                } else {
                    $this->db->execute(
                        'UPDATE posts SET ban_message = ? WHERE board_uri = ? AND post_id = ?',
                        [$msgText, $boardUri, $postId]
                    );
                }
            }
        }

        $deleted = ['removedThreads' => 0, 'removedPosts' => 0];
        if ($alsoDelete && $postings !== []) {
            $deleted = $this->postingOps->deleteContent($postings, null, false, !empty($params['deleteMedia']), $user);
        }

        return [
            'banned' => $banned,
            'deletedThreads' => $deleted['removedThreads'],
            'deletedPosts' => $deleted['removedPosts'],
        ];
    }

    /**
     * Deletes all posts/threads from an IP (either globally or on a specific board).
     * Mirrors /deleteFromIp.js and /deleteFromIpOnBoard.
     *
     * @param array<string, mixed> $user
     * @return array{removedThreads: int, removedPosts: int}
     */
    public function deleteFromIp(string $ip, ?string $boardUri, array $user, bool $deleteMedia = false): array
    {
        $ip = trim($ip);
        if ($ip === '') {
            throw new \InvalidArgumentException('IP is required.');
        }

        $cleanBoard = ($boardUri !== null && trim($boardUri) !== '') ? trim($boardUri) : null;
        if ($cleanBoard === null) {
            RoleOps::requireGlobalRole($user, RoleOps::ROLE_GLOBAL_VOLUNTEER);
            $threads = $this->db->fetchAll('SELECT board_uri, thread_id FROM threads WHERE ip = ?', [$ip]);
            $posts = $this->db->fetchAll('SELECT board_uri, thread_id, post_id FROM posts WHERE ip = ?', [$ip]);
        } else {
            $board = $this->boardOps->getBoard($cleanBoard);
            if ($board === null) {
                throw new \RuntimeException('Board not found.');
            }
            RoleOps::requireBoardMod($board, $user);
            $threads = $this->db->fetchAll('SELECT board_uri, thread_id FROM threads WHERE board_uri = ? AND ip = ?', [$cleanBoard, $ip]);
            $posts = $this->db->fetchAll('SELECT board_uri, thread_id, post_id FROM posts WHERE board_uri = ? AND ip = ?', [$cleanBoard, $ip]);
        }

        $targets = [];
        foreach ($posts as $p) {
            $targets[] = ['board' => (string) $p['board_uri'], 'thread' => (int) $p['thread_id'], 'post' => (int) $p['post_id']];
        }
        foreach ($threads as $t) {
            $targets[] = ['board' => (string) $t['board_uri'], 'thread' => (int) $t['thread_id']];
        }

        $res = $this->postingOps->deleteContent($targets, null, false, $deleteMedia, $user);
        $this->logOps->record(
            (string) $user['login'],
            $cleanBoard === null,
            $cleanBoard,
            'ipDeletion',
            sprintf('User %s deleted %d thread(s) and %d post(s) by IP.', $user['login'], $res['removedThreads'], $res['removedPosts'])
        );
        return $res;
    }

    /**
     * Resolves IPs from selected postings and deletes all content by those IPs (contentActions ip-deletion).
     *
     * @param list<array{board: string, thread: int|string, post?: int|string}> $postings
     * @param array<string, mixed> $user
     * @return array{removedThreads: int, removedPosts: int}
     */
    public function deleteByIpFromPostings(array $postings, bool $globalScope, array $user): array
    {
        $totalThreads = 0;
        $totalPosts = 0;
        $done = [];

        foreach ($postings as $item) {
            $boardUri = (string) ($item['board'] ?? '');
            $threadId = (int) ($item['thread'] ?? 0);
            $postId = isset($item['post']) && $item['post'] !== '' ? (int) $item['post'] : null;
            if ($boardUri === '' || $threadId <= 0) {
                continue;
            }
            $isThread = ($postId === null || $postId === $threadId);
            $row = $isThread
                ? $this->db->fetchOne('SELECT ip FROM threads WHERE board_uri = ? AND thread_id = ?', [$boardUri, $threadId])
                : $this->db->fetchOne('SELECT ip FROM posts WHERE board_uri = ? AND thread_id = ? AND post_id = ?', [$boardUri, $threadId, $postId]);
            if ($row === null || empty($row['ip'])) {
                continue;
            }
            $ip = (string) $row['ip'];
            $scopeBoard = $globalScope ? null : $boardUri;
            $key = ($scopeBoard ?? '*') . '|' . $ip;
            if (isset($done[$key])) {
                continue;
            }
            $done[$key] = true;
            $res = $this->deleteFromIp($ip, $scopeBoard, $user);
            $totalThreads += $res['removedThreads'];
            $totalPosts += $res['removedPosts'];
        }

        return ['removedThreads' => $totalThreads, 'removedPosts' => $totalPosts];
    }
}
