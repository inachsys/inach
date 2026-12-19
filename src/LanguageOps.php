<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Alternative frontend / language pack registry.
 * Mirrors /languages.js, /addLanguage.js, /deleteLanguage.js.
 */
final class LanguageOps
{
    public function __construct(
        private readonly Db $db,
        private readonly LogOps $logOps
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listLanguages(): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM languages ORDER BY id ASC');
        foreach ($rows as &$row) {
            $vals = json_decode((string) ($row['header_values_json'] ?? '[]'), true);
            $row['headerValues'] = is_array($vals) ? $vals : [];
        }
        unset($row);
        return $rows;
    }

    /**
     * @param array<string, mixed> $actor
     */
    public function addLanguage(string $headerValuesRaw, string $frontEndPath, string $languagePackPath, array $actor): int
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_ADMIN);

        $headers = array_values(array_filter(array_map(
            static fn(string $s): string => strtolower(trim($s)),
            explode(',', $headerValuesRaw)
        )));
        if ($headers === []) {
            throw new \InvalidArgumentException('At least one Accept-Language header value is required.');
        }

        $this->db->execute(
            'INSERT INTO languages (header_values_json, front_end_path, language_pack_path) VALUES (?, ?, ?)',
            [
                json_encode($headers),
                trim($frontEndPath),
                trim($languagePackPath),
            ]
        );
        $id = (int) $this->db->lastInsertId();

        $this->logOps->record(
            (string) $actor['login'],
            true,
            null,
            'languageAdd',
            sprintf('User %s added language mapping (%s).', $actor['login'], implode(', ', $headers))
        );
        return $id;
    }

    /**
     * @param array<string, mixed> $actor
     */
    public function deleteLanguage(int $languageId, array $actor): void
    {
        RoleOps::requireGlobalRole($actor, RoleOps::ROLE_ADMIN);
        $this->db->execute('DELETE FROM languages WHERE id = ?', [$languageId]);
        $this->logOps->record(
            (string) $actor['login'],
            true,
            null,
            'languageDelete',
            sprintf('User %s deleted language mapping #%d.', $actor['login'], $languageId)
        );
    }
}
