# Plan: hotel staff Sign out now + Delete, check-in User column, Outbox Sent tab (2026-12-04)

FEATURE, owner's words 2026-12-04 (answers already given). Risk: CRITICAL overall (access, external integration
panel<->HMS, live systems, one panel migration). Hotel paths below are relative to `OneDrive/MSP` (e.g.
`Liwonde_Sun_Hotel_2026/includes/licence-staff.php`); panel paths are relative to the panel repo root.
NEW files are written in plain text (not in backticks) because they do not exist yet.

GOAL: From the panel's HMS staff page the owner can (1) sign a hotel staff member out of the hotel system at once
(they may sign straight back in) and (2) delete a deactivated staff member ("remove, keep history": gone from the hotel
Users page and from the list the hotel reports, never able to sign in again, old records still show who did what). The
business page's Recent check-ins shows which hotel staff member's page visit made each check-in, and the Outbox gets a
read-only Sent tab over every email in cp_email_log.

## Design decisions (settled here; the spec-check confirms them)

1. Command kinds (panel and hotel): `signout` (label "Sign out now") and `remove` (label "Delete (keep history)").
   Both fit cp_hms_commands.kind VARCHAR(20) (`migrations/009_hms_staff.sql`): no panel DDL for them. The name `remove`
   is deliberate: the hotel's own Users page already has a HARD delete (`DELETE FROM admin_users`,
   `Liwonde_Sun_Hotel_2026/admin/user-management.php` lines 432-470). The panel command must NEVER use it, and that
   hotel button is not touched.
2. Rules (same as existing kinds): never a super admin; never the hotel's last active administrator. `signout` only
   for an active person (a deactivated one is already signed out by the guard). `remove` only once the person is
   deactivated: the panel offers it only when the last report shows them inactive, and the hotel checks
   `is_active = 0` again when it runs (the hotel admin may have reactivated them meanwhile). Any other kind for a
   removed person fails at the hotel ("This person was deleted; their history is kept"); `remove` again returns ok
   "Was already deleted".
3. Support gating (required, prevents a stuck command): today an unknown kind is dropped by the hotel
   (`rh_licence_staff_commands`, licence-staff.php line 46). It never runs, later commands move `staff_done_id` past it,
   and as `sent_at` is set it never lapses, so it would sit at "Sent, waiting" forever. So: the hotel adds
   `kinds` (= RH_LICENCE_STAFF_KINDS) to the catalog it reports. The panel's `hms_clean_catalog` keeps a cleaned
   `kinds` list. `hms_validate_command` refuses `signout` / `remove` when the catalog lacks them ("This hotel's
   system must be updated before it can do this"), and `public/staff.php` shows those two forms only when supported.
   Old panels ignore the extra catalog key; old hotels never get the new kinds. Deploy order is therefore free; the
   order below is still Liwonde, panel, then Rosalyn's.
4. Hotel storage, NO hotel DDL: two `site_settings` rows, in line with the "Settings rows used (site_settings, no new
   tables)" design at the top of `Liwonde_Sun_Hotel_2026/includes/licence-staff.php` (line 22):
   - `licence_staff_signout`: JSON {user_id: unix time of the sign-out}. Entries older than 2 days are pruned on
     each write (a session is dead after 8 h idle, RH_ADMIN_IDLE_SECONDS in
     `Liwonde_Sun_Hotel_2026/includes/admin-session.php`, so an older stamp can no longer match a live session).
   - `licence_staff_removed`: JSON {user_id: unix time of the delete}. Never pruned.
   - Both are written ONLY inside `rh_licence_staff_run` while it holds its GET_LOCK (licence-staff.php line 406 on),
     so read-modify-write cannot race. Readers use a fresh read (`rh_licence_settings_fresh`,
     `Liwonde_Sun_Hotel_2026/includes/licence.php` line 951), never a cached getSetting.
   - Why not a column (`admin_users.deleted_at`): that is live DDL on Rosalyn's database (needs the owner's exact OK)
     for little gain: the readers that must honour the list are the six places in task H3. A JSON row is safe at this
     size (a hotel has tens of staff). Known weakness (see RISKS): if the row were lost, removed people would show
     again on the Users page, still inactive and unable to sign in.
5. Sign out mechanism: `Liwonde_Sun_Hotel_2026/admin/login.php` (line 244-246, the only place a staff session is made)
   also sets `$_SESSION['admin_signed_in_at'] = time()`. `rh_staff_session_guard`
   (`Liwonde_Sun_Hotel_2026/includes/licence-guard.php` lines 539-579) already runs on every staff page, admin API and
   station screen after the database is loaded. It also signs the session out when the user has a stamp and
   `signed_in_at <= stamp`. Same-second: fails closed (a sign-in in the very second of the stamp is signed out once and
   simply signs in again). A session from before this release has no `admin_signed_in_at` and counts as 0 (correct: it
   is older than any stamp). The browser lands on `login.php?error=signed_out` with the words "You were signed out by
   your administrator. Sign in again to continue." The API answer is 401 with the same words. The comparison is a pure
   function with tests. A removed person is already inactive, so the existing inactive branch signs them out. The
   guard also treats an id in `licence_staff_removed` as inactive (defence in depth).
6. Delete keeps every row: `admin_users` row stays (is_active 0, username and email unchanged so history screens that
   print them stay right), `user_permissions` stay. On `remove` the hotel also: voids unused invitation / reset links
   (`UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL`, the same statement
   `Liwonde_Sun_Hotel_2026/admin/includes/staff-invite-lib.php` uses at line 28), adds a sign-out stamp, and clears
   presence if `rh_presence_clear` exists. Activity log: "deleted <username> (history kept)" by the system provider.
7. Check-in user: `rh_licence_ask_panel` (`Liwonde_Sun_Hotel_2026/includes/licence.php` line 601, request built at line
   612) adds `user` = {"username": ≤100 chars, "name": ≤100 chars} ONLY on a web request (PHP_SAPI !== 'cli') with
   `$_SESSION['admin_user_id']` set. A pure helper `rh_licence_checkin_user(array $session, string $sapi): ?array`
   builds it. It is placed BEFORE `deploy` in `$req` (the 4096-byte fit at line 933 trims only `deploy`). Each trigger:
   - lazy check after a staff page visit (licence.php line 1140; the guard calls it only with a signed-in admin,
     licence-guard.php line 607): the visitor;
   - "Check now" on `Liwonde_Sun_Hotel_2026/admin/licence.php` (lines 35, 61, 93): the admin who clicked;
   - the backup re-check (licence.php line 1033) follows what started it: a page visit gives the visitor, a nudge gives blank;
   - the panel's nudge (`Liwonde_Sun_Hotel_2026/api/licence-ping.php`, no staff session), `Liwonde_Sun_Hotel_2026/scripts/licence-check.php`
     and `scripts/deploy-check.php` (CLI): blank.
   `$_SESSION` stays readable after `session_write_close()` in the shutdown hook (licence.php line 1158).
   Panel: stores it only on the authenticated log (`public/api/licence.php` line 240), never on the denied log (line
   110). A pure `hms_checkin_user($v): ?string` cleans it with `hms_str` to "Full name (username)" or "username",
   capped at 255. It is stored as text, because a deleted person drops out of cp_hms_staff.
8. Outbox Sent tab: read-only, no buttons. Server-side GET filters: `q` (search to_email + subject, prepared LIKE
   with `\`, `%`, `_` escaped, ≤100 chars), `business` (tenant id; matches `l.tenant_id = ?` OR the row's client
   belongs to that business through cp_clients; `none` = rows with neither, e.g. password resets), `kind` (only a value
   from `SELECT DISTINCT kind FROM cp_email_log`). Newest first, capped at the newest 500 matching rows (a note says so),
   then `data-paginate` (10 per page, 10/25/50/All, `public/assets/app.js` line 31). Kind labels: own map for
   `maintenance`, `problem_report`, `password_reset`, `password_changed`, else `billing_mail_kind_label`
   (`app/billing_mail.php` line 39, which is NOT edited: it is money-critical). Key emails stay unlogged
   (`app/key_mail.php` line 6), and the Settings "Recent emails" table (`public/settings.php` line 284) stays as it is.

## DDL (each needs the owner's exact OK; nothing else in this plan is DDL)

Panel, NEW migrations/020_licence_check_user.sql, applied to the LIVE panel DB with `php scripts/migrate.php`, then
`php scripts/export-db.php`. Additive and nullable. It must be applied BEFORE the panel code that writes it is pushed:
`licence_log` swallows errors, so with the code ahead of the column every check-in row would be silently lost, and
`hms_last_check` and the dashboard read those rows.

```sql
ALTER TABLE cp_licence_checks
  ADD COLUMN checked_by VARCHAR(255) NULL DEFAULT NULL AFTER result_status;
```
Rollback (commented in the file in the 019 style, no semicolons inside comments):
```sql
ALTER TABLE cp_licence_checks DROP COLUMN checked_by;
DELETE FROM cp_schema_migrations WHERE filename = '020_licence_check_user.sql';
```
Hotel DDL: none (design 4). cp_hms_commands DDL: none (design 1).

DONE WHEN:
- [ ] spec-check PASS on this design (migration 020 + hotel sign-out/delete access logic)
- [ ] Liwonde: `signout` and `remove` run from a signed answer; refused for super admin / last active admin; `remove`
      refused while active; removed people are missing from the Users page, its counts and the staff report, cannot sign
      in, reset or be reactivated; old records still show their name
- [ ] Liwonde: a signed-in session of a signed-out person ends at its next request (page, admin API, station screen);
      they can sign straight back in
- [ ] Liwonde: catalog carries `kinds`; check-in request carries `user` only for a signed-in staff web request
- [ ] Hotel pure suites `licence_staff.php` and `licence_extras.php` pass (0 failed); reviewer-critical PASS on the hotel
      diff; panel-security-lead PASS on the guard/login part
- [ ] Owner OK'd and migration 020 applied to the panel DB; database/ export refreshed
- [ ] Panel: Sign out now / Delete forms on `public/staff.php` (only when the hotel supports them), validator rules as
      design 2-3, check-in `user` stored, "User" column with "?" helper on the Recent check-ins table
- [ ] Panel: Outbox Sent tab with search, business and kind filters, 10/25/50/All, "?" helpers, read-only
- [ ] All panel pure suites 0 failed (no `--db`); reviewer-critical PASS on the panel diff
- [ ] Rosalyn's port done (login.php by hand), its pure suites pass, reviewer-critical PASS
- [ ] Panel and hotel STATUS.md updated; work committed and pushed per RULES.md (Liwonde, panel, Rosalyn's)

TASKS:
| # | What | Files (exact) | Risk | Owner | Depends | Proof (command -> expected) |
|---|------|---------------|------|-------|---------|-----------------------------|
| 0 | Spec-check the design above (sections 1-8 and the DDL): sign-out stamp rule, soft-delete list, support gating, check-in user trust, migration order | this plan; `Liwonde_Sun_Hotel_2026/includes/licence-staff.php`; `Liwonde_Sun_Hotel_2026/includes/licence-guard.php`; `app/hms.php`; `public/api/licence.php` | CRITICAL: access, integration, migration | spec-check | none | report -> PASS (or blockers fixed in this plan first) |
| H1 | Hotel (Liwonde) commands: add `signout`, `remove` to RH_LICENCE_STAFF_KINDS (line 34); handlers in `rh_licence_staff_apply` (lines 133-249, rules design 2, effects design 6); refuse every kind for a removed id; pure helpers for the two JSON rows (parse, add, prune 2 days); snapshot (lines 345-399) leaves out removed ids and returns `kinds` in the catalog | `Liwonde_Sun_Hotel_2026/includes/licence-staff.php`; `Liwonde_Sun_Hotel_2026/scripts/tests/licence_staff.php` | CRITICAL: access, people's data, integration | builder-critical (main session) | 0 | `php Liwonde_Sun_Hotel_2026/scripts/tests/licence_staff.php` (run from MSP) -> `licence_staff: N passed, 0 failed` |
| H2 | Hotel sign-out enforcement: login sets `admin_signed_in_at` (login.php lines 244-246); `rh_staff_session_guard` (licence-guard.php lines 539-579) adds the stamp check and the removed-id check, using the pure comparison from H1; login message for `error=signed_out` (near login.php line 377); login also refuses a removed id (lines 205-209) | `Liwonde_Sun_Hotel_2026/admin/login.php`; `Liwonde_Sun_Hotel_2026/includes/licence-guard.php`; `Liwonde_Sun_Hotel_2026/scripts/tests/licence_staff.php` | CRITICAL: access, security, live | builder-critical (main session) | H1 | `php Liwonde_Sun_Hotel_2026/scripts/tests/licence_staff.php` -> 0 failed (new pure cases: no sign-in time, older, same second, newer; source checks that the guard reads the stamp) and `php -l` on both files -> no syntax errors |
| H3 | Hotel removed people hidden and locked: Users list query (user-management.php lines 548-556) leaves out removed ids; POST handlers update_user (194-313), save_permissions (315), reset_permissions (379), resend_welcome (401), bulk_role_change (474) refuse a removed target; `getUserCountByRole` (permissions.php line 2672) leaves them out; reset-password token lookup (reset-password.php lines 56-63) refuses a removed id. Builder also greps for any code that deletes or rewrites site_settings rows in bulk and reports it | `Liwonde_Sun_Hotel_2026/admin/user-management.php`; `Liwonde_Sun_Hotel_2026/admin/includes/permissions.php`; `Liwonde_Sun_Hotel_2026/admin/reset-password.php`; `Liwonde_Sun_Hotel_2026/scripts/tests/licence_staff.php` | CRITICAL: access, people's data, data integrity | builder-critical (main session) | H1 | `php Liwonde_Sun_Hotel_2026/scripts/tests/licence_staff.php` -> 0 failed (source checks for each refusal) and `php -l` on the 3 files -> clean |
| H4 | Hotel check-in user: pure `rh_licence_checkin_user`; `rh_licence_ask_panel` adds `user` before `deploy` (design 7); `rh_licence_request_json` (line 933) also drops `user` when the body is still over 4096 after `deploy` is gone (every other field is sent untrimmed, and an over-size body is a 400 at the panel) | `Liwonde_Sun_Hotel_2026/includes/licence.php`; `Liwonde_Sun_Hotel_2026/scripts/tests/licence_extras.php` | CRITICAL: integration, people's data | builder-critical (main session) | 0 | `php Liwonde_Sun_Hotel_2026/scripts/tests/licence_extras.php` -> 0 failed (cli gives null, no session gives null, caps at 100, a worst-case body with every field at its cap plus user and deploy fits at most 4096, and `user` is dropped when only that makes it fit) |
| H5 | Review hotel H1-H4, then commit and push Liwonde; update its STATUS.md | Liwonde diff; `Liwonde_Sun_Hotel_2026/STATUS.md` | CRITICAL | reviewer-critical; panel-security-lead reviews H2 | H1-H4 | reviewer re-runs both suites -> 0 failed; PASS |
| P1 | Write migration 020 (exact SQL above, rollback commented), get the owner's exact OK, apply it, refresh export | NEW migrations/020_licence_check_user.sql; `scripts/migrate.php`; `scripts/export-db.php` | CRITICAL: migration, live system | panel-operations-lead (writes); main session applies after OK | 0, owner OK | `php scripts/migrate.php` -> lists `020_licence_check_user.sql` as applied; `php scripts/export-db.php` -> completes |
| P2 | Panel commands: HMS_KINDS (line 23) adds `signout` / `remove`; `hms_clean_catalog` (line 80) keeps a cleaned `kinds` list; `hms_validate_command` (lines 242-353) adds the two cases with rules from design 2-3; header comment updated; pure tests | `app/hms.php`; `scripts/tests/hms_test.php` | CRITICAL: access, decision logic, integration | panel-hms-lead | 0 | `php scripts/tests/hms_test.php` -> `... 0 failed` (super admin, last admin, active/inactive, unsupported hotel, supported hotel cases; round trip: report catalog with kinds -> `hms_clean_catalog` -> json_encode -> `hms_catalog()` (line 376) still has kinds) |
| P3 | Panel check-in user: pure `hms_checkin_user` in `app/hms.php`; `licence_log` (licence.php lines 36-46) takes `?string $by = null` and writes `checked_by`; only the success call (line 240) passes it; header comment lists the new request field | `public/api/licence.php`; `app/hms.php`; `scripts/tests/hms_test.php` | CRITICAL: integration, people's data | panel-hms-lead | P1 applied, P2 | `php scripts/tests/hms_test.php` -> 0 failed (missing, wrong type, control chars, over-long, name-only, username-only) and `php -l public/api/licence.php` -> clean |
| P4 | Panel screens: Sign out now tool (active people) and Delete tool (deactivated people, confirm box "Delete X? They disappear from the hotel's staff lists and can never sign in again. Their history is kept.") beside Deactivate/Reactivate (staff.php lines 152-161), shown only when the catalog has the kind, else one muted line; Recent check-ins (tenant.php lines 989-1010) gets a "User" column with a "?" helper (design 7 wording: staff member whose page visit made the check-in; blank = automatic check or an older hotel system) | `public/staff.php`; `public/tenant.php` | CRITICAL: access (screen that queues access changes) | panel-hms-lead | P2, P3 | `php -l public/staff.php` and `php -l public/tenant.php` -> clean; `php scripts/tests/hms_test.php` -> 0 failed |
| P5 | Outbox Sent tab (design 8): NEW app/email_log.php (pure filter builder + list + kinds + label), outbox.php tab (line 14 `$tab`, nav lines 85-86, new branch after line 133; POST redirects lines 30/41 unchanged), "?" on every column (When, Email, Business or client, To, Subject, Result, Document); NEW scripts/tests/email_log_test.php (pure: LIKE escaping, kind not in list ignored, business id / none, q cap) | `public/outbox.php`; NEW app/email_log.php; NEW scripts/tests/email_log_test.php | CRITICAL: people's data (read-only) | panel-messages-lead | none (no spec-check needed: read-only, no money/migration/auth) | php scripts/tests/email_log_test.php (NEW) -> `... 0 failed`; `php -l public/outbox.php` -> clean |
| P6 | Review panel P2-P5, run all pure suites, update STATUS.md, commit and push (only after P1 is applied) | panel diff; `STATUS.md` | CRITICAL | reviewer-critical; panel-licensing-lead signs off the licence request change; panel-security-lead the staff tools | P1-P5 | `for f in scripts/tests/*_test.php; do php $f; done` (no `--db`) -> every suite 0 failed; PASS |
| R1 | Port H1-H4 to Rosalyn's (LIVE). Checked 2026-12-04: licence-staff.php, licence-guard.php, licence.php and user-management.php are identical to Liwonde's (port by applying the same diff); login.php, includes/permissions.php and reset-password.php DIFFER (port those changes by hand) | `Rosalyns-hotel-2026/includes/licence-staff.php`; `Rosalyns-hotel-2026/includes/licence-guard.php`; `Rosalyns-hotel-2026/includes/licence.php`; `Rosalyns-hotel-2026/admin/login.php`; `Rosalyns-hotel-2026/admin/user-management.php`; `Rosalyns-hotel-2026/admin/includes/permissions.php`; `Rosalyns-hotel-2026/admin/reset-password.php`; `Rosalyns-hotel-2026/scripts/tests/licence_staff.php`; `Rosalyns-hotel-2026/scripts/tests/licence_extras.php` | CRITICAL: live system, access | builder-critical (main session) | H5 | `php Rosalyns-hotel-2026/scripts/tests/licence_staff.php` and `php Rosalyns-hotel-2026/scripts/tests/licence_extras.php` (from MSP) -> 0 failed; reviewer-critical PASS; then commit and push |

Test rules: pure tests only. Never `--db` on the panel. Never run `Liwonde_Sun_Hotel_2026/scripts/tests/licence_client.php` or
`Liwonde_Sun_Hotel_2026/scripts/tests/admin_presence.php`, because both load `Liwonde_Sun_Hotel_2026/config/database.php` (the hotel `.env`
files point at LIVE databases). Before running any other hotel suite, check that it does not load the database. Live
behaviour is checked by the owner on Liwonde (the test hotel) after its deploy: sign a test person out, delete a
deactivated test person, and look at the business page check-ins.

RISKS:
- The `licence_staff_removed` row is the only deleted marker. If it were lost or overwritten, removed people would show
  again on the hotel Users page and in the panel list, still inactive and unable to sign in, but reactivatable there.
- The hotel's own hard Delete on its Users page stays as it is (out of scope): it removes the account row, so history
  joins lose the name. Only the panel's Delete keeps history.
- Three entry points call `rh_admin_session_start` without the guard (`Liwonde_Sun_Hotel_2026/docs/contract.php`,
  `Liwonde_Sun_Hotel_2026/docs/equipment.php`, `Liwonde_Sun_Hotel_2026/docs/guides/owner-handover.php`). Sign out now
  does not reach them, which is the same gap deactivation has today. Not widened here.
- Same second: a sign-in in the very second of the stamp is signed out once (fails closed).
- Rosalyn's is LIVE: port last, after Liwonde has run it; three of its files differ and are ported by hand.
- The Sent tab shows people's email addresses to every panel user (the panel has no roles), the same as the Settings table today.

OPEN QUESTIONS FOR THE OWNER:
1. Migration 020 on the live panel DB: OK to run the exact `ALTER TABLE cp_licence_checks ADD COLUMN checked_by ...` above?
2. A deleted person's username and email stay taken in that hotel (so old records never point at a new person with the
   same name). Adding a new staff member with the same username or email is then refused by the hotel. Keep it that way
   (recommended), or free them?

## Spec-check 2026-12-04: CHANGES, 3 blockers (fixed in this plan; builders MUST do these)
1. H4: `rh_licence_request_json` (Liwonde includes/licence.php:935) calls json_encode without INVALID_UTF8 flags; a name
   cut by bytes or a bad byte makes it return false -> empty body -> panel 400 (public/api/licence.php:69) -> every
   check-in that person triggers is lost. Build the user value with `mb_scrub` + `mb_substr` (never byte cuts). Tests: a
   multibyte name at the cap, and a name with an invalid byte, both give a body that json_encodes.
2. H1: `rh_licence_staff_set` ignores keys not in `rh_licence_staff_setting_keys` (licence-staff.php:93-103). Add BOTH new
   keys there; test that they are in the list.
3. H1: if the existing `licence_staff_removed` row is present but cannot be parsed, the `remove` handler FAILS (never
   treat it as {} and overwrite: that would drop everyone removed earlier). Test it.
Spec-check confirmed: every staff entry point goes through the guard (admin-init.php:80, api-init.php:53, station APIs);
no remember-me cookies or staff API tokens; forgot-password needs is_active; super admin refused first
(licence-staff.php:156, hms.php:290); staff.php CSRF + double-submit (42, 55); migration 020 before code (hms.php:407);
2-day prune safe vs the 8h idle limit.
LATER (do if cheap, else STATUS LATER lines): run the `remove` effects before writing the removed row, and have "already
deleted" void the links again; refuse the hotel's own `delete_user` for removed ids; a hotel rolled back to an older
copy leaves sent commands stuck; the guard fails open on a DB fault (licence-guard.php:552, existing).
