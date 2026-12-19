<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Global staff management, global settings, accounts administration,
 * special board moderation settings, and latest postings feed.
 * Mirrors /globalManagement.js, /globalSettings.js, /saveGlobalSettings.js,
 * /setGlobalRole.js, /accounts.js, /addAccount.js, /accountManagement.js,
 * /deleteAccount.js, /boardModeration.js, /setSpecialBoardSettings.js, /latestPostings.js.
 */
final class GlobalOps
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly AccountOps $accountOps,
        private readonly BoardOps $boardOps,
        private readonly LogOps $logOps,
        private readonly array $config
    ) {
    }

    /**
     * Returns merged global settings (config defaults overlaid with `global_settings` table).
     *
     * @return array<string, mixed>
     */
    public function getGlobalSettings(): array
    {
        $defaults = [
            'siteTitle' => (string) ($this->config['site_title'] ?? 'LynxChan PHP'),
            'maxFileSizeMB' => (float) ($this->config['max_file_size_mb'] ?? 10),
            'messageLength' => (int) ($this->config['max_message_length'] ?? 4096),
            'boardMessageLength' => (int) ($this->config['max_board_message_length'] ?? 1024),
            'acceptedMimes' => (array) ($this->config['accepted_mimes'] ?? []),
            'maxFiles' => (int) ($this->config['max_files_per_post'] ?? 5),
            'floodTimerSec' => 10,
            'bypassMaxPosts' => 20,
            'bypassDurationHours' => 24,
            'bypassMode' => 0,
            'defaultAnonymousName' => (string) ($this->config['default_anonymous'] ?? 'Anonymous'),
            'defaultBanMessage' => '(USER WAS BANNED FOR THIS POST)',
            'forceCaptcha' => false,
            'globalLatestPosts' => 5,
            'globalLatestImages' => 4,
            'latestPostCount' => (int) ($this->config['preview_posts_per_thread'] ?? 5),
            'maxThreadCount' => (int) ($this->config['default_thread_limit'] ?? 50),
            'pageSize' => (int) ($this->config['threads_per_page'] ?? 10),
            'topBoardsCount' => 10,
            'boardsPerPage' => 50,
            'autoSageLimit' => (int) ($this->config['default_bump_limit'] ?? 250),
            'thumbSize' => (int) ($this->config['thumb_max_size'] ?? 256),
            'captchaExpiration' => (int) ($this->config['captcha_expiration'] ?? 300),
            'rssDomain' => (string) ($this->config['site_url'] ?? 'http://127.0.0.1:8080'),
            'allowGlobalBoardModeration' => true,
            'useGlobalBanners' => false,
            'maintenance' => false,
            'disableAccountCreation' => empty($this->config['allow_account_creation']),
            'clearIpMinRole' => RoleOps::ROLE_ADMIN,
            'boardCreationRequirement' => empty($this->config['allow_board_creation']) ? RoleOps::ROLE_ADMIN : RoleOps::ROLE_USER,
        ];

        try {
            $rows = $this->db->fetchAll('SELECT setting_key, setting_value FROM global_settings');
            foreach ($rows as $row) {
                $key = (string) $row['setting_key'];
                $decoded = json_decode((string) $row['setting_value'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $defaults[$key] = $decoded;
                } else {
                    $defaults[$key] = $row['setting_value'];
                }
            }
        } catch (\Throwable) {
            // Table may not exist yet before setup
        }

        return $defaults;
    }

    /**
     * Saves global settings from /saveGlobalSettings.js (Admin/Root only).
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $actor
     */
    public function saveGlobalSettings(array $params, array $actor): void
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_ADMIN);

        $intKeys = [
            'messageLength', 'boardMessageLength', 'maxFiles', 'floodTimerSec',
            'bypassMaxPosts', 'bypassDurationHours', 'bypassMode', 'globalLatestPosts',
            'globalLatestImages', 'latestPostCount', 'maxThreadCount', 'pageSize',
            'topBoardsCount', 'boardsPerPage', 'autoSageLimit', 'thumbSize',
            'captchaExpiration', 'clearIpMinRole', 'boardCreationRequirement',
        ];
        $floatKeys = ['maxFileSizeMB'];
        $boolKeys = [
            'forceCaptcha', 'allowGlobalBoardModeration', 'useGlobalBanners',
            'maintenance', 'disableAccountCreation',
        ];
        $stringKeys = ['siteTitle', 'defaultAnonymousName', 'defaultBanMessage', 'rssDomain'];

        $toSave = [];

        foreach ($stringKeys as $k) {
            if (array_key_exists($k, $params)) {
                $toSave[$k] = trim((string) $params[$k]);
            }
        }
        foreach ($intKeys as $k) {
            if (array_key_exists($k, $params) && $params[$k] !== '') {
                $toSave[$k] = (int) $params[$k];
            }
        }
        foreach ($floatKeys as $k) {
            if (array_key_exists($k, $params) && $params[$k] !== '') {
                $toSave[$k] = max(0.5, (float) $params[$k]);
            }
        }
        foreach ($boolKeys as $k) {
            $toSave[$k] = !empty($params[$k]) && $params[$k] !== 'false' && $params[$k] !== '0';
        }
        if (array_key_exists('acceptedMimes', $params)) {
            $rawMimes = $params['acceptedMimes'];
            if (is_string($rawMimes)) {
                $mimes = array_values(array_filter(array_map('trim', explode(',', $rawMimes))));
            } elseif (is_array($rawMimes)) {
                $mimes = array_values(array_filter(array_map('trim', $rawMimes)));
            } else {
                $mimes = [];
            }
            if ($mimes !== []) {
                $toSave['acceptedMimes'] = $mimes;
            }
        }

        foreach ($toSave as $k => $v) {
            $encoded = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->db->execute(
                'INSERT INTO global_settings (setting_key, setting_value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
                [$k, $encoded]
            );
        }

        $this->logOps->record(
            (string) $actor['login'],
            true,
            null,
            'globalSettings',
            sprintf('User %s updated global settings.', $actor['login'])
        );
    }

    /**
     * Lists all global staff (global_role <= ROLE_GLOBAL_JANITOR).
     *
     * @return list<array<string, mixed>>
     */
    public function listGlobalStaff(): array
    {
        return $this->db->fetchAll(
            'SELECT login, email, global_role, last_seen, created_at
             FROM users
             WHERE global_role <= ?
             ORDER BY global_role ASC, login ASC',
            [RoleOps::ROLE_GLOBAL_JANITOR]
        );
    }

    /**
     * Sets a user's global role (/setGlobalRole.js).
     *
     * @param array<string, mixed> $actor
     */
    public function setGlobalRole(string $targetLogin, int $newRole, array $actor): void
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_ADMIN);

        $targetLogin = trim($targetLogin);
        if ($targetLogin === '') {
            throw new \InvalidArgumentException('Login is required.');
        }
        if ($newRole < RoleOps::ROLE_ADMIN || $newRole > RoleOps::ROLE_USER) {
            throw new \InvalidArgumentException('Invalid role value.');
        }
        if ($newRole === RoleOps::ROLE_ADMIN && !RoleOps::isRoot($actor)) {
            throw new \RuntimeException('denied');
        }

        $target = $this->db->fetchOne('SELECT login, global_role FROM users WHERE login = ?', [$targetLogin]);
        if ($target === null) {
            throw new \RuntimeException('User not found.');
        }
        if ((int) $target['global_role'] <= RoleOps::globalRole($actor) && !RoleOps::isRoot($actor)) {
            throw new \RuntimeException('denied');
        }
        if ((int) $target['global_role'] === RoleOps::ROLE_ROOT) {
            throw new \RuntimeException('Cannot modify Root role.');
        }

        $this->db->execute('UPDATE users SET global_role = ? WHERE login = ?', [$newRole, $targetLogin]);
        $this->logOps->record(
            (string) $actor['login'],
            true,
            null,
            'globalRoleChange',
            sprintf('User %s changed %s global role to %s.', $actor['login'], $targetLogin, RoleOps::getRoleLabel($newRole))
        );
    }

    /**
     * Lists user accounts for /accounts.js (Admin+ only).
     *
     * @param array<string, mixed> $actor
     * @return list<array<string, mixed>>
     */
    public function listAccounts(array $actor): array
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_ADMIN);
        return $this->db->fetchAll(
            'SELECT login, email, global_role, last_seen, created_at FROM users ORDER BY global_role ASC, login ASC LIMIT 500'
        );
    }

    /**
     * Creates a new user account from /addAccount.js (Admin+ only).
     *
     * @param array<string, mixed> $actor
     */
    public function addAccount(string $login, string $password, ?string $email, int $role, array $actor, string $ip): void
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_ADMIN);
        if ($role < RoleOps::ROLE_ADMIN || $role > RoleOps::ROLE_USER) {
            $role = RoleOps::ROLE_USER;
        }
        if ($role === RoleOps::ROLE_ADMIN && !RoleOps::isRoot($actor)) {
            throw new \RuntimeException('denied');
        }

        $this->accountOps->register($login, $password, $email, $ip, $role);
        $this->logOps->record(
            (string) $actor['login'],
            true,
            null,
            'accountCreation',
            sprintf('User %s created account %s (%s).', $actor['login'], $login, RoleOps::getRoleLabel($role))
        );
    }

    /**
     * Fetches account details + owned/volunteered boards for /accountManagement.js.
     *
     * @param array<string, mixed> $actor
     * @return array<string, mixed>
     */
    public function getAccountDetails(string $login, array $actor): array
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_ADMIN);

        $user = $this->db->fetchOne(
            'SELECT login, email, global_role, last_seen, created_at FROM users WHERE login = ?',
            [$login]
        );
        if ($user === null) {
            throw new \RuntimeException('Account not found.');
        }

        $owned = $this->db->fetchAll(
            'SELECT board_uri, board_name FROM boards WHERE owner = ? ORDER BY board_uri ASC',
            [$login]
        );
        $volunteered = $this->db->fetchAll(
            'SELECT b.board_uri, b.board_name
             FROM board_volunteers bv
             INNER JOIN boards b ON b.board_uri = bv.board_uri
             WHERE bv.login = ?
             ORDER BY b.board_uri ASC',
            [$login]
        );

        return [
            'user' => $user,
            'ownedBoards' => $owned,
            'volunteeredBoards' => $volunteered,
        ];
    }

    /**
     * Deletes an account (/deleteAccount.js) — Admin+ only; cannot delete Root or accounts owning boards.
     *
     * @param array<string, mixed> $actor
     */
    public function deleteAccount(string $targetLogin, array $actor): void
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_ADMIN);

        $target = $this->db->fetchOne('SELECT login, global_role FROM users WHERE login = ?', [$targetLogin]);
        if ($target === null) {
            throw new \RuntimeException('Account not found.');
        }
        if ((int) $target['global_role'] === RoleOps::ROLE_ROOT) {
            throw new \RuntimeException('Cannot delete the Root account.');
        }
        if ((int) $target['global_role'] <= RoleOps::globalRole($actor) && !RoleOps::isRoot($actor)) {
            throw new \RuntimeException('denied');
        }

        $ownedCount = (int) $this->db->fetchColumn('SELECT COUNT(*) FROM boards WHERE owner = ?', [$targetLogin]);
        if ($ownedCount > 0) {
            throw new \RuntimeException('Transfer or delete boards owned by this account before deleting it.');
        }

        $this->db->execute('DELETE FROM users WHERE login = ?', [$targetLogin]);
        $this->logOps->record(
            (string) $actor['login'],
            true,
            null,
            'accountDeletion',
            sprintf('User %s deleted account %s.', $actor['login'], $targetLogin)
        );
    }

    /**
     * Sets special board moderation settings (SFW flag, board lock) via /setSpecialBoardSettings.js.
     *
     * @param array<string, mixed> $actor
     */
    public function setSpecialBoardSettings(string $boardUri, bool $isSfw, bool $locked, array $actor): void
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_GLOBAL_VOLUNTEER);

        $board = $this->boardOps->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }

        $this->db->execute(
            'UPDATE boards SET is_sfw = ?, locked = ? WHERE board_uri = ?',
            [$isSfw ? 1 : 0, $locked ? 1 : 0, $boardUri]
        );

        $this->logOps->record(
            (string) $actor['login'],
            true,
            $boardUri,
            'boardSettings',
            sprintf('User %s set special settings on /%s/ (sfw=%d, locked=%d).', $actor['login'], $boardUri, $isSfw ? 1 : 0, $locked ? 1 : 0)
        );
    }

    /**
     * Fetches latest postings across the site or filtered by boards/date for /latestPostings.js.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $actor
     * @return array{postings: list<array<string, mixed>>, page: int, hasNext: bool}
     */
    public function getLatestPostings(array $query, array $actor): array
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_GLOBAL_JANITOR);

        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = 50;
        $offset = ($page - 1) * $limit;
        $boardsRaw = trim((string) ($query['boards'] ?? ''));
        $dateRaw = trim((string) ($query['date'] ?? ''));

        $where = ['trash = 0'];
        $params = [];

        if ($boardsRaw !== '') {
            $boards = array_values(array_filter(array_map('trim', explode(',', $boardsRaw))));
            if ($boards !== []) {
                $ph = implode(',', array_fill(0, count($boards), '?'));
                $where[] = "board_uri IN ({$ph})";
                $params = array_merge($params, $boards);
            }
        }
        if ($dateRaw !== '' && preg_match('/^\d{4}-\d{2}-\d{2}/', $dateRaw)) {
            $where[] = 'created_at <= ?';
            $params[] = substr($dateRaw, 0, 10) . ' 23:59:59';
        }

        $whereSql = implode(' AND ', $where);
        $unionParams = array_merge($params, $params);

        $rows = $this->db->fetchAll(
            "SELECT * FROM (
                SELECT board_uri, thread_id, thread_id AS post_id, subject, name, email, signed_role,
                       message, markdown, ip, ban_message, created_at, 1 AS is_thread
                FROM threads WHERE {$whereSql}
                UNION ALL
                SELECT board_uri, thread_id, post_id, subject, name, email, signed_role,
                       message, markdown, ip, ban_message, created_at, 0 AS is_thread
                FROM posts WHERE {$whereSql}
             ) combined
             ORDER BY created_at DESC
             LIMIT " . ($limit + 1) . ' OFFSET ' . $offset,
            $unionParams
        );

        $hasNext = count($rows) > $limit;
        if ($hasNext) {
            array_pop($rows);
        }

        return [
            'postings' => $rows,
            'page' => $page,
            'hasNext' => $hasNext,
        ];
    }
}
