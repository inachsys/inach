<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Overboard & SFW Overboard thread aggregation.
 * Mirrors src/be/engine/overboardOps.js and /overboard/, /sfw/.
 */
final class OverboardOps
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly MediaOps $mediaOps,
        private readonly array $config
    ) {
    }

    /**
     * Fetches latest bumped threads across boards, excluding unindexed boards
     * (and excluding non-SFW boards when $sfwOnly is true).
     *
     * @return list<array<string, mixed>>
     */
    public function getThreads(bool $sfwOnly, int $limit = 30): array
    {
        $limit = max(1, min(150, $limit));
        $sfwSql = $sfwOnly ? 'AND b.is_sfw = 1' : '';

        $rows = $this->db->fetchAll(
            "SELECT t.*, b.board_name, b.settings_json AS board_settings_json
             FROM threads t
             INNER JOIN boards b ON b.board_uri = t.board_uri
             WHERE t.archived = 0 AND t.trash = 0 {$sfwSql}
             ORDER BY t.last_bump DESC
             LIMIT " . ($limit * 3)
        );

        $filtered = [];
        foreach ($rows as $row) {
            $bSettings = json_decode((string) ($row['board_settings_json'] ?? '[]'), true);
            if (is_array($bSettings) && in_array('unindex', $bSettings, true)) {
                continue;
            }
            $filtered[] = $row;
            if (count($filtered) >= $limit) {
                break;
            }
        }

        return $filtered;
    }

    /**
     * Builds LynxChan-compatible JSON for /<overboard>/1.json.
     *
     * @return array<string, mixed>
     */
    public function buildOverboardJson(bool $sfwOnly, int $limit = 30): array
    {
        $threads = $this->getThreads($sfwOnly, $limit);
        $previewLimit = (int) ($this->config['preview_posts_per_thread'] ?? 5);
        $outThreads = [];

        foreach ($threads as $t) {
            $bUri = (string) $t['board_uri'];
            $tid = (int) $t['thread_id'];

            $replies = array_reverse($this->db->fetchAll(
                "SELECT * FROM posts
                 WHERE board_uri = ? AND thread_id = ? AND trash = 0
                 ORDER BY post_id DESC
                 LIMIT {$previewLimit}",
                [$bUri, $tid]
            ));

            $postIds = [$tid];
            foreach ($replies as $r) {
                $postIds[] = (int) $r['post_id'];
            }
            $filesByPost = $this->mediaOps->getFilesForPosts($bUri, $postIds);

            $postsJson = [];
            foreach ($replies as $r) {
                $pid = (int) $r['post_id'];
                $postsJson[] = [
                    'name' => (string) $r['name'],
                    'signedRole' => $r['signed_role'],
                    'email' => $r['email'],
                    'id' => $r['poster_id'],
                    'subject' => $r['subject'],
                    'markdown' => (string) $r['markdown'],
                    'message' => (string) $r['message'],
                    'postId' => $pid,
                    'creation' => $this->toIso8601((string) $r['created_at']),
                    'files' => $filesByPost[$pid] ?? [],
                ];
            }

            $outThreads[] = [
                'boardUri' => $bUri,
                'threadId' => $tid,
                'name' => (string) $t['name'],
                'subject' => $t['subject'],
                'markdown' => (string) $t['markdown'],
                'message' => (string) $t['message'],
                'locked' => (int) $t['locked'] === 1,
                'pinned' => (int) $t['pinned'] === 1,
                'cyclic' => (int) $t['cyclic'] === 1,
                'autoSage' => (int) $t['auto_sage'] === 1,
                'postCount' => (int) $t['post_count'],
                'fileCount' => (int) $t['file_count'],
                'creation' => $this->toIso8601((string) $t['created_at']),
                'lastBump' => $this->toIso8601((string) $t['last_bump']),
                'files' => $filesByPost[$tid] ?? [],
                'posts' => $postsJson,
            ];
        }

        return ['threads' => $outThreads];
    }

    /**
     * Builds catalog JSON for /<overboard>/catalog.json.
     *
     * @return list<array<string, mixed>>
     */
    public function buildCatalogJson(bool $sfwOnly, int $limit = 60): array
    {
        $threads = $this->getThreads($sfwOnly, $limit);
        $catalog = [];

        foreach ($threads as $t) {
            $bUri = (string) $t['board_uri'];
            $tid = (int) $t['thread_id'];
            $filesByPost = $this->mediaOps->getFilesForPosts($bUri, [$tid]);
            $files = $filesByPost[$tid] ?? [];

            $catalog[] = [
                'boardUri' => $bUri,
                'threadId' => $tid,
                'subject' => $t['subject'],
                'message' => (string) $t['message'],
                'markdown' => (string) $t['markdown'],
                'postCount' => (int) $t['post_count'],
                'fileCount' => (int) $t['file_count'],
                'locked' => (int) $t['locked'] === 1,
                'pinned' => (int) $t['pinned'] === 1,
                'cyclic' => (int) $t['cyclic'] === 1,
                'autoSage' => (int) $t['auto_sage'] === 1,
                'lastBump' => $this->toIso8601((string) $t['last_bump']),
                'creation' => $this->toIso8601((string) $t['created_at']),
                'thumb' => $files !== [] ? (string) $files[0]['thumb'] : null,
            ];
        }

        return $catalog;
    }

    private function toIso8601(string $sqlUtc): string
    {
        $ts = strtotime($sqlUtc . ' UTC');
        return $ts !== false ? gmdate('Y-m-d\TH:i:s.000\Z', $ts) : $sqlUtc;
    }
}
