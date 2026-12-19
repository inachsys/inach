<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Board & Global Customization:
 * - Word Filters (/filterManagement.js, /createFilter.js, /deleteFilter.js)
 * - Rules (/rules.js, /ruleManagement.js, /createRule.js, /ruleAction.js)
 * - Banners (/bannerManagement.js, /createBanner.js, /createBanners.js, /deleteBanner.js, /randomBanner.js)
 * - Custom Flags (/flags.js, /createFlag.js, /deleteFlag.js)
 * - Custom CSS & Custom Spoiler (/setCustomCss.js, /setCustomSpoiler.js)
 */
final class BoardCustomOps
{
    private const ALLOWED_IMAGE_MIMES = [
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
        private readonly BoardOps $boardOps,
        private readonly LogOps $logOps,
        private readonly array $config
    ) {
    }

    // -------------------------------------------------------------------------
    // Filters
    // -------------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function listFilters(?string $boardUri): array
    {
        if ($boardUri !== null && $boardUri !== '') {
            return $this->db->fetchAll('SELECT * FROM filters WHERE board_uri = ? ORDER BY id ASC', [$boardUri]);
        }
        return $this->db->fetchAll('SELECT * FROM filters WHERE board_uri IS NULL ORDER BY id ASC');
    }

    /**
     * @param array<string, mixed> $actor
     */
    public function createFilter(
        ?string $boardUri,
        string $originalTerm,
        string $replacementTerm,
        bool $caseInsensitive,
        array $actor
    ): int {
        $cleanBoard = ($boardUri !== null && trim($boardUri) !== '') ? trim($boardUri) : null;
        $this->assertCanCustomize($cleanBoard, $actor);

        $orig = mb_substr(trim($originalTerm), 0, 128, 'UTF-8');
        $repl = mb_substr(trim($replacementTerm), 0, 128, 'UTF-8');
        if ($orig === '' || $repl === '') {
            throw new \InvalidArgumentException('Both original term and replacement term are required.');
        }

        $this->db->execute(
            'INSERT INTO filters (board_uri, original_term, replacement_term, case_insensitive) VALUES (?, ?, ?, ?)',
            [$cleanBoard, $orig, $repl, $caseInsensitive ? 1 : 0]
        );
        $id = (int) $this->db->lastInsertId();

        $this->logOps->record(
            (string) $actor['login'],
            $cleanBoard === null,
            $cleanBoard,
            'filterCreate',
            sprintf('User %s added filter "%s" -> "%s".', $actor['login'], $orig, $repl)
        );
        return $id;
    }

    /**
     * @param array<string, mixed> $actor
     */
    public function deleteFilter(?string $boardUri, string $filterIdentifier, array $actor): void
    {
        $cleanBoard = ($boardUri !== null && trim($boardUri) !== '') ? trim($boardUri) : null;
        $this->assertCanCustomize($cleanBoard, $actor);

        if (ctype_digit($filterIdentifier)) {
            $this->db->execute('DELETE FROM filters WHERE id = ?', [(int) $filterIdentifier]);
        } elseif ($cleanBoard !== null) {
            $this->db->execute(
                'DELETE FROM filters WHERE board_uri = ? AND original_term = ?',
                [$cleanBoard, $filterIdentifier]
            );
        } else {
            $this->db->execute(
                'DELETE FROM filters WHERE board_uri IS NULL AND original_term = ?',
                [$filterIdentifier]
            );
        }

        $this->logOps->record(
            (string) $actor['login'],
            $cleanBoard === null,
            $cleanBoard,
            'filterDelete',
            sprintf('User %s deleted filter "%s".', $actor['login'], $filterIdentifier)
        );
    }

    // -------------------------------------------------------------------------
    // Rules
    // -------------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function listRules(string $boardUri): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM rules WHERE board_uri = ? ORDER BY rule_order ASC, id ASC',
            [$boardUri]
        );
    }

    /**
     * @param array<string, mixed> $actor
     */
    public function createRule(string $boardUri, string $ruleText, array $actor): int
    {
        $this->assertCanCustomize($boardUri, $actor);

        $text = mb_substr(trim($ruleText), 0, 512, 'UTF-8');
        if ($text === '') {
            throw new \InvalidArgumentException('Rule text cannot be blank.');
        }

        $maxOrder = (int) $this->db->fetchColumn(
            'SELECT COALESCE(MAX(rule_order), -1) FROM rules WHERE board_uri = ?',
            [$boardUri]
        );
        $this->db->execute(
            'INSERT INTO rules (board_uri, rule_order, text) VALUES (?, ?, ?)',
            [$boardUri, $maxOrder + 1, $text]
        );
        $id = (int) $this->db->lastInsertId();

        $this->logOps->record(
            (string) $actor['login'],
            false,
            $boardUri,
            'ruleCreate',
            sprintf('User %s added rule on /%s/: %s', $actor['login'], $boardUri, $text)
        );
        return $id;
    }

    /**
     * Deletes or reorders a rule by 0-based index (or ID) via /ruleAction.js.
     *
     * @param array<string, mixed> $actor
     */
    public function ruleAction(string $boardUri, int $ruleIndex, string $action, array $actor): void
    {
        $this->assertCanCustomize($boardUri, $actor);

        $rules = $this->listRules($boardUri);
        if (!isset($rules[$ruleIndex])) {
            throw new \RuntimeException('Rule not found.');
        }

        $action = strtolower(trim($action));
        if ($action === 'delete' || $action === '') {
            $this->db->execute('DELETE FROM rules WHERE id = ?', [(int) $rules[$ruleIndex]['id']]);
            // Re-sequence rule_order
            $remaining = $this->listRules($boardUri);
            foreach ($remaining as $idx => $r) {
                $this->db->execute('UPDATE rules SET rule_order = ? WHERE id = ?', [$idx, (int) $r['id']]);
            }
            $this->logOps->record(
                (string) $actor['login'],
                false,
                $boardUri,
                'ruleDelete',
                sprintf('User %s deleted rule #%d on /%s/.', $actor['login'], $ruleIndex + 1, $boardUri)
            );
            return;
        }

        if ($action === 'up' && $ruleIndex > 0) {
            $curr = $rules[$ruleIndex];
            $prev = $rules[$ruleIndex - 1];
            $this->db->execute('UPDATE rules SET rule_order = ? WHERE id = ?', [$ruleIndex - 1, (int) $curr['id']]);
            $this->db->execute('UPDATE rules SET rule_order = ? WHERE id = ?', [$ruleIndex, (int) $prev['id']]);
        } elseif ($action === 'down' && $ruleIndex < count($rules) - 1) {
            $curr = $rules[$ruleIndex];
            $next = $rules[$ruleIndex + 1];
            $this->db->execute('UPDATE rules SET rule_order = ? WHERE id = ?', [$ruleIndex + 1, (int) $curr['id']]);
            $this->db->execute('UPDATE rules SET rule_order = ? WHERE id = ?', [$ruleIndex, (int) $next['id']]);
        }
    }

    // -------------------------------------------------------------------------
    // Banners
    // -------------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function listBanners(?string $boardUri): array
    {
        if ($boardUri !== null && $boardUri !== '') {
            return $this->db->fetchAll('SELECT * FROM banners WHERE board_uri = ? ORDER BY id DESC', [$boardUri]);
        }
        return $this->db->fetchAll('SELECT * FROM banners WHERE board_uri IS NULL ORDER BY id DESC');
    }

    /**
     * Uploads one or more banners from $_FILES or API base64 files.
     *
     * @param array<string, mixed> $phpFiles
     * @param list<array<string, mixed>> $apiFiles
     * @param array<string, mixed> $actor
     * @return list<int>
     */
    public function createBanners(?string $boardUri, array $phpFiles, array $apiFiles, array $actor): array
    {
        $cleanBoard = ($boardUri !== null && trim($boardUri) !== '') ? trim($boardUri) : null;
        $this->assertCanCustomize($cleanBoard, $actor);

        $dir = rtrim((string) $this->config['storage_dir'], '/') . '/banners';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $rawUploads = $this->extractImageUploads($phpFiles, $apiFiles);
        if ($rawUploads === []) {
            throw new \InvalidArgumentException('Please select an image file to upload.');
        }

        $ids = [];
        foreach ($rawUploads as $up) {
            $bytes = $up['bytes'];
            if (strlen($bytes) > 2 * 1024 * 1024) {
                throw new \RuntimeException('fileTooLarge');
            }
            $mime = $this->detectImageMime($bytes);
            if ($mime === null) {
                throw new \RuntimeException('formatNotAllowed');
            }
            $ext = self::ALLOWED_IMAGE_MIMES[$mime];
            $filename = bin2hex(random_bytes(16)) . '.' . $ext;
            file_put_contents($dir . '/' . $filename, $bytes);

            $this->db->execute(
                'INSERT INTO banners (board_uri, filename, mime) VALUES (?, ?, ?)',
                [$cleanBoard, $filename, $mime]
            );
            $ids[] = (int) $this->db->lastInsertId();
        }

        $this->logOps->record(
            (string) $actor['login'],
            $cleanBoard === null,
            $cleanBoard,
            'bannerCreate',
            sprintf('User %s uploaded %d banner(s).', $actor['login'], count($ids))
        );

        return $ids;
    }

    /**
     * @param array<string, mixed> $actor
     */
    public function deleteBanner(int $bannerId, array $actor): void
    {
        $row = $this->db->fetchOne('SELECT * FROM banners WHERE id = ?', [$bannerId]);
        if ($row === null) {
            throw new \RuntimeException('Banner not found.');
        }
        $cleanBoard = $row['board_uri'] !== null ? (string) $row['board_uri'] : null;
        $this->assertCanCustomize($cleanBoard, $actor);

        $path = rtrim((string) $this->config['storage_dir'], '/') . '/banners/' . basename((string) $row['filename']);
        if (is_file($path)) {
            @unlink($path);
        }
        $this->db->execute('DELETE FROM banners WHERE id = ?', [$bannerId]);
        $this->logOps->record(
            (string) $actor['login'],
            $cleanBoard === null,
            $cleanBoard,
            'bannerDelete',
            sprintf('User %s deleted banner #%d.', $actor['login'], $bannerId)
        );
    }

    /**
     * Picks a random banner for a board (falling back to global banners).
     *
     * @return array{path: string, mime: string}|null
     */
    public function getRandomBanner(?string $boardUri): ?array
    {
        $row = null;
        if ($boardUri !== null && $boardUri !== '') {
            $row = $this->db->fetchOne(
                'SELECT filename, mime FROM banners WHERE board_uri = ? ORDER BY RAND() LIMIT 1',
                [$boardUri]
            );
        }
        if ($row === null) {
            $row = $this->db->fetchOne(
                'SELECT filename, mime FROM banners WHERE board_uri IS NULL ORDER BY RAND() LIMIT 1'
            );
        }
        if ($row === null) {
            return null;
        }
        $fullPath = rtrim((string) $this->config['storage_dir'], '/') . '/banners/' . basename((string) $row['filename']);
        if (!is_file($fullPath)) {
            return null;
        }
        return ['path' => $fullPath, 'mime' => (string) $row['mime']];
    }

    // -------------------------------------------------------------------------
    // Custom Flags
    // -------------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function listFlags(string $boardUri): array
    {
        return $this->db->fetchAll('SELECT * FROM flags WHERE board_uri = ? ORDER BY name ASC, id ASC', [$boardUri]);
    }

    /**
     * @param array<string, mixed> $phpFiles
     * @param list<array<string, mixed>> $apiFiles
     * @param array<string, mixed> $actor
     */
    public function createFlag(string $boardUri, string $flagName, array $phpFiles, array $apiFiles, array $actor): int
    {
        $this->assertCanCustomize($boardUri, $actor);

        $name = mb_substr(trim($flagName), 0, 64, 'UTF-8');
        if ($name === '') {
            throw new \InvalidArgumentException('Flag name is required.');
        }

        $rawUploads = $this->extractImageUploads($phpFiles, $apiFiles);
        if ($rawUploads === []) {
            throw new \InvalidArgumentException('Flag image file is required.');
        }

        $bytes = $rawUploads[0]['bytes'];
        if (strlen($bytes) > 256 * 1024) {
            throw new \RuntimeException('fileTooLarge');
        }
        $mime = $this->detectImageMime($bytes);
        if ($mime === null) {
            throw new \RuntimeException('formatNotAllowed');
        }
        $ext = self::ALLOWED_IMAGE_MIMES[$mime];

        $dir = rtrim((string) $this->config['storage_dir'], '/') . '/flags';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $filename = bin2hex(random_bytes(12)) . '.' . $ext;
        file_put_contents($dir . '/' . $filename, $bytes);

        $this->db->execute(
            'INSERT INTO flags (board_uri, name, filename, mime) VALUES (?, ?, ?, ?)',
            [$boardUri, $name, $filename, $mime]
        );
        $id = (int) $this->db->lastInsertId();

        $this->logOps->record(
            (string) $actor['login'],
            false,
            $boardUri,
            'flagCreate',
            sprintf('User %s created flag "%s" on /%s/.', $actor['login'], $name, $boardUri)
        );
        return $id;
    }

    /**
     * @param array<string, mixed> $actor
     */
    public function deleteFlag(int $flagId, array $actor): void
    {
        $row = $this->db->fetchOne('SELECT * FROM flags WHERE id = ?', [$flagId]);
        if ($row === null) {
            throw new \RuntimeException('Flag not found.');
        }
        $boardUri = (string) $row['board_uri'];
        $this->assertCanCustomize($boardUri, $actor);

        $path = rtrim((string) $this->config['storage_dir'], '/') . '/flags/' . basename((string) $row['filename']);
        if (is_file($path)) {
            @unlink($path);
        }
        $this->db->execute('DELETE FROM flags WHERE id = ?', [$flagId]);
        $this->logOps->record(
            (string) $actor['login'],
            false,
            $boardUri,
            'flagDelete',
            sprintf('User %s deleted flag "%s" on /%s/.', $actor['login'], $row['name'], $boardUri)
        );
    }

    // -------------------------------------------------------------------------
    // Custom CSS & Custom Spoiler
    // -------------------------------------------------------------------------

    /**
     * Uploads or clears a board's custom CSS (/setCustomCss.js).
     *
     * @param array<string, mixed> $phpFiles
     * @param list<array<string, mixed>> $apiFiles
     * @param array<string, mixed> $actor
     */
    public function setCustomCss(string $boardUri, array $phpFiles, array $apiFiles, array $actor): void
    {
        $this->assertCanCustomize($boardUri, $actor);

        $rawUploads = $this->extractImageUploads($phpFiles, $apiFiles);
        if ($rawUploads === []) {
            $this->db->execute('UPDATE boards SET custom_css = NULL WHERE board_uri = ?', [$boardUri]);
            $this->logOps->record((string) $actor['login'], false, $boardUri, 'customCss', "User {$actor['login']} removed custom CSS on /{$boardUri}/.");
            return;
        }

        $css = $rawUploads[0]['bytes'];
        if (strlen($css) > 256 * 1024) {
            throw new \RuntimeException('fileTooLarge');
        }

        $this->db->execute('UPDATE boards SET custom_css = ? WHERE board_uri = ?', [$css, $boardUri]);
        $this->logOps->record((string) $actor['login'], false, $boardUri, 'customCss', "User {$actor['login']} updated custom CSS on /{$boardUri}/.");
    }

    /**
     * Uploads or clears a board's custom spoiler image (/setCustomSpoiler.js).
     *
     * @param array<string, mixed> $phpFiles
     * @param list<array<string, mixed>> $apiFiles
     * @param array<string, mixed> $actor
     */
    public function setCustomSpoiler(string $boardUri, array $phpFiles, array $apiFiles, array $actor): void
    {
        $this->assertCanCustomize($boardUri, $actor);

        $dir = rtrim((string) $this->config['storage_dir'], '/') . '/spoilers';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $existing = $this->db->fetchColumn('SELECT custom_spoiler FROM boards WHERE board_uri = ?', [$boardUri]);
        $rawUploads = $this->extractImageUploads($phpFiles, $apiFiles);

        if ($rawUploads === []) {
            if (is_string($existing) && $existing !== '') {
                @unlink($dir . '/' . basename($existing));
            }
            $this->db->execute('UPDATE boards SET custom_spoiler = NULL WHERE board_uri = ?', [$boardUri]);
            $this->logOps->record((string) $actor['login'], false, $boardUri, 'customSpoiler', "User {$actor['login']} removed custom spoiler on /{$boardUri}/.");
            return;
        }

        $bytes = $rawUploads[0]['bytes'];
        if (strlen($bytes) > 512 * 1024) {
            throw new \RuntimeException('fileTooLarge');
        }
        $mime = $this->detectImageMime($bytes);
        if ($mime === null) {
            throw new \RuntimeException('formatNotAllowed');
        }
        $ext = self::ALLOWED_IMAGE_MIMES[$mime];
        $filename = $boardUri . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        file_put_contents($dir . '/' . $filename, $bytes);

        if (is_string($existing) && $existing !== '') {
            @unlink($dir . '/' . basename($existing));
        }

        $this->db->execute('UPDATE boards SET custom_spoiler = ? WHERE board_uri = ?', [$filename, $boardUri]);
        $this->logOps->record((string) $actor['login'], false, $boardUri, 'customSpoiler', "User {$actor['login']} updated custom spoiler on /{$boardUri}/.");
    }

    /**
     * @param array<string, mixed> $actor
     */
    private function assertCanCustomize(?string $boardUri, array $actor): void
    {
        if ($boardUri === null || $boardUri === '') {
            RoleOps::requireGlobalRole($actor, RoleOps::ROLE_ADMIN);
            return;
        }
        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        RoleOps::requireBoardOwnerOrAdmin($board, $actor);
    }

    /**
     * Normalizes file uploads from $_FILES['files'] or JSON API base64 files[].
     *
     * @param array<string, mixed> $phpFiles
     * @param list<array<string, mixed>> $apiFiles
     * @return list<array{name: string, bytes: string}>
     */
    private function extractImageUploads(array $phpFiles, array $apiFiles): array
    {
        $out = [];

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
                $out[] = ['name' => (string) ($f['name'] ?? 'upload'), 'bytes' => $decoded];
            }
        }

        foreach ($phpFiles as $entry) {
            if (!is_array($entry) || !isset($entry['tmp_name'])) {
                continue;
            }
            if (is_array($entry['tmp_name'])) {
                foreach ($entry['tmp_name'] as $i => $tmp) {
                    $err = (int) ($entry['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                    if ($err === UPLOAD_ERR_OK && is_string($tmp) && is_file($tmp)) {
                        $bytes = (string) file_get_contents($tmp);
                        if ($bytes !== '') {
                            $out[] = ['name' => (string) ($entry['name'][$i] ?? 'upload'), 'bytes' => $bytes];
                        }
                    }
                }
            } else {
                $err = (int) ($entry['error'] ?? UPLOAD_ERR_NO_FILE);
                $tmp = (string) $entry['tmp_name'];
                if ($err === UPLOAD_ERR_OK && $tmp !== '' && is_file($tmp)) {
                    $bytes = (string) file_get_contents($tmp);
                    if ($bytes !== '') {
                        $out[] = ['name' => (string) ($entry['name'] ?? 'upload'), 'bytes' => $bytes];
                    }
                }
            }
        }

        return $out;
    }

    private function detectImageMime(string $bytes): ?string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->buffer($bytes);
        if (!is_string($mime)) {
            return null;
        }
        return isset(self::ALLOWED_IMAGE_MIMES[$mime]) ? $mime : null;
    }
}
