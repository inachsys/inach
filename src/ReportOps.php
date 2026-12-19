<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Open and closed report queues and report closure actions.
 * Mirrors /openReports.js, /closeReports.js, /closedReports.js.
 */
final class ReportOps
{
    public function __construct(
        private readonly Db $db,
        private readonly BoardOps $boardOps,
        private readonly PostingOps $postingOps,
        private readonly BanOps $banOps,
        private readonly LogOps $logOps
    ) {
    }

    /**
     * Lists open reports for a board (or global open reports when $boardUri is null).
     *
     * @return list<array<string, mixed>>
     */
    public function listOpenReports(?string $boardUri = null): array
    {
        if ($boardUri !== null && $boardUri !== '') {
            return $this->db->fetchAll(
                'SELECT * FROM reports WHERE board_uri = ? AND closed_at IS NULL ORDER BY created_at DESC LIMIT 300',
                [$boardUri]
            );
        }
        return $this->db->fetchAll(
            'SELECT * FROM reports WHERE is_global = 1 AND closed_at IS NULL ORDER BY created_at DESC LIMIT 300'
        );
    }

    /**
     * Lists closed reports for a board (or global closed reports when $boardUri is null).
     *
     * @return list<array<string, mixed>>
     */
    public function listClosedReports(?string $boardUri = null): array
    {
        if ($boardUri !== null && $boardUri !== '') {
            return $this->db->fetchAll(
                'SELECT * FROM reports WHERE board_uri = ? AND closed_at IS NOT NULL ORDER BY closed_at DESC LIMIT 300',
                [$boardUri]
            );
        }
        return $this->db->fetchAll(
            'SELECT * FROM reports WHERE is_global = 1 AND closed_at IS NOT NULL ORDER BY closed_at DESC LIMIT 300'
        );
    }

    /**
     * Closes one or more reports, optionally deleting reported content and/or banning the reporter.
     *
     * @param list<int> $reportIds
     * @param array<string, mixed> $user
     */
    public function closeReports(
        array $reportIds,
        bool $deleteContent,
        bool $banReporter,
        string $banReason,
        string $banDuration,
        array $user
    ): int {
        $closed = 0;
        $now = gmdate('Y-m-d H:i:s');

        foreach ($reportIds as $rid) {
            if ($rid <= 0) {
                continue;
            }
            $report = $this->db->fetchOne('SELECT * FROM reports WHERE id = ? AND closed_at IS NULL', [$rid]);
            if ($report === null) {
                continue;
            }

            $boardUri = (string) $report['board_uri'];
            $isGlobal = (int) $report['is_global'] === 1;

            if ($isGlobal) {
                if (!RoleOps::isGlobalStaff($user)) {
                    $board = $this->boardOps->getBoard($boardUri);
                    if ($board === null || !RoleOps::canModerateBoard($board, $user)) {
                        continue;
                    }
                }
            } else {
                $board = $this->boardOps->getBoard($boardUri);
                if ($board === null || !RoleOps::canModerateBoard($board, $user)) {
                    continue;
                }
            }

            if ($deleteContent) {
                $this->postingOps->deleteContent([[
                    'board' => $boardUri,
                    'thread' => (int) $report['thread_id'],
                    'post' => $report['post_id'] !== null ? (int) $report['post_id'] : null,
                ]], null, false, false, $user);
            }

            if ($banReporter && !empty($report['reporter_ip'])) {
                $this->banOps->placeIpBan(
                    (string) $report['reporter_ip'],
                    $isGlobal ? null : $boardUri,
                    $banReason !== '' ? $banReason : 'Abuse of report system',
                    $banDuration !== '' ? $banDuration : '1d',
                    $user
                );
            }

            $this->db->execute(
                'UPDATE reports SET closed_by = ?, closed_at = ? WHERE id = ?',
                [(string) $user['login'], $now, $rid]
            );

            $this->logOps->record(
                (string) $user['login'],
                $isGlobal,
                $boardUri,
                'reportClosure',
                sprintf(
                    'User %s closed report #%d on /%s/%d%s.',
                    $user['login'],
                    $rid,
                    $boardUri,
                    (int) ($report['post_id'] ?? $report['thread_id']),
                    $deleteContent ? ' (deleted content)' : ''
                )
            );
            $closed++;
        }

        return $closed;
    }
}
