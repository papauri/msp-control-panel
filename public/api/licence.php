<?php
// Licence check-in endpoint. POST JSON only, no cookies, no sessions.
// Request:  {"tenant": "<slug>", "domain": "<site host>", "key": "<api key>", "version": "<pms version>", "backup": {...optional, its own backup state}}
// The signed payload also carries backup_requested_at (2026-11-09): when the panel last asked this business to back up.
// The signed payload also carries business_type and modules (licensed module keys) for the PMS to enforce,
// and trial (bool) / trial_until (Y-m-d|null) for the free-trial wording on the PMS (BILLING.md Part 3).
// It also carries staff_commands (staff changes queued on the panel) and staff_list_requested_at (2026-11-10, app/hms.php).
// One kind of staff command, ai_setup (2026-11-11, app/ai.php), sets up the hotel's Assistant; its AI key is encrypted under this
// business's own licence key, so the stored answer never holds it readable.
// It also carries maintenance (2026-11-23, app/maintenance.php): null or {id, scope, announce_from, starts_at, ends_at, message}.
// It also carries system_version, system_released and vendor {name, website, support_email, sales_email, phone, support_hours}
// (2026-12-03, app/vendor.php), read by the hotel's includes/system-info.php.
// It also carries report_problem, terms, whats_new and notices (2026-12-03, app/report_terms.php); the request may carry
// terms_accepted {version, by, at} (.claude/SPEC_2026-12-03_report-terms-whatsnew.md).
// The request may carry user {username, name} (2026-12-04, .claude/STAFF_SIGNOUT_PLAN.md design 7): the hotel staff member whose
// page visit made this check-in, absent for an automatic check. Cleaned by hms_checkin_user (app/hms.php) and stored as
// cp_licence_checks.checked_by (migration 020) on the authenticated log row only. Shown only; it never changes the answer.
// Response: {"payload": base64url(JSON), "sig": base64url(DER ECDSA P-256/SHA-256 over the JSON bytes)}

require_once __DIR__ . '/../../app/bootstrap.php';

const LICENCE_VALID_SECONDS = 35 * 86400;

function licence_reply(int $code, array $body): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body);
    exit;
}

function licence_denied(): void
{
    licence_reply(403, ['error' => 'denied']);
}

/** $by: the cleaned check-in user (hms_checkin_user), passed only on the authenticated row. null leaves checked_by out. */
function licence_log(PDO $pdo, ?int $tenantId, string $domain, string $version, string $result, ?string $by = null): void
{
    try {
        $vals = [$tenantId, client_ip(), substr($domain, 0, 255), substr($version, 0, 40), substr($result, 0, 20)];
        if ($by !== null && $by !== '') {
            $st = $pdo->prepare(
                'INSERT INTO cp_licence_checks (tenant_id, ip, domain_reported, pms_version, result_status, checked_by) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $vals[] = mb_substr($by, 0, 255);
        } else {
            $st = $pdo->prepare(
                'INSERT INTO cp_licence_checks (tenant_id, ip, domain_reported, pms_version, result_status) VALUES (?, ?, ?, ?, ?)'
            );
        }
        $st->execute($vals);
    } catch (Throwable $e) {
        error_log('licence_log: ' . $e->getMessage());
    }
}

set_exception_handler(function ($e) {
    error_log('licence exception: ' . get_class($e) . ': ' . $e->getMessage());
    licence_reply(500, ['error' => 'unavailable']);
});

header('Content-Type: application/json; charset=utf-8');

// The API key must never travel in clear: HTTPS only (loopback allowed for local testing).
if (!is_https() && !in_array(client_ip(), ['127.0.0.1', '::1'], true)) {
    licence_reply(403, ['error' => 'https_required']);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    licence_reply(405, ['error' => 'method']);
}
$ctype = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
if (strpos($ctype, 'application/json') !== 0) {
    licence_reply(415, ['error' => 'content_type']);
}
$raw = file_get_contents('php://input', false, null, 0, 4097);
if ($raw === false || $raw === '' || strlen($raw) > 4096) {
    licence_reply(400, ['error' => 'bad_request']);
}
$in = json_decode($raw, true);
if (!is_array($in)) {
    licence_reply(400, ['error' => 'bad_request']);
}
$slug = isset($in['tenant']) && is_string($in['tenant']) ? $in['tenant'] : '';
$domainIn = isset($in['domain']) && is_string($in['domain']) ? $in['domain'] : '';
$keyIn = isset($in['key']) && is_string($in['key']) ? $in['key'] : '';
$version = isset($in['version']) && is_string($in['version']) ? $in['version'] : '';
if ($slug === '' || strlen($slug) > 64 || $domainIn === '' || strlen($domainIn) > 255 || $keyIn === '' || strlen($keyIn) > 200 || strlen($version) > 40) {
    licence_reply(400, ['error' => 'bad_request']);
}
$version = preg_replace('/[^\x20-\x7E]/', '', $version);

// Signing key must be usable before anything else; otherwise never sign.
$privateKey = signing_load_private_key((string)env('PRIVATE_KEY_PATH', ''));
if ($privateKey === null) {
    error_log('licence: private key missing or unreadable');
    licence_reply(503, ['error' => 'unavailable']);
}

$pdo = db();

// Per-IP limit applies to every request (valid or not), so it cannot reveal which tenants exist.
if (!rate_limit_hit($pdo, 'lic-ip:' . client_ip(), 30, 3600)) {
    licence_reply(429, ['error' => 'rate_limited']);
}

$st = $pdo->prepare('SELECT * FROM cp_tenants WHERE slug = ?');
$st->execute([strtolower($slug)]);
$tenant = $st->fetch();

// Always spend one password_verify so timing is the same for unknown tenant / no key / wrong key.
$hash = ($tenant && !empty($tenant['api_key_hash'])) ? $tenant['api_key_hash'] : AUTH_DUMMY_HASH;
$keyOk = password_verify($keyIn, $hash) && $tenant && !empty($tenant['api_key_hash']);
$domainOk = $tenant
    && hash_equals(licence_normalise_domain((string)$tenant['domain']), licence_normalise_domain($domainIn));

if (!$keyOk || !$domainOk) {
    licence_log($pdo, $tenant ? (int)$tenant['id'] : null, $domainIn, $version, $keyOk ? 'domain_mismatch' : 'denied');
    licence_denied();
}

// Authenticated from here on, so a tenant-specific limit is safe to disclose and cannot be
// burned by strangers guessing keys.
if (!rate_limit_hit($pdo, 'lic-t:' . sha1((string)$tenant['id']), 30, 3600)) {
    licence_reply(429, ['error' => 'rate_limited']);
}

$status = status_compute($tenant, status_today());
$now = time();
// What the business reports about its own backups (app/backup.php). Only after the key and domain matched.
try {
    $report = backup_clean_report($in['backup'] ?? null, $now);
    if ($report !== null) {
        backup_store_report((int)$tenant['id'], $report);
    }
} catch (Throwable $e) {
    error_log('licence backup report: ' . $e->getMessage()); // never blocks the licence answer
}
$backupAsk = 0;
try {
    $backupAsk = backup_requested_at((int)$tenant['id']);
} catch (Throwable $e) {
    error_log('licence backup request: ' . $e->getMessage());
}
$payload = [
    'v' => 1,
    'tenant' => $tenant['slug'],
    'domain' => licence_normalise_domain((string)$tenant['domain']),
    'business_type' => (string)($tenant['business_type'] ?? 'full_hotel'),
    'modules' => catalog_tenant_modules($tenant),
    'status' => $status,
    'override' => !empty($tenant['status_override']),
    'paid_until' => $tenant['paid_until'],
    'grace_days' => (int)$tenant['grace_days'],
    'readonly_days' => (int)$tenant['readonly_days'],
    'issued_at' => $now,
    'valid_until' => $now + LICENCE_VALID_SECONDS,
    'backup_requested_at' => $backupAsk,
    // Part 3 (2026-11-09): free trial. trial = true while trial_until is set and not converted. Old sites ignore both.
    'trial' => !empty($tenant['trial_until']) && empty($tenant['trial_converted_at']),
    'trial_until' => !empty($tenant['trial_until']) ? (string)$tenant['trial_until'] : null,
    // 2026-11-10: view-only free trial. true = every staff member can read, nobody can change anything. Old sites ignore it.
    'trial_view_only' => trial_view_only_now($tenant),
];
// Staff changes queued on the panel (app/hms.php). A fault here never blocks the licence answer.
try {
    $doneId = isset($in['staff_done_id']) && is_int($in['staff_done_id']) ? max(0, $in['staff_done_id']) : 0;
    if (isset($in['staff_error']) && is_string($in['staff_error'])) {
        hms_store_error($pdo, $tenant, $in['staff_error']);
    }
    $payload += hms_answer_fields($pdo, $tenant, $doneId, $keyIn); // $keyIn: verified above; protects an Assistant set-up's AI key
} catch (Throwable $e) {
    error_log('licence staff commands: ' . $e->getMessage());
}
// Maintenance window (2026-11-23, app/maintenance.php): null = none, so the business comes back online. The business echoes
// the window it holds (maintenance_seen). On a fault the field is left out and the business keeps what it holds (it ends on
// the business's own clock). Never blocks the licence answer.
try {
    $seen = isset($in['maintenance_seen']) && is_int($in['maintenance_seen']) ? $in['maintenance_seen'] : 0;
    maint_store_seen($pdo, (int)$tenant['id'], $seen, $now);
    $payload['maintenance'] = maint_answer_block($pdo, (int)$tenant['id'], $now);
} catch (Throwable $e) {
    error_log('licence maintenance: ' . $e->getMessage());
}
// Deployments (2026-11-23, app/deploy.php): stores the business's optional `deploy` report {seen_id, done_id, ok, msg, sha}
// (strictly cleaned; shown only) and answers deploy_requested {id, at} | null for its live copy. Left out when it has none
// or on a fault. Never blocks the licence answer.
try {
    $payload += deploy_answer_fields($pdo, $tenant, $in['deploy'] ?? null, $now);
} catch (Throwable $e) {
    error_log('licence deploy: ' . $e->getMessage());
}
// Supplier details and system version (2026-12-03, app/vendor.php): system_version, system_released, vendor {...}. Only values
// that pass the hotel's own checks are added; += never changes a field above. On a fault they are left out and the hotel keeps
// its built-in values. Never blocks the licence answer.
try {
    $payload += vendor_payload_fields(vendor_settings_load($pdo), $tenant);
} catch (Throwable $e) {
    error_log('licence vendor: ' . $e->getMessage());
}
// Report a problem, licence terms, What's new and banners (2026-12-03, app/report_terms.php, migration 018). Each block in its
// own try/catch, added with += (never changes a field above); on a fault the field is left out, which the hotel reads as
// "nothing to show". The hotel's optional terms_accepted is recorded first so this same answer says accepted: true.
try {
    $rp = rt_report_problem_field($tenant);
    if ($rp !== null) {
        $payload += ['report_problem' => $rp];
    }
} catch (Throwable $e) {
    error_log('licence report_problem: ' . $e->getMessage());
}
try {
    $acc = rt_clean_terms_accepted($in['terms_accepted'] ?? null, $now);
    if ($acc !== null) {
        rt_terms_record_hotel($pdo, $tenant, $acc, $now);
    }
} catch (Throwable $e) {
    error_log('licence terms_accepted: ' . $e->getMessage());
}
try {
    $payload += ['terms' => rt_terms_answer($pdo, $tenant, $now)];
} catch (Throwable $e) {
    error_log('licence terms: ' . $e->getMessage());
}
try {
    $payload += ['whats_new' => rt_whats_new_answer($pdo, $tenant)];
} catch (Throwable $e) {
    error_log('licence whats_new: ' . $e->getMessage());
}
try {
    $payload += ['notices' => rt_notices_answer($pdo, (int)$tenant['id'], status_today())];
} catch (Throwable $e) {
    error_log('licence notices: ' . $e->getMessage());
}
// Keeps the answer under the hotel's 65536-byte cap: drops whats_new, then the terms text block, then notices if ever needed.
// On a fault here the optional fields are all left out, so the signed answer itself still goes out.
try {
    $payload = rt_fit_answer($payload);
} catch (Throwable $e) {
    error_log('licence fit: ' . $e->getMessage());
    unset($payload['whats_new'], $payload['terms'], $payload['notices']);
}
$token =signing_make_token($payload, $privateKey);
if ($token === null) {
    error_log('licence: signing failed');
    licence_reply(503, ['error' => 'unavailable']);
}
licence_log($pdo, (int)$tenant['id'], $domainIn, $version, $status, hms_checkin_user($in['user'] ?? null));
licence_reply(200, $token);
