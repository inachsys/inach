<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Global Media Management, File Unlinking, and Custom MIME Thumbnails.
 * Mirrors /mediaManagement.js, /mediaDetails.js, /deleteMedia.js,
 * /removeFiles.js, /unlinkSingle.js, /customThumbs.js, /createMimeThumb.js, /deleteMimeThumb.js.
 */
final class MediaAdminOps
{
    private const ALLOWED_THUMB_MIMES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly MediaOps $mediaOps,
        private readonly BoardOps $boardOps,
        private readonly LogOps $logOps,
        private readonly array $config
    ) {
    }

    /**
     * Paginated, filterable media listing for /mediaManagement.js (Global Volunteer+).
     *
     * @param array<string, mixed> $query
     * @return array{files: list<array<string, mixed>>, page: int, pageCount: int}
     */
    public function listMedia(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = 40;
        $filter = trim((string) ($query['filter'] ?? ''));
        $orphaned = !empty($query['orphaned']);

        $where = ['1=1'];
        $params = [];

        if ($filter !== '') {
            $where[] = '(f.sha256 LIKE ? OR f.md5 LIKE ? OR f.mime LIKE ?)';
            $like = '%' . $filter . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if ($orphaned) {
            $where[] = 'f.ref_count = 0';
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) $this->db->fetchColumn("SELECT COUNT(*) FROM files f WHERE {$whereSql}", $params);
        $pageCount = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pageCount);
        $offset = ($page - 1) * $perPage;

        $rows = $this->db->fetchAll(
            "SELECT f.* FROM files f
             WHERE {$whereSql}
             ORDER BY f.created_at DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return [
            'files' => $rows,
            'page' => $page,
            'pageCount' => $pageCount,
        ];
    }

    /**
     * Returns full metadata + all post/thread references for a SHA-256 or MD5 identifier (/mediaDetails.js).
     *
     * @return array<string, mixed>|null
     */
    public function getMediaDetails(string $identifier): ?array
    {
        $clean = strtolower(trim(explode('-', $identifier, 2)[0]));
        if ($clean === '') {
            return null;
        }

        $file = strlen($clean) === 64
            ? $this->db->fetchOne('SELECT * FROM files WHERE sha256 = ?', [$clean])
            : $this->db->fetchOne('SELECT * FROM files WHERE md5 = ? LIMIT 1', [$clean]);

        if ($file === null) {
            return null;
        }

        $refs = $this->db->fetchAll(
            'SELECT id, board_uri, thread_id, post_id, original_name, spoiler
             FROM post_files
             WHERE sha256 = ?
             ORDER BY board_uri ASC, post_id DESC',
            [(string) $file['sha256']]
        );

        return [
            'file' => $file,
            'references' => $refs,
        ];
    }

    /**
     * Permanently deletes one or more files from disk and DB (and removes all post_files links).
     *
     * @param list<string> $identifiers
     * @param array<string, mixed> $actor
     */
    public function deleteMedia(array $identifiers, array $actor): int
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_GLOBAL_VOLUNTEER);

        $deleted = 0;
        $mediaDir = rtrim((string) $this->config['media_dir'], '/');

        foreach ($identifiers as $rawId) {
            $clean = strtolower(trim(explode('-', (string) $rawId, 2)[0]));
            if ($clean === '') {
                continue;
            }
            $file = strlen($clean) === 64
                ? $this->db->fetchOne('SELECT * FROM files WHERE sha256 = ?', [$clean])
                : $this->db->fetchOne('SELECT * FROM files WHERE md5 = ? LIMIT 1', [$clean]);

            if ($file === null) {
                continue;
            }

            $sha = (string) $file['sha256'];
            $mainFile = $mediaDir . '/' . basename((string) $file['path']);
            $thumbFile = $mediaDir . '/' . basename((string) $file['thumb_path']);
            if (is_file($mainFile)) {
                @unlink($mainFile);
            }
            if (str_starts_with((string) $file['thumb_path'], '/.media/') && is_file($thumbFile)) {
                @unlink($thumbFile);
            }

            $this->db->execute('DELETE FROM post_files WHERE sha256 = ?', [$sha]);
            $this->db->execute('DELETE FROM files WHERE sha256 = ?', [$sha]);
            $deleted++;
        }

        if ($deleted > 0) {
            $this->logOps->record(
                (string) $actor['login'],
                true,
                null,
                'mediaDeletion',
                sprintf('User %s permanently deleted %d media file(s).', $actor['login'], $deleted)
            );
        }

        return $deleted;
    }

    /**
     * Unlinks a single file attachment from a post/thread (/unlinkSingle.js or /removeFiles.js).
     *
     * @param array<string, mixed> $actor
     */
    public function unlinkSingle(string $boardUri, int $postId, ?int $index, ?string $sha256, array $actor): bool
    {
        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        RoleOps::requireBoardMod($board, $actor);

        $target = null;
        if ($sha256 !== null && $sha256 !== '') {
            $target = $this->db->fetchOne(
                'SELECT id, thread_id, sha256 FROM post_files WHERE board_uri = ? AND post_id = ? AND sha256 = ? LIMIT 1',
                [$boardUri, $postId, strtolower(trim($sha256))]
            );
        } else {
            $rows = $this->db->fetchAll(
                'SELECT id, thread_id, sha256 FROM post_files WHERE board_uri = ? AND post_id = ? ORDER BY sort_order ASC, id ASC',
                [$boardUri, $postId]
            );
            $idx = max(0, (int) $index);
            $target = $rows[$idx] ?? null;
        }

        if ($target === null) {
            return false;
        }

        $this->db->execute('DELETE FROM post_files WHERE id = ?', [(int) $target['id']]);
        $this->db->execute('UPDATE files SET ref_count = GREATEST(0, ref_count - 1) WHERE sha256 = ?', [(string) $target['sha256']]);
        $this->db->execute(
            'UPDATE threads SET file_count = GREATEST(0, file_count - 1) WHERE board_uri = ? AND thread_id = ?',
            [$boardUri, (int) $target['thread_id']]
        );

        $this->logOps->record(
            (string) $actor['login'],
            false,
            $boardUri,
            'fileUnlink',
            sprintf('User %s unlinked a file from /%s/%d.', $actor['login'], $boardUri, $postId)
        );
        return true;
    }

    // -------------------------------------------------------------------------
    // Custom MIME Thumbnails
    // -------------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function listMimeThumbs(): array
    {
        return $this->db->fetchAll('SELECT * FROM mime_thumbs ORDER BY mime ASC');
    }

    public function getCustomThumbUrlForMime(string $mime): ?string
    {
        $row = $this->db->fetchOne('SELECT filename FROM mime_thumbs WHERE mime = ? LIMIT 1', [strtolower(trim($mime))]);
        if ($row === null) {
            return null;
        }
        return '/.mime_thumbs/' . basename((string) $row['filename']);
    }

    /**
     * @param array<string, mixed> $phpFiles
     * @param list<array<string, mixed>> $apiFiles
     * @param array<string, mixed> $actor
     */
    public function createMimeThumb(string $mime, array $phpFiles, array $apiFiles, array $actor): int
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_ADMIN);

        $cleanMime = strtolower(trim($mime));
        if ($cleanMime === '' || !str_contains($cleanMime, '/')) {
            throw new \InvalidArgumentException('Valid MIME type is required (e.g. application/pdf).');
        }

        $bytes = $this->extractSingleUploadBytes($phpFiles, $apiFiles);
        if ($bytes === null || $bytes === '') {
            throw new \InvalidArgumentException('Thumbnail image file is required.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $imgMime = (string) $finfo->buffer($bytes);
        if (!isset(self::ALLOWED_THUMB_MIMES[$imgMime])) {
            throw new \RuntimeException('formatNotAllowed');
        }

        $dir = rtrim((string) $this->config['storage_dir'], '/') . '/mime_thumbs';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $filename = preg_replace('/[^a-z0-9_.-]/i', '_', $cleanMime) . '_' . bin2hex(random_bytes(6)) . '.' . self::ALLOWED_THUMB_MIMES[$imgMime];
        file_put_contents($dir . '/' . $filename, $bytes);

        $existing = $this->db->fetchOne('SELECT id, filename FROM mime_thumbs WHERE mime = ?', [$cleanMime]);
        if ($existing !== null) {
            @unlink($dir . '/' . basename((string) $existing['filename']));
            $this->db->execute('UPDATE mime_thumbs SET filename = ? WHERE id = ?', [$filename, (int) $existing['id']]);
            $id = (int) $existing['id'];
        } else {
            $this->db->execute('INSERT INTO mime_thumbs (mime, filename) VALUES (?, ?)', [$cleanMime, $filename]);
            $id = (int) $this->db->lastInsertId();
        }

        $this->logOps->record(
            (string) $actor['login'],
            true,
            null,
            'mimeThumb',
            sprintf('User %s set custom MIME thumb for %s.', $actor['login'], $cleanMime)
        );
        return $id;
    }

    /**
     * @param array<string, mixed> $actor
     */
    public function deleteMimeThumb(int $thumbId, array $actor): void
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_ADMIN);
        $row = $this->db->fetchOne('SELECT * FROM mime_thumbs WHERE id = ?', [$thumbId]);
        if ($row === null) {
            throw new \RuntimeException('Custom MIME thumb not found.');
        }

        $dir = rtrim((string) $this->config['storage_dir'], '/') . '/mime_thumbs';
        @unlink($dir . '/' . basename((string) $row['filename']));
        $this->db->execute('DELETE FROM mime_thumbs WHERE id = ?', [$thumbId]);
    }

    /**
     * @param array<string, mixed> $phpFiles
     * @param list<array<string, mixed>> $apiFiles
     */
    private function extractSingleUploadBytes(array $phpFiles, array $apiFiles): ?string
    {
        foreach ($apiFiles as $f) {
            $content = (string) ($f['content'] ?? '');
            if ($content === '') {
                continue;
            }
            if (preg_match('/^data:[^;]+;base64,(.+)$/s', $content, $m)) {
                $decoded = base64_decode($m[1], true);
            } else {
                $decoded = base64_decode($content, true);
            }
            if ($decoded !== false && $decoded !== '') {
                return $decoded;
            }
        }
        foreach ($phpFiles as $entry) {
            if (!is_array($entry) || !isset($entry['tmp_name'])) {
                continue;
            }
            $tmp = is_array($entry['tmp_name']) ? ($entry['tmp_name'][0] ?? '') : $entry['tmp_name'];
            $err = is_array($entry['error'] ?? null) ? (int) ($entry['error'][0] ?? UPLOAD_ERR_NO_FILE) : (int) ($entry['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_OK && is_string($tmp) && is_file($tmp)) {
                return (string) file_get_contents($tmp);
            }
        }
        return null;
    }
}
