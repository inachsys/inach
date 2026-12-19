<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Thread archiving and searchable archive listing.
 * Mirrors /archiveThread.js, /.api/archiveThread, and /archives.js.
 */
final class ArchiveOps
{
    public function __construct(
        private readonly Db $db,
        private readonly BoardOps $boardOps,
        private readonly LogOps $logOps
    ) {
    }

    /**
     * Archives and locks a thread (staff action or auto-archive on prune).
     *
     * @param array<string, mixed>|null $actor
     */
    public function archiveThread(string $boardUri, int $threadId, ?array $actor = null): void
    {
        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        if ($actor !== null) {
            RoleOps::requireBoardMod($board, $actor);
        }

        $thread = $this->db->fetchOne(
            'SELECT thread_id FROM threads WHERE board_uri = ? AND thread_id = ?',
            [$boardUri, $threadId]
        );
        if ($thread === null) {
            throw new \RuntimeException('Thread not found.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $by = $actor !== null ? (string) $actor['login'] : 'system';

        $this->db->execute(
            'UPDATE threads SET archived = 1, locked = 1, archived_at = ? WHERE board_uri = ? AND thread_id = ?',
            [$now, $boardUri, $threadId]
        );

        $this->db->execute(
            'INSERT INTO archives (board_uri, thread_id, archived_at, archived_by)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE archived_at = VALUES(archived_at), archived_by = VALUES(archived_by)',
            [$boardUri, $threadId, $now, $by]
        );

        if ($actor !== null) {
            $this->logOps->record(
                (string) $actor['login'],
                false,
                $boardUri,
                'archive',
                sprintf('User %s archived thread /%s/%d.', $actor['login'], $boardUri, $threadId)
            );
        }
    }

    /**
     * Paginated, board-filterable archive listing for /archives.js.
     *
     * @param array<string, mixed> $query
     * @return array{threads: list<array<string, mixed>>, page: int, pageCount: int}
     */
    public function listArchives(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = 50;
        $offset = ($page - 1) * $perPage;

        $boardsRaw = trim((string) ($query['boards'] ?? ($query['boardUri'] ?? '')));
        $where = ['t.archived = 1', 't.trash = 0'];
        $params = [];

        if ($boardsRaw !== '') {
            $boards = array_values(array_filter(array_map('trim', explode(',', $boardsRaw))));
            if ($boards !== []) {
                $ph = implode(',', array_fill(0, count($boards), '?'));
                $where[] = "t.board_uri IN ({$ph})";
                $params = array_merge($params, $boards);
            }
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) $this->db->fetchColumn(
            "SELECT COUNT(*) FROM threads t WHERE {$whereSql}",
            $params
        );
        $pageCount = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pageCount);
        $offset = ($page - 1) * $perPage;

        $rows = $this->db->fetchAll(
            "SELECT t.board_uri, t.thread_id, t.subject, t.message, t.name, t.created_at,
                    COALESCE(t.archived_at, a.archived_at, t.last_bump) AS archived_at,
                    t.post_count, t.file_count
             FROM threads t
             LEFT JOIN archives a ON a.board_uri = t.board_uri AND a.thread_id = t.thread_id
             WHERE {$whereSql}
             ORDER BY archived_at DESC, t.thread_id DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return [
            'threads' => $rows,
            'page' => $page,
            'pageCount' => $pageCount,
        ];
    }
}
