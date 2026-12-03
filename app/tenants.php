<?php
// Tenant helpers shared by the dashboard, tenant page and licence endpoint.

function tenant_find(PDO $pdo, int $id, bool $forUpdate = false): ?array
{
    $st = $pdo->prepare('SELECT * FROM cp_tenants WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ?: null;
}

function tenant_valid_date(string $d): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
        return false;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && (int)$m[1] >= 2000 && (int)$m[1] <= 2100;
}

// 256-bit random key. Returned once to the owner; only a hash is stored.
function tenant_new_api_key(): string
{
    return 'mspk_' . bin2hex(random_bytes(32));
}

// Last 4 characters of a licence key, shown so the owner can match keys. Useless on its own.
function tenant_key_hint(string $key): string
{
    return strlen($key) >= 12 ? substr($key, -4) : '';
}

// Returns [array $errors, array $clean]. $isNew allows setting the slug.
function tenant_validate(array $in, bool $isNew): array
{
    $err = [];
    $s = function ($k, $max) use ($in) {
        $v = isset($in[$k]) && is_string($in[$k]) ? trim($in[$k]) : '';
        return mb_substr($v, 0, $max);
    };
    $clean = [
        'slug' => strtolower($s('slug', 64)),
        'name' => $s('name', 190),
        'domain' => licence_normalise_domain($s('domain', 255)),
        'plan' => $s('plan', 60),
        'currency' => strtoupper($s('currency', 3)),
        'paid_until' => $s('paid_until', 10),
        'notes' => $s('notes', 2000),
        'business_type' => $s('business_type', 40),
    ];
    if (!isset(catalog_business_types()[$clean['business_type']])) {
        $err[] = 'Choose a business type from the list.';
        $clean['business_type'] = 'custom';
    }
    $clean['modules'] = catalog_clean_modules($in['modules'] ?? []);
    // A preset type must match its preset exactly (the Assistant add-on may be added). Otherwise it is Custom.
    if ($clean['business_type'] !== 'custom' && !catalog_matches_preset($clean['business_type'], $clean['modules'])) {
        $clean['business_type'] = 'custom';
    }
    // At least one module besides Finance (always on in the HMS): an empty list is never saved by a slip (2026-11-10).
    if (array_values(array_diff($clean['modules'], ['finance'])) === []) {
        $err[] = 'Tick at least one module besides Finance: the business\'s system switches off every module that is not ticked.';
    }
    $clean['modules_json'] = json_encode($clean['modules']);
    if ($isNew && !preg_match('/^[a-z0-9][a-z0-9-]{1,62}$/', $clean['slug'])) {
        $err[] = 'Short name must be 2-63 characters: lowercase letters, numbers and hyphens.';
    }
    if ($clean['name'] === '') {
        $err[] = 'Business name is required.';
    }
    if (!licence_domain_valid($clean['domain'])) {
        $err[] = 'Enter the business website domain, for example shop.example.com.';
    }
    if (!preg_match('/^[A-Z]{3}$/', $clean['currency'])) {
        $err[] = 'Currency must be a 3-letter code such as MWK.';
    }
    if (!tenant_valid_date($clean['paid_until'])) {
        $err[] = 'Paid until must be a valid date (YYYY-MM-DD).';
    }
    $fee = isset($in['monthly_fee']) && is_string($in['monthly_fee']) ? trim($in['monthly_fee']) : '';
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $fee)) {
        $err[] = 'Monthly fee must be a number, for example 150000 or 150000.50.';
    }
    $clean['monthly_fee'] = $fee === '' ? '0' : $fee;
    // Billing contact (2026-11-09). All optional; empty values are stored as NULL.
    $clean['contact_name'] = $s('contact_name', 120);
    $clean['billing_email'] = $s('billing_email', 190);
    $clean['contact_phone'] = $s('contact_phone', 60);
    $clean['billing_address'] = str_replace("\r\n", "\n", $s('billing_address', 1000));
    if ($clean['billing_email'] !== '' && !filter_var($clean['billing_email'], FILTER_VALIDATE_EMAIL)) {
        $err[] = 'Billing email is not a valid email address.';
    }
    $cc = [];
    foreach (preg_split('/[\s,;]+/', $s('cc_emails', 500)) as $addr) {
        if ($addr === '') {
            continue;
        }
        if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
            $err[] = 'Copy-to email is not a valid email address: ' . $addr;
            continue;
        }
        $cc[strtolower($addr)] = $addr;
    }
    $clean['cc_emails'] = mb_substr(implode(', ', $cc), 0, 500);
    foreach (['grace_days' => 'Grace days', 'readonly_days' => 'Read-only days'] as $k => $label) {
        $v = isset($in[$k]) && is_string($in[$k]) ? trim($in[$k]) : '';
        if (!preg_match('/^\d{1,3}$/', $v) || (int)$v > 365) {
            $err[] = $label . ' must be a whole number from 0 to 365.';
            $clean[$k] = 0;
        } else {
            $clean[$k] = (int)$v;
        }
    }
    return [$err, $clean];
}

/**
 * Nudge a business's system to check in now (POST https://<domain>/api/licence-ping.php). The nudge carries nothing:
 * the business still fetches and verifies the signed answer itself, so a change made here reaches it within seconds
 * instead of waiting for its hourly check. Best effort: a short timeout, the result is ignored.
 */
function tenant_nudge(PDO $pdo, int $tenantId): void
{
    tenant_nudge_domain(tenant_nudge_target($pdo, $tenantId));
}

/** The business's checked domain to nudge, or '' when there is none (or the lookup failed). */
function tenant_nudge_target(PDO $pdo, int $tenantId): string
{
    try {
        $t = tenant_find($pdo, $tenantId);
        $domain = $t ? licence_normalise_domain((string)$t['domain']) : '';
        return $domain !== '' && licence_domain_valid($domain) ? $domain : '';
    } catch (Throwable $e) {
        error_log('tenant_nudge: ' . $e->getMessage());
        return '';
    }
}

/** The nudge itself: no database (so it still works after a long wait, whatever MySQL's wait_timeout). */
function tenant_nudge_domain(string $domain): void
{
    try {
        if ($domain === '' || !function_exists('curl_init')) {
            return;
        }
        $ch = curl_init('https://' . $domain . '/api/licence-ping.php');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        curl_exec($ch);
        curl_close($ch);
    } catch (Throwable $e) {
        error_log('tenant_nudge: ' . $e->getMessage());
    }
}

/**
 * Seconds before a nudge to a business that checked in $age seconds ago is no longer ignored. A business checks in at
 * most once a minute after a nudge (its api/licence-ping.php), so a nudge sent under a minute after its last check-in
 * is dropped and the change waited for its hourly check. 0 = nudge now. A null age (never checked in) is 0.
 */
function tenant_nudge_wait(?int $age): int
{
    if ($age === null || $age < 0 || $age >= 60) {
        return 0;
    }
    return 62 - $age; // two seconds spare for the clocks of the two servers
}

/**
 * Only after the response is sent (it can wait up to about a minute): nudge the business now and, if it checked in
 * under a minute ago (so it ignores this nudge), nudge it again once that minute is over. Owner 2026-12-04: a second
 * change made straight after another (sign out, then deactivate) took up to an hour; now it lands within about a minute.
 */
function tenant_nudge_settled(PDO $pdo, int $tenantId): void
{
    $wait = 0;
    try {
        $st = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, MAX(checked_at), NOW()) FROM cp_licence_checks WHERE tenant_id = ?');
        $st->execute([$tenantId]);
        $age = $st->fetchColumn();
        $wait = tenant_nudge_wait($age === null || $age === false ? null : (int)$age);
    } catch (Throwable $e) {
        error_log('tenant_nudge_settled: ' . $e->getMessage());
    }
    $domain = tenant_nudge_target($pdo, $tenantId); // looked up once, before any wait
    tenant_nudge_domain($domain);
    // Wait only when the reply has really gone (FastCGI / LiteSpeed): otherwise the owner would wait the minute too.
    if ($wait > 0 && $domain !== '' && (function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request'))) {
        @ignore_user_abort(true);
        @set_time_limit($wait + 30);
        sleep($wait);
        tenant_nudge_domain($domain);
    }
}

function flash_set(string $type, string $msg): void
{
    $_SESSION['flash'][] = [$type, $msg];
}

function flash_take(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}
