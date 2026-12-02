# SPEC 2026-12-03: Report a problem, Licence terms acceptance, What's new + banners (panel + hotels)

Owner 2026-12-03: "Do all these 3 in 1 session" (overrides one-feature-per-session and the handover's order).
Owner answers 2026-12-03: apply migration 018 on the live panel DB (export before/after); Rosalyn's terms acceptance is
recorded automatically for the FIRST published version only; Report a problem default = all signed-in staff; a starter
terms text is drafted into the panel UNPUBLISHED (hotels see nothing until the owner publishes). Dismissals of the
What's-new card and banners are per browser (localStorage), no hotel DB writes beyond site_settings keys.
Source handover: `.claude/HANDOVER_2026-12-03_hotel-about-version.md` items 2-4.

This file is the CONTRACT between the panel build and the hotel build. Field names, types and limits below are fixed.

## 1. Licence answer (signed payload) additions: panel `public/api/licence.php`
Each block in its own try/catch, added with `+=` after the vendor block, like it. On a fault the field is left out.
Old hotels ignore unknown fields. Hotel treats a missing field exactly as stated under "missing".

| field | value | missing / invalid on the hotel |
|---|---|---|
| `report_problem` | `{"enabled": bool, "who": "all"\|"managers"}` | button hidden |
| `terms` | `null` (nothing published) or `{"version": int>=1, "title": str<=120, "published": "YYYY-MM-DD", "accepted": bool, "text": str<=20000}`; `text` is ALWAYS sent (changed 2026-12-03 so the hotel Licence page can show accepted terms) | no terms prompt; Licence page says "No licence terms published yet" |
| `whats_new` | `null` or `{"version": str (same rules as system_version), "title": str<=120, "body": str<=4000, "released": "YYYY-MM-DD"\|""}` | no card |
| `notices` | `[]` or up to 3 `{"id": int>=1, "message": str<=300, "link": "https://..."\|"", "until": "YYYY-MM-DD"\|null}` | no banner |

- All strings plain text: no control characters except `\n` in `terms.text` / `whats_new.body`. Hotel escapes everything
  (`htmlspecialchars`, then `nl2br`); never renders HTML from the panel. Values the hotel would reject are never sent.
- `terms`: current = highest PUBLISHED version. `accepted` = an acceptance row exists for (tenant, version).
  If the tenant has `terms_auto_accept = 1` and no row for the current version: insert one (`source = 'auto'`,
  `accepted_by = 'Recorded by the supplier: live before the terms were published'`), set `terms_auto_accept = 0`
  (first version only, owner 2026-12-03), audit-log it, answer `accepted: true`.
- `whats_new`: the release note whose `version` equals the tenant's EFFECTIVE system version as computed by the
  existing resolver in `app/vendor.php` (do not compute it a second way), and only when that note has `show = 1`.
- `notices`: `active = 1`, `starts_on <= today`, (`ends_on` null or `>= today`), scope all clients or this tenant;
  newest first, max 3.

## 2. Licence check-in REQUEST addition (hotel -> panel)
`"terms_accepted": {"version": int>=1, "by": str<=120, "at": int unix}`, optional.
- Panel: only after key+domain matched; `version` must be a PUBLISHED version; first acceptance per (tenant, version)
  wins (INSERT IGNORE on a unique key); `source = 'hotel'`; strip control chars; audit-log it. A fault never blocks
  the answer. The same answer then carries `terms.accepted: true`.
- Hotel: sends it while its stored acceptance version != an answer showing `accepted: true` for that version; stops
  after. Small (< 200 bytes); place it in the request so `rh_licence_request_json` trimming still only touches `deploy`.

## 3. Problem report endpoint: panel `public/api/report.php` (new), modelled on `public/api/hms-staff.php`
POST JSON only, HTTPS (loopback allowed), `hms_authenticate()` key+domain, per-IP 30/h and per-tenant 20/h, body cap
16384 bytes. Request:
`{"tenant","domain","key","report":{"subject": str<=120 (required), "message": str<=4000 (required), "page": str<=255,
"browser": str<=255, "user": {"name": str<=120, "username": str<=60, "role": str<=40, "email": str<=120},
"version": str<=20, "errors": [up to 10 str<=300]}}`
- Tenant with `report_enabled = 0` -> 403 `{"error":"off"}`. Bad/missing required -> 400 `{"error":"bad_request"}`.
- Store in `cp_problem_reports`; reply `{"ok": true, "ref": <id>}`.
- Email to the supplier `support_email` from the panel's supplier settings (app/vendor.php), through the panel's
  existing mail path (outbox/queue if one exists; never the owner's Outlook). A mail fault never fails the API reply;
  the report shows "email not sent" on the panel. Subject: `Problem report #<id> from <business name>: <subject>`.
  All hotel strings escaped in HTML mail.
- Nothing in this reply is an instruction to the hotel.

## 4. Migration `migrations/018_report_terms_whatsnew.sql` (additive; owner OK 2026-12-03)
- `cp_tenants`: `report_enabled TINYINT(1) NOT NULL DEFAULT 1`, `report_who VARCHAR(10) NOT NULL DEFAULT 'all'`,
  `terms_auto_accept TINYINT(1) NOT NULL DEFAULT 0`.
- `UPDATE cp_tenants SET terms_auto_accept = 1 WHERE slug = <Rosalyn's slug>` (look the slug up; never a hard-coded id).
- `cp_problem_reports` (id, tenant_id, subject, message, page, browser, reporter_name, reporter_username, reporter_role,
  reporter_email, version, errors_json, ip, status ENUM open/closed default open, note, mail_status, created_at,
  closed_at, closed_by).
- `cp_terms_versions` (id, version INT NULL UNIQUE, title, body MEDIUMTEXT, status draft/published, created_at,
  created_by, published_at, published_by). Published rows are never edited; at most one draft.
- `cp_terms_acceptances` (id, tenant_id, version, accepted_by, accepted_at, source hotel/auto/panel, recorded_at,
  UNIQUE(tenant_id, version)).
- `cp_release_notes` (id, version VARCHAR(20) UNIQUE, title, body TEXT, released DATE NULL, `show` TINYINT default 1,
  updated_at, updated_by).
- `cp_notices` (id, message VARCHAR(300), link VARCHAR(255), starts_on DATE, ends_on DATE NULL, tenant_id NULL = all,
  active TINYINT default 1, created_at, created_by).
- Seed ONE draft terms row with the starter text in section 7 (status draft).

## 5. Panel screens (owner UI rules: plain, one accent, "?" helpers, 10/25/50/All lists, filter tabs go to rows)
- **Problem reports** (new page + nav item with the open count): Open / Closed / All tabs, client filter, list
  (ref, client, subject, who, page, version, received, email), view one (all fields, errors list), Close / Reopen with
  a note. Audit-logged.
- **Licence terms** (new page): edit the one draft, Publish (confirm; assigns next version number), past versions
  read-only, acceptances table per client (version, accepted by, when, how: hotel / recorded automatically / panel).
- **What's new and banners** (new page): release notes per version (add / edit / "Show to hotels" on-off; the
  version list hints the versions in use by clients), banners (message, optional https link, from, until, all clients
  or one client, on/off).
- **Business page** (`public/tenant.php`): Report a problem on/off + who (all staff / managers and admins);
  Terms: current version accepted? by whom/when; "Record acceptance of the next published terms automatically".
- Guide (`public/guide.php`): one short section per feature.

## 6. Hotel (Liwonde first, then port to Rosalyn's). Live DBs: no migrations, `site_settings` keys only.
- **Report a problem**: link in the staff user menu/footer when `report_problem.enabled` and the user's role is
  allowed (`managers` = manager level and above; builder finds the role levels). A page/modal: subject, what
  happened; page (the page they came from), browser, user, version (rh_system_info) and the last 10 browser errors
  (a tiny `window.onerror` buffer in sessionStorage) attached. CSRF. Hotel PHP posts server-side to
  `<panel>/api/report.php` with the licence key (browser never calls the panel). Shows "Sent. Reference #N." or a
  plain failure with the support email. Own rate limit per user (e.g. 5 per hour).
- **Terms**: administrators (top role) only. When `terms.accepted` is false and the local accepted version !=
  `terms.version`: a modal on admin pages with the text, "I accept on behalf of <business>" + Accept, and "Later"
  (closes for this browser session). NEVER a lock: no other staff blocked, front desk and POS keep working.
  Accept (POST + CSRF + role check): store `licence_terms_accepted_version/_by/_at`, then best-effort
  `rh_licence_check_now()` so the panel records it. Licence page: "Licence terms" section (version, accepted by/when
  or the Accept button; full text viewable).
- **What's new**: card "What's new in {version}" shown once per browser per version (localStorage key
  `rh_whatsnew_seen` = version) to signed-in staff, closable. Also viewable from the Licence page "About" section.
- **Banners**: closable strip at the top of admin pages, one per notice id (localStorage `rh_notice_closed_<id>`);
  reuse the maintenance announce strip look (`includes/licence-maintenance.php`).
- Guides/GUIDES_AI_SYNC lines for the new staff-facing bits, per the hotel repos' own rules.

## 7. Starter terms text (DRAFT, owner edits before publishing)
Title: `Software licence terms`
```
These terms apply to the hotel management system supplied by ProManaged IT ("we") to your business ("you").

1. Licence. We grant you a non-exclusive, non-transferable licence to use the system for your own business, at the sites and for the modules on your licence, while your subscription is paid up or your licence is otherwise valid.
2. Accounts. You decide who on your staff gets access and what they may do. You keep passwords private and tell us straight away if you think an account has been misused.
3. Your data. The bookings, guests, sales, stock and other records you enter belong to you. We process them only to provide, support and back up the system, as set out in our data processing agreement.
4. Payment. Fees are as set out in your quotation or invoice. If payment is late, the system may first show reminders, then become view-only, and then stop, as described on your licence page. Your data is not deleted because of late payment.
5. Updates and support. We may update the system to fix faults, improve security or add features. We announce planned maintenance in the system beforehand where we can. Support is by email to the support address shown on your licence page.
6. Acceptable use. You will not copy, resell, reverse engineer or try to get around the licence checks of the system, and you will not use it for anything unlawful.
7. Availability. We work to keep the system available and your data backed up, but we cannot promise it will never be interrupted. Keep your own copies of anything you must not lose, such as reports you need for tax.
8. Liability. Our total liability to you in any year is limited to the fees you paid us in that year. We are not liable for indirect losses such as lost profits.
9. Ending the licence. Either side may end the licence with 30 days' written notice. When it ends, we will give you an export of your data on request.
10. Changes to these terms. If we change these terms, the new version will be shown to your administrator to accept.
11. Law. These terms are governed by the laws of Malawi.
```
