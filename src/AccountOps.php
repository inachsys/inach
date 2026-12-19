<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Account registration, authentication, session cookies (login/hash), and profile management.
 * Mirrors src/be/engine/accountOps.js.
 */
final class AccountOps
{
    public const ROLE_ROOT = 0;
    public const ROLE_ADMIN = 1;
    public const ROLE_GLOBAL_VOLUNTEER = 2;
    public const ROLE_GLOBAL_JANITOR = 3;
    public const ROLE_USER = 4;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly array $config
    ) {
    }

    public static function getRoleLabel(int $role): string
    {
        return match ($role) {
            self::ROLE_ROOT => 'Root',
            self::ROLE_ADMIN => 'Admin',
            self::ROLE_GLOBAL_VOLUNTEER => 'Global volunteer',
            self::ROLE_GLOBAL_JANITOR => 'Global janitor',
            default => 'Regular user',
        };
    }

    /**
     * @return array{login: string, hash: string, expiresAtUtc: string, expiresTs: int}
     */
    public function register(
        string $login,
        string $password,
        ?string $email,
        string $ip,
        int $role = self::ROLE_USER
    ): array {
        $login = trim($login);
        $email = $email !== null ? trim($email) : null;
        if ($email === '') {
            $email = null;
        }

        if ($login === '' || $password === '') {
            throw new \InvalidArgumentException('Both login and password are required.');
        }
        if (strlen($login) > 16 || !preg_match('/^[A-Za-z0-9_]+$/', $login)) {
            throw new \InvalidArgumentException('Invalid login (alphanumeric/underscore, max 16 chars).');
        }
        if ($email !== null && strlen($email) > 64) {
            throw new \InvalidArgumentException('E-mail must be 64 characters or fewer.');
        }

        $exists = $this->db->fetchOne('SELECT login FROM users WHERE login = ?', [$login]);
        if ($exists !== null) {
            throw new \RuntimeException('An account with that login already exists.');
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $this->db->execute(
            'INSERT INTO users (login, password_hash, email, global_role, settings_json, email_confirmed)
             VALUES (?, ?, ?, ?, ?, 1)',
            [$login, $passwordHash, $email, $role, '[]']
        );

        return $this->createSession($login, true, $ip);
    }

    /**
     * @return array{login: string, hash: string, expiresAtUtc: string, expiresTs: int}
     */
    public function login(string $login, string $password, bool $remember, string $ip): array
    {
        $login = trim($login);
        if ($login === '' || $password === '') {
            throw new \InvalidArgumentException('Both login and password are required.');
        }

        $user = $this->db->fetchOne('SELECT * FROM users WHERE login = ?', [$login]);
        if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
            throw new \RuntimeException('Invalid login or password.');
        }

        $this->db->execute('UPDATE users SET last_seen = UTC_TIMESTAMP() WHERE login = ?', [(string) $user['login']]);
        return $this->createSession((string) $user['login'], $remember, $ip);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function authenticate(?string $login, ?string $hash): ?array
    {
        $login = trim((string) $login);
        $hash = trim((string) $hash);
        if ($login === '' || $hash === '' || $login === 'invalid+login' || $hash === 'invalid+hash') {
            return null;
        }

        $row = $this->db->fetchOne(
            'SELECT u.login, u.email, u.global_role, u.settings_json, u.email_confirmed, s.hash, s.expires_at
             FROM sessions s
             INNER JOIN users u ON u.login = s.login
             WHERE s.login = ? AND s.hash = ? AND s.expires_at > UTC_TIMESTAMP()
             LIMIT 1',
            [$login, $hash]
        );
        if ($row === null) {
            return null;
        }

        $settings = json_decode((string) ($row['settings_json'] ?? '[]'), true);
        $row['settings'] = is_array($settings) ? $settings : [];
        $row['global_role'] = (int) $row['global_role'];
        return $row;
    }

    public function logout(?string $hash): void
    {
        $hash = trim((string) $hash);
        if ($hash !== '') {
            $this->db->execute('DELETE FROM sessions WHERE hash = ?', [$hash]);
        }
    }

    /**
     * @param list<string> $settings
     */
    public function changeSettings(string $login, ?string $email, array $settings): void
    {
        $email = $email !== null ? trim($email) : null;
        if ($email === '') {
            $email = null;
        }
        if ($email !== null && strlen($email) > 64) {
            throw new \InvalidArgumentException('E-mail must be 64 characters or fewer.');
        }

        $allowed = ['alwaysSignRole', 'reportNotify'];
        $clean = array_values(array_intersect($allowed, $settings));

        $this->db->execute(
            'UPDATE users SET email = ?, settings_json = ? WHERE login = ?',
            [$email, json_encode($clean), $login]
        );
    }

    public function changePassword(
        string $login,
        string $currentPassword,
        string $newPassword,
        string $confirmation
    ): void {
        if ($newPassword === '') {
            throw new \InvalidArgumentException('New password cannot be blank.');
        }
        if ($newPassword !== $confirmation) {
            throw new \InvalidArgumentException('Password confirmation does not match.');
        }

        $user = $this->db->fetchOne('SELECT password_hash FROM users WHERE login = ?', [$login]);
        if ($user === null || !password_verify($currentPassword, (string) $user['password_hash'])) {
            throw new \RuntimeException('Current password is incorrect.');
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $this->db->execute('UPDATE users SET password_hash = ? WHERE login = ?', [$newHash, $login]);
    }

    /**
     * @return array{login: string, hash: string, expiresAtUtc: string, expiresTs: int}
     */
    private function createSession(string $login, bool $remember, string $ip): array
    {
        $this->db->execute('DELETE FROM sessions WHERE expires_at <= UTC_TIMESTAMP()');

        $hash = bin2hex(random_bytes(32));
        $days = $remember ? (int) ($this->config['session_days'] ?? 30) : 1;
        $expiresTs = time() + ($days * 86400);
        $expiresSql = gmdate('Y-m-d H:i:s', $expiresTs);
        $expiresUtc = gmdate('D, d M Y H:i:s', $expiresTs) . ' GMT';

        $this->db->execute(
            'INSERT INTO sessions (login, hash, ip, expires_at) VALUES (?, ?, ?, ?)',
            [$login, $hash, $ip, $expiresSql]
        );

        return [
            'login' => $login,
            'hash' => $hash,
            'expiresAtUtc' => $expiresUtc,
            'expiresTs' => $expiresTs,
        ];
    }
}
