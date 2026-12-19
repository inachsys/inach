<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * PHP GD 6-character captcha generator and MySQL-backed validator.
 * Compatible with LynxChan's /captcha.js, /.api/solveCaptcha, and captcha.js cookies.
 */
final class CaptchaOps
{
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly array $config
    ) {
    }

    /**
     * Generates a new captcha, persists it in MySQL, sets cookies, and returns PNG bytes.
     *
     * @return array{captchaId: string, expiresAtUtc: string, png: string}
     */
    public function generate(): array
    {
        $this->purgeExpired();

        $captchaId = bin2hex(random_bytes(12)); // 24 hex chars (matches LynxChan's 24-char ObjectId)
        $answer = '';
        $maxIdx = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < 6; $i++) {
            $answer .= self::ALPHABET[random_int(0, $maxIdx)];
        }

        $ttl = (int) ($this->config['captcha_expiration'] ?? 300);
        $expiresTs = time() + $ttl;
        $expiresSql = gmdate('Y-m-d H:i:s', $expiresTs);
        $expiresUtc = gmdate('D, d M Y H:i:s', $expiresTs) . ' GMT';

        $this->db->execute(
            'INSERT INTO captchas (captcha_id, answer, solved, expires_at) VALUES (?, ?, 0, ?)',
            [$captchaId, $answer, $expiresSql]
        );

        $png = $this->renderPng($answer);

        return [
            'captchaId' => $captchaId,
            'expiresAtUtc' => $expiresUtc,
            'png' => $png,
        ];
    }

    /**
     * Renders PNG bytes for an existing, unexpired captcha ID (used by /noCookieCaptcha.js).
     */
    public function renderExisting(string $captchaId): ?string
    {
        $this->purgeExpired();
        $row = $this->db->fetchOne(
            'SELECT answer FROM captchas WHERE captcha_id = ? AND expires_at > UTC_TIMESTAMP()',
            [$captchaId]
        );
        if ($row === null) {
            return null;
        }
        return $this->renderPng((string) $row['answer']);
    }

    /**
     * Marks a captcha as solved (used by frontend JS via /.api/solveCaptcha).
     */
    public function solve(string $captchaId, string $answer): bool
    {
        $this->purgeExpired();
        $row = $this->db->fetchOne(
            'SELECT captcha_id, answer FROM captchas WHERE captcha_id = ? AND expires_at > UTC_TIMESTAMP()',
            [$captchaId]
        );
        if ($row === null) {
            return false;
        }
        if (strcasecmp((string) $row['answer'], trim($answer)) !== 0) {
            return false;
        }
        $this->db->execute('UPDATE captchas SET solved = 1 WHERE captcha_id = ?', [$captchaId]);
        return true;
    }

    /**
     * Verifies either a 24-char pre-solved captchaId OR a cookie captchaId + 6-char answer.
     */
    public function verify(?string $cookieCaptchaId, ?string $submittedInput, bool $consume = true): bool
    {
        $this->purgeExpired();
        $input = trim((string) $submittedInput);

        if ($input === '') {
            return false;
        }

        // Case 1: 24-char captchaId passed directly (after /.api/solveCaptcha or noCookieCaptcha)
        if (strlen($input) === 24) {
            $row = $this->db->fetchOne(
                'SELECT captcha_id, solved FROM captchas WHERE captcha_id = ? AND expires_at > UTC_TIMESTAMP()',
                [$input]
            );
            if ($row === null || (int) $row['solved'] !== 1) {
                return false;
            }
            if ($consume) {
                $this->db->execute('DELETE FROM captchas WHERE captcha_id = ?', [$input]);
            }
            return true;
        }

        // Case 2: Cookie captchaId + 6-char answer (standard form POST or direct API)
        $cid = trim((string) $cookieCaptchaId);
        if ($cid === '') {
            return false;
        }

        $row = $this->db->fetchOne(
            'SELECT captcha_id, answer, solved FROM captchas WHERE captcha_id = ? AND expires_at > UTC_TIMESTAMP()',
            [$cid]
        );
        if ($row === null) {
            return false;
        }

        $valid = ((int) $row['solved'] === 1) || (strcasecmp((string) $row['answer'], $input) === 0);
        if ($valid && $consume) {
            $this->db->execute('DELETE FROM captchas WHERE captcha_id = ?', [$cid]);
        }
        return $valid;
    }

    public function purgeExpired(): void
    {
        $this->db->execute('DELETE FROM captchas WHERE expires_at <= UTC_TIMESTAMP()');
    }

    private function renderPng(string $text): string
    {
        $width = 240;
        $height = 80;

        $img = imagecreatetruecolor($width, $height);
        if ($img === false) {
            throw new \RuntimeException('Failed to initialize GD image for captcha.');
        }

        $bg = imagecolorallocate($img, 245, 244, 240);
        imagefilledrectangle($img, 0, 0, $width, $height, $bg);

        // Background interference lines
        for ($i = 0; $i < 8; $i++) {
            $lineColor = imagecolorallocate($img, random_int(150, 210), random_int(150, 210), random_int(150, 210));
            imageline(
                $img,
                random_int(0, $width),
                random_int(0, $height),
                random_int(0, $width),
                random_int(0, $height),
                $lineColor
            );
        }

        // Render each character into a temporary canvas and copy scaled/rotated
        $len = strlen($text);
        $slotWidth = (int) (($width - 24) / $len);
        for ($i = 0; $i < $len; $i++) {
            $charImg = imagecreatetruecolor(24, 28);
            $charBg = imagecolorallocate($charImg, 255, 255, 255);
            imagefilledrectangle($charImg, 0, 0, 24, 28, $charBg);
            imagecolortransparent($charImg, $charBg);

            $fg = imagecolorallocate($charImg, random_int(20, 90), random_int(20, 90), random_int(20, 90));
            imagestring($charImg, 5, 6, 5, $text[$i], $fg);

            $scaleW = random_int(28, 36);
            $scaleH = random_int(38, 48);
            $destX = 12 + ($i * $slotWidth) + random_int(-3, 3);
            $destY = random_int(12, $height - $scaleH - 6);

            imagecopyresized($img, $charImg, $destX, $destY, 0, 0, $scaleW, $scaleH, 24, 28);
            imagedestroy($charImg);
        }

        // Noise dots
        for ($i = 0; $i < 220; $i++) {
            $dotColor = imagecolorallocate($img, random_int(100, 190), random_int(100, 190), random_int(100, 190));
            imagesetpixel($img, random_int(0, $width - 1), random_int(0, $height - 1), $dotColor);
        }

        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        return $png;
    }
}
