<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Thrown when one or more uploaded files match a SHA-256 hash ban.
 */
final class HashBanException extends \RuntimeException
{
    /**
     * @param list<array{file: string, boardUri: ?string, sha256: string, reason: string}> $matches
     */
    public function __construct(
        public readonly array $matches,
        string $message = 'One or more uploaded files are hash-banned.'
    ) {
        parent::__construct($message);
    }
}
