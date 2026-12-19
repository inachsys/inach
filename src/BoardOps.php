<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Board creation, discovery, settings, volunteers, ownership transfer, and rules.
 * Mirrors src/be/engine/boardOps/.
 */
final class BoardOps
{
    public const ALLOWED_SETTINGS = [
        'textBoard',
        'uniqueFiles',
        'uniquePosts',
        'disableIds',
        'requireThreadFile',
        'blockDeletion',
        'allowCode',
        'unindex',
        'forceAnonymity',
        'early404',
    ];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly Markdown $markdown,
        private readonly array $config
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getBoard(string $boardUri): ?array
    {
        $board = $this->db->fetchOne('SELECT * FROM boards WHERE board_uri = ?', [$boardUri]);
        if ($board === null) {
            return null;
        }
        return $this->hydrateBoard($board);
    }

    /**
     * @param array<string, mixed> $board
     * @param array<string, mixed>|null $user
     */
    public function canManageBoard(array $board, ?array $user): bool
    {
        if ($user === null) {
            return false;
        }
        if ((int) $user['global_role'] <= AccountOps::ROLE_ADMIN) {
            return true;
        }
        if ((string) $board['owner'] === (string) $user['login']) {
            return true;
        }
        return in_array((string) $user['login'], $board['volunteers'] ?? [], true);
    }

    /**
     * @param array<string, mixed> $board
     * @param array<string, mixed>|null $user
     */
    public function isOwnerOrAdmin(array $board, ?array $user): bool
    {
        if ($user === null) {
            return false;
        }
        return (int) $user['global_role'] <= AccountOps::ROLE_ADMIN
            || (string) $board['owner'] === (string) $user['login'];
    }

    /**
     * @return array<string, mixed>
     */
    public function createBoard(
        string $boardUri,
        string $boardName,
        string $boardDescription,
        string $ownerLogin
    ): array {
        $boardUri = trim($boardUri);
        $boardName = trim($boardName);
        $boardDescription = trim($boardDescription);

        if ($boardUri === '' || $boardName === '') {
            throw new \InvalidArgumentException('Board URI and name are mandatory.');
        }
        if (strlen($boardUri) > 32 || !preg_match('/^[A-Za-z0-9]+$/', $boardUri)) {
            throw new \InvalidArgumentException('Board URI must be alphanumeric (max 32 characters).');
        }

        $exists = $this->db->fetchOne('SELECT board_uri FROM boards WHERE board_uri = ?', [$boardUri]);
        if ($exists !== null) {
            throw new \RuntimeException('Board /' . $boardUri . '/ already exists.');
        }

        $ipSalt = bin2hex(random_bytes(16));
        $this->db->execute(
            'INSERT INTO boards (
                board_uri, board_name, board_description, owner, anonymous_name,
                max_files, max_file_size_mb, max_thread_count, auto_sage_limit,
                captcha_mode, settings_json, tags_json, ip_salt
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $boardUri,
                mb_substr($boardName, 0, 128, 'UTF-8'),
                mb_substr($boardDescription, 0, 255, 'UTF-8'),
                $ownerLogin,
                (string) ($this->config['default_anonymous'] ?? 'Anonymous'),
                (int) $this->config['max_files_per_post'],
                (float) $this->config['max_file_size_mb'],
                (int) $this->config['default_thread_limit'],
                (int) $this->config['default_bump_limit'],
                (int) $this->config['default_captcha_mode'],
                json_encode(['allowCode']),
                '[]',
                $ipSalt,
            ]
        );

        return $this->getBoard($boardUri) ?? [];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $user
     */
    public function saveSettings(string $boardUri, array $params, array $user): void
    {
        $board = $this->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        if (!$this->canManageBoard($board, $user)) {
            throw new \RuntimeException('denied');
        }

        $boardName = trim((string) ($params['boardName'] ?? $board['board_name']));
        $boardDesc = trim((string) ($params['boardDescription'] ?? $board['board_description']));
        if ($boardName === '' || $boardDesc === '') {
            throw new \InvalidArgumentException('Board name and description are mandatory.');
        }

        $maxBoardMsg = (int) ($this->config['max_board_message_length'] ?? 1024);
        $boardMessage = trim((string) ($params['boardMessage'] ?? ''));
        if (mb_strlen($boardMessage, 'UTF-8') > $maxBoardMsg) {
            throw new \InvalidArgumentException('Board message exceeds maximum length.');
        }
        $boardMarkdown = $boardMessage !== ''
            ? $this->markdown->render($boardMessage, $boardUri, false, true)
            : '';

        $anonymousName = trim((string) ($params['anonymousName'] ?? ''));
        if ($anonymousName === '') {
            $anonymousName = (string) ($this->config['default_anonymous'] ?? 'Anonymous');
        }

        $maxFiles = isset($params['maxFiles']) && $params['maxFiles'] !== ''
            ? max(1, min((int) $params['maxFiles'], (int) $this->config['max_files_per_post']))
            : (int) $board['max_files'];

        $maxFileSizeMb = isset($params['maxFileSizeMB']) && $params['maxFileSizeMB'] !== ''
            ? max(0.1, min((float) $params['maxFileSizeMB'], (float) $this->config['max_file_size_mb']))
            : (float) $board['max_file_size_mb'];

        $maxThreads = isset($params['maxThreadCount']) && $params['maxThreadCount'] !== ''
            ? max(1, min((int) $params['maxThreadCount'], (int) $this->config['default_thread_limit'] * 4))
            : (int) $board['max_thread_count'];

        $maxBumpAge = isset($params['maxBumpAge']) && $params['maxBumpAge'] !== ''
            ? max(0, (int) $params['maxBumpAge'])
            : (int) $board['max_bump_age'];

        $autoSageLimit = isset($params['autoSageLimit']) && $params['autoSageLimit'] !== ''
            ? max(1, (int) $params['autoSageLimit'])
            : (int) $board['auto_sage_limit'];

        $hourlyThreadLimit = isset($params['hourlyThreadLimit']) && $params['hourlyThreadLimit'] !== ''
            ? max(0, (int) $params['hourlyThreadLimit'])
            : (int) $board['hourly_thread_limit'];

        $autoCaptchaLimit = isset($params['autoCaptchaLimit']) && $params['autoCaptchaLimit'] !== ''
            ? max(0, (int) $params['autoCaptchaLimit'])
            : (int) $board['auto_captcha_limit'];

        $captchaMode = isset($params['captchaMode']) && $params['captchaMode'] !== ''
            ? max(0, min(2, (int) $params['captchaMode']))
            : (int) $board['captcha_mode'];

        $locationFlagMode = isset($params['locationFlagMode']) && $params['locationFlagMode'] !== ''
            ? max(0, min(2, (int) $params['locationFlagMode']))
            : (int) $board['location_flag_mode'];

        // Accepted MIMEs
        $rawMimes = $params['acceptedMimes'] ?? [];
        if (is_string($rawMimes)) {
            $rawMimes = explode(',', $rawMimes);
        }
        $acceptedMimes = [];
        if (is_array($rawMimes)) {
            foreach ($rawMimes as $m) {
                $m = trim((string) $m);
                if ($m !== '') {
                    $acceptedMimes[] = $m;
                }
            }
        }

        // Tags
        $rawTags = $params['tags'] ?? [];
        if (is_string($rawTags)) {
            $rawTags = explode(',', $rawTags);
        }
        $tags = [];
        if (is_array($rawTags)) {
            foreach ($rawTags as $t) {
                $t = trim((string) $t);
                if ($t !== '') {
                    $tags[] = mb_substr($t, 0, 32, 'UTF-8');
                }
            }
        }

        // Settings flags (supports both API array `settings: [...]` and form checkboxes)
        $settings = [];
        if (isset($params['settings']) && is_array($params['settings'])) {
            $settings = array_values(array_intersect(self::ALLOWED_SETTINGS, $params['settings']));
        } else {
            foreach (self::ALLOWED_SETTINGS as $flag) {
                if (!empty($params[$flag])) {
                    $settings[] = $flag;
                }
            }
        }

        $this->db->execute(
            'UPDATE boards SET
                board_name = ?,
                board_description = ?,
                board_message = ?,
                board_markdown = ?,
                anonymous_name = ?,
                max_files = ?,
                max_file_size_mb = ?,
                max_thread_count = ?,
                max_bump_age = ?,
                auto_sage_limit = ?,
                hourly_thread_limit = ?,
                auto_captcha_limit = ?,
                captcha_mode = ?,
                location_flag_mode = ?,
                accepted_mimes_json = ?,
                tags_json = ?,
                settings_json = ?
             WHERE board_uri = ?',
            [
                mb_substr($boardName, 0, 128, 'UTF-8'),
                mb_substr($boardDesc, 0, 255, 'UTF-8'),
                $boardMessage,
                $boardMarkdown,
                mb_substr($anonymousName, 0, 64, 'UTF-8'),
                $maxFiles,
                $maxFileSizeMb,
                $maxThreads,
                $maxBumpAge,
                $autoSageLimit,
                $hourlyThreadLimit,
                $autoCaptchaLimit,
                $captchaMode,
                $locationFlagMode,
                json_encode($acceptedMimes),
                json_encode($tags),
                json_encode($settings),
                $boardUri,
            ]
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    public function setVolunteer(string $boardUri, string $targetLogin, bool $add, array $user): void
    {
        $board = $this->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        if (!$this->isOwnerOrAdmin($board, $user)) {
            throw new \RuntimeException('denied');
        }

        $targetLogin = trim($targetLogin);
        if ($targetLogin === '') {
            throw new \InvalidArgumentException('Volunteer login is required.');
        }

        if ($add) {
            $target = $this->db->fetchOne('SELECT login FROM users WHERE login = ?', [$targetLogin]);
            if ($target === null) {
                throw new \RuntimeException('User "' . $targetLogin . '" does not exist.');
            }
            if ((string) $board['owner'] === $targetLogin) {
                throw new \RuntimeException('User is already the board owner.');
            }
            $this->db->execute(
                'INSERT IGNORE INTO board_volunteers (board_uri, login) VALUES (?, ?)',
                [$boardUri, $targetLogin]
            );
        } else {
            $this->db->execute(
                'DELETE FROM board_volunteers WHERE board_uri = ? AND login = ?',
                [$boardUri, $targetLogin]
            );
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    public function transferOwnership(string $boardUri, string $targetLogin, array $user): void
    {
        $board = $this->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        if (!$this->isOwnerOrAdmin($board, $user)) {
            throw new \RuntimeException('denied');
        }

        $targetLogin = trim($targetLogin);
        $target = $this->db->fetchOne('SELECT login FROM users WHERE login = ?', [$targetLogin]);
        if ($target === null) {
            throw new \RuntimeException('Target user does not exist.');
        }

        $this->db->execute('UPDATE boards SET owner = ? WHERE board_uri = ?', [$targetLogin, $boardUri]);
        $this->db->execute('DELETE FROM board_volunteers WHERE board_uri = ? AND login = ?', [$boardUri, $targetLogin]);
    }

    /**
     * @param array<string, mixed> $user
     */
    public function deleteBoard(string $boardUri, bool $confirmed, array $user): void
    {
        if (!$confirmed) {
            throw new \InvalidArgumentException('Board deletion confirmation is required.');
        }
        $board = $this->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        if (!$this->isOwnerOrAdmin($board, $user)) {
            throw new \RuntimeException('denied');
        }
        $this->db->execute('DELETE FROM boards WHERE board_uri = ?', [$boardUri]);
    }

    /**
     * @param array<string, mixed> $query
     * @return array{boards: list<array<string, mixed>>, pageCount: int, page: int}
     */
    public function listBoards(array $query = []): array
    {
        $where = ['1=1'];
        $params = [];

        if (!empty($query['boardUri'])) {
            $where[] = 'board_uri LIKE ?';
            $params[] = '%' . trim((string) $query['boardUri']) . '%';
        }
        if (!empty($query['sfw'])) {
            $where[] = 'is_sfw = 1';
        }
        if (!empty($query['inactive'])) {
            $where[] = 'is_inactive = 1';
        }
        if (!empty($query['tags'])) {
            $tagList = array_filter(array_map('trim', explode(',', (string) $query['tags'])));
            foreach ($tagList as $tag) {
                $where[] = 'tags_json LIKE ?';
                $params[] = '%' . $tag . '%';
            }
        }

        $orderBy = match ((string) ($query['sorting'] ?? '')) {
            '1' => 'unique_ips ASC, post_count ASC',
            '2' => 'post_count DESC',
            '3' => 'post_count ASC',
            '4' => 'posts_per_hour DESC',
            '5' => 'posts_per_hour ASC',
            '6' => 'board_uri ASC',
            '7' => 'board_uri DESC',
            default => 'unique_ips DESC, post_count DESC, board_uri ASC',
        };

        $whereSql = implode(' AND ', $where);
        $perPage = 50;
        $page = max(1, (int) ($query['page'] ?? 1));
        $offset = ($page - 1) * $perPage;

        $total = (int) $this->db->fetchColumn("SELECT COUNT(*) FROM boards WHERE $whereSql", $params);
        $pageCount = max(1, (int) ceil($total / $perPage));

        $rows = $this->db->fetchAll(
            "SELECT * FROM boards WHERE $whereSql ORDER BY $orderBy LIMIT $perPage OFFSET $offset",
            $params
        );

        $boards = [];
        foreach ($rows as $row) {
            $hydrated = $this->hydrateBoard($row);
            if (!in_array('unindex', $hydrated['settings'], true) || !empty($query['boardUri'])) {
                $boards[] = $hydrated;
            }
        }

        return [
            'boards' => $boards,
            'pageCount' => $pageCount,
            'page' => $page,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getTopBoards(int $limit = 10): array
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM boards ORDER BY post_count DESC, board_uri ASC LIMIT ' . max(1, $limit)
        );
        $out = [];
        foreach ($rows as $row) {
            $hydrated = $this->hydrateBoard($row);
            if (!in_array('unindex', $hydrated['settings'], true)) {
                $out[] = $hydrated;
            }
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    public function getOwnedBoards(string $login): array
    {
        $rows = $this->db->fetchAll(
            'SELECT board_uri FROM boards WHERE owner = ? ORDER BY board_uri ASC',
            [$login]
        );
        return array_map(static fn (array $r): string => (string) $r['board_uri'], $rows);
    }

    /**
     * @return list<string>
     */
    public function getVolunteeredBoards(string $login): array
    {
        $rows = $this->db->fetchAll(
            'SELECT board_uri FROM board_volunteers WHERE login = ? ORDER BY board_uri ASC',
            [$login]
        );
        return array_map(static fn (array $r): string => (string) $r['board_uri'], $rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRules(string $boardUri): array
    {
        return $this->db->fetchAll(
            'SELECT id, rule_order, text FROM rules WHERE board_uri = ? ORDER BY rule_order ASC, id ASC',
            [$boardUri]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getOpenReports(string $boardUri): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM reports WHERE board_uri = ? AND closed_at IS NULL ORDER BY created_at DESC LIMIT 100',
            [$boardUri]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateBoard(array $row): array
    {
        $settings = json_decode((string) ($row['settings_json'] ?? '[]'), true);
        $tags = json_decode((string) ($row['tags_json'] ?? '[]'), true);
        $mimes = json_decode((string) ($row['accepted_mimes_json'] ?? '[]'), true);

        $volRows = $this->db->fetchAll(
            'SELECT login FROM board_volunteers WHERE board_uri = ? ORDER BY login ASC',
            [$row['board_uri']]
        );

        $row['settings'] = is_array($settings) ? $settings : [];
        $row['tags'] = is_array($tags) ? $tags : [];
        $row['accepted_mimes'] = is_array($mimes) ? $mimes : [];
        $row['volunteers'] = array_map(static fn (array $v): string => (string) $v['login'], $volRows);

        return $row;
    }
}
