<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Bans, Range/ASN Bans, SHA-256 Hash Bans, Appeals, Warnings, and Mass Bans.
 * Mirrors src/be/engine/modOps/ipBanOps/, hashBanOps.js, and ban enforcement.
 */
final class BanOps
{
    public function __construct(
        private readonly Db $db,
        private readonly LogOps $logOps,
        private readonly BypassOps $bypassOps,
        private readonly ?OffenseOps $offenseOps = null
    ) {
    }

    /**
     * Parses LynxChan duration strings like "1h", "2d", "1M", "1y", "30m", "2d 12h" into seconds.
     * Defaults to 24 hours if empty or unrecognized.
     */
    public static function parseDurationSeconds(?string $duration): int
    {
        $raw = trim((string) $duration);
        if ($raw === '') {
            return 86400; // 1 day default
        }
        if (ctype_digit($raw)) {
            return max(60, (int) $raw * 86400);
        }

        $total = 0;
        if (preg_match_all('/(\d+)\s*([yMdhm])/u', $raw, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $val = (int) $m[1];
                $unit = $m[2];
                $total += match ($unit) {
                    'y' => $val * 365 * 86400,
                    'M' => $val * 30 * 86400,
                    'd' => $val * 86400,
                    'h' => $val * 3600,
                    'm' => $val * 60,
                    default => 0,
                };
            }
        }

        return $total > 0 ? $total : 86400;
    }

    /**
     * Checks IP bans and Range/ASN bans for a posting attempt.
     * Respects active block bypass tokens unless the ban is marked non_bypassable.
     * Warnings are acknowledged and cleared (or converted to expired) on first view.
     *
     * @throws BanException
     */
    public function enforcePostingBans(string $boardUri, string $ip, ?string $bypassToken = null): void
    {
        $hasValidBypass = $this->bypassOps->isValid($bypassToken);

        // 1. Direct IP bans (global or board-specific)
        $bans = $this->db->fetchAll(
            'SELECT * FROM bans
             WHERE ip = ? AND (board_uri IS NULL OR board_uri = ?) AND expires_at > UTC_TIMESTAMP()
             ORDER BY non_bypassable DESC, warning ASC, expires_at DESC',
            [$ip, $boardUri]
        );

        foreach ($bans as $ban) {
            $isWarning = (int) ($ban['warning'] ?? 0) === 1;
            $nonBypassable = (int) ($ban['non_bypassable'] ?? 0) === 1;

            if ($isWarning) {
                // Consume warning on display so user sees it once and can then post
                $this->db->execute('DELETE FROM bans WHERE id = ?', [(int) $ban['id']]);
                throw new BanException([
                    'id' => (int) $ban['id'],
                    'banId' => (string) $ban['id'],
                    'board' => $ban['board_uri'] !== null ? '/' . $ban['board_uri'] . '/' : 'all boards',
                    'boardUri' => $ban['board_uri'],
                    'reason' => (string) ($ban['reason'] ?: 'Warning issued by staff.'),
                    'expiration' => (string) $ban['expires_at'],
                    'appealed' => false,
                    'appealled' => false,
                    'denied' => false,
                    'warning' => true,
                    'nonBypassable' => false,
                    'range' => null,
                ], 'Warning: ' . ($ban['reason'] ?: 'You received a warning.'));
            }

            if (!$nonBypassable && $hasValidBypass) {
                $this->bypassOps->consumeUse($bypassToken);
                continue;
            }

            throw new BanException([
                'id' => (int) $ban['id'],
                'banId' => (string) $ban['id'],
                'board' => $ban['board_uri'] !== null ? '/' . $ban['board_uri'] . '/' : 'all boards',
                'boardUri' => $ban['board_uri'],
                'reason' => (string) ($ban['reason'] ?: 'No reason provided.'),
                'expiration' => (string) $ban['expires_at'],
                'appealed' => (int) $ban['appealed'] === 1,
                'appealled' => (int) $ban['appealed'] === 1,
                'denied' => (int) $ban['denied'] === 1,
                'warning' => false,
                'nonBypassable' => $nonBypassable,
                'range' => null,
            ], 'You are banned.');
        }

        // 2. Range & ASN bans
        $rangeBans = $this->db->fetchAll(
            'SELECT * FROM range_bans
             WHERE board_uri IS NULL OR board_uri = ?
             ORDER BY non_bypassable DESC, id DESC',
            [$boardUri]
        );

        foreach ($rangeBans as $rb) {
            $pattern = trim((string) $rb['range_cidr_or_prefix']);
            $isAsn = (int) ($rb['asn_flag'] ?? 0) === 1;
            $matched = $isAsn ? false : self::ipMatchesRange($ip, $pattern);
            if (!$matched) {
                continue;
            }

            $nonBypassable = (int) ($rb['non_bypassable'] ?? 0) === 1;
            if (!$nonBypassable && $hasValidBypass) {
                $this->bypassOps->consumeUse($bypassToken);
                continue;
            }

            throw new BanException([
                'id' => (int) $rb['id'],
                'banId' => (string) $rb['id'],
                'board' => $rb['board_uri'] !== null ? '/' . $rb['board_uri'] . '/' : 'all boards',
                'boardUri' => $rb['board_uri'],
                'reason' => (string) ($rb['reason'] ?: 'Your IP range is banned.'),
                'expiration' => null,
                'appealed' => false,
                'appealled' => false,
                'denied' => true,
                'warning' => false,
                'nonBypassable' => $nonBypassable,
                'range' => $pattern,
            ], 'Your IP range is banned.');
        }
    }

    /**
     * Checks uploaded files' SHA-256 hashes against active global or board hash bans.
     *
     * @param list<array<string, mixed>> $uploadedFiles
     * @throws HashBanException
     */
    public function enforceHashBans(string $boardUri, array $uploadedFiles): void
    {
        if ($uploadedFiles === []) {
            return;
        }

        $hashes = array_values(array_unique(array_filter(array_map(
            static fn(array $f): string => strtolower((string) ($f['sha256'] ?? '')),
            $uploadedFiles
        ))));

        if ($hashes === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($hashes), '?'));
        $params = array_merge($hashes, [$boardUri]);
        $rows = $this->db->fetchAll(
            "SELECT sha256, board_uri, reason FROM hash_bans
             WHERE sha256 IN ({$placeholders}) AND (board_uri IS NULL OR board_uri = ?)",
            $params
        );

        if ($rows === []) {
            return;
        }

        $byHash = [];
        foreach ($rows as $row) {
            $byHash[strtolower((string) $row['sha256'])] = $row;
        }

        $matches = [];
        foreach ($uploadedFiles as $f) {
            $sha = strtolower((string) ($f['sha256'] ?? ''));
            if (isset($byHash[$sha])) {
                $matches[] = [
                    'file' => (string) ($f['originalName'] ?? $sha),
                    'boardUri' => $byHash[$sha]['board_uri'] !== null ? (string) $byHash[$sha]['board_uri'] : null,
                    'sha256' => $sha,
                    'reason' => (string) ($byHash[$sha]['reason'] ?? ''),
                ];
            }
        }

        if ($matches !== []) {
            throw new HashBanException($matches);
        }
    }

    /**
     * Places an IP ban (or warning) and optionally records a ban_message on the target posting.
     *
     * @param array<string, mixed> $actor
     */
    public function placeIpBan(
        string $ip,
        ?string $boardUri,
        string $reason,
        ?string $duration,
        array $actor,
        bool $isWarning = false,
        bool $nonBypassable = false,
        int $rangeType = 0
    ): int {
        $ip = trim($ip);
        if ($ip === '') {
            throw new \InvalidArgumentException('IP address is required.');
        }

        $seconds = $isWarning ? 365 * 86400 : self::parseDurationSeconds($duration);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $seconds);
        $cleanReason = mb_substr(trim($reason), 0, 255, 'UTF-8');
        $cleanBoard = ($boardUri !== null && trim($boardUri) !== '') ? trim($boardUri) : null;

        $this->db->execute(
            'INSERT INTO bans (board_uri, ip, range_type, reason, applied_by, warning, non_bypassable, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $cleanBoard,
                $ip,
                $rangeType,
                $cleanReason,
                (string) $actor['login'],
                $isWarning ? 1 : 0,
                $nonBypassable ? 1 : 0,
                $expiresAt,
            ]
        );
        $banId = (int) $this->db->lastInsertId();

        $this->offenseOps?->record($ip, $cleanBoard, $cleanReason, $expiresAt, (string) $actor['login']);

        $scope = $cleanBoard !== null ? '/' . $cleanBoard . '/' : 'global';
        $kind = $isWarning ? 'warned' : 'banned';
        $this->logOps->record(
            (string) $actor['login'],
            $cleanBoard === null,
            $cleanBoard,
            'ban',
            sprintf('User %s %s an IP on %s (Ban #%d, expires %s UTC). Reason: %s', $actor['login'], $kind, $scope, $banId, $expiresAt, $cleanReason ?: 'none')
        );

        return $banId;
    }

    /**
     * Mass-bans a newline/comma-separated list of clear IPs (global staff only).
     *
     * @param array<string, mixed> $actor
     */
    public function massBan(
        string $ipsRaw,
        ?string $duration,
        string $reason,
        bool $nonBypassable,
        array $actor
    ): int {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_GLOBAL_VOLUNTEER);

        $parts = preg_split('/[\r\n,;\s]+/', trim($ipsRaw)) ?: [];
        $count = 0;
        foreach ($parts as $ip) {
            $ip = trim($ip);
            if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $this->placeIpBan($ip, null, $reason, $duration, $actor, false, $nonBypassable);
            $count++;
        }
        return $count;
    }

    /**
     * Submits a ban appeal from a banned user.
     */
    public function appealBan(int $banId, string $appealText): void
    {
        $appealText = mb_substr(trim($appealText), 0, 512, 'UTF-8');
        if ($appealText === '') {
            throw new \InvalidArgumentException('Appeal text cannot be blank.');
        }

        $ban = $this->db->fetchOne('SELECT * FROM bans WHERE id = ? AND expires_at > UTC_TIMESTAMP()', [$banId]);
        if ($ban === null) {
            throw new \RuntimeException('Ban not found or already expired.');
        }
        if ((int) $ban['denied'] === 1) {
            throw new \RuntimeException('This ban appeal has already been denied.');
        }
        if ((int) $ban['appealed'] === 1) {
            throw new \RuntimeException('This ban has already been appealed.');
        }

        $this->db->execute(
            'UPDATE bans SET appealed = 1, appeal_text = ? WHERE id = ?',
            [$appealText, $banId]
        );
    }

    /**
     * Denies a ban appeal.
     *
     * @param array<string, mixed> $actor
     */
    public function denyAppeal(int $banId, array $actor, BoardOps $boardOps): void
    {
        $ban = $this->db->fetchOne('SELECT * FROM bans WHERE id = ?', [$banId]);
        if ($ban === null) {
            throw new \RuntimeException('Ban not found.');
        }
        $this->assertCanManageBanScope($ban['board_uri'] !== null ? (string) $ban['board_uri'] : null, $actor, $boardOps);

        $this->db->execute('UPDATE bans SET denied = 1 WHERE id = ?', [$banId]);
        $this->logOps->record(
            (string) $actor['login'],
            $ban['board_uri'] === null,
            $ban['board_uri'] !== null ? (string) $ban['board_uri'] : null,
            'banDeny',
            sprintf('User %s denied appeal for ban #%d.', $actor['login'], $banId)
        );
    }

    /**
     * Lifts an IP ban or range/ASN ban.
     *
     * @param array<string, mixed> $actor
     */
    public function liftBan(int $banId, array $actor, BoardOps $boardOps, bool $isRange = false): void
    {
        if ($isRange) {
            $rb = $this->db->fetchOne('SELECT * FROM range_bans WHERE id = ?', [$banId]);
            if ($rb === null) {
                throw new \RuntimeException('Range ban not found.');
            }
            $this->assertCanManageBanScope($rb['board_uri'] !== null ? (string) $rb['board_uri'] : null, $actor, $boardOps);
            $this->db->execute('DELETE FROM range_bans WHERE id = ?', [$banId]);
            $this->logOps->record(
                (string) $actor['login'],
                $rb['board_uri'] === null,
                $rb['board_uri'] !== null ? (string) $rb['board_uri'] : null,
                'banLift',
                sprintf('User %s lifted range/ASN ban #%d (%s).', $actor['login'], $banId, $rb['range_cidr_or_prefix'])
            );
            return;
        }

        $ban = $this->db->fetchOne('SELECT * FROM bans WHERE id = ?', [$banId]);
        if ($ban === null) {
            // Fallback: check range_bans in case frontend submitted /liftBan.js from rangeBans.html
            $rb = $this->db->fetchOne('SELECT * FROM range_bans WHERE id = ?', [$banId]);
            if ($rb !== null) {
                $this->liftBan($banId, $actor, $boardOps, true);
                return;
            }
            throw new \RuntimeException('Ban not found.');
        }

        $this->assertCanManageBanScope($ban['board_uri'] !== null ? (string) $ban['board_uri'] : null, $actor, $boardOps);
        $this->db->execute('DELETE FROM bans WHERE id = ?', [$banId]);
        $this->logOps->record(
            (string) $actor['login'],
            $ban['board_uri'] === null,
            $ban['board_uri'] !== null ? (string) $ban['board_uri'] : null,
            'banLift',
            sprintf('User %s lifted ban #%d.', $actor['login'], $banId)
        );
    }

    /**
     * Lists active IP bans (optionally filtered by boardUri and/or appealed-only).
     *
     * @return list<array<string, mixed>>
     */
    public function listBans(?string $boardUri, bool $appealedOnly = false): array
    {
        $where = ['expires_at > UTC_TIMESTAMP()'];
        $params = [];

        if ($boardUri !== null && $boardUri !== '') {
            $where[] = 'board_uri = ?';
            $params[] = $boardUri;
        } else {
            $where[] = 'board_uri IS NULL';
        }

        if ($appealedOnly) {
            $where[] = 'appealed = 1 AND denied = 0';
        }

        return $this->db->fetchAll(
            'SELECT * FROM bans WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC LIMIT 500',
            $params
        );
    }

    /**
     * Places a range ban (CIDR or IP prefix) or ASN ban.
     *
     * @param array<string, mixed> $actor
     */
    public function placeRangeBan(
        string $rangeOrAsn,
        ?string $boardUri,
        string $reason,
        bool $isAsn,
        bool $nonBypassable,
        array $actor,
        BoardOps $boardOps
    ): int {
        $cleanBoard = ($boardUri !== null && trim($boardUri) !== '') ? trim($boardUri) : null;
        $this->assertCanManageBanScope($cleanBoard, $actor, $boardOps);

        $pattern = trim($rangeOrAsn);
        if ($pattern === '') {
            throw new \InvalidArgumentException($isAsn ? 'ASN is required.' : 'IP range is required.');
        }
        if ($isAsn && !preg_match('/^(AS)?\d+$/i', $pattern)) {
            throw new \InvalidArgumentException('Invalid ASN format (e.g. 12345 or AS12345).');
        }

        $this->db->execute(
            'INSERT INTO range_bans (range_cidr_or_prefix, board_uri, reason, asn_flag, non_bypassable, applied_by)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                $pattern,
                $cleanBoard,
                mb_substr(trim($reason), 0, 255, 'UTF-8'),
                $isAsn ? 1 : 0,
                $nonBypassable ? 1 : 0,
                (string) $actor['login'],
            ]
        );
        $id = (int) $this->db->lastInsertId();

        $this->logOps->record(
            (string) $actor['login'],
            $cleanBoard === null,
            $cleanBoard,
            $isAsn ? 'asnBan' : 'rangeBan',
            sprintf('User %s placed %s ban #%d (%s).', $actor['login'], $isAsn ? 'ASN' : 'range', $id, $pattern)
        );
        return $id;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRangeBans(?string $boardUri, bool $asnOnly = false): array
    {
        $asnVal = $asnOnly ? 1 : 0;
        if ($boardUri !== null && $boardUri !== '') {
            return $this->db->fetchAll(
                'SELECT * FROM range_bans WHERE board_uri = ? AND asn_flag = ? ORDER BY created_at DESC LIMIT 500',
                [$boardUri, $asnVal]
            );
        }
        return $this->db->fetchAll(
            'SELECT * FROM range_bans WHERE board_uri IS NULL AND asn_flag = ? ORDER BY created_at DESC LIMIT 500',
            [$asnVal]
        );
    }

    /**
     * Places a SHA-256 hash ban (global or per-board).
     *
     * @param array<string, mixed> $actor
     */
    public function placeHashBan(
        string $sha256,
        ?string $boardUri,
        string $reason,
        array $actor,
        BoardOps $boardOps
    ): int {
        $cleanBoard = ($boardUri !== null && trim($boardUri) !== '') ? trim($boardUri) : null;
        $this->assertCanManageBanScope($cleanBoard, $actor, $boardOps);

        $hash = strtolower(trim($sha256));
        if (!preg_match('/^[a-f0-9]{64}$/', $hash)) {
            throw new \InvalidArgumentException('Hash must be a valid 64-character SHA-256 hex digest.');
        }

        $this->db->execute(
            'INSERT IGNORE INTO hash_bans (sha256, board_uri, reason, applied_by) VALUES (?, ?, ?, ?)',
            [$hash, $cleanBoard, mb_substr(trim($reason), 0, 255, 'UTF-8'), (string) $actor['login']]
        );
        $id = (int) $this->db->lastInsertId();

        $this->logOps->record(
            (string) $actor['login'],
            $cleanBoard === null,
            $cleanBoard,
            'hashBan',
            sprintf('User %s hash-banned SHA-256 %s.', $actor['login'], $hash)
        );
        return $id;
    }

    /**
     * Lifts a hash ban by ID.
     *
     * @param array<string, mixed> $actor
     */
    public function liftHashBan(int $hashBanId, array $actor, BoardOps $boardOps): void
    {
        $row = $this->db->fetchOne('SELECT * FROM hash_bans WHERE id = ?', [$hashBanId]);
        if ($row === null) {
            throw new \RuntimeException('Hash ban not found.');
        }
        $this->assertCanManageBanScope($row['board_uri'] !== null ? (string) $row['board_uri'] : null, $actor, $boardOps);

        $this->db->execute('DELETE FROM hash_bans WHERE id = ?', [$hashBanId]);
        $this->logOps->record(
            (string) $actor['login'],
            $row['board_uri'] === null,
            $row['board_uri'] !== null ? (string) $row['board_uri'] : null,
            'hashBanLift',
            sprintf('User %s lifted hash ban %s.', $actor['login'], $row['sha256'])
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listHashBans(?string $boardUri): array
    {
        if ($boardUri !== null && $boardUri !== '') {
            return $this->db->fetchAll(
                'SELECT * FROM hash_bans WHERE board_uri = ? ORDER BY created_at DESC LIMIT 500',
                [$boardUri]
            );
        }
        return $this->db->fetchAll(
            'SELECT * FROM hash_bans WHERE board_uri IS NULL ORDER BY created_at DESC LIMIT 500'
        );
    }

    /**
     * Checks if an IPv4 or IPv6 address matches a CIDR block (e.g. 192.168.1.0/24)
     * or LynxChan-style prefix (e.g. 192.168 or 192.168.1 or 192.168.*).
     */
    public static function ipMatchesRange(string $ip, string $pattern): bool
    {
        $ip = trim($ip);
        $pattern = trim($pattern);
        if ($ip === '' || $pattern === '') {
            return false;
        }
        if ($ip === $pattern) {
            return true;
        }

        // CIDR match (IPv4 or IPv6)
        if (str_contains($pattern, '/')) {
            [$subnet, $bitsStr] = explode('/', $pattern, 2);
            $bits = (int) $bitsStr;
            $ipBin = @inet_pton($ip);
            $subBin = @inet_pton($subnet);
            if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
                return false;
            }
            $maxBits = strlen($ipBin) * 8;
            if ($bits < 0 || $bits > $maxBits) {
                return false;
            }
            $fullBytes = intdiv($bits, 8);
            $remBits = $bits % 8;
            if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subBin, 0, $fullBytes)) {
                return false;
            }
            if ($remBits > 0) {
                $mask = (0xFF << (8 - $remBits)) & 0xFF;
                if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subBin[$fullBytes]) & $mask)) {
                    return false;
                }
            }
            return true;
        }

        // Prefix match (e.g. "192.168" or "192.168.1." or "192.168.*")
        $cleanPrefix = rtrim(str_replace('*', '', $pattern), '.');
        if ($cleanPrefix !== '' && (str_starts_with($ip, $cleanPrefix . '.') || $ip === $cleanPrefix)) {
            return true;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $actor
     */
    private function assertCanManageBanScope(?string $boardUri, array $actor, BoardOps $boardOps): void
    {
        if ($boardUri === null || $boardUri === '') {
            RoleOps::requireGlobalRole($actor, RoleOps::ROLE_GLOBAL_VOLUNTEER);
            return;
        }
        $board = $boardOps->getBoard($boardUri);
        if ($board === null) {
            throw new \RuntimeException('Board not found.');
        }
        RoleOps::requireBoardMod($board, $actor);
    }
}
