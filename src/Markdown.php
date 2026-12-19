<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * LynxChan-compatible Markdown renderer, word-filter applier, and DES/SHA tripcode processor.
 * Mirrors src/be/engine/postingOps/common.js.
 */
final class Markdown
{
    public function __construct(
        private readonly Db $db,
        private readonly string $tripcodeSecret = 'lynxchan-php-default-tripcode-secret'
    ) {
    }

    /**
     * Escapes HTML entities using &apos; for single quotes so '''bold''' and ''italic'' parse identically to LynxChan.
     */
    public static function cleanHtml(string $text): string
    {
        return str_replace(
            ['&', '<', '>', '"', "'"],
            ['&amp;', '&lt;', '&gt;', '&quot;', '&apos;'],
            $text
        );
    }

    /**
     * Applies board-specific and global word filters before markdown conversion.
     */
    public function applyFilters(string $boardUri, string $message, int $maxLength = 4096): string
    {
        $filters = $this->db->fetchAll(
            'SELECT original_term, replacement_term, case_insensitive
             FROM filters
             WHERE board_uri IS NULL OR board_uri = ?
             ORDER BY id ASC',
            [$boardUri]
        );

        foreach ($filters as $filter) {
            $term = (string) $filter['original_term'];
            if ($term === '') {
                continue;
            }
            $replacement = (string) $filter['replacement_term'];
            $flags = ((int) $filter['case_insensitive'] === 1) ? 'iu' : 'u';
            $pattern = '/' . preg_quote($term, '/') . '/' . $flags;
            $replaced = preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $replacement), $message);
            if ($replaced !== null) {
                $message = $replaced;
            }
        }

        if (mb_strlen($message, 'UTF-8') > $maxLength) {
            $message = mb_substr($message, 0, $maxLength, 'UTF-8');
        }

        return $message;
    }

    /**
     * Processes DES (#pass) and SHA-256 (##secure) tripcodes and #rs role signature requests.
     *
     * @return array{name: string, wishesToSign: bool}
     */
    public function processNameAndTripcode(string $rawName, string $defaultAnonymous = 'Anonymous'): array
    {
        $name = trim($rawName);
        if ($name === '') {
            return ['name' => $defaultAnonymous, 'wishesToSign' => false];
        }

        $wishesToSign = false;
        $rsPos = stripos($name, '#rs');
        if ($rsPos !== false) {
            $wishesToSign = true;
            $name = substr($name, 0, $rsPos);
            $name = trim($name);
            return [
                'name' => $name !== '' ? $name : $defaultAnonymous,
                'wishesToSign' => true,
            ];
        }

        $hashPos = strpos($name, '#');
        if ($hashPos === false) {
            return ['name' => $name, 'wishesToSign' => false];
        }

        $baseName = substr($name, 0, $hashPos);
        $rest = substr($name, $hashPos);

        // Secure tripcode: ##password (SHA-256 keyed)
        if (str_starts_with($rest, '##')) {
            $securePass = substr($rest, 2);
            if ($securePass === '') {
                return ['name' => $baseName !== '' ? $baseName : $defaultAnonymous, 'wishesToSign' => false];
            }
            $trip = $this->resolveSecureTripcode($securePass);
            return [
                'name' => $baseName . '##' . $trip,
                'wishesToSign' => false,
            ];
        }

        // Standard tripcode: #password (DES crypt, with SHA fallback if crypt unavailable)
        $password = substr($rest, 1);
        if ($password === '') {
            return ['name' => $baseName !== '' ? $baseName : $defaultAnonymous, 'wishesToSign' => false];
        }

        $trip = $this->computeDesTripcode($password);
        return [
            'name' => $baseName . '#' . $trip,
            'wishesToSign' => false,
        ];
    }

    private function computeDesTripcode(string $password): string
    {
        $saltSource = substr($password . 'H.', 1, 2);
        $salt = preg_replace('/[^\.-z]/', '.', $saltSource) ?? '..';
        $salt = strtr($salt, ':;<=>?@[\\]^_`', 'ABCDEFGabcdef');

        $crypted = crypt($password, $salt);
        if (strlen($crypted) >= 10 && !str_starts_with($crypted, '*')) {
            return substr($crypted, -10);
        }

        // Fallback to SHA-256 base64 (matching LynxChan's Node crypto fallback)
        return substr(base64_encode(hash('sha256', $password, true)), 0, 10);
    }

    private function resolveSecureTripcode(string $password): string
    {
        $passHash = hash('sha256', $password);
        $existing = $this->db->fetchOne(
            'SELECT tripcode FROM tripcodes WHERE password_hash = ?',
            [$passHash]
        );
        if ($existing !== null) {
            return (string) $existing['tripcode'];
        }

        $raw = hash_hmac('sha256', $password, $this->tripcodeSecret, true);
        $trip = substr(str_replace(['+', '/', '='], ['A', 'B', ''], base64_encode($raw)), 0, 10);

        try {
            $this->db->execute(
                'INSERT INTO tripcodes (password_hash, tripcode) VALUES (?, ?)',
                [$passHash, $trip]
            );
        } catch (\Throwable) {
            // Concurrent insert race; safe to return deterministic tripcode
        }

        return $trip;
    }

    /**
     * Converts raw post message text into LynxChan HTML markdown.
     */
    public function render(
        string $message,
        string $boardUri,
        bool $allowCode = true,
        bool $isBoardMessage = false
    ): string {
        $escaped = self::cleanHtml($message);
        $escaped = str_replace(["\r\n", "\r"], "\n", $escaped);

        if (!$isBoardMessage) {
            $escaped = $this->replaceQuotes($escaped, $boardUri);
        }

        return $this->replaceStyleMarkdown($escaped, $allowCode, $isBoardMessage);
    }

    /**
     * Resolves >>123 and >>>/board/123 quotelinks against MySQL threads/posts.
     */
    private function replaceQuotes(string $escaped, string $currentBoard): string
    {
        /** @var array<string, array<int, true>> $toLookup */
        $toLookup = [];

        if (preg_match_all('/&gt;&gt;&gt;\/(\w+)\/(\d+)/', $escaped, $crossMatches, PREG_SET_ORDER)) {
            foreach ($crossMatches as $m) {
                $toLookup[$m[1]][(int) $m[2]] = true;
            }
        }

        if (preg_match_all('/(?<!&gt;)&gt;&gt;(\d+)/', $escaped, $localMatches)) {
            foreach ($localMatches[1] as $pid) {
                $toLookup[$currentBoard][(int) $pid] = true;
            }
        }

        /** @var array<string, array<int, int>> $postToThread */
        $postToThread = [];
        foreach ($toLookup as $bUri => $idMap) {
            $ids = array_keys($idMap);
            if ($ids === []) {
                continue;
            }
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $params = array_merge([$bUri], $ids);

            $rows = $this->db->fetchAll(
                "SELECT post_id, thread_id FROM posts WHERE board_uri = ? AND post_id IN ($placeholders)",
                $params
            );
            foreach ($rows as $row) {
                $postToThread[$bUri][(int) $row['post_id']] = (int) $row['thread_id'];
            }

            $tRows = $this->db->fetchAll(
                "SELECT thread_id FROM threads WHERE board_uri = ? AND thread_id IN ($placeholders)",
                $params
            );
            foreach ($tRows as $row) {
                $tid = (int) $row['thread_id'];
                $postToThread[$bUri][$tid] = $tid;
            }
        }

        // Cross-board post quotes: >>>/b/123
        $escaped = preg_replace_callback(
            '/&gt;&gt;&gt;\/(\w+)\/(\d+)/',
            static function (array $m) use ($postToThread): string {
                $qBoard = $m[1];
                $qPost = (int) $m[2];
                $qThread = $postToThread[$qBoard][$qPost] ?? $qPost;
                $href = '/' . $qBoard . '/res/' . $qThread . '.html#' . $qPost;
                return '<a class="quoteLink" href="' . $href . '">&gt;&gt;&gt;/' . $qBoard . '/' . $qPost . '</a>';
            },
            $escaped
        ) ?? $escaped;

        // Cross-board board links: >>>/b/
        $escaped = preg_replace_callback(
            '/&gt;&gt;&gt;\/(\w+)\/(?!\d)/',
            static function (array $m): string {
                $qBoard = $m[1];
                return '<a href="/' . $qBoard . '/">&gt;&gt;&gt;/' . $qBoard . '/</a>';
            },
            $escaped
        ) ?? $escaped;

        // Same-board quotes: >>123
        $escaped = preg_replace_callback(
            '/(?<!&gt;)&gt;&gt;(\d+)/',
            static function (array $m) use ($postToThread, $currentBoard): string {
                $qPost = (int) $m[1];
                $qThread = $postToThread[$currentBoard][$qPost] ?? $qPost;
                $href = '/' . $currentBoard . '/res/' . $qThread . '.html#' . $qPost;
                return '<a class="quoteLink" href="' . $href . '">&gt;&gt;' . $qPost . '</a>';
            },
            $escaped
        ) ?? $escaped;

        return $escaped;
    }

    private function replaceStyleMarkdown(string $message, bool $replaceCode, bool $isBoardMessage): string
    {
        $codeSplits = $replaceCode ? $this->getTagSplits($message, 'code') : [];
        $lastEnd = 0;
        $final = '';

        foreach ($codeSplits as $split) {
            $final .= $this->replaceChunkMarkdown(substr($message, $lastEnd, $split['start'] - $lastEnd));
            $codeChunk = substr($message, $split['start'] + 6, $split['end'] - ($split['start'] + 6));
            $final .= '<code>' . $codeChunk . '</code>';
            $lastEnd = $split['end'] + 7;
        }

        $final .= $this->replaceChunkMarkdown(substr($message, $lastEnd));

        if (!$isBoardMessage) {
            $final = preg_replace_callback(
                '/(?<!href=&quot;|href=")(https?:\/\/[^\s<]+)/',
                static function (array $m): string {
                    $url = $m[1];
                    return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $url . '</a>';
                },
                $final
            ) ?? $final;
        }

        return $final;
    }

    private function replaceChunkMarkdown(string $message): string
    {
        $aaSplits = $this->getTagSplits($message, 'aa');
        $lastEnd = 0;
        $final = '';

        foreach ($aaSplits as $split) {
            $final .= $this->getSubChunkMarkdown(substr($message, $lastEnd, $split['start'] - $lastEnd));
            $aaChunk = substr($message, $split['start'] + 4, $split['end'] - ($split['start'] + 4));
            $final .= '<span class="aa">' . $aaChunk . '</span>';
            $lastEnd = $split['end'] + 5;
        }

        $final .= $this->getSubChunkMarkdown(substr($message, $lastEnd));
        return $final;
    }

    private function getSubChunkMarkdown(string $chunk): string
    {
        $lines = explode("\n", $chunk);
        foreach ($lines as &$line) {
            $line = $this->processLine($line);
        }
        unset($line);
        return implode("\n", $lines);
    }

    private function processLine(string $line): string
    {
        // Greentext (only lines starting with '>' that are not already quotelink anchors)
        if (str_starts_with($line, '&gt;')) {
            $line = '<span class="greenText">' . $line . '</span>';
        }

        // ==redtext==
        $line = preg_replace('/==(.+?)==/', '<span class="redText">$1</span>', $line) ?? $line;

        // '''bold'''
        $line = preg_replace('/&apos;&apos;&apos;(.+?)&apos;&apos;&apos;/', '<strong>$1</strong>', $line) ?? $line;

        // ''italic''
        $line = preg_replace('/&apos;&apos;(.+?)&apos;&apos;/', '<em>$1</em>', $line) ?? $line;

        // __underline__
        $line = preg_replace('/__(.+?)__/', '<u>$1</u>', $line) ?? $line;

        // ~~strikethrough~~
        $line = preg_replace('/~~(.+?)~~/', '<s>$1</s>', $line) ?? $line;

        // [spoiler]...[/spoiler]
        $line = preg_replace('/\[spoiler\](.+?)\[\/spoiler\]/', '<span class="spoiler">$1</span>', $line) ?? $line;

        // **spoiler**
        $line = preg_replace('/\*\*(.+?)\*\*/', '<span class="spoiler">$1</span>', $line) ?? $line;

        return $line;
    }

    /**
     * @return list<array{start: int, end: int}>
     */
    private function getTagSplits(string $message, string $tag): array
    {
        $splits = [];
        $open = '[' . $tag . ']';
        $close = '[/' . $tag . ']';
        $offset = 0;
        $openPos = null;

        while (true) {
            $needle = $openPos === null ? $open : $close;
            $pos = strpos($message, $needle, $offset);
            if ($pos === false) {
                break;
            }
            $offset = $pos + 1;
            if ($openPos === null) {
                $openPos = $pos;
            } else {
                $splits[] = ['start' => $openPos, 'end' => $pos];
                $openPos = null;
            }
        }

        return $splits;
    }
}
