<?php
// Outbox "Sent" tab: a read-only look at every email the panel logged in cp_email_log (invoices, quotes, receipts,
// reminders, statements, maintenance notices, problem-report mails, password mails). Nothing here sends, edits or deletes.
// Key emails are deliberately not logged (app/key_mail.php), so they never show up here either.
//
//   email_log_filter($_GET, $knownKinds)  pure: cleans the GET filters and builds the WHERE part (placeholders only)
//   email_log_list($pdo, $filter)         the newest EMAIL_LOG_CAP matching rows + the total that matched
//   email_log_kinds($pdo) / email_log_businesses($pdo)   the values the two drop-downs may offer

const EMAIL_LOG_CAP = 500;
const EMAIL_LOG_Q_MAX = 100;

/** Pure. Escapes a search term for LIKE: \ % _ are literal, wrapped in % on both sides. */
function email_log_like(string $q): string
{
    return '%' . addcslashes($q, '\\%_') . '%';
}

/** Plain words for a logged kind. Own words for the kinds billing_mail_kind_label does not know. */
function email_log_kind_label(string $kind): string
{
    $own = ['maintenance' => 'Maintenance notice', 'problem_report' => 'Problem report', 'password_reset' => 'Password reset link',
        'password_changed' => 'Password changed notice'];
    if (isset($own[$kind])) {
        return $own[$kind];
    }
    if (function_exists('billing_mail_kind_label')) {
        return billing_mail_kind_label($kind);
    }
    return ucfirst(str_replace('_', ' ', $kind));
}

/**
 * Pure. Cleans the GET filters and builds the WHERE for the log (alias l = cp_email_log, c = cp_clients joined on
 * l.client_id). $knownKinds is the list of kinds that really exist in the log: any other kind is ignored.
 *   q         search in to_email and subject, at most EMAIL_LOG_Q_MAX characters, LIKE with \ % _ escaped
 *   business  a business (tenant) id: rows of that business directly or through their client; 'none' = rows with neither
 *   kind      one value from $knownKinds
 * Returns ['q' => string, 'business' => '' | 'none' | '<id>', 'kind' => string, 'where' => string, 'args' => array].
 * Every value goes in as a placeholder argument; no user text is ever put into the SQL.
 */
function email_log_filter(array $get, array $knownKinds): array
{
    $q = isset($get['q']) && is_string($get['q']) ? $get['q'] : '';
    $q = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $q) ?? '';
    $q = trim(mb_substr(trim($q), 0, EMAIL_LOG_Q_MAX, 'UTF-8'));

    $business = '';
    $b = isset($get['business']) && is_string($get['business']) ? trim($get['business']) : '';
    if ($b === 'none') {
        $business = 'none';
    } elseif ($b !== '' && strlen($b) <= 10 && ctype_digit($b) && (int)$b > 0) {
        $business = (string)(int)$b;
    }

    $kind = '';
    $k = isset($get['kind']) && is_string($get['kind']) ? $get['kind'] : '';
    if ($k !== '' && in_array($k, $knownKinds, true)) {
        $kind = $k;
    }

    $where = [];
    $args = [];
    if ($q !== '') {
        $like = email_log_like($q);
        $where[] = '(l.to_email LIKE ? OR l.subject LIKE ?)';
        array_push($args, $like, $like);
    }
    if ($business === 'none') {
        $where[] = '(l.tenant_id IS NULL AND c.tenant_id IS NULL)';
    } elseif ($business !== '') {
        $where[] = '(l.tenant_id = ? OR c.tenant_id = ?)';
        array_push($args, (int)$business, (int)$business);
    }
    if ($kind !== '') {
        $where[] = 'l.kind = ?';
        $args[] = $kind;
    }
    return ['q' => $q, 'business' => $business, 'kind' => $kind, 'where' => $where ? implode(' AND ', $where) : '1=1', 'args' => $args];
}

/** Kinds present in the log: kind => plain label, in label order. */
function email_log_kinds(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT DISTINCT kind FROM cp_email_log')->fetchAll(PDO::FETCH_COLUMN) as $k) {
        $out[(string)$k] = email_log_kind_label((string)$k);
    }
    asort($out, SORT_NATURAL | SORT_FLAG_CASE);
    return $out;
}

/** Businesses for the filter drop-down: [['id' => int, 'name' => string]], by name. */
function email_log_businesses(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT id, name FROM cp_tenants ORDER BY name')->fetchAll() as $t) {
        $out[] = ['id' => (int)$t['id'], 'name' => (string)$t['name']];
    }
    return $out;
}

/**
 * The newest EMAIL_LOG_CAP rows that match $filter (from email_log_filter), newest first, and how many matched in all.
 * Each row: the log row plus client_name, client_tenant_id, business_id, business_name, document_number, document_kind.
 * Read-only: two SELECTs.
 * @return array{rows: array, total: int}
 */
function email_log_list(PDO $pdo, array $filter): array
{
    $from = ' FROM cp_email_log l LEFT JOIN cp_clients c ON c.id = l.client_id
        LEFT JOIN cp_tenants t ON t.id = COALESCE(l.tenant_id, c.tenant_id)
        LEFT JOIN cp_documents d ON d.id = l.document_id
        WHERE ' . $filter['where'];
    $n = $pdo->prepare('SELECT COUNT(*)' . $from);
    $n->execute($filter['args']);
    $total = (int)$n->fetchColumn();
    $st = $pdo->prepare(
        'SELECT l.id, l.created_at, l.kind, l.to_email, l.subject, l.status, l.error, l.document_id, l.client_id,
                c.name AS client_name, t.id AS business_id, t.name AS business_name, d.number AS document_number, d.kind AS document_kind'
        . $from . ' ORDER BY l.id DESC LIMIT ' . EMAIL_LOG_CAP
    );
    $st->execute($filter['args']);
    return ['rows' => $st->fetchAll(), 'total' => $total];
}
