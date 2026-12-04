<?php
/**
 * Outbound engine: approve-and-drip sending, dedupe keys, email verification, warm-up cap, bounce breaker,
 * sender-domain checks, public web-form helpers (token, rate limit, SSRF guard, web leads).
 * Safe to include from the sales front controller, run_agents.php, send_due.php and enquire.php.
 */
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/sendschedule.php'; // when sending is open, and the time a single email waits for
if (!function_exists('pm_leads')) {
    require_once __DIR__ . '/agents.php';
}

/* ---------------- small helpers ---------------- */

/** Now, or PM_TEST_NOW (tests only) so the working-hours logic can be exercised. */
function pm_now(): int
{
    $t = getenv('PM_TEST_NOW');
    return ($t !== false && $t !== '' && ($x = strtotime($t)) !== false) ? $x : time();
}

/** Is sending open for a business (the one in use unless named) at $ts? Its own days and hours (Sales > Targeting and messages > When emails go out); Mon-Fri 08:00-16:30 Africa/Blantyre until it saves its own. */
function pm_send_window(?int $ts = null, ?string $brand = null): bool
{
    return pm_ss_open($brand ?? pm_brand(), $ts ?? pm_now());
}

function pm_ob_read(string $name): array
{
    $f = PM_DATA . "/$name.json";
    $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    return is_array($d) ? $d : [];
}

/** Read-modify-write one of our small state files under a lock. */
function pm_ob_update(string $name, callable $fn): array
{
    $lock = @fopen(PM_DATA . '/outbound.lock', 'c');
    if ($lock) {
        flock($lock, LOCK_EX);
    }
    $d = $fn(pm_ob_read($name));
    pm_save($name, $d);
    if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $d;
}

/* ---------------- Dedupe keys ---------------- */

const PM_SHARED_HOSTS = ['facebook.com', 'fb.com', 'instagram.com', 'linkedin.com', 'tiktok.com', 'twitter.com', 'x.com', 'youtube.com', 'wa.me', 'linktr.ee', 'google.com', 'goo.gl', 'g.page'];

/** Website -> comparable key: host without www; for social/shared hosts the page path too (so two Facebook pages are not "the same site"). */
function pm_host_key(string $url): string
{
    $u = strtolower(trim($url));
    if ($u === '') {
        return '';
    }
    if (!preg_match('#^[a-z][a-z0-9+.-]*://#', $u)) {
        $u = 'http://' . $u;
    }
    $p = parse_url($u);
    $h = preg_replace('/^(www|m|web|mobile)\./', '', (string)($p['host'] ?? ''));
    if ($h === '' || !str_contains($h, '.')) {
        return '';
    }
    if (in_array($h, PM_SHARED_HOSTS, true)) {
        $seg = array_values(array_filter(explode('/', (string)($p['path'] ?? ''))));
        $path = in_array($seg[0] ?? '', ['pages', 'people', 'groups', 'p'], true) ? implode('/', array_slice($seg, 0, 3)) : ($seg[0] ?? '');
        parse_str((string)($p['query'] ?? ''), $q);
        $path .= isset($q['id']) ? '?id=' . $q['id'] : '';
        return $path === '' ? '' : "$h/$path";
    }
    return $h;
}

/** Everything that identifies the same business: website host, last 9 digits of every phone/WhatsApp, lower-case email. */
function pm_lead_keys(array $l): array
{
    $k = [];
    if (($h = pm_host_key((string)($l['website'] ?? ''))) !== '') {
        $k[] = "w:$h";
    }
    foreach (['phone', 'whatsapp'] as $f) {
        $raw = $l[$f] ?? '';
        foreach (preg_split('/[\/,;|\n]| or | and /i', is_scalar($raw) ? (string)$raw : '') as $part) {
            $n = preg_replace('/\D+/', '', $part);
            if (strlen($n) >= 9 && !preg_match('/^(\d)\1+$/', $n)) {
                $k[] = 'p:' . substr($n, -9);
            }
        }
    }
    $e = strtolower(trim((string)($l['email'] ?? '')));
    if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) {
        $k[] = "e:$e";
    }
    return array_values(array_unique($k));
}

/** Id of an existing lead of the same brand sharing any key with $cand, else null. Names alone never match. */
function pm_lead_find_dupe(array $leads, array $cand, string $brand): ?string
{
    $brand = pm_brand_norm($brand);
    $ck = pm_lead_keys($cand);
    if (!$ck) {
        return null;
    }
    foreach ($leads as $k => $o) {
        if (($o['brand'] ?? 'promanaged') === $brand && array_intersect($ck, pm_lead_keys($o))) {
            return (string)($o['id'] ?? $k);
        }
    }
    return null;
}

/**
 * Name of another lead (any brand; leads of both brands share one file) at the same company that was emailed or WhatsApped
 * within $days, else null. Same company = any shared key, or the same non-free email domain.
 */
function pm_company_contacted_with(array $all, array $lead, int $days = 7): ?string
{
    $keys = pm_lead_keys($lead);
    $dom = pm_email_domain((string)($lead['email'] ?? ''));
    $dom = in_array($dom, PM_FREE_MAIL, true) ? '' : $dom;
    $cut = time() - $days * 86400;
    $myId = (string)($lead['id'] ?? '');
    foreach ($all as $k => $o) {
        if ($myId !== '' && (string)($o['id'] ?? $k) === $myId && ($o['brand'] ?? 'promanaged') === ($lead['brand'] ?? 'promanaged')) {
            continue;
        }
        $same = ($keys && array_intersect($keys, pm_lead_keys($o))) || ($dom !== '' && pm_email_domain((string)($o['email'] ?? '')) === $dom);
        if (!$same) {
            continue;
        }
        foreach (array_merge((array)($o['sent'] ?? []), (array)($o['wa_sent'] ?? [])) as $at) {
            if (strtotime((string)$at) > $cut) {
                return (string)($o['name'] ?? 'another lead');
            }
        }
    }
    return null;
}

/** Who sent the lead our last message: the person signed in, or "System" for the scheduler. Kept beside last_out so the team sees who is on a lead. */
function pm_lead_mark_by(array &$L): void
{
    $L['last_by'] = function_exists('pm_ta_actor') ? pm_ta_actor()[1] : (string)($GLOBALS['PM_WHO'] ?? '');
}

/** Someone else wrote to this lead in the last $hours: [who, when, "an email" / "a WhatsApp"], else null. Stops two people sending the same lead a message on the same day. */
function pm_lead_other_touch(array $L, int $hours = 20): ?array
{
    $at = (string)($L['last_out'] ?? '');
    if ($at === '' || strtotime($at) < time() - $hours * 3600) {
        return null;
    }
    $by = (string)($L['last_by'] ?? '');
    $me = function_exists('pm_ta_actor') ? pm_ta_actor()[1] : (string)($GLOBALS['PM_WHO'] ?? '');
    if ($by !== '' && $by === $me) {
        return null;
    }
    $ch = 'a message';
    foreach (array_reverse((array)($L['thread'] ?? [])) as $t) {
        if (($t['dir'] ?? '') === 'out') {
            $ch = ($t['ch'] ?? '') === 'wa' ? 'a WhatsApp' : 'an email';
            break;
        }
    }
    return [$by !== '' ? $by : 'Someone', substr($at, 0, 10) === date('Y-m-d') ? 'at ' . substr($at, 11, 5) . ' today' : date('j M \a\t H:i', strtotime($at)), $ch];
}

/** A chip that says who last wrote to the lead and when ("Jayne · WhatsApp 2 h ago"), for the last 14 days; '' otherwise. The whole team sees who is on it. */
function pm_lead_touch_chip(array $L): string
{
    $at = strtotime((string)($L['last_out'] ?? '')) ?: 0;
    if (!$at || $at < time() - 14 * 86400) {
        return '';
    }
    $ch = 'message';
    foreach (array_reverse((array)($L['thread'] ?? [])) as $t) {
        if (($t['dir'] ?? '') === 'out') {
            $ch = ($t['ch'] ?? '') === 'wa' ? 'WhatsApp' : 'email';
            break;
        }
    }
    $s = time() - $at;
    $ago = $s < 3600 ? max(1, intdiv($s, 60)) . ' min ago' : ($s < 86400 ? intdiv($s, 3600) . ' h ago' : intdiv($s, 86400) . ' d ago');
    $by = trim((string)($L['last_by'] ?? '')) ?: trim((string)($L['owner'] ?? ''));
    return '<span class="pill' . ($s < 86400 ? ' info' : '') . '" title="Our last message to them: ' . pm_h(date('j M H:i', $at)) . '">' . pm_h(($by !== '' ? $by . ' · ' : '') . $ch . ' ' . $ago) . '</span>';
}

/** The refusal shown when pm_lead_other_touch() found someone. */
function pm_lead_other_touch_msg(array $L, array $t): string
{
    return $t[0] . ' sent ' . ($L['name'] ?? 'this lead') . ' ' . $t[2] . ' ' . $t[1] . '. Not sent, so they do not hear from us twice in a day.';
}

function pm_company_contacted_recently(array $leadsAllBrands, array $lead, int $days = 7): bool
{
    return pm_company_contacted_with($leadsAllBrands, $lead, $days) !== null;
}

/* ---------------- Email verification ---------------- */

const PM_MAIL_TYPOS = ['gmial.com' => 'gmail.com', 'gmail.con' => 'gmail.com', 'gmai.com' => 'gmail.com', 'gnail.com' => 'gmail.com', 'gamil.com' => 'gmail.com', 'gmal.com' => 'gmail.com',
    'gmail.co' => 'gmail.com', 'gmail.cm' => 'gmail.com', 'gmail.comm' => 'gmail.com', 'hotmial.com' => 'hotmail.com', 'hotmal.com' => 'hotmail.com', 'hotmail.con' => 'hotmail.com',
    'yaho.com' => 'yahoo.com', 'yahooo.com' => 'yahoo.com', 'yahoo.con' => 'yahoo.com', 'outlok.com' => 'outlook.com', 'outlook.con' => 'outlook.com'];
const PM_MAIL_DISPOSABLE = ['mailinator.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com', 'temp-mail.org', 'yopmail.com', 'trashmail.com', 'sharklasers.com',
    'getnada.com', 'dispostable.com', 'throwawaymail.com', 'maildrop.cc', 'fakeinbox.com', 'example.com', 'example.org', 'test.com', 'invalid.com'];

function pm_dns_up(): bool
{
    static $up = null;
    return $up ??= (bool)@checkdnsrr('google.com.', 'A');
}

/** Does the domain accept mail (MX, else A)? Cached 7 days (1 day when no); null when our own DNS looks down. */
function pm_mail_domain_ok(string $domain): ?bool
{
    $c = pm_ob_read('email_verify');
    $hit = $c['dns'][$domain] ?? null;
    if ($hit && time() - (int)$hit[1] < ($hit[0] ? 7 : 1) * 86400) {
        return (bool)$hit[0];
    }
    $ok = @checkdnsrr($domain . '.', 'MX') || @checkdnsrr($domain . '.', 'A') || @checkdnsrr($domain . '.', 'AAAA');
    if (!$ok && !pm_dns_up()) {
        return null;
    }
    pm_ob_update('email_verify', function ($d) use ($domain, $ok) {
        $d['dns'][$domain] = [$ok, time()];
        return $d;
    });
    return $ok;
}

/** Emails on the business's own site (cached 7 days). Needs P3's pm_site_check()['emails']; missing means none. */
function pm_site_emails(string $website): array
{
    $h = pm_host_key($website);
    if ($h === '' || !function_exists('pm_site_check')) {
        return [];
    }
    $c = pm_ob_read('email_verify');
    if (isset($c['site'][$h]) && time() - (int)$c['site'][$h][1] < 7 * 86400) {
        return (array)$c['site'][$h][0];
    }
    try {
        $r = pm_site_check(preg_match('#^https?://#i', $website) ? $website : 'http://' . $website);
    } catch (Throwable) {
        return [];
    }
    $em = array_values(array_unique(array_map('strtolower', array_filter((array)($r['emails'] ?? []), 'is_string'))));
    pm_ob_update('email_verify', function ($d) use ($h, $em) {
        $d['site'][$h] = [$em, time()];
        return $d;
    });
    return $em;
}

/** ['ok','src'=>'on_site|domain_match|unverified','why']. ok=false means do not send (typo, throwaway, no mail server). $fetch=false never opens the website. */
function pm_verify_email(string $email, string $website = '', bool $fetch = true): array
{
    $email = strtolower(trim($email));
    $no = fn(string $why) => ['ok' => false, 'src' => 'unverified', 'why' => $why];
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen(strstr($email, '@', true)) > 64) {
        return $no('Not a valid email address.');
    }
    $dom = pm_email_domain($email);
    if (isset(PM_MAIL_TYPOS[$dom])) {
        return $no("The domain $dom looks like a typo of " . PM_MAIL_TYPOS[$dom] . '.');
    }
    if (in_array($dom, PM_MAIL_DISPOSABLE, true)) {
        return $no("$dom is a throwaway or example domain.");
    }
    $mx = pm_mail_domain_ok($dom);
    if ($mx === false) {
        return $no("$dom has no mail server, so mail would bounce.");
    }
    $wh = pm_host_key($website);
    if ($wh !== '' && ($wh === $dom || str_ends_with($wh, ".$dom") || str_ends_with($dom, ".$wh"))) {
        return ['ok' => true, 'src' => 'domain_match', 'why' => 'The address is on the business\'s own domain.'];
    }
    if ($fetch && $wh !== '' && in_array($email, pm_site_emails($website), true)) {
        return ['ok' => true, 'src' => 'on_site', 'why' => 'The address is published on the business\'s website.'];
    }
    return ['ok' => true, 'src' => 'unverified', 'why' => $mx === null ? 'Could not check DNS from here.' : 'The domain accepts mail, but the address is not confirmed by the business\'s own site.'];
}

/* ---------------- Warm-up cap, bounce breaker, sender-domain check ---------------- */

/** Daily cap that ramps with the age of the mailbox's sending: 3 on day 0, +2 a week, never above the configured send_cap. Then nudged by the trailing bounce rate (adaptive). */
function pm_effective_send_cap(array $cfg): int
{
    return 100000; // the owner decides how many emails go out: no daily limit, no warm-up. pm_send_advice() says what the numbers suggest instead.
}

function pm_send_stats_mark(): void
{
    pm_ob_update('send_stats', function ($d) {
        $b = pm_brand();
        $d['brands'][$b]['first_send'] ??= date('Y-m-d');
        $d['first_send'] ??= date('Y-m-d');
        return $d;
    });
}

/** Owner has fixed the bad addresses: forget bounces before now. */
function pm_send_breaker_reset(): void
{
    pm_ob_update('send_stats', function ($d) {
        $d['breaker_reset'] = time();
        return $d;
    });
}

/** Among the last 20 sends (last 14 days, after any reset) > 5% bounced (needs 10+ sends): sending is blocked. */
function pm_send_breaker(?array $leads = null): array
{
    $leads ??= pm_load('leads', fn() => []);
    $from = max(time() - 14 * 86400, (int)(pm_ob_read('send_stats')['breaker_reset'] ?? 0));
    $ev = [];
    foreach ($leads as $k => $l) {
        $ts = array_values(array_filter(array_map('strtotime', array_map('strval', (array)($l['sent'] ?? [])))));
        if (!$ts) {
            continue;
        }
        $bi = -1;
        if (!empty($l['bounced_at']) && ($bt = strtotime((string)$l['bounced_at']))) {
            foreach ($ts as $i => $t) { // the bounce belongs to the last send before it
                if ($t <= $bt + 60) {
                    $bi = $i;
                }
            }
            $bi = $bi < 0 ? count($ts) - 1 : $bi;
        }
        foreach ($ts as $i => $t) {
            if ($t >= $from) {
                $ev[] = [$t, $i === $bi];
            }
        }
    }
    usort($ev, fn($a, $b) => $b[0] <=> $a[0]);
    $ev = array_slice($ev, 0, 20);
    $n = count($ev);
    $bad = count(array_filter($ev, fn($e) => $e[1]));
    if ($n >= 10 && $bad / $n > 0.05) {
        return ['blocked' => true, 'why' => "Sending is paused: $bad of the last $n emails bounced (" . round(100 * $bad / $n) . '%). Fix or remove the bad addresses; the pause lifts when bounces drop under 5% or after 14 days.'];
    }
    return ['blocked' => false, 'why' => $n < 10 ? "Watching bounces ($n sends so far)." : "$bad of the last $n emails bounced."];
}

/** SPF, DMARC and DKIM for the From domain, with plain-language advice. Cached 6 hours. */
/** The SPF include each known mail server needs, by the SMTP host name. */
const PM_SPF_INCLUDES = ['privateemail.com' => 'spf.privateemail.com', 'gmail.com' => '_spf.google.com', 'google.com' => '_spf.google.com', 'office365.com' => 'spf.protection.outlook.com',
    'outlook.com' => 'spf.protection.outlook.com', 'zoho.com' => 'zoho.com', 'webhostingireland.ie' => 'spf.webhostingireland.ie', 'mailgun.org' => 'mailgun.org', 'sendgrid.net' => 'sendgrid.net'];

/** What is wrong with one SPF record, in plain words: [] when it is fine. $host is the SMTP server we send through. */
function pm_spf_problems(string $spf, string $host = ''): array
{
    $bad = [];
    foreach (preg_split('/\s+/', trim($spf)) ?: [] as $i => $t) {
        if ($i === 0 || $t === '') {
            continue;
        }
        if (!preg_match('/^[+\-~?]?(all|include:[a-z0-9_][a-z0-9._-]*\.[a-z]{2,}|a(:[a-z0-9._-]+)?(\/\d+)?|mx(:[a-z0-9._-]+)?(\/\d+)?|ip4:[0-9.]+(\/\d+)?|ip6:[0-9a-f:]+(\/\d+)?|exists:\S+|ptr(:\S+)?|redirect=[a-z0-9._-]+|exp=\S+)$/i', $t)) {
            $bad[] = '"' . $t . '" is not a valid SPF part';
        }
    }
    if (preg_match('/[~\-?+]?all\b\s+\S/i', $spf)) {
        $bad[] = 'there is text after "all", which mail servers ignore or reject';
    }
    $host = strtolower(trim($host));
    foreach (PM_SPF_INCLUDES as $h => $inc) {
        if ($host !== '' && ($host === $h || str_ends_with($host, '.' . $h)) && stripos($spf, 'include:' . $inc) === false) {
            $bad[] = 'it does not include ' . $inc . ', the server your emails go out through (' . $host . ')';
        }
    }
    return $bad;
}

/** The SPF record to put in place: the parts that are valid, plus the sending server's include, ending in ~all. */
function pm_spf_suggest(array $records, string $host = ''): string
{
    $keep = [];
    foreach ($records as $spf) {
        foreach (preg_split('/\s+/', trim($spf)) ?: [] as $i => $t) {
            if ($i > 0 && !preg_match('/^[+\-~?]?all$/i', $t) && !pm_spf_problems('v=spf1 ' . $t)) {
                $keep[strtolower($t)] = $t;
            }
        }
    }
    $host = strtolower(trim($host));
    foreach (PM_SPF_INCLUDES as $h => $inc) {
        if ($host !== '' && ($host === $h || str_ends_with($host, '.' . $h))) {
            $keep['include:' . $inc] = 'include:' . $inc;
        }
    }
    return trim('v=spf1 ' . implode(' ', $keep) . ' ~all');
}

function pm_email_auth_check(string $domain, bool $fresh = false, string $host = ''): array
{
    $domain = strtolower(trim($domain));
    $host = $host !== '' ? $host : (string)(pm_settings()['smtp']['host'] ?? '');
    $out = ['domain' => $domain, 'spf' => ['status' => 'missing', 'detail' => ''], 'dmarc' => ['status' => 'missing', 'detail' => ''], 'dkim' => ['status' => 'missing', 'detail' => ''], 'advice' => [], 'checked' => false];
    if ($domain === '' || !str_contains($domain, '.')) {
        $out['advice'][] = 'Set a From address on your own domain (Operations > Email).';
        return $out;
    }
    if (in_array($domain, PM_FREE_MAIL, true)) {
        $out['advice'][] = "$domain is a free mailbox: you cannot set SPF/DKIM there. Send from an address on your own domain.";
        return $out;
    }
    $c = pm_ob_read('email_verify');
    if (!$fresh && isset($c['auth'][$domain]) && time() - (int)$c['auth'][$domain]['at'] < 6 * 3600) {
        return $c['auth'][$domain]['r'];
    }
    if (!pm_dns_up()) {
        $out['advice'][] = 'Could not look up DNS from this computer just now. Try again later.';
        return $out;
    }
    $out['checked'] = true;
    $txt = function (string $name, int $type = DNS_TXT) {
        $r = @dns_get_record($name, $type);
        $o = [];
        foreach (is_array($r) ? $r : [] as $x) {
            $o[] = (string)($x['txt'] ?? $x['target'] ?? (isset($x['entries']) ? implode('', $x['entries']) : ''));
        }
        return $o;
    };
    $spf = array_values(array_filter($txt($domain), fn($t) => stripos($t, 'v=spf1') === 0));
    $fix = pm_spf_suggest($spf, $host);
    if (count($spf) > 1) {
        $out['spf'] = ['status' => 'weak', 'detail' => 'More than one SPF record'];
        $out['advice'][] = 'Your domain has ' . count($spf) . ' SPF records, which makes SPF fail everywhere (Gmail blocks the mail). Delete them all and add this one TXT record (host @): ' . $fix;
    } elseif ($spf) {
        $probs = pm_spf_problems($spf[0], $host);
        $weak = $probs || preg_match('/\+all|\?all/i', $spf[0]) || !preg_match('/[~-]all/i', $spf[0]);
        $out['spf'] = ['status' => $weak ? 'weak' : 'ok', 'detail' => $spf[0]];
        if ($probs) {
            $out['advice'][] = 'Your SPF record is broken: ' . implode('; ', $probs) . '. Gmail treats your mail as unauthenticated. Replace it with this TXT record (host @): ' . $fix;
        } elseif ($weak) {
            $out['advice'][] = 'Your SPF record should end in ~all or -all so forged mail is rejected.';
        }
    } else {
        $out['advice'][] = 'No SPF record: Gmail blocks unauthenticated mail. Add this TXT record (host @): ' . $fix;
    }
    $dm = array_values(array_filter($txt('_dmarc.' . $domain), fn($t) => stripos($t, 'v=DMARC1') === 0));
    if ($dm) {
        $none = preg_match('/p\s*=\s*none/i', $dm[0]);
        $out['dmarc'] = ['status' => $none ? 'weak' : 'ok', 'detail' => $dm[0]];
        $none && $out['advice'][] = 'DMARC is in monitor-only mode (p=none). That is fine to start; move to quarantine once SPF and DKIM pass.';
    } else {
        $out['advice'][] = 'No DMARC record. Add one (start with v=DMARC1; p=none; rua=mailto:you@yourdomain) so Gmail and Yahoo accept your mail reliably.';
    }
    foreach (['default', 'privateemail', 'google', 'selector1', 'selector2', 'k1', 'dkim', 'mail', 's1', 's2'] as $sel) {
        $r = array_merge($txt("$sel._domainkey.$domain"), $txt("$sel._domainkey.$domain", DNS_CNAME));
        if (array_filter($r, fn($t) => $t !== '')) {
            $out['dkim'] = ['status' => 'ok', 'detail' => "selector $sel"];
            break;
        }
    }
    if ($out['dkim']['status'] === 'missing') {
        $out['advice'][] = str_contains(strtolower($host), 'privateemail.com')
            ? 'No DKIM key: in Namecheap open Private Email, switch DKIM on for this domain and add the TXT record it gives you (host privateemail._domainkey, exactly as Private Email shows it) in Advanced DNS.'
            : 'No DKIM key found under the common selector names. If your host uses another selector this may be a false alarm; otherwise ask your email host to switch DKIM signing on.';
    }
    pm_ob_update('email_verify', function ($d) use ($domain, $out) {
        $d['auth'][$domain] = ['at' => time(), 'r' => $out];
        return $d;
    });
    return $out;
}

/* ---------------- Approve and send ---------------- */

function pm_ob_res(bool $ok, string $msg, string $kind): array
{
    return ['ok' => $ok, 'msg' => $msg, 'kind' => $kind]; // kind: ok | cap | breaker | lead (this lead cannot be sent) | smtp
}

/** Send one lead's first email (or follow-up) after every safety check. $mailer(settings, message) mimics pm_mail; null = pm_mail. */
function pm_send_first(array &$leads, string $id, string $which, ?callable $mailer = null): array
{
    if (!isset($leads[$id])) {
        return pm_ob_res(false, 'That lead was not found.', 'lead');
    }
    $prev = pm_brand();
    pm_brand_set((string)($leads[$id]['brand'] ?? 'promanaged')); // act as the brand this lead was approached by
    try {
        $key = in_array($which, ['followup', 'followup_draft'], true) ? 'followup_draft' : (in_array($which, ['winback', 'winback_draft'], true) ? 'winback_draft' : 'drafts');
        if ($key === 'followup_draft' && ($leads[$id]['status'] ?? '') === 'contacted' && function_exists('pm_followup_for_send')) {
            $leads[$id]['followup_draft'] = pm_followup_for_send($leads[$id]); // the draft, else the one the Follow-up head prepared for this number, else the default for it; "I wrote to you ..." set from the real date
        }
        return pm_send_first_run($leads, $id, $key, $mailer);
    } finally {
        pm_brand_set($prev);
    }
}

/**
 * The email exactly as it goes out, without the address: subject, body with the share kit (a first email only) and the signature, the headers, the link card and the
 * attachments. The real send and the test send both use it, so a test shows what the lead will get.
 */
function pm_outreach_message(array $lead, string $which, array $settings): array
{
    $d = (array)($lead[$which] ?? []);
    $fromAddr = ($settings['smtp']['from_email'] ?? '') ?: ($settings['email'] ?? '');
    $kit = $which === 'drafts' && function_exists('pm_share_email_block'); // a first email also carries the share kit: the PDF and the direct links (follow-ups do not repeat it)
    $kitBlock = $kit ? pm_share_email_block((string)($d['email_body'] ?? '')) : '';
    return ['subject' => pm_no_usd(pm_subject_tidy((string)($d['email_subject'] ?? ''), $lead), $lead), 'body' => pm_no_usd((string)($d['email_body'] ?? ''), $lead) . $kitBlock . pm_outreach_footer($settings),
        'headers' => ['List-Unsubscribe' => '<mailto:' . $fromAddr . '?subject=STOP>', 'Auto-Submitted' => 'no'], 'link' => function_exists('pm_link_card') ? pm_link_card() : null,
        'attachments' => $kit ? pm_share_attachments() : []];
}

/**
 * Sends the lead's email to $to as a test: the same subject (marked [Test]), body, signature, links and attachments. Nothing is recorded on the lead and nothing counts
 * against the daily limit. Returns [ok, message]; the message also says what would stop the real send (the wording rules).
 */
function pm_send_test(array $lead, string $which, string $to, ?callable $mailer = null): array
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return [false, 'Type the address the test should go to.'];
    }
    $prev = pm_brand();
    pm_brand_set((string)($lead['brand'] ?? 'promanaged'));
    try {
        $settings = pm_settings();
        $d = (array)($lead[$which] ?? []);
        if (trim((string)($d['email_body'] ?? '')) === '') {
            return [false, 'There is no email written yet to test.'];
        }
        if ($mailer === null) {
            if (!function_exists('pm_mail') && is_file(__DIR__ . '/mail.php')) {
                require_once __DIR__ . '/mail.php';
            }
            $mailer = 'pm_mail';
        }
        $m = pm_outreach_message($lead, $which, $settings);
        $m['subject'] = '[Test] ' . $m['subject'];
        unset($m['headers']['List-Unsubscribe']);
        [$ok, $why] = array_pad((array)$mailer($settings, ['to' => $to, 'kind' => 'test', 'lead' => (string)($lead['id'] ?? '')] + $m), 2, '');
        if (!$ok) {
            return [false, 'The test did not go: ' . (function_exists('pm_mail_fail') ? pm_mail_fail($settings, (string)$why) : (string)$why)];
        }
        $problems = pm_outreach_lint((string)($d['email_subject'] ?? ''), (string)$d['email_body'], $which === 'drafts');
        return [true, 'Test sent to ' . $to . ': open it to see exactly what ' . ($lead['name'] ?? 'the lead') . ' will get.' . ($problems ? ' Before the real send, fix: ' . implode(' ', $problems) : '')];
    } finally {
        pm_brand_set($prev);
    }
}

function pm_send_first_run(array &$leads, string $id, string $which, ?callable $mailer): array
{
    $lead = $leads[$id];
    $settings = pm_settings();
    $cfg = pm_agents_config();
    $d = (array)($lead[$which] ?? []);
    $d['email_subject'] = pm_subject_tidy((string)($d['email_subject'] ?? ''), $lead); // a capital letter first and names in capitals, whatever the draft says
    $no = fn(string $m, string $kind = 'lead') => pm_ob_res(false, $m, $kind);
    if (($lead['status'] ?? '') === 'optout') {
        return $no(($lead['name'] ?? 'This business') . ' asked not to be contacted.');
    }
    if ($which === 'drafts' && !empty($lead['sent'])) {
        return $no(($lead['name'] ?? 'This business') . ' already had its first email on ' . (string)end($lead['sent']) . ': it is not sent twice. Use a follow-up instead.');
    }
    if ($which === 'drafts' && !in_array($lead['status'] ?? '', ['new', 'qualified', 'drafted'], true)) {
        return $no(($lead['name'] ?? 'This business') . ' is past the cold first email (they wrote back, have a proposal, or the lead is closed): answer them personally instead.');
    }
    if ($which !== 'drafts' && empty($lead['sent'])) {
        return $no('No first email has gone to this address yet, so a follow-up would refer to an email they never had. Send the first email instead.');
    }
    if ($which === 'drafts' && pm_lead_is_client($lead)) {
        return $no(($lead['name'] ?? 'This business') . ' is already a client: message them personally, not with a cold email.');
    }
    $advice = []; // never a limit: said with the result, the owner decides
    if (($b = pm_send_breaker())['blocked']) {
        $advice[] = $b['why'];
    }
    if (($why = pm_send_auth_block()) !== '') {
        $advice[] = $why;
    }
    $email = trim((string)($lead['email'] ?? ''));
    if (empty($d['email_body']) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return $no('This lead needs a valid email address and a draft first.');
    }
    if (!empty($lead['email_bad']) && ($lead['email_bad'] === true || strcasecmp((string)$lead['email_bad'], $email) === 0)) {
        return $no('That address bounced before. Find a different email address first.');
    }
    if (pm_suppressed($leads, $email, $id)) {
        return $no('That address or company asked not to be contacted.');
    }
    if ($which === 'drafts' && !empty($lead['sent'])) {
        return $no('You have already sent this business a first email. Use a follow-up instead.');
    }
    if ($which !== 'drafts' && ($t = pm_lead_other_touch(pm_load('leads', fn() => [])[$id] ?? $lead)) && $t[0] !== 'Someone') { // a named teammate already wrote to them today: said, not stopped
        $advice[] = $t[0] . ' also wrote to ' . ($lead['name'] ?? 'them') . ' ' . $t[2] . ' ' . $t[1] . '.';
    }
    if (!($v = pm_verify_email($email, (string)($lead['website'] ?? ''), false))['ok']) {
        return $no('Not sent: ' . $v['why']);
    }
    if (($who = pm_company_contacted_with($leads, $lead, 7)) !== null) {
        $advice[] = "This company was also contacted this week ($who).";
    }
    if ($problems = pm_outreach_lint((string)($d['email_subject'] ?? ''), (string)$d['email_body'], $which === 'drafts')) {
        return $no('Not sent. ' . implode(' ', $problems) . ' Edit the draft and try again.');
    }
    $disk = pm_load('leads', fn() => [])[$id] ?? null; // what another process (the drip, the inbox, a second screen) did meanwhile decides
    if (is_array($disk) && (($disk['status'] ?? '') === 'optout' || ($which === 'drafts' && !empty($disk['sent'])) || ($which !== 'drafts' && count((array)($disk['sent'] ?? [])) > count((array)($lead['sent'] ?? []))))) {
        return $no(($disk['status'] ?? '') === 'optout' ? ($lead['name'] ?? 'This business') . ' asked not to be contacted.' : 'This email was sent a moment ago from elsewhere: not sent twice.');
    }
    if ($mailer === null) {
        if (!function_exists('pm_mail') && is_file(__DIR__ . '/mail.php')) {
            require_once __DIR__ . '/mail.php';
        }
        $mailer = 'pm_mail';
    }
    if ($which === 'drafts' && $mailer === 'pm_mail' && function_exists('pm_ml_sent_to')) { // the other copy of the app (or a person) may have written already: the Sent folder knows
        $seen = pm_ml_sent_to((string)($lead['brand'] ?? pm_brand()), $email, 365);
        if ($seen['found']) {
            $L = &$leads[$id];
            $L['sent'][] = $seen['at'] ?: date('Y-m-d H:i');
            $L['thread'][] = ['dir' => 'out', 'at' => $seen['at'] ?: date('Y-m-d H:i'), 'text' => '(Found in the Sent folder) ' . $seen['subject']];
            $L['last_contacted'] = $L['last_out'] = $seen['at'] ?: date('Y-m-d H:i');
            $L['status'] = 'contacted';
            unset($L['approved_at'], $L['send_after']);
            pm_lead_note($L, 'Not sent: ' . $email . ' was already emailed on ' . ($seen['at'] ?: 'an earlier date') . ' ("' . $seen['subject'] . '"), found in the Sent folder');
            unset($L);
            pm_leads_save($leads);
            return $no(($lead['name'] ?? 'This business') . ' was already emailed from this mailbox on ' . ($seen['at'] ?: 'an earlier date') . ' ("' . $seen['subject'] . '"): it is in the Sent folder, so it was not sent again. The lead is now marked contacted.', 'lead');
        }
    }
    if ($which !== 'drafts' && $mailer === 'pm_mail' && function_exists('pm_ml_sent_to')) { // a follow-up or win-back: if the other copy (or a person) wrote to them after our last known email, this one waits
        $seen = pm_ml_sent_to((string)($lead['brand'] ?? pm_brand()), $email, 60);
        $lastOut = max(array_merge([(string)($lead['last_out'] ?? ''), (string)($lead['last_contacted'] ?? '')], array_map('strval', (array)($lead['sent'] ?? []))));
        if ($seen['found'] && $seen['at'] !== '' && strtotime($seen['at']) > strtotime($lastOut ?: '2000-01-01') + 180) {
            $L = &$leads[$id];
            if (!preg_match('/^\s*(re|aw|sv)\s*:/i', $seen['subject'])) { // a follow-up that went from elsewhere: counted, so the next one is timed from it
                $L['sent'][] = $seen['at'];
                $L['followups'] = max((int)($L['followups'] ?? 0), count($L['sent']) - 1);
                $L['last_contacted'] = $seen['at'];
            }
            $L['thread'][] = ['dir' => 'out', 'at' => $seen['at'], 'text' => '(Found in the Sent folder) ' . $seen['subject']];
            $L['last_out'] = $seen['at'];
            unset($L['approved_at'], $L['send_after'], $L['followup_approved'], $L['followup_draft']);
            pm_lead_note($L, 'Not sent: ' . $email . ' was emailed on ' . $seen['at'] . ' ("' . $seen['subject'] . '") from elsewhere, found in the Sent folder');
            unset($L);
            pm_leads_save($leads);
            return $no(($lead['name'] ?? 'This business') . ' was emailed on ' . $seen['at'] . ' ("' . $seen['subject'] . '") from the other copy of the app or by hand: it is in the Sent folder, so this one was not sent. Sync brings everything up to date.', 'lead');
        }
    }
    $kitBlock = $which === 'drafts' && function_exists('pm_share_email_block') ? pm_share_email_block((string)$d['email_body']) : ''; // for the conversation record
    $res = $mailer($settings, ['to' => $email, 'lead' => $id, 'kind' => ['drafts' => 'first', 'followup_draft' => 'followup', 'winback_draft' => 'winback'][$which] ?? 'email',
        'dedupe' => ['drafts' => 'first:' . $id, 'followup_draft' => 'followup:' . $id . ':' . ((int)($lead['followups'] ?? 0) + 1), 'winback_draft' => 'winback:' . $id][$which] ?? '']
        + pm_outreach_message($lead, $which, $settings));
    [$ok, $why, $mid] = array_pad((array)$res, 3, '');
    if (!$ok && preg_match('/^This email was already sent to .+ on (\d{4}-\d\d-\d\d \d\d:\d\d)/', (string)$why, $was)) { // the ledger knows it went (the lead record was lost or is older): mend the lead
        if ($which === 'drafts' && empty($leads[$id]['sent'])) {
            $leads[$id]['sent'][] = $was[1];
            $leads[$id]['last_contacted'] = $leads[$id]['last_out'] = $was[1];
            $leads[$id]['status'] = 'contacted';
            unset($leads[$id]['approved_at'], $leads[$id]['send_after']);
            pm_lead_note($leads[$id], 'Marked contacted: the email log shows the first email went on ' . $was[1]);
            pm_leads_save($leads);
        }
        return $no((string)$why . ' The lead is marked contacted.', 'lead');
    }
    if (!$ok && preg_match('/^(This email is being sent right now|An earlier try at)/', (string)$why)) {
        return $no((string)$why, 'lead');
    }
    if (!$ok) {
        return $no('Could not send: ' . (function_exists('pm_mail_fail') ? pm_mail_fail($settings, (string)$why) : $why), 'smtp');
    }
    $L = &$leads[$id];
    if (empty($L['owner']) && ($GLOBALS['PM_WHO'] ?? '') !== '') {
        $L['owner'] = $GLOBALS['PM_WHO']; // whoever sends it owns the follow-up
    }
    $now = date('Y-m-d H:i');
    $play = $which === 'drafts' ? 'value_first' : (function_exists('pm_soften') ? pm_soften($L, max(1, (int)($cfg['max_followups'] ?? 3)))['play'] : ''); // the move this message made (lib/soften.php), so the next one tries another
    $L['sent'][] = $now;
    $L['thread'][] = ['dir' => 'out', 'at' => $now, 'text' => $d['email_body'] . $kitBlock] + ($mid ? ['mid' => $mid] : []);
    if ($mid) {
        $L['msg_ids'] = array_slice(array_merge((array)($L['msg_ids'] ?? []), [(string)$mid]), -20);
    }
    $L['last_contacted'] = $L['last_out'] = $now;
    pm_lead_mark_by($L);
    $L['status'] = 'contacted';
    unset($L['approved_at'], $L['send_fail_at'], $L['send_after']);
    $play !== '' && function_exists('pm_soften_used') && pm_soften_used($L, $play);
    if ($which === 'followup_draft') {
        if (function_exists('pm_followup_log_sent')) { // C2-A03: remember the subject arm so the follow-up experiment can score it
            pm_followup_log_sent($L, $d, $now);
        }
        $L['followups'] = (int)($L['followups'] ?? 0) + 1;
        unset($L['followup_draft'], $L['followup_approved'], $L['followup_ready']);
    }
    if ($which === 'winback_draft') { // C2-A01: one fresh try after a no; no automatic follow-ups after it
        $L['winback_sent_at'] = $now;
        $L['followups'] = (int)$cfg['max_followups'];
        unset($L['winback_draft'], $L['snooze_until']);
    }
    if ($which !== 'winback_draft' && function_exists('pm_followup_fill_gaps')) { // no slip-ups: the next follow-up is ready the moment this one goes (the Follow-up head rewrites it with the AI in the morning)
        $one = [$id => $L];
        pm_followup_fill_gaps($one, (string)($L['brand'] ?? pm_brand()));
        $L = $one[$id];
    }
    pm_lead_note($L, ($which === 'drafts' ? 'First email' : ($which === 'winback_draft' ? 'Win-back email' : 'Follow-up')) . ' sent to ' . $email);
    unset($L);
    try {
        pm_send_stats_mark();
        pm_leads_save($leads);
    } catch (Throwable $e) { // the email is gone: say so loudly, so nobody sends it twice because the page still shows a draft
        @file_put_contents(sys_get_temp_dir() . '/pm_sent_unrecorded.log', date('c') . ' ' . ($lead['name'] ?? '') . ' <' . $email . '> ' . $e->getMessage() . "
", FILE_APPEND);
        return pm_ob_res(false, 'The email to ' . ($lead['name'] ?? 'the lead') . ' WAS sent, but the app could not save that (' . mb_substr($e->getMessage(), 0, 120) . '). Do NOT send it again. Check that the data folder is writable (Operations > Health), then mark the lead contacted by hand.', 'smtp');
    }
    return pm_ob_res(true, 'Sent to ' . ($lead['name'] ?? 'the lead') . '.' . ($advice ? ' Note: ' . implode(' ', array_unique($advice)) : ''), 'ok');
}

/** Owner approves drafts for the slow drip: only drafted/qualified leads with a valid, verified address and a clean draft. Returns how many were approved. */
function pm_approve_for_send(array &$leads, array $ids): int
{
    $n = 0;
    foreach (array_unique($ids) as $id) {
        $l = $leads[$id] ?? null;
        if ($l && ($l['status'] ?? '') === 'contacted' && !empty($l['followup_draft']['email_body']) && empty($l['approved_at']) && filter_var($l['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            $leads[$id]['approved_at'] = date('Y-m-d H:i:s'); // a follow-up: the drip sends it in the sending hours
            $leads[$id]['followup_approved'] = true;
            pm_lead_note($leads[$id], 'Follow-up approved for sending (goes out in the sending hours)');
            $n++;
            continue;
        }
        $d = (array)($l['drafts'] ?? []);
        if (!$l || !in_array($l['status'] ?? '', ['drafted', 'qualified'], true) || !empty($l['approved_at']) || !empty($l['sent']) || empty($d['email_body']) || pm_lead_is_client($l)) {
            continue;
        }
        $email = trim((string)($l['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || pm_suppressed($leads, $email, (string)$id)
            || (!empty($l['email_bad']) && ($l['email_bad'] === true || strcasecmp((string)$l['email_bad'], $email) === 0))
            || !pm_verify_email($email, (string)($l['website'] ?? ''), false)['ok']
            || pm_outreach_lint((string)($d['email_subject'] ?? ''), (string)$d['email_body'], true)) {
            continue;
        }
        $leads[$id]['approved_at'] = date('Y-m-d H:i:s');
        pm_lead_note($leads[$id], 'Approved for sending (goes out slowly, in the sending hours of the business)');
        $n++;
    }
    if ($n) {
        pm_leads_save($leads);
    }
    return $n;
}

/** Take leads back out of the send queue. Returns how many. */
function pm_unapprove(array &$leads, array $ids): int
{
    $n = 0;
    foreach ($ids as $id) {
        if (!empty($leads[$id]['approved_at'])) {
            unset($leads[$id]['approved_at'], $leads[$id]['send_after']);
            pm_lead_note($leads[$id], 'Taken out of the send queue');
            $n++;
        }
    }
    $n && pm_leads_save($leads);
    return $n;
}

/** Approved leads, best score first (optionally one brand). */
function pm_send_queue(array $leads, ?string $brand = null): array
{
    $q = array_filter($leads, fn($l) => !empty($l['approved_at']) && (!empty($l['sent']) ? !in_array($l['status'] ?? '', ['optout', 'won', 'lost'], true) : in_array($l['status'] ?? '', ['new', 'qualified', 'drafted'], true))
        && ($brand === null || ($l['brand'] ?? 'promanaged') === $brand));
    uasort($q, fn($a, $b) => [(int)($b['score'] ?? 0), (string)($a['approved_at'])] <=> [(int)($a['score'] ?? 0), (string)($b['approved_at'])]);
    return $q;
}

/** When an approved email is expected to go, in words ('sends ~14:30', 'scheduled ~Wed 09:00'). $pos = place in the queue (0 = next); $left = sends left under today's cap. */
function pm_approved_eta(array $lead, int $pos = 0, ?int $left = null): string
{
    return pm_ss_eta($lead, $pos, $left);
}

/* ---------------- Public web forms: token, rate limit, SSRF guard, web leads ---------------- */

function pm_form_secret(): string
{
    $f = PM_DATA . '/enquire_secret.txt';
    if (!is_file($f) || strlen(trim((string)@file_get_contents($f))) < 32) {
        if (!is_dir(PM_DATA)) {
            mkdir(PM_DATA, 0775, true);
        }
        if (($h = @fopen($f, 'x')) !== false) { // only ever created, never overwritten
            fwrite($h, bin2hex(random_bytes(32)));
            fclose($h);
        }
    }
    return trim((string)@file_get_contents($f));
}

function pm_form_token(string $ctx, ?int $ts = null): string
{
    $ts ??= time();
    return $ts . '.' . hash_hmac('sha256', "$ts|$ctx", pm_form_secret());
}

/** Valid when signed for this context, at least $min seconds old (bots post instantly) and under $max seconds old. */
function pm_form_token_ok(string $token, string $ctx, int $min = 3, int $max = 7200): bool
{
    if (!preg_match('/^(\d{9,11})\.([a-f0-9]{64})$/', $token, $m)) {
        return false;
    }
    $age = time() - (int)$m[1];
    return $age >= $min && $age <= $max && hash_equals(hash_hmac('sha256', "{$m[1]}|$ctx", pm_form_secret()), $m[2]);
}

/** Visitor IP for rate limits. REMOTE_ADDR, since a forwarded header can be forged unless TRUST_CF_IP=1 is set in .env (site behind Cloudflare). */
function pm_visitor_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ((pm_env()['TRUST_CF_IP'] ?? '') === '1' && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '', FILTER_VALIDATE_IP)) {
        $ip = (string)$_SERVER['HTTP_CF_CONNECTING_IP'];
    }
    return $ip;
}

/** Sliding-window limit: true and records a hit when under $max in the last $window seconds. Files under data/ratelimit/ are created by this code only. */
function pm_rate_hit(string $bucket, string $key, int $max, int $window = 3600): bool
{
    $dir = PM_DATA . '/ratelimit';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $h = @fopen($dir . '/' . preg_replace('/[^a-z]/', '', $bucket) . '_' . substr(hash('sha256', $key), 0, 24) . '.json', 'c+');
    if (!$h) {
        return false; // cannot count: refuse rather than allow unlimited
    }
    flock($h, LOCK_EX);
    $now = time();
    $hits = array_values(array_filter((array)json_decode((string)stream_get_contents($h), true), fn($t) => is_int($t) && $t > $now - $window));
    $ok = count($hits) < $max;
    if ($ok) {
        $hits[] = $now;
    }
    ftruncate($h, 0);
    rewind($h);
    fwrite($h, json_encode($hits));
    flock($h, LOCK_UN);
    fclose($h);
    return $ok;
}

/** Resolve a host to its public IPs; [] when it does not resolve or any address is private/reserved. */
function pm_public_ips(string $host): array
{
    $host = trim($host, '[]');
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips = [$host];
    } else {
        $ips = (array)(@gethostbynamel($host) ?: []);
        foreach ((array)(@dns_get_record($host, DNS_AAAA) ?: []) as $r) {
            $ips[] = (string)($r['ipv6'] ?? '');
        }
        $ips = array_values(array_filter($ips));
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) // also covers ::1, fc00::/7, fe80::/10, ::ffff:x
            || (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && (ip2long($ip) >> 22) === (ip2long("100.64.0.0") >> 22))) { // carrier-grade NAT
            return [];
        }
        $h = bin2hex((string)@inet_pton($ip));
        if (strlen($h) === 32) { // IPv6: refuse mapped IPv4, loopback/unspecified (::/8), unique-local, link-local, 6to4 and NAT64
            $o = hexdec(substr($h, 0, 2));
            if (str_starts_with($h, '00000000000000000000ffff') || $o === 0 || ($o & 0xfe) === 0xfc || ($o === 0xfe && (hexdec(substr($h, 2, 2)) & 0xc0) === 0x80)
                || str_starts_with($h, '2002') || str_starts_with($h, '0064ff9b')) {
                return [];
            }
        }
    }
    return $ips;
}

/** SSRF guard. ['ok'=>true,'url'=>clean url] or ['ok'=>false,'why'=>...]. http/https only, no credentials, ports 80/443, public IPs only. */
function pm_url_safe(string $url): array
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 300 || preg_match('/[\x00-\x20\x7f]/', $url)) {
        return ['ok' => false, 'why' => 'Please enter a website address such as www.example.com.'];
    }
    if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
        $url = 'http://' . $url;
    }
    $p = parse_url($url);
    if (!$p || !in_array(strtolower((string)($p['scheme'] ?? '')), ['http', 'https'], true) || empty($p['host'])) {
        return ['ok' => false, 'why' => 'Only http and https website addresses can be checked.'];
    }
    if (isset($p['user']) || isset($p['pass'])) {
        return ['ok' => false, 'why' => 'Addresses with a username or password cannot be checked.'];
    }
    if (isset($p['port']) && !in_array((int)$p['port'], [80, 443], true)) {
        return ['ok' => false, 'why' => 'Only normal website addresses (ports 80 and 443) can be checked.'];
    }
    $host = strtolower(rtrim($p['host'], '.'));
    if ($host === 'localhost' || (!str_contains($host, '.') && !str_contains($host, ':'))) {
        return ['ok' => false, 'why' => 'That address is not a public website.'];
    }
    if (!pm_public_ips($host)) {
        return ['ok' => false, 'why' => 'We could not find a public website at that address.'];
    }
    return ['ok' => true, 'url' => $url];
}

/** Follow redirects by hand (max 5), re-checking every hop with pm_url_safe and pinning the checked IP; returns the final safe URL or a refusal. */
function pm_url_safe_final(string $url): array
{
    for ($i = 0; $i < 6; $i++) {
        $r = pm_url_safe($url);
        if (!$r['ok']) {
            return $r;
        }
        $url = $r['url'];
        $p = parse_url($url);
        $port = (int)($p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80));
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_HEADER => true,
            CURLOPT_RESOLVE => [strtolower($p['host']) . ":$port:" . (pm_public_ips($p['host'])[0] ?? '0.0.0.0')]]);
        $h = pm_curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!is_string($h) || $code < 300 || $code >= 400 || !preg_match('/^location:\s*(\S+)/im', $h, $m)) {
            return ['ok' => true, 'url' => $url];
        }
        $loc = trim($m[1]);
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $loc)) { // relative redirect
            $loc = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . ($loc[0] === '/' ? '' : '/') . $loc;
        }
        $url = $loc;
    }
    return ['ok' => false, 'why' => 'That website redirects too many times to check.'];
}

function pm_web_clean(mixed $v, int $max): string
{
    return mb_substr(trim(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', (string)$v)), 0, $max);
}

/**
 * A lead created by a public web form (enquiry, free site check, Travel Malawi host sign-up). Merges into an existing lead
 * of the same brand when any key matches, else adds one. Returns ['id','merged','lead'].
 * $d: brand, kind (enquiry|check|host), name, business, phone, email, website, message, src, type, city, evidence[].
 * Optional: src_tag (where it came from; src is read as the legacy name), ref (4-character post code), referred_by (lead id), channel (web|whatsapp|facebook|...),
 * audience (host|traveller|unknown), source ('web' by default), status ('replied' by default), label, note, first_touch_at.
 * A traveller is not a business: type "traveller", score 40, no proposal. A Travel Malawi enquiry of unknown kind scores 70, no proposal.
 */
function pm_web_lead(array $d): array
{
    $brand = pm_brand_norm($d['brand'] ?? '');
    $now = date('Y-m-d H:i');
    $leads = pm_leads();
    $biz = pm_web_clean(($d['business'] ?? '') ?: ($d['name'] ?? '') ?: 'Website enquiry', 100);
    $cand = ['name' => $biz, 'website' => (string)($d['website'] ?? ''), 'phone' => (string)($d['phone'] ?? ''), 'whatsapp' => (string)($d['phone'] ?? ''), 'email' => (string)($d['email'] ?? '')];
    $id = pm_lead_find_dupe($leads, $cand, $brand);
    $merged = $id !== null;
    $label = pm_web_clean($d['label'] ?? '', 100) ?: (['enquiry' => 'Asked via website form', 'check' => 'Asked via website form (free website check)', 'host' => 'Host sign-up via website form'][$d['kind'] ?? 'enquiry'] ?? 'Asked via website form');
    $aud = in_array($d['audience'] ?? '', ['host', 'traveller', 'unknown'], true) ? $d['audience'] : ($brand === 'travel' ? (($d['kind'] ?? '') === 'host' ? 'host' : 'unknown') : '');
    $trav = $aud === 'traveller';
    $soft = $trav || $aud === 'unknown'; // not a business to pitch: no proposal, lower score
    $srcTag = pm_web_clean(($d['src_tag'] ?? '') ?: ($d['src'] ?? ''), 40);
    $status = in_array($d['status'] ?? '', ['qualified', 'replied', 'proposal'], true) ? $d['status'] : 'replied';
    $attr = ['source_post' => '', 'source_ref' => pm_web_clean($d['ref'] ?? '', 8), 'source_pillar' => '', 'source_format' => ''];
    if (function_exists('pm_lead_attrib')) {
        $attr = pm_lead_attrib(['brand' => $brand, 'source_ref' => $attr['source_ref']], ($d['message'] ?? '') . ' ' . ($d['business'] ?? '')) + $attr;
    }
    $ev = array_values(array_unique(array_merge([$label], array_map('strval', array_slice((array)($d['evidence'] ?? []), 0, 8)))));
    $msg = pm_web_clean($d['message'] ?? '', 1500);
    $thread = ['dir' => 'in', 'at' => $now, 'text' => ($msg !== '' ? $msg : $label . (!empty($d['name']) ? ' by ' . $d['name'] : ''))];
    if (!$merged) {
        $id = pm_lead_id($biz, (string)($d['city'] ?? ''), $brand);
        if (isset($leads[$id])) { // same normalised name, different contact details: a different business
            $id = substr(md5($id . '|' . $now . '|' . random_int(1, PHP_INT_MAX)), 0, 12);
        }
        $leads[$id] = ['id' => $id, 'brand' => $brand, 'name' => $biz, 'type' => pm_web_clean($d['type'] ?? '', 60) ?: 'business', 'city' => pm_web_clean($d['city'] ?? '', 60), 'address' => '',
            'website' => pm_web_clean($d['website'] ?? '', 200), 'phone' => pm_web_clean($d['phone'] ?? '', 60), 'email' => pm_web_clean($d['email'] ?? '', 120), 'whatsapp' => pm_web_clean($d['phone'] ?? '', 60),
            'contact' => pm_web_clean($d['name'] ?? '', 80), 'contact_title' => '', 'evidence' => $ev, 'need_signals' => [], 'score' => $trav ? 40 : ($soft ? 70 : 85), 'status' => $status, 'notes' => [], 'drafts' => [],
            'sent' => [], 'followups' => 0, 'source' => pm_web_clean($d['source'] ?? '', 20) ?: 'web', 'src' => pm_web_clean($d['src'] ?? '', 40) ?: $srcTag, 'src_tag' => $srcTag, 'want_proposal' => !$soft, 'reason' => $label, 'thread' => [$thread],
            'channel' => pm_web_clean($d['channel'] ?? '', 20) ?: 'web', 'audience' => $aud, 'first_touch_at' => pm_web_clean($d['first_touch_at'] ?? '', 40) ?: date('c'), 'first_reply_at' => '',
            'referred_by' => preg_match('/^[a-f0-9]{12}$/', (string)($d['referred_by'] ?? '')) ? $d['referred_by'] : '',
            'last_reply' => $now, 'created' => $now, 'updated' => $now] + $attr;
        pm_lead_note($leads[$id], $label . ($msg !== '' ? ': ' . mb_substr($msg, 0, 200) : '') . (($d['note'] ?? '') !== '' ? ' ' . pm_web_clean($d['note'], 300) : ''));
    } else {
        $L = &$leads[$id];
        foreach (['phone' => 60, 'email' => 120, 'website' => 200, 'contact' => 80] as $f => $max) {
            if (trim((string)($L[$f] ?? '')) === '' && ($d[$f === 'contact' ? 'name' : $f] ?? '') !== '') {
                $L[$f] = pm_web_clean($d[$f === 'contact' ? 'name' : $f], $max);
            }
        }
        $L['evidence'] = array_values(array_unique(array_merge((array)($L['evidence'] ?? []), $ev)));
        $L['thread'][] = $thread;
        $L['last_reply'] = $now;
        if (!$soft) {
            $L['score'] = max(85, (int)($L['score'] ?? 0));
            $L['want_proposal'] = true;
        }
        $L['source'] = $L['source'] ?? 'web';
        foreach (['src_tag' => $srcTag, 'source_post' => $attr['source_post'], 'source_ref' => $attr['source_ref'], 'source_pillar' => $attr['source_pillar'], 'source_format' => $attr['source_format']] as $f => $v) {
            if ($v !== '' && trim((string)($L[$f] ?? '')) === '') {
                $L[$f] = $v; // the first touch wins: later enquiries never rewrite where a lead came from
            }
        }
        $L['channel'] = $L['channel'] ?? (pm_web_clean($d['channel'] ?? '', 20) ?: 'web');
        $L['first_touch_at'] = ($L['first_touch_at'] ?? '') ?: date('c');
        if (empty($L['referred_by']) && preg_match('/^[a-f0-9]{12}$/', (string)($d['referred_by'] ?? '')) && $d['referred_by'] !== $id) {
            $L['referred_by'] = $d['referred_by'];
        }
        if ($aud !== '' && empty($L['audience'])) {
            $L['audience'] = $aud;
        }
        if (($L['status'] ?? '') !== 'optout' && ($L['status'] ?? '') !== 'won') {
            $L['status'] = $status; // they asked us: that beats any cold-outreach state
        }
        unset($L['approved_at']); // never send a cold email to someone who just wrote to us
        pm_lead_note($L, $label . ' (matched an existing lead)' . ($msg !== '' ? ': ' . mb_substr($msg, 0, 200) : '') . (($d['note'] ?? '') !== '' ? ' ' . pm_web_clean($d['note'], 300) : ''));
        unset($L);
    }
    if (!empty($d['wa_ok']) && trim((string)($leads[$id]['phone'] ?? '')) !== '' && function_exists('pm_wa_optin_record')) { // C3-A01: they ticked "you may message me on WhatsApp"
        pm_wa_optin_record($leads[$id], 'form', $now);
    }
    pm_leads_save($leads);
    return ['id' => $id, 'merged' => $merged, 'lead' => $leads[$id]];
}

/** Our posts if the social module is loaded, else read from the file (the enquiry page does not load the social code). */
function pm_social_posts_safe(): array
{
    try {
        return function_exists('pm_social_posts') ? pm_social_posts() : pm_load('social_posts', fn() => []);
    } catch (Throwable) {
        return [];
    }
}

/** Tell the owner about a web lead: pm_notify_owner() when P2 provides it, else a plain email to the business address. Never throws. */
function pm_web_notify(array $lead, bool $merged): bool
{
    try {
        pm_brand_set((string)($lead['brand'] ?? 'promanaged'));
        $s = pm_settings();
        $subject = ($merged ? 'Website enquiry (existing lead): ' : 'New website enquiry: ') . preg_replace('/\s+/', ' ', (string)$lead['name']);
        $last = (array)end($lead['thread']);
        $link = pm_app_url() !== '' ? "

Open it: " . pm_app_link('agents&brand=' . ($lead['brand'] ?? 'promanaged') . '&lead=' . $lead['id']) : '';
        $from = function_exists('pm_lead_src_tag') ? pm_lead_src_tag($lead) : (is_string($lead['src'] ?? null) ? $lead['src'] : '');
        $by = '';
        if (!empty($lead['referred_by'])) {
            $rl = pm_leads_read()[$lead['referred_by']] ?? null;
            $by = "\nReferred by: " . ($rl['name'] ?? 'an existing client') . ($rl && !empty($rl['contact']) ? ' (' . $rl['contact'] . ')' : '');
        }
        $post = '';
        if (!empty($lead['source_post'])) {
            $sp = array_values(array_filter(pm_social_posts_safe(), fn($x) => ($x['id'] ?? '') === $lead['source_post']))[0] ?? null;
            $post = $sp ? "\nCame from our post: " . ($sp['headline'] ?? '') . ' (' . ($sp['pillar'] ?? '') . ')' : '';
        }
        $body = "Someone asked for you through the website.\n\nBusiness: {$lead['name']}\nName: " . ($lead['contact'] ?? '') . "\nPhone/WhatsApp: " . ($lead['phone'] ?? '') . "\nEmail: " . ($lead['email'] ?? '')
            . "\nWebsite: " . ($lead['website'] ?? '') . "\nCame from: " . ($from ?: 'direct') . $post . $by . "\n\nWhat they wrote:\n" . ($last['text'] ?? '')
            . ($lead['evidence'] ? "\n\nNotes:\n- " . implode("\n- ", array_map('strval', (array)$lead['evidence'])) : '') . $link;
        if (function_exists('pm_notify_owner')) {
            try {
                pm_notify_owner($subject, $body);
                return true;
            } catch (Throwable) { // different signature: fall back to plain email
            }
        }
        if (!function_exists('pm_mail') && is_file(__DIR__ . '/mail.php')) {
            require_once __DIR__ . '/mail.php';
        }
        $to = trim((string)($s['email'] ?? ''));
        return $to !== '' && pm_mail($s, ['to' => $to, 'subject' => $subject, 'body' => $body, 'bcc_self' => false, 'kind' => 'notify'])[0];
    } catch (Throwable) {
        return false;
    }
}

/** Short honest receipt to the visitor: no promises, no prices. Once a day per lead. */
function pm_web_ack(array $lead): bool
{
    try {
        $email = trim((string)($lead['email'] ?? ''));
        if ($email === '' || ($lead['status'] ?? '') === 'optout' || !pm_verify_email($email, '', false)['ok']) {
            return false;
        }
        if (!empty($lead['ack_at']) && strtotime((string)$lead['ack_at']) > time() - 86400) {
            return false;
        }
        pm_brand_set((string)($lead['brand'] ?? 'promanaged'));
        $s = pm_settings();
        if (!function_exists('pm_mail') && is_file(__DIR__ . '/mail.php')) {
            require_once __DIR__ . '/mail.php';
        }
        $first = trim(explode(' ', trim((string)($lead['contact'] ?? '')))[0] ?? '');
        $first = preg_replace('/[^\p{L}\' -]/u', '', $first);
        $r = pm_mail($s, ['to' => $email, 'subject' => 'We received your message - ' . $s['company_name'], 'bcc_self' => false, 'kind' => 'ack',
            'body' => ($first !== '' ? "Hello $first,\n\n" : "Hello,\n\n") . "Thank you for getting in touch with {$s['company_name']}. We have your message and a member of our team will read it and reply to you personally.\n\n"
                . "If you did not send this message, please ignore this email; we will not contact you again.\n\n{$s['company_name']}\n" . implode('  ·  ', array_filter([$s['phone'] ?? '', $s['email'] ?? ''])),
            'headers' => ['Auto-Submitted' => 'auto-replied']]);
        if ($r[0]) {
            $leads = pm_leads();
            if (isset($leads[$lead['id']])) {
                $leads[$lead['id']]['ack_at'] = date('Y-m-d H:i');
                pm_leads_save($leads);
            }
        }
        return (bool)$r[0];
    } catch (Throwable) {
        return false;
    }
}

foreach (['sx_replies', 'sx_inbound', 'sx_attrib', 'sx_links', 'sx_magnet'] as $m) { // inbound helpers the public enquiry page needs
    if (is_file(__DIR__ . "/$m.php")) {
        require_once __DIR__ . "/$m.php";
    }
}
if (is_file(__DIR__ . '/view_outbound.php')) {
    require_once __DIR__ . '/view_outbound.php'; // echo-functions for the Agents and Settings screens
}

/**
 * A server refused our email because the sending domain is not authenticated (Gmail's 550 5.7.26: SPF and DKIM did not pass). That is our setup, not the lead's address:
 * the address is kept, the first email counts as not sent (so it can go again), and this business stops sending until its SPF and DKIM pass again (checked here, so it
 * lifts by itself once the DNS is fixed).
 */
function pm_auth_failed(array &$lead): string
{
    $brand = (string)($lead['brand'] ?? pm_brand());
    pm_ob_update('send_stats', function ($d) use ($brand) {
        $d['brands'][$brand]['auth_fail'] = time();
        return $d;
    });
    if (count((array)($lead['sent'] ?? [])) === 1 && (int)($lead['followups'] ?? 0) === 0 && ($lead['status'] ?? '') === 'contacted') {
        $lead['sent'] = [];
        $lead['status'] = 'drafted'; // never reached them: the same draft goes again once the domain passes
        unset($lead['last_contacted'], $lead['last_out']);
    }
    pm_lead_note($lead, 'Not delivered: the receiving server blocked it because our domain failed SPF/DKIM. Their address is fine. Fix the DNS (Operations > Email), then send again.');
    return 'not delivered: our domain failed SPF/DKIM (their address is fine)';
}

/** Why this business may not send now because its domain failed authentication, or '' (no failure, or the DNS now passes). */
function pm_send_auth_block(): string
{
    $at = (int)(pm_ob_read('send_stats')['brands'][pm_brand()]['auth_fail'] ?? 0);
    if ($at === 0) {
        return '';
    }
    $s = pm_settings();
    $dom = function_exists('pm_email_domain') ? pm_email_domain((string)(($s['smtp']['from_email'] ?? '') ?: ($s['email'] ?? ''))) : '';
    static $a = null; // one DNS look per page or run
    $a ??= pm_email_auth_check($dom, time() - $at >= 600); // looked again: once SPF or DKIM passes (what Gmail asks for), sending carries on
    if ($a['checked'] && ($a['spf']['status'] === 'ok' || $a['dkim']['status'] === 'ok')) {
        pm_ob_update('send_stats', function ($d) {
            unset($d['brands'][pm_brand()]['auth_fail']);
            return $d;
        });
        return '';
    }
    return 'Sending is paused for ' . pm_brand_name(pm_brand()) . ': a receiving server (Gmail) blocked our email because ' . ($dom ?: 'our domain') . ' fails SPF/DKIM. '
        . 'Fix the DNS as Operations > Email shows; sending starts again by itself once the check passes.';
}