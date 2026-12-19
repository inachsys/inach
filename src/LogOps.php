<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Public staff action logs.
 * Mirrors src/be/engine/logOps.js and /logs.js.
 */
final class LogOps
{
    public function __construct(
        private readonly Db $db
    ) {
    }

    public function record(
        string $userLogin,
        bool $globalFlag,
        ?string $boardUri,
        string $type,
        string $description
    ): void {
        $this->db->execute(
            'INSERT INTO staff_logs (user_login, global_flag, board_uri, type, description, log_time)
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())',
            [
                $userLogin,
                $globalFlag ? 1 : 0,
                $boardUri !== '' ? $boardUri : null,
                mb_substr($type, 0, 64, 'UTF-8'),
                $description,
            ]
        );
    }

    /**
     * Returns distinct YYYY-MM-DD log dates (most recent first).
     *
     * @return list<array{date: string, count: int}>
     */
    public function listLogDates(?string $boardUri = null): array
    {
        if ($boardUri !== null && $boardUri !== '') {
            $rows = $this->db->fetchAll(
                'SELECT DATE(log_time) AS log_date, COUNT(*) AS cnt
                 FROM staff_logs
                 WHERE board_uri = ?
                 GROUP BY DATE(log_time)
                 ORDER BY log_date DESC
                 LIMIT 90',
                [$boardUri]
            );
        } else {
            $rows = $this->db->fetchAll(
                'SELECT DATE(log_time) AS log_date, COUNT(*) AS cnt
                 FROM staff_logs
                 GROUP BY DATE(log_time)
                 ORDER BY log_date DESC
                 LIMIT 90'
            );
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'date' => (string) $row['log_date'],
                'count' => (int) $row['cnt'],
            ];
        }
        return $out;
    }

    /**
     * Returns all staff log entries for a specific YYYY-MM-DD date (optional boardUri filter).
     *
     * @return list<array<string, mixed>>
     */
    public function getLogsForDate(string $dateYmd, ?string $boardUri = null): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateYmd)) {
            return [];
        }

        $start = $dateYmd . ' 00:00:00';
        $end = $dateYmd . ' 23:59:59';

        if ($boardUri !== null && $boardUri !== '') {
            return $this->db->fetchAll(
                'SELECT * FROM staff_logs
                 WHERE board_uri = ? AND log_time BETWEEN ? AND ?
                 ORDER BY log_time DESC, id DESC
                 LIMIT 1000',
                [$boardUri, $start, $end]
            );
        }

        return $this->db->fetchAll(
            'SELECT * FROM staff_logs
             WHERE log_time BETWEEN ? AND ?
             ORDER BY log_time DESC, id DESC
             LIMIT 1000',
            [$start, $end]
        );
    }
}
