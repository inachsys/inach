<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Thrown when an IP or range/ASN ban blocks posting.
 * Carries structured ban metadata for ban.html rendering and /.api/* JSON responses.
 */
final class BanException extends \RuntimeException
{
    /**
     * @param array<string, mixed> $banData
     */
    public function __construct(
        public readonly array $banData,
        string $message = 'You are banned.'
    ) {
        parent::__construct($message);
    }
}
