<?php
// Owner 2026-12-01: the signing key is emailed to the admin's own address. Pure checks only: never calls
// keys_email_private_key() or mail_send() (bootstrap loads the real .env SMTP settings), no database.
require __DIR__ . '/_harness.php';
require __DIR__ . '/../../app/bootstrap.php'; // functions only: nothing here connects to the database
require __DIR__ . '/../../app/key_mail.php';

$pair = signing_generate_keypair();
if ($pair === null) {
    echo "FAIL: openssl cannot generate P-256 keys here\n";
    exit(1);
}
$priv = $pair['private'];
$pub = $pair['public'];
$live = ['test_raw' => '', 'test_to' => []];

// ── Refusals ──
t_eq('allowed: live mode, key, valid address', '', key_mail_refusal($live, $priv, 'admin@example.com'));
t_eq('test mode with a valid MAIL_TEST_TO refuses', KEY_MAIL_TEST_MODE_REFUSAL,
    key_mail_refusal(['test_raw' => 'tester@example.com', 'test_to' => ['tester@example.com']], $priv, 'admin@example.com'));
t_eq('test mode with an invalid MAIL_TEST_TO still refuses', KEY_MAIL_TEST_MODE_REFUSAL,
    key_mail_refusal(['test_raw' => 'not-an-address', 'test_to' => []], $priv, 'admin@example.com'));
t_eq('test mode with only spaces is not test mode', '', key_mail_refusal(['test_raw' => '   ', 'test_to' => []], $priv, 'admin@example.com'));
t_eq('exact test-mode wording', 'Test mode is on (MAIL_TEST_TO): the signing key is never sent to the test address. Remove MAIL_TEST_TO first.', KEY_MAIL_TEST_MODE_REFUSAL);
t_eq('test mode wins over a missing key', KEY_MAIL_TEST_MODE_REFUSAL, key_mail_refusal(['test_raw' => 'x@example.com', 'test_to' => ['x@example.com']], null, 'admin@example.com'));
t_ok('no key refuses', key_mail_refusal($live, null, 'admin@example.com') !== '');
t_ok('empty key refuses', key_mail_refusal($live, "  \n", 'admin@example.com') !== '');
t_ok('public key only refuses', key_mail_refusal($live, $pub, 'admin@example.com') !== '');
t_ok('no address refuses', key_mail_refusal($live, $priv, '') !== '');
t_ok('bad address refuses', key_mail_refusal($live, $priv, 'nope') !== '');
t_ok('two addresses refuse', key_mail_refusal($live, $priv, 'a@example.com, b@example.com') !== '');
t_ok('header injection refuses', key_mail_refusal($live, $priv, "a@example.com\r\nBcc: x@example.com") !== '');

// ── Message ──
$m = key_mail_message('admin@example.com', $priv, $pub, '/home/u/keys/licence-private.pem', 'created', '2026-12-01 10:00');
t_eq('to is exactly the admin', ['admin@example.com'], $m['to']);
t_eq('cc is empty', [], $m['cc']);
t_ok('no bcc or reply-to', !isset($m['bcc']) && !isset($m['reply_to']));
t_eq('two attachments', 2, count($m['attachments']));
t_eq('private attachment name', 'licence-private.pem', $m['attachments'][0]['name']);
t_eq('private attachment mime', 'application/x-pem-file', $m['attachments'][0]['mime']);
t_ok('private attachment bytes are the PEM', $m['attachments'][0]['bytes'] === $priv);
t_eq('public attachment name', 'licence-public.pem', $m['attachments'][1]['name']);
t_eq('public attachment mime', 'application/x-pem-file', $m['attachments'][1]['mime']);
t_ok('public attachment bytes are the public PEM', $m['attachments'][1]['bytes'] === $pub);

$visible = $m['subject'] . "\n" . $m['html'] . "\n" . $m['text'];
t_ok('no PEM header in subject/body', stripos($visible, 'BEGIN') === false && stripos($visible, '-----') === false);
$leak = false;
foreach (preg_split('/\R/', trim($priv)) as $line) {
    $line = trim($line);
    if ($line !== '' && strpos($line, '-----') !== 0 && strpos($visible, $line) !== false) {
        $leak = true;
    }
}
t_ok('no private key base64 line in subject/body', !$leak);
$b64 = preg_replace('/-----[^-]+-----|\s+/', '', $priv);
t_ok('no 16-char run of the private key base64 in subject/body', (function () use ($b64, $visible) {
    $flat = preg_replace('/\s+/', '', $visible);
    for ($i = 0; $i + 16 <= strlen($b64); $i++) {
        if (strpos($flat, substr($b64, $i, 16)) !== false) {
            return false;
        }
    }
    return true;
})());
t_ok('body says keep it secret', stripos($m['text'], 'secret') !== false);
t_ok('body says never forward', stripos($m['text'], 'never forward') !== false);
t_ok('body names the restore folder', strpos($m['text'], '/home/u/keys') !== false);
t_ok('body says chmod 600', strpos($m['text'], 'chmod 600') !== false);
t_ok('body carries the public fingerprint', strpos($m['text'], keys_public_fingerprint($pub)) !== false);
t_ok('html is escaped', strpos(key_mail_message('a@example.com', $priv, $pub, '/x/<b>/k.pem', 'requested', 'now')['html'], '<b>') === false);
t_ok('created vs requested wording differs', $m['text'] !== key_mail_message('admin@example.com', $priv, $pub, '/home/u/keys/licence-private.pem', 'requested', '2026-12-01 10:00')['text']);

// ── Recipients after mail_recipients (what mail_send would use) in live mode: admin only ──
$r = mail_recipients($m['to'], $m['cc'], $m['subject'], []);
t_eq('live send goes to the admin only', ['admin@example.com'], $r['to']);
t_eq('live send has no cc', [], $r['cc']);

// ── Fingerprint ──
$fp = keys_public_fingerprint($pub);
t_ok('fingerprint is 16 hex', (bool)preg_match('/^[0-9a-f]{16}$/', $fp));
t_eq('fingerprint ignores line endings', $fp, keys_public_fingerprint(str_replace("\n", "\r\n", $pub)));
t_ok('different keys differ', $fp !== keys_public_fingerprint(signing_generate_keypair()['public']));

t_done('key_mail_test');
