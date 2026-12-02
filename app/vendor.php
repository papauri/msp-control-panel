<?php
// Supplier details and system version in the signed licence answer (owner 2026-12-03: "all these are controlled from the
// msp control panel db including the version"). The hotels read them in includes/system-info.php (rh_system_info()):
//   "system_version", "system_released" (YYYY-MM-DD) and
//   "vendor": {name, website, support_email, sales_email, phone, support_hours}, all optional, top level of the payload.
// A value the hotel finds bad is ignored there and its built-in value kept, so the validators below copy the hotel's rules
// exactly (trimmed, byte lengths, no control characters) and the panel never sends a value the hotel would drop. They also
// refuse invalid UTF-8: json_encode() in signing_make_token() fails on it, which would stop every licence answer.
// Stored in cp_settings (keys below). The version is global with a per-business override (cp_tenants.system_version and
// system_released, migration 017). Before 017 is applied the columns are missing and the global version is used.
// Phone is always sent as "" (owner 2026-12-03: no telephone numbers).
// The pure part (defaults, validators, effective version, payload fields) needs no database and no other app file.

const VENDOR_MAX = ['name' => 80, 'website' => 200, 'email' => 120, 'hours' => 120, 'version' => 20, 'released' => 10];

/** cp_settings key => default. The version defaults match the hotel's built-in RH_SYSTEM_VERSION / RH_SYSTEM_RELEASED. */
function vendor_defaults(): array
{
    return [
        'vendor_name' => 'ProManaged IT',
        'vendor_website' => 'https://promanaged-it.com',
        'vendor_support_email' => 'support@promanaged-it.com',
        'vendor_sales_email' => 'sales@promanaged-it.com',
        'vendor_support_hours' => '',
        'system_version' => '2026.12.1',
        'system_released' => '2026-12-03',
    ];
}

/** Pure. The hotel's text check: a string, trimmed, not empty, at most $max bytes, no control characters; also valid UTF-8. */
function vendor_clean_text($v, int $max): ?string
{
    if (!is_string($v)) {
        return null;
    }
    $v = trim($v);
    if ($v === '' || strlen($v) > $max || preg_match('/[\x00-\x1F\x7F]/', $v) || preg_match('//u', $v) !== 1) {
        return null;
    }
    return $v;
}

/** Pure. A version the hotel accepts ("2026.12.1"), or null. */
function vendor_valid_version($v): ?string
{
    $v = vendor_clean_text($v, VENDOR_MAX['version']);
    return ($v !== null && preg_match('/^[0-9A-Za-z][0-9A-Za-z.\-]*$/', $v)) ? $v : null;
}

/** Pure. A real YYYY-MM-DD date, or null. */
function vendor_valid_date($v): ?string
{
    $v = vendor_clean_text($v, VENDOR_MAX['released']);
    return ($v !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) ? $v : null;
}

/** Pure. The supplier name (at most 80 bytes), or null. */
function vendor_valid_name($v): ?string
{
    return vendor_clean_text($v, VENDOR_MAX['name']);
}

/** Pure. An https:// address with no spaces, quotes or angle brackets (at most 200 bytes), or null. */
function vendor_valid_website($v): ?string
{
    $v = vendor_clean_text($v, VENDOR_MAX['website']);
    return ($v !== null && preg_match('#^https://[^\s<>"\']+$#i', $v)) ? $v : null;
}

/** Pure. A valid email address (at most 120 bytes), or null. */
function vendor_valid_email($v): ?string
{
    $v = vendor_clean_text($v, VENDOR_MAX['email']);
    return ($v !== null && filter_var($v, FILTER_VALIDATE_EMAIL)) ? $v : null;
}

/** Pure. Support hours: '' (clears them on the hotel; spaces only count as '') or text of at most 120 bytes; null = bad. */
function vendor_valid_hours($v): ?string
{
    if (!is_string($v)) {
        return null;
    }
    return trim($v) === '' ? '' : vendor_clean_text($v, VENDOR_MAX['hours']);
}

/** Pure. The stored settings (key => value) completed with the defaults for any key not stored. */
function vendor_settings(array $stored): array
{
    $out = [];
    foreach (vendor_defaults() as $k => $d) {
        $out[$k] = array_key_exists($k, $stored) && $stored[$k] !== null ? (string)$stored[$k] : $d;
    }
    return $out;
}

/**
 * Pure. Checks the Settings form. Returns [errors, clean] with clean = every vendor_defaults() key, trimmed.
 * Name, website, both emails, version and release date are required; hours may be empty.
 */
function vendor_settings_validate(array $in): array
{
    $err = [];
    $get = static fn(string $k): string => isset($in[$k]) && is_string($in[$k]) ? $in[$k] : '';
    $clean = [];
    $checks = [
        'vendor_name' => ['vendor_valid_name', 'Supplier name: 1 to 80 characters, no line breaks.'],
        'vendor_website' => ['vendor_valid_website', 'Website: an address starting with https:// (no spaces), at most 200 characters.'],
        'vendor_support_email' => ['vendor_valid_email', 'Support email: a valid email address.'],
        'vendor_sales_email' => ['vendor_valid_email', 'Sales email: a valid email address.'],
        'vendor_support_hours' => ['vendor_valid_hours', 'Support hours: at most 120 characters, no line breaks.'],
        'system_version' => ['vendor_valid_version', 'Version: letters, digits, dots and dashes, starting with a letter or digit, at most 20 characters (for example 2026.12.1).'],
        'system_released' => ['vendor_valid_date', 'Release date: a real date (YYYY-MM-DD).'],
    ];
    foreach ($checks as $k => [$fn, $msg]) {
        $v = $fn($get($k));
        if ($v === null) {
            $err[] = $msg;
        } else {
            $clean[$k] = $v;
        }
    }
    return [$err, $err ? [] : $clean];
}

/**
 * Pure. Checks the per-business override form. Both empty = clear the override. A version needs its own release date
 * (an override version never travels with the global version's date). Returns [errors, ['system_version' => ?string,
 * 'system_released' => ?string]].
 */
function vendor_override_validate(string $version, string $released): array
{
    $version = trim($version);
    $released = trim($released);
    if ($version === '' && $released === '') {
        return [[], ['system_version' => null, 'system_released' => null]];
    }
    $err = [];
    $v = vendor_valid_version($version);
    $r = vendor_valid_date($released);
    if ($v === null) {
        $err[] = 'Version: letters, digits, dots and dashes, starting with a letter or digit, at most 20 characters (for example 2026.12.1).';
    }
    if ($r === null) {
        $err[] = 'Release date: a real date (YYYY-MM-DD) is needed with the version.';
    }
    return [$err, $err ? [] : ['system_version' => $v, 'system_released' => $r]];
}

/** Pure. Does this cp_tenants row have the override columns (migration 017 applied)? The row must come from SELECT *. */
function vendor_override_supported(array $tenant): bool
{
    return array_key_exists('system_version', $tenant) && array_key_exists('system_released', $tenant);
}

/**
 * Pure. The version this business gets: its own override when set and valid (with its own release date, or none), else
 * the global one. Returns ['version' => ?string, 'released' => ?string, 'source' => 'override'|'global'].
 * A release date is only given together with a version.
 */
function vendor_effective_version(array $settings, array $tenant): array
{
    if (vendor_override_supported($tenant)) {
        $ov = vendor_valid_version($tenant['system_version']);
        if ($ov !== null) {
            return ['version' => $ov, 'released' => vendor_valid_date($tenant['system_released']), 'source' => 'override'];
        }
    }
    $gv = vendor_valid_version($settings['system_version'] ?? null);
    return ['version' => $gv, 'released' => $gv !== null ? vendor_valid_date($settings['system_released'] ?? null) : null, 'source' => 'global'];
}

/**
 * Pure. The fields added to the licence payload, in a fixed order: system_version, system_released, vendor {name, website,
 * support_email, sales_email, phone, support_hours}. A value that fails its check is left out (the hotel keeps its own);
 * phone is always "".
 */
function vendor_payload_fields(array $settings, array $tenant): array
{
    $out = [];
    $eff = vendor_effective_version($settings, $tenant);
    if ($eff['version'] !== null) {
        $out['system_version'] = $eff['version'];
        if ($eff['released'] !== null) {
            $out['system_released'] = $eff['released'];
        }
    }
    $vendor = [];
    $fields = ['name' => ['vendor_name', 'vendor_valid_name'], 'website' => ['vendor_website', 'vendor_valid_website'],
        'support_email' => ['vendor_support_email', 'vendor_valid_email'], 'sales_email' => ['vendor_sales_email', 'vendor_valid_email']];
    foreach ($fields as $name => [$key, $fn]) {
        $v = $fn($settings[$key] ?? null);
        if ($v !== null) {
            $vendor[$name] = $v;
        }
    }
    $vendor['phone'] = '';
    $hours = vendor_valid_hours($settings['vendor_support_hours'] ?? null);
    if ($hours !== null) {
        $vendor['support_hours'] = $hours;
    }
    $out['vendor'] = $vendor;
    return $out;
}

/** The stored supplier and version settings, with defaults for any not stored. */
function vendor_settings_load(PDO $pdo): array
{
    $keys = array_keys(vendor_defaults());
    $st = $pdo->prepare('SELECT setting_key, setting_value FROM cp_settings WHERE setting_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
    $st->execute($keys);
    $stored = [];
    foreach ($st->fetchAll() as $r) {
        $stored[(string)$r['setting_key']] = (string)$r['setting_value'];
    }
    return vendor_settings($stored);
}

/** Saves the checked settings (vendor_settings_validate's clean) in one transaction, audited. Returns the changed keys. */
function vendor_settings_save(PDO $pdo, array $clean, int $adminId): array
{
    $pdo->beginTransaction();
    try {
        $before = vendor_settings_load($pdo);
        $st = $pdo->prepare('INSERT INTO cp_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        $b = [];
        $a = [];
        foreach (array_keys(vendor_defaults()) as $k) {
            if (!array_key_exists($k, $clean) || !is_string($clean[$k])) {
                continue;
            }
            $st->execute([$k, $clean[$k]]);
            if ($before[$k] !== $clean[$k]) {
                $b[$k] = $before[$k];
                $a[$k] = $clean[$k];
            }
        }
        if ($a) {
            audit_log($pdo, $adminId > 0 ? $adminId : null, 'vendor_settings_saved', null, $b, $a);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    if (function_exists('billing_settings_cache')) {
        billing_settings_cache(null, true);
    }
    return array_keys($a);
}

/**
 * Sets (version + date) or clears (both null) one business's version override, audited, after vendor_override_validate().
 * Returns ['ok' => bool, 'error' => string, 'changed' => bool]. Refuses when migration 017 is not applied.
 */
function vendor_override_save(PDO $pdo, int $tenantId, array $clean, int $adminId): array
{
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM cp_tenants WHERE id = ? FOR UPDATE');
        $st->execute([$tenantId]);
        $row = $st->fetch();
        if (!$row) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Business not found.', 'changed' => false];
        }
        if (!vendor_override_supported($row)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'The version override needs a database update (migration 017) first. Nothing was changed.', 'changed' => false];
        }
        $before = ['system_version' => $row['system_version'], 'system_released' => $row['system_released'] !== null ? substr((string)$row['system_released'], 0, 10) : null];
        $after = ['system_version' => $clean['system_version'] ?? null, 'system_released' => $clean['system_released'] ?? null];
        if ($before === $after) {
            $pdo->rollBack();
            return ['ok' => true, 'error' => '', 'changed' => false];
        }
        $pdo->prepare('UPDATE cp_tenants SET system_version = ?, system_released = ? WHERE id = ?')
            ->execute([$after['system_version'], $after['system_released'], $tenantId]);
        audit_log($pdo, $adminId > 0 ? $adminId : null, $after['system_version'] === null ? 'version_override_cleared' : 'version_override_set', $tenantId, $before, $after);
        $pdo->commit();
        return ['ok' => true, 'error' => '', 'changed' => true];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
