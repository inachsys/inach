<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Account recovery and e-mail confirmation lifecycle using unmodified
 * frontend/templates/emails/{recoveryEmail,resetEmail,confirmationEmail}.html.
 * Sends via mail() when MAIL_ENABLED=1 or logs rendered emails + links to storage/mail.log in dev mode.
 */
final class AccountLifecycleOps
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Db $db,
        private readonly DomManipulator $dom,
        private readonly CaptchaOps $captchaOps,
        private readonly array $config
    ) {
    }

    /**
     * Issues a 24h recovery token and sends/logs emails/recoveryEmail.html (/requestAccountRecovery.js).
     */
    public function requestAccountRecovery(string $login, ?string $cookieCaptchaId, ?string $captchaInput): void
    {
        $login = trim($login);
        if ($login === '') {
            throw new \InvalidArgumentException('Login is required.');
        }
        if ((int) ($this->config['default_captcha_mode'] ?? 0) > 0) {
            if (!$this->captchaOps->verify($cookieCaptchaId, $captchaInput)) {
                throw new \RuntimeException('Invalid or expired captcha.');
            }
        }

        $user = $this->db->fetchOne('SELECT login, email FROM users WHERE login = ?', [$login]);
        if ($user === null || empty($user['email'])) {
            throw new \RuntimeException('Account not found or has no e-mail address configured.');
        }

        $rawToken = bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 86400);

        $this->db->execute(
            "INSERT INTO account_tokens (token_hash, user_login, token_type, expires_at) VALUES (?, ?, 'recovery', ?)",
            [$tokenHash, $login, $expiresAt]
        );

        $link = rtrim((string) $this->config['site_url'], '/') . '/recoverAccount.js?login=' . urlencode($login) . '&hash=' . urlencode($rawToken);
        $doc = $this->dom->loadPage('recoveryEmail');
        $this->dom->setText($this->dom->byId($doc, 'loginLabel'), $login);
        $this->dom->setAttr($this->dom->byId($doc, 'linkRecovery'), 'href', $link);
        $html = $this->dom->savePage($doc);

        $this->deliverEmail((string) $user['email'], 'LynxChan Account Recovery', $html, $link);
    }

    /**
     * Verifies a recovery token, resets password to a random 12-char password, and delivers emails/resetEmail.html.
     *
     * @return string The newly generated password
     */
    public function recoverAccount(string $login, string $rawToken): string
    {
        $login = trim($login);
        $tokenHash = hash('sha256', trim($rawToken));

        $row = $this->db->fetchOne(
            "SELECT * FROM account_tokens
             WHERE token_hash = ? AND user_login = ? AND token_type = 'recovery' AND expires_at > UTC_TIMESTAMP()",
            [$tokenHash, $login]
        );
        if ($row === null) {
            throw new \RuntimeException('Invalid or expired recovery token.');
        }

        $user = $this->db->fetchOne('SELECT login, email FROM users WHERE login = ?', [$login]);
        if ($user === null) {
            throw new \RuntimeException('Account not found.');
        }

        $newPass = bin2hex(random_bytes(6));
        $this->db->execute(
            'UPDATE users SET password_hash = ? WHERE login = ?',
            [password_hash($newPass, PASSWORD_DEFAULT), $login]
        );
        $this->db->execute('DELETE FROM account_tokens WHERE token_hash = ?', [$tokenHash]);

        $doc = $this->dom->loadPage('resetEmail');
        $this->dom->setText($this->dom->byId($doc, 'labelNewPass'), $newPass);
        $html = $this->dom->savePage($doc);

        if (!empty($user['email'])) {
            $this->deliverEmail((string) $user['email'], 'LynxChan Password Reset', $html, "New password: {$newPass}");
        }

        return $newPass;
    }

    /**
     * Issues a 24h e-mail confirmation token and sends/logs emails/confirmationEmail.html.
     *
     * @param array<string, mixed> $user
     */
    public function requestEmailConfirmation(array $user): void
    {
        $login = (string) $user['login'];
        $email = trim((string) ($user['email'] ?? ''));
        if ($email === '') {
            throw new \RuntimeException('No e-mail address configured on this account.');
        }

        $rawToken = bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 86400);

        $this->db->execute(
            "INSERT INTO account_tokens (token_hash, user_login, token_type, expires_at) VALUES (?, ?, 'confirm', ?)",
            [$tokenHash, $login, $expiresAt]
        );

        $link = rtrim((string) $this->config['site_url'], '/') . '/confirmEmail.js?login=' . urlencode($login) . '&hash=' . urlencode($rawToken);
        $doc = $this->dom->loadPage('confirmationEmail');
        $this->dom->setText($this->dom->byId($doc, 'loginLabel'), $login);
        $this->dom->setAttr($this->dom->byId($doc, 'confirmationLink'), 'href', $link);
        $html = $this->dom->savePage($doc);

        $this->deliverEmail($email, 'LynxChan E-mail Confirmation', $html, $link);
    }

    /**
     * Confirms a user's e-mail address via /confirmEmail.js.
     */
    public function confirmEmail(string $login, string $rawToken): void
    {
        $login = trim($login);
        $tokenHash = hash('sha256', trim($rawToken));

        $row = $this->db->fetchOne(
            "SELECT * FROM account_tokens
             WHERE token_hash = ? AND user_login = ? AND token_type = 'confirm' AND expires_at > UTC_TIMESTAMP()",
            [$tokenHash, $login]
        );
        if ($row === null) {
            throw new \RuntimeException('Invalid or expired confirmation link.');
        }

        $this->db->execute('UPDATE users SET email_confirmed = 1 WHERE login = ?', [$login]);
        $this->db->execute('DELETE FROM account_tokens WHERE token_hash = ?', [$tokenHash]);
    }

    private function deliverEmail(string $to, string $subject, string $htmlBody, string $summaryNote): void
    {
        $logPath = rtrim((string) $this->config['storage_dir'], '/') . '/mail.log';
        $entry = sprintf(
            "[%s UTC] TO: %s | SUBJECT: %s | %s\n",
            gmdate('Y-m-d H:i:s'),
            $to,
            $subject,
            $summaryNote
        );
        @file_put_contents($logPath, $entry, FILE_APPEND | LOCK_EX);

        if (!empty($this->config['mail_enabled'])) {
            $from = (string) ($this->config['mail_from'] ?? 'noreply@localhost');
            $headers = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nFrom: {$from}\r\n";
            @mail($to, $subject, $htmlBody, $headers);
        }
    }
}
