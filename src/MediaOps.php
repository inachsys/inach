<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Local disk media storage with SHA-256 deduplication and GD/Imagick/ffmpeg thumbnails.
 * Replaces LynxChan's MongoDB GridFS (gridFsHandler.js + uploadHandler.js).
 */
final class MediaOps
{
    private const MIME_TO_EXT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'video/webm' => 'webm',
        'video/mp4' => 'mp4',
        'video/ogg' => 'ogv',
        'audio/mpeg' => 'mp3',
        'audio/ogg' => 'ogg',
        'audio/webm' => 'weba',
    ];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly array $config
    ) {
        $mediaDir = (string) $this->config['media_dir'];
        if (!is_dir($mediaDir)) {
            mkdir($mediaDir, 0775, true);
        }
    }

    /**
     * Checks whether a file with given md5-mime identifier already exists (for postCommon.js dedup).
     */
    public function identifierExists(string $identifier): bool
    {
        $parts = explode('-', $identifier, 2);
        if (count($parts) !== 2) {
            return false;
        }
        $hash = strtolower(trim($parts[0]));
        $mimeNoSlash = strtolower(trim($parts[1]));
        if (strlen($hash) === 64) {
            $rows = $this->db->fetchAll('SELECT mime FROM files WHERE sha256 = ?', [$hash]);
        } elseif (strlen($hash) === 32) {
            $rows = $this->db->fetchAll('SELECT mime FROM files WHERE md5 = ?', [$hash]);
        } else {
            return false;
        }
        foreach ($rows as $row) {
            if (strtolower(str_replace('/', '', (string) $row['mime'])) === $mimeNoSlash) {
                return true;
            }
        }
        return false;
    }

    /**
     * Processes uploaded files from either multipart $_FILES or JSON API base64/md5 descriptors.
     *
     * @param array<string, mixed> $board
     * @param list<array<string, mixed>> $apiFiles
     * @param array<string, mixed> $phpFiles
     * @return list<array{sha256: string, original_name: string, spoiler: int, path: string, thumb: string, mime: string, size: int, width: ?int, height: ?int}>
     */
    public function processUploads(
        array $board,
        array $apiFiles = [],
        array $phpFiles = [],
        bool $globalSpoiler = false
    ): array {
        $maxFiles = min(
            (int) ($board['max_files'] ?? $this->config['max_files_per_post']),
            (int) $this->config['max_files_per_post']
        );
        $boardMaxBytes = (int) (((float) ($board['max_file_size_mb'] ?? $this->config['max_file_size_mb'])) * 1024 * 1024);
        $maxBytes = min($boardMaxBytes, (int) $this->config['max_file_size_bytes']);

        $acceptedMimes = $this->resolveAcceptedMimes($board);
        $normalized = [];

        // 1. Normalize multipart $_FILES['files']
        if (isset($phpFiles['files']) && is_array($phpFiles['files'])) {
            $f = $phpFiles['files'];
            if (is_array($f['name'])) {
                $count = count($f['name']);
                for ($i = 0; $i < $count; $i++) {
                    if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                        continue;
                    }
                    if (($f['error'][$i] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                        throw new \RuntimeException('File upload error code: ' . (int) $f['error'][$i]);
                    }
                    $normalized[] = [
                        'tmp_path' => (string) $f['tmp_name'][$i],
                        'name' => (string) $f['name'][$i],
                        'spoiler' => $globalSpoiler,
                    ];
                }
            } elseif (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $normalized[] = [
                    'tmp_path' => (string) $f['tmp_name'],
                    'name' => (string) $f['name'],
                    'spoiler' => $globalSpoiler,
                ];
            }
        }

        // 2. Normalize JSON API files (base64 data URLs or deduplicated md5 references)
        foreach ($apiFiles as $item) {
            if (!is_array($item)) {
                continue;
            }
            $spoiler = $globalSpoiler || !empty($item['spoiler']);
            $origName = (string) ($item['name'] ?? 'file');

            if (!empty($item['md5']) && !empty($item['mime']) && empty($item['content'])) {
                $normalized[] = [
                    'dedup_md5' => strtolower((string) $item['md5']),
                    'dedup_mime' => strtolower((string) $item['mime']),
                    'name' => $origName,
                    'spoiler' => $spoiler,
                ];
                continue;
            }

            if (!empty($item['content']) && is_string($item['content'])) {
                $content = $item['content'];
                $commaPos = strpos($content, ',');
                $b64 = $commaPos !== false ? substr($content, $commaPos + 1) : $content;
                $rawBytes = base64_decode($b64, true);
                if ($rawBytes === false) {
                    throw new \RuntimeException('Failed to decode uploaded file data.');
                }
                $normalized[] = [
                    'bytes' => $rawBytes,
                    'name' => $origName,
                    'spoiler' => $spoiler,
                ];
            }
        }

        if (count($normalized) > $maxFiles) {
            $normalized = array_slice($normalized, 0, $maxFiles);
        }

        $results = [];
        foreach ($normalized as $entry) {
            if (isset($entry['dedup_md5'])) {
                $existing = $this->db->fetchOne(
                    'SELECT * FROM files WHERE md5 = ? AND mime = ? LIMIT 1',
                    [$entry['dedup_md5'], $entry['dedup_mime']]
                );
                if ($existing === null) {
                    throw new \RuntimeException('Referenced file does not exist on server.');
                }
                if (!in_array((string) $existing['mime'], $acceptedMimes, true)) {
                    throw new \RuntimeException('formatNotAllowed');
                }
                if ((int) $existing['size'] > $maxBytes) {
                    throw new \RuntimeException('fileTooLarge');
                }
                $results[] = $this->formatStoredFile($existing, $entry['name'], (bool) $entry['spoiler']);
                continue;
            }

            if (isset($entry['tmp_path'])) {
                $bytes = file_get_contents($entry['tmp_path']);
                if ($bytes === false) {
                    throw new \RuntimeException('Could not read uploaded file.');
                }
            } else {
                $bytes = (string) $entry['bytes'];
            }

            $size = strlen($bytes);
            if ($size === 0) {
                continue;
            }
            if ($size > $maxBytes) {
                throw new \RuntimeException('fileTooLarge');
            }

            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime = (string) $finfo->buffer($bytes);
            if (!in_array($mime, $acceptedMimes, true)) {
                throw new \RuntimeException('formatNotAllowed');
            }

            $stored = $this->storeBytes($bytes, $mime);
            $results[] = $this->formatStoredFile($stored, $entry['name'], (bool) $entry['spoiler']);
        }

        return $results;
    }

    /**
     * Stores bytes with SHA-256 deduplication and generates thumbnail.
     *
     * @return array<string, mixed>
     */
    public function storeBytes(string $bytes, string $mime): array
    {
        $sha256 = hash('sha256', $bytes);
        $md5 = md5($bytes);
        $size = strlen($bytes);

        $existing = $this->db->fetchOne('SELECT * FROM files WHERE sha256 = ?', [$sha256]);
        if ($existing !== null) {
            $diskPath = $this->config['media_dir'] . '/' . $sha256 . '.' . $existing['ext'];
            if (is_file($diskPath)) {
                return $existing;
            }
        }

        $ext = self::MIME_TO_EXT[$mime] ?? 'bin';
        $filename = $sha256 . '.' . $ext;
        $diskPath = $this->config['media_dir'] . '/' . $filename;
        if (file_put_contents($diskPath, $bytes) === false) {
            throw new \RuntimeException('Failed to write media file to storage.');
        }

        $width = null;
        $height = null;
        $thumbPublicPath = '/.media/' . $filename;

        if (str_starts_with($mime, 'image/')) {
            $info = @getimagesize($diskPath);
            if (is_array($info)) {
                $width = (int) $info[0];
                $height = (int) $info[1];
            }
            $thumbName = 't_' . $sha256 . '.png';
            $thumbDisk = $this->config['media_dir'] . '/' . $thumbName;
            if ($this->generateImageThumb($diskPath, $thumbDisk, $mime)) {
                $thumbPublicPath = '/.media/' . $thumbName;
            }
        } elseif (str_starts_with($mime, 'video/')) {
            $thumbName = 't_' . $sha256 . '.jpg';
            $thumbDisk = $this->config['media_dir'] . '/' . $thumbName;
            if ($this->generateVideoThumb($diskPath, $thumbDisk)) {
                $thumbPublicPath = '/.media/' . $thumbName;
                $info = @getimagesize($thumbDisk);
                if (is_array($info)) {
                    $width = (int) $info[0];
                    $height = (int) $info[1];
                }
            } else {
                $thumbPublicPath = '/audioGenericThumb.png';
            }
        } elseif (str_starts_with($mime, 'audio/')) {
            $thumbPublicPath = $this->lookupCustomMimeThumb($mime) ?? '/audioGenericThumb.png';
        } else {
            $customThumb = $this->lookupCustomMimeThumb($mime);
            if ($customThumb !== null) {
                $thumbPublicPath = $customThumb;
            }
        }

        $publicPath = '/.media/' . $filename;

        $this->db->execute(
            'INSERT INTO files (sha256, md5, mime, ext, size, width, height, path, thumb_path, ref_count)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
             ON DUPLICATE KEY UPDATE path = VALUES(path), thumb_path = VALUES(thumb_path)',
            [$sha256, $md5, $mime, $ext, $size, $width, $height, $publicPath, $thumbPublicPath]
        );

        return [
            'sha256' => $sha256,
            'md5' => $md5,
            'mime' => $mime,
            'ext' => $ext,
            'size' => $size,
            'width' => $width,
            'height' => $height,
            'path' => $publicPath,
            'thumb_path' => $thumbPublicPath,
        ];
    }

    /**
     * Links stored files to a post/thread and increments reference counts.
     *
     * @param list<array<string, mixed>> $files
     */
    public function attachToPosting(string $boardUri, int $threadId, int $postId, array $files): void
    {
        foreach ($files as $idx => $file) {
            $this->db->execute(
                'INSERT INTO post_files (board_uri, thread_id, post_id, sha256, original_name, spoiler, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    $boardUri,
                    $threadId,
                    $postId,
                    $file['sha256'],
                    mb_substr((string) $file['original_name'], 0, 255, 'UTF-8'),
                    (int) $file['spoiler'],
                    $idx,
                ]
            );
            $this->db->execute(
                'UPDATE files SET ref_count = ref_count + 1 WHERE sha256 = ?',
                [$file['sha256']]
            );
        }
    }

    /**
     * Fetches attached files for a set of post IDs on a board.
     *
     * @param list<int> $postIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function getFilesForPosts(string $boardUri, array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($postIds), '?'));
        $params = array_merge([$boardUri], $postIds);

        $rows = $this->db->fetchAll(
            "SELECT pf.post_id, pf.original_name, pf.spoiler, f.sha256, f.md5, f.mime, f.size, f.width, f.height, f.path, f.thumb_path
             FROM post_files pf
             INNER JOIN files f ON f.sha256 = pf.sha256
             WHERE pf.board_uri = ? AND pf.post_id IN ($placeholders)
             ORDER BY pf.sort_order ASC, pf.id ASC",
            $params
        );

        $grouped = [];
        foreach ($rows as $row) {
            $pid = (int) $row['post_id'];
            $isSpoiler = (int) $row['spoiler'] === 1;
            $grouped[$pid][] = [
                'originalName' => (string) $row['original_name'],
                'path' => (string) $row['path'],
                'thumb' => $isSpoiler ? '/spoiler.png' : (string) $row['thumb_path'],
                'mime' => (string) $row['mime'],
                'size' => (int) $row['size'],
                'width' => $row['width'] !== null ? (int) $row['width'] : null,
                'height' => $row['height'] !== null ? (int) $row['height'] : null,
                'sha256' => (string) $row['sha256'],
                'md5' => (string) $row['md5'],
                'spoiler' => $isSpoiler,
            ];
        }
        return $grouped;
    }

    /**
     * Detaches files from a post (or thread) and removes unreferenced files if requested.
     */
    public function removeFilesForPosting(string $boardUri, int $postId, bool $deleteMediaFromDisk = false): int
    {
        $rows = $this->db->fetchAll(
            'SELECT sha256 FROM post_files WHERE board_uri = ? AND post_id = ?',
            [$boardUri, $postId]
        );
        if ($rows === []) {
            return 0;
        }

        $this->db->execute(
            'DELETE FROM post_files WHERE board_uri = ? AND post_id = ?',
            [$boardUri, $postId]
        );

        foreach ($rows as $row) {
            $sha = (string) $row['sha256'];
            $this->db->execute(
                'UPDATE files SET ref_count = GREATEST(0, ref_count - 1) WHERE sha256 = ?',
                [$sha]
            );
            if ($deleteMediaFromDisk) {
                $this->pruneUnreferencedFile($sha);
            }
        }

        return count($rows);
    }

    public function removeFilesForThread(string $boardUri, int $threadId, bool $deleteMediaFromDisk = true): void
    {
        $rows = $this->db->fetchAll(
            'SELECT sha256 FROM post_files WHERE board_uri = ? AND thread_id = ?',
            [$boardUri, $threadId]
        );
        if ($rows === []) {
            return;
        }

        $this->db->execute(
            'DELETE FROM post_files WHERE board_uri = ? AND thread_id = ?',
            [$boardUri, $threadId]
        );

        $seen = [];
        foreach ($rows as $row) {
            $sha = (string) $row['sha256'];
            $this->db->execute(
                'UPDATE files SET ref_count = GREATEST(0, ref_count - 1) WHERE sha256 = ?',
                [$sha]
            );
            $seen[$sha] = true;
        }

        if ($deleteMediaFromDisk) {
            foreach (array_keys($seen) as $sha) {
                $this->pruneUnreferencedFile($sha);
            }
        }
    }

    private function pruneUnreferencedFile(string $sha256): void
    {
        $file = $this->db->fetchOne('SELECT ext, thumb_path, ref_count FROM files WHERE sha256 = ?', [$sha256]);
        if ($file === null || (int) $file['ref_count'] > 0) {
            return;
        }

        $mediaDir = (string) $this->config['media_dir'];
        $mainFile = $mediaDir . '/' . $sha256 . '.' . $file['ext'];
        if (is_file($mainFile)) {
            @unlink($mainFile);
        }

        $thumbPath = (string) $file['thumb_path'];
        if (str_starts_with($thumbPath, '/.media/t_')) {
            $thumbFile = $mediaDir . '/' . basename($thumbPath);
            if (is_file($thumbFile)) {
                @unlink($thumbFile);
            }
        }

        $this->db->execute('DELETE FROM files WHERE sha256 = ?', [$sha256]);
    }

    private function generateImageThumb(string $srcPath, string $destPath, string $mime): bool
    {
        $maxDim = (int) ($this->config['thumb_max_size'] ?? 256);

        // Prefer Imagick if installed
        if (class_exists(\Imagick::class)) {
            try {
                $im = new \Imagick($srcPath . '[0]');
                $w = $im->getImageWidth();
                $h = $im->getImageHeight();
                if ($w > $maxDim || $h > $maxDim) {
                    $im->thumbnailImage($maxDim, $maxDim, true);
                }
                $im->setImageFormat('png');
                $im->writeImage($destPath);
                $im->clear();
                $im->destroy();
                return is_file($destPath);
            } catch (\Throwable) {
                // Fall through to GD
            }
        }

        $src = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($srcPath),
            'image/png' => @imagecreatefrompng($srcPath),
            'image/gif' => @imagecreatefromgif($srcPath),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($srcPath) : false,
            default => false,
        };

        if ($src === false) {
            return false;
        }

        $origW = imagesx($src);
        $origH = imagesy($src);
        if ($origW <= 0 || $origH <= 0) {
            imagedestroy($src);
            return false;
        }

        $ratio = min($maxDim / $origW, $maxDim / $origH, 1.0);
        $newW = max(1, (int) round($origW * $ratio));
        $newH = max(1, (int) round($origH * $ratio));

        $dst = imagecreatetruecolor($newW, $newH);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $newW, $newH, $transparent);

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
        $ok = imagepng($dst, $destPath, 6);

        imagedestroy($dst);
        imagedestroy($src);

        return $ok && is_file($destPath);
    }

    private function generateVideoThumb(string $srcPath, string $destPath): bool
    {
        $ffmpeg = trim((string) @shell_exec('command -v ffmpeg 2>/dev/null'));
        if ($ffmpeg === '') {
            return false;
        }

        $maxDim = (int) ($this->config['thumb_max_size'] ?? 256);
        $cmd = sprintf(
            '%s -y -i %s -ss 00:00:00.5 -vframes 1 -vf %s %s 2>/dev/null',
            escapeshellcmd($ffmpeg),
            escapeshellarg($srcPath),
            escapeshellarg("scale='min({$maxDim},iw)':'min({$maxDim},ih)':force_original_aspect_ratio=decrease"),
            escapeshellarg($destPath)
        );
        @exec($cmd, $out, $exitCode);
        return $exitCode === 0 && is_file($destPath) && filesize($destPath) > 0;
    }

    /**
     * @param array<string, mixed> $board
     * @return list<string>
     */
    private function resolveAcceptedMimes(array $board): array
    {
        $global = (array) ($this->config['accepted_mimes'] ?? array_keys(self::MIME_TO_EXT));
        if (!empty($board['accepted_mimes_json'])) {
            $decoded = json_decode((string) $board['accepted_mimes_json'], true);
            if (is_array($decoded) && $decoded !== []) {
                $filtered = array_values(array_intersect($global, array_map('trim', $decoded)));
                if ($filtered !== []) {
                    return $filtered;
                }
            }
        }
        return $global;
    }

    /**
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private function formatStoredFile(array $stored, string $originalName, bool $spoiler): array
    {
        return [
            'sha256' => (string) $stored['sha256'],
            'original_name' => basename($originalName) !== '' ? basename($originalName) : 'file',
            'spoiler' => $spoiler ? 1 : 0,
            'path' => (string) $stored['path'],
            'thumb' => $spoiler ? '/spoiler.png' : (string) $stored['thumb_path'],
            'mime' => (string) $stored['mime'],
            'size' => (int) $stored['size'],
            'width' => $stored['width'] !== null ? (int) $stored['width'] : null,
            'height' => $stored['height'] !== null ? (int) $stored['height'] : null,
        ];
    }

    private function lookupCustomMimeThumb(string $mime): ?string
    {
        try {
            $row = $this->db->fetchOne('SELECT filename FROM mime_thumbs WHERE mime = ? LIMIT 1', [strtolower(trim($mime))]);
            if ($row !== null && !empty($row['filename'])) {
                return '/.mime_thumbs/' . (string) $row['filename'];
            }
        } catch (\Throwable) {
            // Table may not exist yet on unmigrated DBs
        }
        return null;
    }
}
