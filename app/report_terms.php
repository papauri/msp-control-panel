<?php
// Report a problem, licence terms acceptance, What's new and banners (owner 2026-12-03, migration 018).
// Contract with the hotels: .claude/SPEC_2026-12-03_report-terms-whatsnew.md. The licence answer (public/api/licence.php)
// carries report_problem, terms, whats_new and notices; the hotel posts problem reports to public/api/report.php and its
// terms acceptance in the licence check-in request (terms_accepted).
// Every value sent to a hotel passes the same checks the hotel makes (plain text, byte lengths, no control characters except
// "\n" in terms.text and whats_new.body, valid UTF-8: json_encode() in signing_make_token() fails on bad UTF-8, which would
// stop the whole licence answer). Lengths are counted in BYTES, which is never more than the hotel's own count.
// Text that comes FROM a hotel (a problem report, the name of who accepted) is cleaned and cut to its limit, never refused
// for being long; it is escaped wherever it is shown (e() on pages, em_e() in the email).
// The pure part needs app/vendor.php only (and app/email_templates.php for rt_report_mail). Including this file opens nothing.

const RT_TITLE_MAX = 120;
const RT_TERMS_MAX = 20000;
const RT_NOTE_BODY_MAX = 4000;
const RT_NOTICE_MAX = 300;
const RT_LINK_MAX = 255;
const RT_NOTICES_SENT = 3;
const RT_REPORT_BODY_MAX = 16384;     // bytes of the request to public/api/report.php
const RT_ANSWER_JSON_MAX = 45000;     // licence answer JSON bytes; base64 makes it ~60000, under the hotel's 65536 cap
const RT_REPORT_LIMITS = ['subject' => 120, 'message' => 4000, 'page' => 255, 'browser' => 255, 'name' => 120, 'username' => 60,
    'role' => 40, 'email' => 120, 'version' => 20, 'error' => 300, 'errors' => 10, 'by' => 120];
const RT_AUTO_BY = 'Recorded by the supplier: live before the terms were published';
const RT_MAIL_STATUSES = ['pending', 'sending', 'sent', 'test', 'failed', 'no_address'];
const RT_MAIL_STUCK = 600;            // seconds after mail_started_at that a 'sending' report counts as stuck
// The cron scripts/report-mail.php (owner 2026-12-04): reports up to 7 days old that are not sent yet; a failed one is tried
// again at most once an hour and only while fewer than 3 failed sends of it are in the email log; at most 10 per run.
const RT_CRON_MAX_AGE = 7 * 86400;
const RT_CRON_RETRY_AFTER = 3600;
const RT_CRON_MAX_FAILED = 3;
const RT_CRON_BATCH = 10;

// ── Pure: cleaning and checks ───────────────────────────────────────────────

/** Pure. One line of plain text for a hotel: trimmed, 1..$max bytes, no control characters, valid UTF-8; else null. */
function rt_clean_line($v, int $max): ?string
{
    return vendor_clean_text($v, $max);
}

/**
 * Pure. Several lines of plain text for a hotel (terms text, What's new body): line ends become "\n", trimmed, 1..$max bytes,
 * valid UTF-8, and no control character other than "\n" (a tab is refused, as the hotel does); else null.
 */
function rt_clean_multiline($v, int $max): ?string
{
    if (!is_string($v)) {
        return null;
    }
    $v = trim(str_replace(["\r\n", "\r"], "\n", $v));
    if ($v === '' || strlen($v) > $max || preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $v) || preg_match('//u', $v) !== 1) {
        return null;
    }
    return $v;
}

/** Pure. Text typed on a panel form made ready for rt_clean_multiline: line ends to "\n", tabs to spaces. */
function rt_form_text($v): string
{
    return is_string($v) ? str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $v) : '';
}

/** Pure. A banner link: '' (none) or an https:// address with no spaces, quotes or angle brackets, at most 255 bytes; else null. */
function rt_valid_link($v): ?string
{
    if (!is_string($v)) {
        return null;
    }
    if (trim($v) === '') {
        return '';
    }
    $v = vendor_clean_text($v, RT_LINK_MAX);
    return ($v !== null && preg_match('#^https://[^\s<>"\']+$#i', $v)) ? $v : null;
}

/**
 * Pure. Text that came from a hotel, made safe to store: not a string = ''; invalid UTF-8 repaired; line ends to "\n";
 * every other control character (and "\n" too unless $multi) becomes a space; trimmed; cut to $max BYTES on a character
 * boundary.
 */
function rt_cut($v, int $max, bool $multi = false): string
{
    if (!is_string($v)) {
        return '';
    }
    if (preg_match('//u', $v) !== 1) {
        $v = mb_convert_encoding($v, 'UTF-8', 'UTF-8');
    }
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    $v = preg_replace($multi ? '/[\x00-\x09\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]+/', ' ', $v) ?? '';
    $v = trim($v);
    return strlen($v) > $max ? rtrim(mb_strcut($v, 0, $max, 'UTF-8')) : $v;
}

/**
 * Pure. The "report" object of a problem report, cleaned (spec section 3), or null when it is not an object or the subject or
 * message is missing or empty. Over-long text is cut to its limit, never refused.
 */
function rt_clean_report($r): ?array
{
    if (!is_array($r)) {
        return null;
    }
    $L = RT_REPORT_LIMITS;
    $subject = rt_cut($r['subject'] ?? null, $L['subject']);
    $message = rt_cut($r['message'] ?? null, $L['message'], true);
    if ($subject === '' || $message === '') {
        return null;
    }
    $u = isset($r['user']) && is_array($r['user']) ? $r['user'] : [];
    $errors = [];
    foreach (isset($r['errors']) && is_array($r['errors']) ? array_values($r['errors']) : [] as $e) {
        if (count($errors) >= $L['errors']) {
            break;
        }
        $e = rt_cut($e, $L['error']);
        if ($e !== '') {
            $errors[] = $e;
        }
    }
    return [
        'subject' => $subject,
        'message' => $message,
        'page' => rt_cut($r['page'] ?? null, $L['page']),
        'browser' => rt_cut($r['browser'] ?? null, $L['browser']),
        'reporter_name' => rt_cut($u['name'] ?? null, $L['name']),
        'reporter_username' => rt_cut($u['username'] ?? null, $L['username']),
        'reporter_role' => rt_cut($u['role'] ?? null, $L['role']),
        'reporter_email' => rt_cut($u['email'] ?? null, $L['email']),
        'version' => rt_cut($r['version'] ?? null, $L['version']),
        'errors' => $errors,
    ];
}

/**
 * Pure. The optional "terms_accepted" of a licence check-in (spec section 2): ['version' => int, 'by' => string, 'at' => int]
 * or null. "at" outside 2000-01-01 .. now + 1 day (a wrong clock) is replaced by $now.
 */
function rt_clean_terms_accepted($v, int $now): ?array
{
    if (!is_array($v) || !isset($v['version']) || !is_int($v['version']) || $v['version'] < 1) {
        return null;
    }
    $by = rt_cut($v['by'] ?? null, RT_REPORT_LIMITS['by']);
    if ($by === '') {
        return null;
    }
    $at = isset($v['at']) && is_int($v['at']) && $v['at'] >= 946684800 && $v['at'] <= $now + 86400 ? $v['at'] : $now;
    return ['version' => $v['version'], 'by' => $by, 'at' => $at];
}

/** Pure. "report_problem" for this cp_tenants row (SELECT *), or null before migration 018 (the field is then left out). */
function rt_report_problem_field(array $tenant): ?array
{
    if (!array_key_exists('report_enabled', $tenant) || !array_key_exists('report_who', $tenant)) {
        return null;
    }
    return ['enabled' => (int)$tenant['report_enabled'] === 1, 'who' => $tenant['report_who'] === 'managers' ? 'managers' : 'all'];
}

/**
 * Pure. "terms" from the current published row (version, title, body, published_at) or null when nothing is published.
 * text is ALWAYS sent (spec change 2026-12-03: the hotel Licence page shows the accepted terms too). Throws on a value the
 * hotel would refuse (the caller then leaves the field out).
 */
function rt_terms_field(?array $row, bool $accepted): ?array
{
    if ($row === null) {
        return null;
    }
    $version = (int)($row['version'] ?? 0);
    $title = rt_clean_line($row['title'] ?? null, RT_TITLE_MAX);
    $published = vendor_valid_date(substr((string)($row['published_at'] ?? ''), 0, 10));
    $text = rt_clean_multiline($row['body'] ?? null, RT_TERMS_MAX);
    if ($version < 1 || $title === null || $published === null || $text === null) {
        throw new RuntimeException('terms version ' . $version . ' fails the hotel checks');
    }
    return ['version' => $version, 'title' => $title, 'published' => $published, 'accepted' => $accepted, 'text' => $text];
}

/** Pure. "whats_new" from the release note for the business's version (or null): null when none, hidden or not valid. */
function rt_whats_new_field(?array $note): ?array
{
    if ($note === null || (int)($note['show'] ?? 0) !== 1) {
        return null;
    }
    $version = vendor_valid_version($note['version'] ?? null);
    $title = rt_clean_line($note['title'] ?? null, RT_TITLE_MAX);
    $body = rt_clean_multiline($note['body'] ?? null, RT_NOTE_BODY_MAX);
    $released = ($note['released'] ?? null) === null || (string)$note['released'] === '' ? '' : vendor_valid_date(substr((string)$note['released'], 0, 10));
    if ($version === null || $title === null || $body === null || $released === null) {
        return null;
    }
    return ['version' => $version, 'title' => $title, 'body' => $body, 'released' => $released];
}

/**
 * Pure. "notices" from cp_notices rows already scoped to this business: on, started by $today (Y-m-d, the panel's clock),
 * not ended before it, valid; newest first (highest id); at most 3.
 */
function rt_notices_field(array $rows, string $today): array
{
    usort($rows, static fn($a, $b) => (int)$b['id'] <=> (int)$a['id']);
    $out = [];
    foreach ($rows as $r) {
        if (count($out) >= RT_NOTICES_SENT) {
            break;
        }
        $id = (int)($r['id'] ?? 0);
        $from = vendor_valid_date(substr((string)($r['starts_on'] ?? ''), 0, 10));
        $until = ($r['ends_on'] ?? null) === null ? null : vendor_valid_date(substr((string)$r['ends_on'], 0, 10));
        $msg = rt_clean_line($r['message'] ?? null, RT_NOTICE_MAX);
        $link = rt_valid_link($r['link'] ?? '');
        if ($id < 1 || (int)($r['active'] ?? 0) !== 1 || $from === null || $from > $today || $msg === null || $link === null
            || (($r['ends_on'] ?? null) !== null && ($until === null || $until < $today))) {
            continue;
        }
        $out[] = ['id' => $id, 'message' => $msg, 'link' => $link, 'until' => $until];
    }
    return $out;
}

/**
 * Pure. Keeps the signed answer under the hotel's 65536-byte cap: while its JSON is over $max bytes, whats_new, then terms (only
 * while it carries text), then notices are left out (a missing field is safe on the hotel). Never touches anything else.
 */
function rt_fit_answer(array $payload, int $max = RT_ANSWER_JSON_MAX): array
{
    $size = static fn(array $p): int => strlen((string)json_encode($p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    foreach (['whats_new', 'terms', 'notices'] as $k) {
        if ($size($payload) <= $max) {
            break;
        }
        if ($k === 'terms' && (!is_array($payload['terms'] ?? null) || ($payload['terms']['text'] ?? '') === '')) {
            continue;
        }
        unset($payload[$k]);
    }
    return $payload;
}

/** Pure. Terms draft form: [errors, ['title', 'body']]. */
function rt_terms_validate(string $title, string $body): array
{
    $t = rt_clean_line($title, RT_TITLE_MAX);
    $b = rt_clean_multiline(rt_form_text($body), RT_TERMS_MAX);
    $err = [];
    if ($t === null) {
        $err[] = 'Title: 1 to ' . RT_TITLE_MAX . ' characters, one line.';
    }
    if ($b === null) {
        $err[] = 'Text: 1 to ' . RT_TERMS_MAX . ' characters of plain text (letters with accents count as 2).';
    }
    return [$err, $err ? [] : ['title' => $t, 'body' => $b]];
}

/** Pure. Release note form: [errors, ['version', 'title', 'body', 'released' (?string), 'show' (0|1)]]. */
function rt_note_validate(array $in): array
{
    $g = static fn(string $k): string => isset($in[$k]) && is_string($in[$k]) ? $in[$k] : '';
    $err = [];
    $v = vendor_valid_version($g('version'));
    $t = rt_clean_line($g('title'), RT_TITLE_MAX);
    $b = rt_clean_multiline(rt_form_text($g('body')), RT_NOTE_BODY_MAX);
    $r = trim($g('released')) === '' ? '' : vendor_valid_date($g('released'));
    if ($v === null) {
        $err[] = 'Version: letters, digits, dots and dashes, starting with a letter or digit, at most 20 characters (for example 2026.12.1).';
    }
    if ($t === null) {
        $err[] = 'Title: 1 to ' . RT_TITLE_MAX . ' characters, one line.';
    }
    if ($b === null) {
        $err[] = 'What changed: 1 to ' . RT_NOTE_BODY_MAX . ' characters of plain text.';
    }
    if ($r === null) {
        $err[] = 'Release date: a real date, or leave it empty.';
    }
    return [$err, $err ? [] : ['version' => $v, 'title' => $t, 'body' => $b, 'released' => $r === '' ? null : $r, 'show' => $g('show') === '1' ? 1 : 0]];
}

/** Pure. Banner form: [errors, ['message', 'link', 'starts_on', 'ends_on' (?string), 'tenant_id' (?int), 'active']]. $tenantIds: valid ids. */
function rt_notice_validate(array $in, array $tenantIds): array
{
    $g = static fn(string $k): string => isset($in[$k]) && is_string($in[$k]) ? $in[$k] : '';
    $err = [];
    $m = rt_clean_line($g('message'), RT_NOTICE_MAX);
    $l = rt_valid_link($g('link'));
    $from = vendor_valid_date($g('starts_on'));
    $until = trim($g('ends_on')) === '' ? '' : vendor_valid_date($g('ends_on'));
    $scope = $g('tenant_id');
    $tid = $scope === '' || $scope === '0' ? null : (ctype_digit($scope) && in_array((int)$scope, array_map('intval', $tenantIds), true) ? (int)$scope : -1);
    if ($m === null) {
        $err[] = 'Message: 1 to ' . RT_NOTICE_MAX . ' characters, one line.';
    }
    if ($l === null) {
        $err[] = 'Link: empty, or an address starting with https:// (no spaces), at most ' . RT_LINK_MAX . ' characters.';
    }
    if ($from === null) {
        $err[] = 'From: a real date.';
    }
    if ($until === null) {
        $err[] = 'Until: a real date, or leave it empty.';
    } elseif ($until !== '' && $from !== null && $until < $from) {
        $err[] = 'Until must be on or after From.';
    }
    if ($tid === -1) {
        $err[] = 'Choose all businesses or one business.';
    }
    return [$err, $err ? [] : ['message' => $m, 'link' => $l, 'starts_on' => $from, 'ends_on' => $until === '' ? null : $until,
        'tenant_id' => $tid, 'active' => $g('active') === '1' ? 1 : 0]];
}

/** Pure. Rows of one list page: [shown, page, pages, total, per (0 = all)]. $perIn: '10' | '25' | '50' | 'all'. */
function rt_page(array $rows, string $perIn, int $page): array
{
    $per = in_array($perIn, ['10', '25', '50'], true) ? (int)$perIn : ($perIn === 'all' ? 0 : 10);
    $total = count($rows);
    $pages = $per > 0 ? max(1, (int)ceil($total / $per)) : 1;
    $page = min(max(1, $page), $pages);
    return [$per > 0 ? array_slice($rows, ($page - 1) * $per, $per) : $rows, $page, $pages, $total, $per];
}

/** Pure. Plain words for a report's email state. */
function rt_mail_words(string $s): string
{
    return ['pending' => 'Not sent yet', 'sending' => 'Sending', 'sent' => 'Sent', 'test' => 'Sent (test mode)', 'failed' => 'Not sent: failed',
        'no_address' => 'Not sent: no support email'][$s] ?? $s;
}

/** Pure. "How" an acceptance was recorded, in plain words. */
function rt_source_words(string $s): string
{
    return ['hotel' => 'Accepted in their system', 'auto' => 'Recorded automatically', 'panel' => 'Recorded on this panel'][$s] ?? $s;
}

/**
 * Pure (needs app/email_templates.php). The email to the supplier about one stored report. Every hotel value is escaped in
 * the HTML (em_e / em_nl2br). $r: cp_problem_reports row; $business: the business name.
 */
function rt_report_mail(array $r, string $business, array $company): array
{
    $id = (int)$r['id'];
    $subject = 'Problem report #' . $id . ' from ' . $business . ': ' . (string)$r['subject'];
    $who = trim((string)$r['reporter_name'] . ((string)$r['reporter_username'] !== '' ? ' (' . $r['reporter_username'] . ')' : ''));
    $facts = [
        'Business' => $business,
        'Reported by' => $who,
        'Role' => (string)$r['reporter_role'],
        'Their email' => (string)$r['reporter_email'],
        'Page' => (string)$r['page'],
        'Browser' => (string)$r['browser'],
        'System version' => (string)$r['version'],
        'Received' => (string)$r['created_at'],
    ];
    $errors = json_decode((string)($r['errors_json'] ?? ''), true);
    $errors = is_array($errors) ? array_values(array_filter($errors, 'is_string')) : [];
    $html = em_p('<strong>' . em_e((string)$r['subject']) . '</strong>');
    $html .= em_p(em_nl2br((string)$r['message']));
    $lines = [];
    $text = "Problem report #$id\n\n" . (string)$r['subject'] . "\n\n" . (string)$r['message'] . "\n\n";
    foreach ($facts as $k => $v) {
        if ($v === '') {
            continue;
        }
        $lines[] = '<strong>' . em_e($k) . ':</strong> ' . em_e($v);
        $text .= $k . ': ' . $v . "\n";
    }
    $html .= em_p(implode('<br>', $lines));
    if ($errors) {
        $html .= em_p('<strong>Last browser errors:</strong><br>' . implode('<br>', array_map('em_e', $errors)));
        $text .= "\nLast browser errors:\n" . implode("\n", $errors) . "\n";
    }
    $html .= em_p('Open it on the licence panel: Problem reports, reference #' . $id . '.');
    $text .= "\nOpen it on the licence panel: Problem reports, reference #$id.\n";
    return ['subject' => $subject, 'html' => em_layout('Problem report #' . $id, $subject, $html, $company, false), 'text' => $text];
}

// ── Database ────────────────────────────────────────────────────────────────

/** Is migration 018 applied (its tables readable)? */
function rt_ready(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT 1 FROM cp_notices LIMIT 1');
        $pdo->query('SELECT 1 FROM cp_problem_reports LIMIT 1');
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/** The current published terms row, or null. */
function rt_terms_current(PDO $pdo): ?array
{
    $r = $pdo->query("SELECT * FROM cp_terms_versions WHERE status = 'published' ORDER BY version DESC LIMIT 1")->fetch();
    return $r ?: null;
}

/** One acceptance row of a business for a version, or null. */
function rt_terms_acceptance(PDO $pdo, int $tenantId, int $version): ?array
{
    $st = $pdo->prepare('SELECT * FROM cp_terms_acceptances WHERE tenant_id = ? AND version = ?');
    $st->execute([$tenantId, $version]);
    return $st->fetch() ?: null;
}

/**
 * The hotel's acceptance from a licence check-in (already key- and domain-checked). Only a PUBLISHED version; the first
 * acceptance per business and version wins. Returns true when a new row was recorded (and audited).
 */
function rt_terms_record_hotel(PDO $pdo, array $tenant, array $acc, int $now): bool
{
    $st = $pdo->prepare("SELECT 1 FROM cp_terms_versions WHERE version = ? AND status = 'published'");
    $st->execute([$acc['version']]);
    if (!$st->fetchColumn()) {
        return false;
    }
    $ins = $pdo->prepare("INSERT IGNORE INTO cp_terms_acceptances (tenant_id, version, accepted_by, accepted_at, source, recorded_at) VALUES (?, ?, ?, ?, 'hotel', ?)");
    $ins->execute([(int)$tenant['id'], $acc['version'], $acc['by'], date('Y-m-d H:i:s', $acc['at']), date('Y-m-d H:i:s', $now)]);
    if ($ins->rowCount() !== 1) {
        return false;
    }
    audit_log($pdo, null, 'terms_accepted', (int)$tenant['id'], null, ['version' => $acc['version'], 'by' => $acc['by'], 'source' => 'hotel']);
    return true;
}

/**
 * "terms" for the licence answer. With terms_auto_accept = 1 and no acceptance of the current version yet, one is recorded
 * (source auto), the flag is set back to 0 (first version only, owner 2026-12-03) and it is audited: the flag is claimed
 * with a conditional UPDATE so two check-ins at once record it once.
 */
function rt_terms_answer(PDO $pdo, array $tenant, int $now): ?array
{
    $cur = rt_terms_current($pdo);
    if ($cur === null) {
        return null;
    }
    $tid = (int)$tenant['id'];
    $ver = (int)$cur['version'];
    $accepted = rt_terms_acceptance($pdo, $tid, $ver) !== null;
    if (!$accepted && (int)($tenant['terms_auto_accept'] ?? 0) === 1) {
        $pdo->beginTransaction();
        try {
            $up = $pdo->prepare('UPDATE cp_tenants SET terms_auto_accept = 0 WHERE id = ? AND terms_auto_accept = 1');
            $up->execute([$tid]);
            if ($up->rowCount() === 1) {
                $stamp = date('Y-m-d H:i:s', $now);
                $ins = $pdo->prepare("INSERT IGNORE INTO cp_terms_acceptances (tenant_id, version, accepted_by, accepted_at, source, recorded_at) VALUES (?, ?, ?, ?, 'auto', ?)");
                $ins->execute([$tid, $ver, RT_AUTO_BY, $stamp, $stamp]);
                audit_log($pdo, null, 'terms_auto_accepted', $tid, ['terms_auto_accept' => 1], ['terms_auto_accept' => 0, 'version' => $ver, 'recorded' => $ins->rowCount() === 1]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $accepted = rt_terms_acceptance($pdo, $tid, $ver) !== null;
    } elseif ($accepted && (int)($tenant['terms_auto_accept'] ?? 0) === 1) {
        // The first published version was already accepted (by the hotel or by hand): the flag is spent, so a later version
        // is never accepted automatically. Cleared once (conditional UPDATE), audited.
        $up = $pdo->prepare('UPDATE cp_tenants SET terms_auto_accept = 0 WHERE id = ? AND terms_auto_accept = 1');
        $up->execute([$tid]);
        if ($up->rowCount() === 1) {
            audit_log($pdo, null, 'terms_auto_accept_cleared', $tid, ['terms_auto_accept' => 1], ['terms_auto_accept' => 0, 'version' => $ver, 'reason' => 'already accepted']);
        }
    }
    return rt_terms_field($cur, $accepted);
}

/** "whats_new" for this business: the note for its EFFECTIVE version (app/vendor.php), when shown. */
function rt_whats_new_answer(PDO $pdo, array $tenant): ?array
{
    $ver = vendor_effective_version(vendor_settings_load($pdo), $tenant)['version'];
    if ($ver === null) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM cp_release_notes WHERE version = ? AND `show` = 1');
    $st->execute([$ver]);
    return rt_whats_new_field($st->fetch() ?: null);
}

/** "notices" for this business on $today (Y-m-d, PHP clock: never the database's CURDATE()). */
function rt_notices_answer(PDO $pdo, int $tenantId, string $today): array
{
    $st = $pdo->prepare('SELECT * FROM cp_notices WHERE active = 1 AND starts_on <= ? AND (ends_on IS NULL OR ends_on >= ?)
        AND (tenant_id IS NULL OR tenant_id = ?) ORDER BY id DESC LIMIT 20');
    $st->execute([$today, $today, $tenantId]);
    return rt_notices_field($st->fetchAll(), $today);
}

/** Stores one cleaned report (mail_status pending). Returns its id. */
function rt_report_store(PDO $pdo, int $tenantId, array $c, string $ip, int $now): int
{
    $st = $pdo->prepare('INSERT INTO cp_problem_reports (tenant_id, subject, message, page, browser, reporter_name, reporter_username, reporter_role,
        reporter_email, version, errors_json, ip, status, mail_status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'open\', \'pending\', ?)');
    $st->execute([$tenantId, $c['subject'], $c['message'], $c['page'], $c['browser'], $c['reporter_name'], $c['reporter_username'],
        $c['reporter_role'], $c['reporter_email'], $c['version'], $c['errors'] ? json_encode($c['errors'], JSON_UNESCAPED_UNICODE) : null,
        substr($ip, 0, 45), date('Y-m-d H:i:s', $now)]);
    return (int)$pdo->lastInsertId();
}

/** One report with its business name, or null. */
function rt_report_find(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT r.*, t.name AS tenant_name FROM cp_problem_reports r LEFT JOIN cp_tenants t ON t.id = r.tenant_id WHERE r.id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * Emails one report to the supplier's support address (Settings > Supplier and version) through the panel's SMTP
 * (app/mailer.php, MAIL_TEST_TO honoured). Claims the row first (pending / failed / no_address, or a send stuck for 10
 * minutes) so two sends never overlap. Logs to cp_email_log. Never throws. Returns ['ok' => bool, 'error' => string].
 */
function rt_report_send_mail(PDO $pdo, int $id, int $adminId): array
{
    try {
        // A send stuck in 'sending' for 10 minutes (from when it STARTED, migration 019; created_at for a row claimed before
        // 019) is marked failed first: 'sending' -> 'sending' changes no row in MySQL.
        $stale = date('Y-m-d H:i:s', time() - RT_MAIL_STUCK);
        $pdo->prepare("UPDATE cp_problem_reports SET mail_status = 'failed' WHERE id = ? AND mail_status = 'sending'
            AND COALESCE(mail_started_at, created_at) < ?")
            ->execute([$id, $stale]);
        $claim = $pdo->prepare("UPDATE cp_problem_reports SET mail_status = 'sending', mail_started_at = ? WHERE id = ?
            AND mail_status IN ('pending', 'failed', 'no_address')");
        $claim->execute([date('Y-m-d H:i:s'), $id]);
        if ($claim->rowCount() !== 1) {
            return ['ok' => false, 'error' => 'This email is already sent or being sent.'];
        }
        $r = rt_report_find($pdo, $id);
        $set = $pdo->prepare('UPDATE cp_problem_reports SET mail_status = ? WHERE id = ?');
        $to = vendor_valid_email(vendor_settings_load($pdo)['vendor_support_email'] ?? null);
        if ($r === null || $to === null) {
            $set->execute(['no_address', $id]);
            return ['ok' => false, 'error' => 'There is no valid support email on Settings > Supplier and version.'];
        }
        require_once __DIR__ . '/mailer.php';
        require_once __DIR__ . '/email_templates.php';
        $company = em_company(function_exists('billing_company') ? billing_company() : []);
        $mail = rt_report_mail($r, (string)($r['tenant_name'] ?? 'a business'), $company);
        $reply = vendor_valid_email($r['reporter_email']);
        try {
            $m = mail_send(['to' => [$to], 'subject' => $mail['subject'], 'html' => $mail['html'], 'text' => $mail['text']] + ($reply !== null ? ['reply_to' => $reply] : []));
        } catch (Throwable $e) {
            error_log('report mail: ' . get_class($e) . ': ' . $e->getMessage());
            $m = ['ok' => false, 'error' => 'an error on this server stopped this email (logged)'];
        }
        $ok = !empty($m['ok']);
        $status = $ok ? (!empty($m['test']) ? 'test' : 'sent') : 'failed';
        $set->execute([$status, $id]);
        try {
            $pdo->prepare('INSERT INTO cp_email_log (tenant_id, kind, to_email, subject, status, error, attachment, admin_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([(int)$r['tenant_id'], 'problem_report', mb_substr(implode(', ', (array)($m['to'] ?? [$to])), 0, 500, 'UTF-8'),
                    mb_substr($mail['subject'], 0, 255, 'UTF-8'), $ok ? (!empty($m['test']) ? 'test' : 'sent') : 'failed',
                    $ok ? null : mb_substr((string)($m['error'] ?? ''), 0, 500, 'UTF-8'), 'problem report #' . $id, $adminId > 0 ? $adminId : null, date('Y-m-d H:i:s')]);
        } catch (Throwable $e) {
            error_log('report mail log: ' . get_class($e));
        }
        if ($adminId > 0) {
            // A Send from the Problem reports page (the automatic send on arrival is covered by 'problem_reported').
            try {
                audit_log($pdo, $adminId, 'problem_report_emailed', (int)$r['tenant_id'], null, ['report' => $id, 'to' => $to, 'status' => $status]);
            } catch (Throwable $e) {
                error_log('report mail audit: ' . get_class($e));
            }
        }
        return ['ok' => $ok, 'error' => $ok ? '' : (string)($m['error'] ?? 'not sent')];
    } catch (Throwable $e) {
        error_log('report mail: ' . get_class($e) . ': ' . $e->getMessage());
        try {
            $pdo->prepare("UPDATE cp_problem_reports SET mail_status = 'failed' WHERE id = ? AND mail_status = 'sending'")->execute([$id]);
        } catch (Throwable $e2) {
            error_log('report mail state: ' . get_class($e2));
        }
        return ['ok' => false, 'error' => 'An error on this server stopped the email (logged).'];
    }
}

/**
 * Pure. Whether the cron (scripts/report-mail.php) should send this report now. Only reports up to 7 days old.
 * 'pending' and 'no_address' (called only once a support address is set): yes. 'failed': only an hour or more after its
 * last try started and while fewer than 3 failed sends of it are in the email log ($failedSends), so a mail server that
 * took the email but answered late, or one that always refuses it, cannot fill the support inbox. Anything else: no.
 */
function rt_report_cron_due(array $r, int $failedSends, int $now): bool
{
    $created = strtotime((string)($r['created_at'] ?? ''));
    if ($created === false || $now - $created > RT_CRON_MAX_AGE) {
        return false;
    }
    $s = (string)($r['mail_status'] ?? '');
    if ($s === 'pending' || $s === 'no_address') {
        return true;
    }
    if ($s !== 'failed' || $failedSends >= RT_CRON_MAX_FAILED) {
        return false;
    }
    $last = strtotime((string)(($r['mail_started_at'] ?? null) ?: $r['created_at']));
    return $last !== false && $now - $last >= RT_CRON_RETRY_AFTER;
}

/**
 * The cron run (scripts/report-mail.php, owner 2026-12-04): emails the problem reports that are not sent yet
 * (rt_report_cron_due), at most RT_CRON_BATCH, oldest first, each through rt_report_send_mail (its claim makes a report
 * go once even if a Send click comes at the same moment). Nothing is claimed while no valid support address is set.
 * One run at a time (named lock). $dry: only lists what it would send, changes nothing.
 * Returns ['ok' => bool, 'summary' => string, 'due' => int, 'sent' => int, 'failed' => int].
 */
function rt_report_cron_run(PDO $pdo, int $now, bool $dry = false): array
{
    $out = ['ok' => true, 'summary' => '', 'due' => 0, 'sent' => 0, 'failed' => 0];
    if (vendor_valid_email(vendor_settings_load($pdo)['vendor_support_email'] ?? null) === null) {
        $out['summary'] = 'no valid support email on Settings > Supplier and version: nothing sent';
        return $out;
    }
    $st = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $st->execute(['cp_report_mail_cron']);
    if ((int)$st->fetchColumn() !== 1) {
        return ['ok' => false, 'summary' => 'another run is still going: nothing done'] + $out;
    }
    try {
        if (!$dry) {
            // A send stuck 10 minutes becomes 'failed', so it waits its hour like any failed send (it may have gone out).
            $pdo->prepare("UPDATE cp_problem_reports SET mail_status = 'failed' WHERE mail_status = 'sending'
                AND COALESCE(mail_started_at, created_at) < ?")->execute([date('Y-m-d H:i:s', $now - RT_MAIL_STUCK)]);
        }
        $rows = $pdo->prepare("SELECT id, mail_status, mail_started_at, created_at FROM cp_problem_reports
            WHERE mail_status IN ('pending', 'no_address', 'failed') AND created_at >= ? ORDER BY mail_status = 'failed', id LIMIT 100"); // never-tried first
        $rows->execute([date('Y-m-d H:i:s', $now - RT_CRON_MAX_AGE)]);
        $fails = $pdo->prepare("SELECT COUNT(*) FROM cp_email_log WHERE kind = 'problem_report' AND attachment = ? AND status = 'failed'");
        $ids = [];
        foreach ($rows->fetchAll() as $r) {
            $fails->execute(['problem report #' . (int)$r['id']]);
            if (rt_report_cron_due($r, (int)$fails->fetchColumn(), $now)) {
                $ids[] = (int)$r['id'];
                if (count($ids) >= RT_CRON_BATCH) {
                    break;
                }
            }
        }
        $out['due'] = count($ids);
        if ($dry) {
            $out['summary'] = $ids ? 'would send ' . count($ids) . ': #' . implode(', #', $ids) : 'nothing to send';
            return $out;
        }
        $errors = [];
        foreach ($ids as $id) {
            @set_time_limit(60);
            $res = rt_report_send_mail($pdo, $id, 0);
            if (!empty($res['ok'])) {
                $out['sent']++;
            } elseif (($res['error'] ?? '') !== 'This email is already sent or being sent.') {
                $out['failed']++;
                $errors[] = '#' . $id . ': ' . (string)($res['error'] ?? 'not sent');
            }
        }
        $out['ok'] = $out['failed'] === 0;
        $out['summary'] = $ids ? 'sent ' . $out['sent'] . ' of ' . count($ids) . ($errors ? ' (' . implode('; ', $errors) . ')' : '') : 'nothing to send';
        return $out;
    } finally {
        try {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute(['cp_report_mail_cron']);
        } catch (Throwable $e) {
            error_log('report cron: release lock: ' . get_class($e)); // the lock ends with the connection anyway
        }
    }
}

/** Close or reopen a report with an optional note, audited. Returns '' or an error. */
function rt_report_set_status(PDO $pdo, int $id, bool $close, string $note, int $adminId): string
{
    $r = rt_report_find($pdo, $id);
    if ($r === null) {
        return 'That report no longer exists.';
    }
    $note = rt_cut($note, 1000, true);
    $from = $close ? 'open' : 'closed';
    $st = $close
        ? $pdo->prepare("UPDATE cp_problem_reports SET status = 'closed', note = ?, closed_at = ?, closed_by = ? WHERE id = ? AND status = 'open'")
        : $pdo->prepare("UPDATE cp_problem_reports SET status = 'open', note = ?, closed_at = NULL, closed_by = NULL WHERE id = ? AND status = 'closed'");
    $st->execute($close ? [$note !== '' ? $note : $r['note'], date('Y-m-d H:i:s'), $adminId, $id] : [$note !== '' ? $note : $r['note'], $id]);
    if ($st->rowCount() !== 1) {
        return 'This report is not ' . $from . ' any more.';
    }
    audit_log($pdo, $adminId, $close ? 'problem_report_closed' : 'problem_report_reopened', (int)$r['tenant_id'],
        ['report' => $id, 'status' => $from, 'note' => $r['note']], ['report' => $id, 'status' => $close ? 'closed' : 'open', 'note' => $note !== '' ? $note : $r['note']]);
    return '';
}

/**
 * Pure. Why a problem report may NOT be deleted ('' = it may). Owner 2026-12-03: reports may be deleted. Refused only
 * while its email is being sent: mail_status 'sending' less than 10 minutes (RT_MAIL_STUCK) after the send started
 * (mail_started_at, migration 019; created_at for a row claimed before 019), the same window after which
 * rt_report_send_mail treats a send as stuck.
 */
function rt_report_delete_error(?array $r, ?int $now = null): string
{
    if ($r === null) {
        return 'That report no longer exists.';
    }
    $at = strtotime((string)(($r['mail_started_at'] ?? null) ?: ($r['created_at'] ?? '')));
    $now = $now ?? time();
    if ((string)($r['mail_status'] ?? '') === 'sending' && ($at === false || $now - $at < RT_MAIL_STUCK)) {
        return 'Its email is being sent right now. Refresh the page in a minute.';
    }
    return '';
}

// Deletes one problem report (rt_report_delete_error decides). One transaction, row locked, the DELETE repeats the
// "not being sent" guard, audited 'problem_report_deleted' with the full row. Returns '' or the reason.
function rt_report_delete(PDO $pdo, int $id, int $adminId): string
{
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $st = $pdo->prepare('SELECT * FROM cp_problem_reports WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $r = $st->fetch() ?: null;
        $err = rt_report_delete_error($r);
        if ($err === '') {
            $del = $pdo->prepare("DELETE FROM cp_problem_reports WHERE id = ? AND NOT (mail_status = 'sending' AND COALESCE(mail_started_at, created_at) > ?)");
            $del->execute([$id, date('Y-m-d H:i:s', time() - RT_MAIL_STUCK)]);
            if ($del->rowCount() !== 1) {
                $err = 'This report changed while it was being deleted. Nothing was deleted; open it again.';
            }
        }
        if ($err !== '') {
            if ($own) {
                $pdo->rollBack();
            }
            return $err;
        }
        audit_log($pdo, $adminId, 'problem_report_deleted', (int)$r['tenant_id'], $r, null);
        if ($own) {
            $pdo->commit();
        }
        return '';
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Open problem reports (for the menu badge). 0 before migration 018. */
function rt_open_count(PDO $pdo): int
{
    try {
        return (int)$pdo->query("SELECT COUNT(*) FROM cp_problem_reports WHERE status = 'open'")->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** The one draft, or null. */
function rt_terms_draft(PDO $pdo): ?array
{
    $r = $pdo->query("SELECT * FROM cp_terms_versions WHERE status = 'draft' ORDER BY id LIMIT 1")->fetch();
    return $r ?: null;
}

/** Saves the draft (creating it when there is none: at most one draft). Audited. */
function rt_terms_save_draft(PDO $pdo, array $clean, int $adminId): void
{
    $pdo->beginTransaction();
    try {
        $d = $pdo->query("SELECT * FROM cp_terms_versions WHERE status = 'draft' ORDER BY id LIMIT 1 FOR UPDATE")->fetch();
        if ($d) {
            $pdo->prepare("UPDATE cp_terms_versions SET title = ?, body = ? WHERE id = ? AND status = 'draft'")->execute([$clean['title'], $clean['body'], (int)$d['id']]);
        } else {
            $pdo->prepare("INSERT INTO cp_terms_versions (version, title, body, status, created_at, created_by) VALUES (NULL, ?, ?, 'draft', ?, ?)")
                ->execute([$clean['title'], $clean['body'], date('Y-m-d H:i:s'), $adminId]);
        }
        audit_log($pdo, $adminId, 'terms_draft_saved', null, $d ? ['title' => $d['title'], 'bytes' => strlen((string)$d['body'])] : null,
            ['title' => $clean['title'], 'bytes' => strlen($clean['body'])]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Publishes the draft as the next version number (highest + 1). The draft must pass the hotel checks. Audited.
 * Returns [error, version].
 */
function rt_terms_publish(PDO $pdo, int $adminId): array
{
    $pdo->beginTransaction();
    try {
        $d = $pdo->query("SELECT * FROM cp_terms_versions WHERE status = 'draft' ORDER BY id LIMIT 1 FOR UPDATE")->fetch();
        if (!$d) {
            $pdo->rollBack();
            return ['There is no draft to publish.', 0];
        }
        [$err] = rt_terms_validate((string)$d['title'], (string)$d['body']);
        if ($err) {
            $pdo->rollBack();
            return ['The draft cannot be published: ' . implode(' ', $err), 0];
        }
        $next = (int)$pdo->query('SELECT COALESCE(MAX(version), 0) FROM cp_terms_versions FOR UPDATE')->fetchColumn() + 1;
        $st = $pdo->prepare("UPDATE cp_terms_versions SET version = ?, status = 'published', published_at = ?, published_by = ? WHERE id = ? AND status = 'draft'");
        $st->execute([$next, date('Y-m-d H:i:s'), $adminId, (int)$d['id']]);
        if ($st->rowCount() !== 1) {
            $pdo->rollBack();
            return ['The draft changed while publishing. Nothing was published.', 0];
        }
        audit_log($pdo, $adminId, 'terms_published', null, null, ['version' => $next, 'title' => $d['title']]);
        $pdo->commit();
        return ['', $next];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Saves a release note (new, or the row $id). Version must be unique. Audited. Returns '' or an error. */
function rt_note_save(PDO $pdo, int $id, array $c, int $adminId): string
{
    $st = $pdo->prepare('SELECT id FROM cp_release_notes WHERE version = ? AND id <> ?');
    $st->execute([$c['version'], $id]);
    if ($st->fetchColumn()) {
        return 'There is already a note for version ' . $c['version'] . ': edit that one.';
    }
    $now = date('Y-m-d H:i:s');
    if ($id > 0) {
        $old = $pdo->prepare('SELECT * FROM cp_release_notes WHERE id = ?');
        $old->execute([$id]);
        $before = $old->fetch();
        if (!$before) {
            return 'That note no longer exists.';
        }
        $pdo->prepare('UPDATE cp_release_notes SET version = ?, title = ?, body = ?, released = ?, `show` = ?, updated_at = ?, updated_by = ? WHERE id = ?')
            ->execute([$c['version'], $c['title'], $c['body'], $c['released'], $c['show'], $now, $adminId, $id]);
        audit_log($pdo, $adminId, 'release_note_saved', null, ['id' => $id, 'version' => $before['version'], 'title' => $before['title'], 'show' => (int)$before['show']],
            ['id' => $id, 'version' => $c['version'], 'title' => $c['title'], 'show' => $c['show']]);
        return '';
    }
    $pdo->prepare('INSERT INTO cp_release_notes (version, title, body, released, `show`, updated_at, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$c['version'], $c['title'], $c['body'], $c['released'], $c['show'], $now, $adminId]);
    audit_log($pdo, $adminId, 'release_note_saved', null, null, ['id' => (int)$pdo->lastInsertId(), 'version' => $c['version'], 'title' => $c['title'], 'show' => $c['show']]);
    return '';
}

/** Switches "Show to hotels" of a note. Audited. */
function rt_note_toggle(PDO $pdo, int $id, bool $show, int $adminId): bool
{
    $st = $pdo->prepare('UPDATE cp_release_notes SET `show` = ?, updated_at = ?, updated_by = ? WHERE id = ? AND `show` <> ?');
    $st->execute([$show ? 1 : 0, date('Y-m-d H:i:s'), $adminId, $id, $show ? 1 : 0]);
    if ($st->rowCount() !== 1) {
        return false;
    }
    audit_log($pdo, $adminId, 'release_note_shown', null, ['id' => $id, 'show' => $show ? 0 : 1], ['id' => $id, 'show' => $show ? 1 : 0]);
    return true;
}

/** Saves a banner (new, or the row $id). Audited. Returns '' or an error. */
function rt_notice_save(PDO $pdo, int $id, array $c, int $adminId): string
{
    if ($id > 0) {
        $old = $pdo->prepare('SELECT * FROM cp_notices WHERE id = ?');
        $old->execute([$id]);
        $before = $old->fetch();
        if (!$before) {
            return 'That banner no longer exists.';
        }
        $pdo->prepare('UPDATE cp_notices SET message = ?, link = ?, starts_on = ?, ends_on = ?, tenant_id = ?, active = ? WHERE id = ?')
            ->execute([$c['message'], $c['link'], $c['starts_on'], $c['ends_on'], $c['tenant_id'], $c['active'], $id]);
        audit_log($pdo, $adminId, 'notice_saved', $c['tenant_id'], array_intersect_key($before, $c), $c + ['id' => $id]);
        return '';
    }
    $pdo->prepare('INSERT INTO cp_notices (message, link, starts_on, ends_on, tenant_id, active, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$c['message'], $c['link'], $c['starts_on'], $c['ends_on'], $c['tenant_id'], $c['active'], date('Y-m-d H:i:s'), $adminId]);
    audit_log($pdo, $adminId, 'notice_saved', $c['tenant_id'], null, $c + ['id' => (int)$pdo->lastInsertId()]);
    return '';
}

/** Switches a banner on or off. Audited. */
function rt_notice_toggle(PDO $pdo, int $id, bool $on, int $adminId): bool
{
    $st = $pdo->prepare('UPDATE cp_notices SET active = ? WHERE id = ? AND active <> ?');
    $st->execute([$on ? 1 : 0, $id, $on ? 1 : 0]);
    if ($st->rowCount() !== 1) {
        return false;
    }
    audit_log($pdo, $adminId, 'notice_switched', null, ['id' => $id, 'active' => $on ? 0 : 1], ['id' => $id, 'active' => $on ? 1 : 0]);
    return true;
}

/** The business page settings: Report a problem on/off + who, and the automatic terms acceptance flag. Audited. Returns '' or an error. */
function rt_tenant_settings_save(PDO $pdo, int $tenantId, bool $enabled, string $who, bool $autoAccept, int $adminId): string
{
    $who = $who === 'managers' ? 'managers' : 'all';
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM cp_tenants WHERE id = ? FOR UPDATE');
        $st->execute([$tenantId]);
        $t = $st->fetch();
        if (!$t || !array_key_exists('report_enabled', $t) || !array_key_exists('terms_auto_accept', $t)) {
            $pdo->rollBack();
            return $t ? 'These settings need a database update (migration 018) first. Nothing was changed.' : 'Business not found.';
        }
        $before = ['report_enabled' => (int)$t['report_enabled'], 'report_who' => (string)$t['report_who'], 'terms_auto_accept' => (int)$t['terms_auto_accept']];
        $after = ['report_enabled' => $enabled ? 1 : 0, 'report_who' => $who, 'terms_auto_accept' => $autoAccept ? 1 : 0];
        if ($before !== $after) {
            $pdo->prepare('UPDATE cp_tenants SET report_enabled = ?, report_who = ?, terms_auto_accept = ? WHERE id = ?')
                ->execute([$after['report_enabled'], $after['report_who'], $after['terms_auto_accept'], $tenantId]);
            audit_log($pdo, $adminId, 'hotel_extras_saved', $tenantId, $before, $after);
        }
        $pdo->commit();
        return '';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
