<?php
// Emails the signing key to the signed-in admin's OWN address (owner decision 2026-12-01: "Always send the MSP main
// admin an email of the signing key instead of storing it locally", chosen in plain after a warning). The key still
// lives on the server (it signs every licence answer); the email is the off-server copy.
// Sent with mail_send() directly: to the admin only, cc empty, never through billing mail, so Settings "always copy
// to", client cc and the Outbox never apply, and nothing is written to cp_email_log. Never sent in test mode
// (MAIL_TEST_TO). The key text is only ever an attachment, never in the subject or body, and never in the audit log.
require_once __DIR__ . '/mailer.php';

const KEY_MAIL_TEST_MODE_REFUSAL = 'Test mode is on (MAIL_TEST_TO): the signing key is never sent to the test address. Remove MAIL_TEST_TO first.';

/** Pure: '' when the key may be sent to $to with mail settings $cfg, else the reason in plain words. */
function key_mail_refusal(array $cfg, ?string $privPem, string $to): string
{
    // Test mode is on whenever MAIL_TEST_TO has any value, even one that does not read as an address.
    if (trim((string)($cfg['test_raw'] ?? '')) !== '' || !empty($cfg['test_to'])) {
        return KEY_MAIL_TEST_MODE_REFUSAL;
    }
    if ($privPem === null || trim($privPem) === '' || strpos($privPem, 'PRIVATE KEY') === false) {
        return 'There is no readable signing key to send.';
    }
    if (count(mail_split([$to])) !== 1) {
        return 'Your account has no valid email address, so the signing key was not sent.';
    }
    return '';
}

/** Pure: the mail_send() message. The PEMs are attachments only; $privPath is where a restored copy goes. */
function key_mail_message(string $to, string $privPem, string $pubPem, string $privPath, string $reason, string $when): array
{
    $fp = keys_public_fingerprint($pubPem);
    $why = $reason === 'created' ? 'A new signing key was just created on the licence panel.' : 'You asked the licence panel to email you its signing key.';
    $dir = dirname($privPath);
    $lines = [
        $why . ' (' . $when . ')',
        '',
        'Attached: licence-private.pem (the PRIVATE signing key) and licence-public.pem (its public key, not secret).',
        'Public key fingerprint: ' . $fp,
        '',
        'What it is: the key the panel signs every business\'s licence answer with. Anyone holding it can make licence answers your businesses will trust, and it also unlocks the panel\'s 2-step codes and backups.',
        '',
        'Keep it secret: save the attachment somewhere safe and offline (password manager or USB stick), then delete this email. Never forward it or send it to anyone.',
        '',
        'How to restore it if the server loses it: upload licence-private.pem to the folder ' . $dir . ' on the server (cPanel File Manager), so it sits at ' . $privPath . ', then set its permissions to 600 (chmod 600). Do not create a new key: the businesses only trust this one.',
    ];
    $text = implode("\n", $lines) . "\n";
    $html = '';
    foreach (explode("\n\n", implode("\n", $lines)) as $para) {
        $html .= '<p>' . nl2br(htmlspecialchars($para, ENT_QUOTES, 'UTF-8')) . '</p>';
    }
    return [
        'to' => [$to],
        'cc' => [],
        'subject' => 'Licence panel signing key - keep secret',
        'html' => $html,
        'text' => $text,
        'attachments' => [
            ['name' => 'licence-private.pem', 'bytes' => $privPem, 'mime' => 'application/x-pem-file'],
            ['name' => 'licence-public.pem', 'bytes' => $pubPem, 'mime' => 'application/x-pem-file'],
        ],
    ];
}

/**
 * Emails the signing key to $admin['email'] only. $reason: 'created' or 'requested'. Never throws.
 * @return array{ok:bool,error:string}
 */
function keys_email_private_key(PDO $pdo, array $admin, string $reason): array
{
    try {
        $reason = $reason === 'created' ? 'created' : 'requested';
        $to = trim((string)($admin['email'] ?? ''));
        $path = keys_private_path();
        $priv = (is_file($path) && is_readable($path)) ? (string)file_get_contents($path) : null;
        $pub = $priv !== null ? keys_public_pem($path) : null;
        if ($pub === null) {
            $priv = null; // unreadable or not a key
        }
        $refusal = key_mail_refusal(mail_config(), $priv, $to);
        if ($refusal !== '') {
            return ['ok' => false, 'error' => $refusal];
        }
        $res = mail_send(key_mail_message($to, (string)$priv, (string)$pub, $path, $reason, date('Y-m-d H:i')));
        $priv = null;
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => (string)($res['error'] ?? 'The email could not be sent.')];
        }
        try {
            audit_log($pdo, (int)($admin['id'] ?? 0) ?: null, 'signing_key_emailed', null, null,
                ['to' => $to, 'reason' => $reason, 'public_key_fingerprint' => keys_public_fingerprint((string)$pub)]);
        } catch (Throwable $e) {
            error_log('key_mail: sent, but the audit row failed: ' . get_class($e)); // the email did go out
        }
        return ['ok' => true, 'error' => ''];
    } catch (Throwable $e) {
        error_log('key_mail: failed: ' . get_class($e)); // the message is not logged: it could carry key material
        return ['ok' => false, 'error' => 'The signing key email could not be sent. Try again from the Signing key page.'];
    }
}
