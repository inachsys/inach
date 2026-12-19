<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Block Bypass token management (CAPTCHA-issued posting bypass tokens).
 * Mirrors src/be/engine/bypassOps.js, /blockBypass.js, /renewBypass.js, /validateBypass.js.
 */
final class BypassOps
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly CaptchaOps $captchaOps,
        private readonly array $config
    ) {
    }

    /**
     * Checks whether a raw bypass token cookie is currently valid (unexpired and uses_left > 0).
     *
     * @return array<string, mixed>|null
     */
    public function getValidBypass(?string $rawToken): ?array
    {
        $rawToken = trim((string) $rawToken);
        if ($rawToken === '') {
            return null;
        }

        $tokenHash = hash('sha256', $rawToken);
        $row = $this->db->fetchOne(
            'SELECT * FROM bypasses
             WHERE token_hash = ? AND expiration > UTC_TIMESTAMP() AND uses_left > 0
             LIMIT 1',
            [$tokenHash]
        );
        return $row;
    }

    public function isValid(?string $rawToken): bool
    {
        return $this->getValidBypass($rawToken) !== null;
    }

    /**
     * Consumes one use from a valid bypass token. Returns true if a valid bypass was consumed.
     */
    public function consumeUse(?string $rawToken): bool
    {
        $row = $this->getValidBypass($rawToken);
        if ($row === null) {
            return false;
        }

        $this->db->execute(
            'UPDATE bypasses SET uses_left = GREATEST(0, uses_left - 1) WHERE id = ?',
            [(int) $row['id']]
        );
        return true;
    }

    /**
     * Renews (issues) a fresh block bypass token after verifying CAPTCHA.
     *
     * @return array{token: string, usesLeft: int, expirationSql: string, expiresTs: int}
     */
    public function renewBypass(
        ?string $cookieCaptchaId,
        ?string $captchaInput,
        int $maxUses = 20,
        int $durationHours = 24
    ): array {
        if (!$this->captchaOps->verify($cookieCaptchaId, $captchaInput)) {
            throw new \RuntimeException('Invalid or expired captcha.');
        }

        // Purge expired bypasses opportunistically
        $this->db->execute('DELETE FROM bypasses WHERE expiration <= UTC_TIMESTAMP() OR uses_left = 0');

        $rawToken = bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $rawToken);
        $maxUses = max(1, $maxUses);
        $durationHours = max(1, $durationHours);
        $expiresTs = time() + ($durationHours * 3600);
        $expirationSql = gmdate('Y-m-d H:i:s', $expiresTs);

        $this->db->execute(
            'INSERT INTO bypasses (token_hash, uses_left, expiration) VALUES (?, ?, ?)',
            [$tokenHash, $maxUses, $expirationSql]
        );

        return [
            'token' => $rawToken,
            'usesLeft' => $maxUses,
            'expirationSql' => $expirationSql,
            'expiresTs' => $expiresTs,
        ];
    }

    /**
     * Validates a bypass token (mirrors /validateBypass.js).
     *
     * @return array{valid: bool, usesLeft: int, expiration: ?string}
     */
    public function validateBypass(?string $rawToken): array
    {
        $row = $this->getValidBypass($rawToken);
        if ($row === null) {
            return [
                'valid' => false,
                'usesLeft' => 0,
                'expiration' => null,
            ];
        }
        return [
            'valid' => true,
            'usesLeft' => (int) $row['uses_left'],
            'expiration' => (string) $row['expiration'],
        ];
    }
}
