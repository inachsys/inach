<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * IP Offense Record history (automatically populated on every ban or warning).
 * Mirrors /offenseRecord.js.
 */
final class OffenseOps
{
    public function __construct(
        private readonly Db $db
    ) {
    }

    public function record(
        string $ip,
        ?string $boardUri,
        string $reason,
        ?string $expirationSql,
        string $appliedBy
    ): void {
        try {
            $this->db->execute(
                'INSERT INTO offenses (ip, board_uri, reason, expiration, applied_by)
                 VALUES (?, ?, ?, ?, ?)',
                [
                    $ip,
                    ($boardUri !== null && $boardUri !== '') ? $boardUri : null,
                    mb_substr(trim($reason), 0, 255, 'UTF-8'),
                    $expirationSql,
                    $appliedBy,
                ]
            );
        } catch (\Throwable) {
            // Do not fail ban placement if offenses table has not been migrated yet
        }
    }

    /**
     * Looks up prior offenses by clear IP or by resolving the IP of a posting (boardUri + postId/threadId).
     *
     * @return array{ip: ?string, offenses: list<array<string, mixed>>}
     */
    public function getOffenses(?string $ip, ?string $boardUri = null, ?int $postId = null, ?int $threadId = null): array
    {
        $targetIp = trim((string) $ip);

        if ($targetIp === '' && $boardUri !== null && $boardUri !== '') {
            if ($postId !== null && $postId > 0) {
                $targetIp = (string) ($this->db->fetchColumn(
                    'SELECT ip FROM posts WHERE board_uri = ? AND post_id = ?',
                    [$boardUri, $postId]
                ) ?: '');
            }
            if ($targetIp === '' && $threadId !== null && $threadId > 0) {
                $targetIp = (string) ($this->db->fetchColumn(
                    'SELECT ip FROM threads WHERE board_uri = ? AND thread_id = ?',
                    [$boardUri, $threadId]
                ) ?: '');
            }
        }

        if ($targetIp === '') {
            return ['ip' => null, 'offenses' => []];
        }

        $rows = $this->db->fetchAll(
            'SELECT * FROM offenses WHERE ip = ? ORDER BY created_at DESC LIMIT 200',
            [$targetIp]
        );

        return [
            'ip' => $targetIp,
            'offenses' => $rows,
        ];
    }
}
