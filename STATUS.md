# STATUS: MSP licence control panel

**Read this first.** Any agent (Claude, Cline, another provider) should be able to continue from this file alone. It is
kept current during work, not only at the end. Last updated: **2026-12-04**.

## What this is
This is a private PHP 8.3 / MySQL panel that licenses and bills the owner's hotel PMS / HMS installs. Each HMS calls
`public/api/licence.php` and gets a signed answer back. That answer carries the status, the modules, the trial and the
staff changes.
- Live at the subdomain on cPanel. Pushing `main` to GitHub deploys it live.
- The panel has its OWN database, `p601229_msp_control_panel` (moved from the Liwonde hotel database 2026-12-01; see
  "DB move" below). Mail settings come from `.env` SMTP_* only. Tenants 1 (Rosalyn's) and 2 (Liwonde) are the live hotels.
- Reading order:
  1. `README.md` (setup and security)
  2. `BILLING.md` (billing design)
  3. `MOVING.md` / `EMERGENCY.md`
  4. In-app guides: `public/guide.php` and `public/guide-sales.php`

## Token cost controls (owner 2026-11-17)
- `.claude/agents/artifacts-lead.md` (byte-identical in both hotel repos): no turn cap (`maxTurns` removed 2026-11-18,
  owner), `autoCompactWindow: 200000`, effort medium; showcase sync once a week from the SYNC QUEUE, not after each ship.
- Workspace-wide status line (`~/.claude/statusline.mjs`) shows context size and says when to /compact or /clear.
- The hotel repos got the full set (qa-quick, read guard, port-commit script; turn caps removed 2026-11-18): see their `STATUS.md`.

## Owner rules (always)
- **Commits and pushes (owner 2026-11-12, replaces "only when the owner asks"):** always commit and push to `main` as soon
  as work is done and checked; do not wait to be asked. Pushing `main` goes live, so push only finished, tested work.
  Stage files by name (never `-a` / `-A`). Never stash.
- **Migrations:** apply every DB migration yourself (`php scripts/migrate.php`). After each one:
  1. Run the `--db` tests.
  2. Refresh the offline copy with `php scripts/export-db.php` (writes `database/cp-export-*.sql`, git-ignored).
  3. Update `database/README.txt`.
- **Secrets:** never print anything from `.env`, SMTP settings or the exports.
- **Hotel repos:** their local `.env` files point at the **live** hotel databases. Run only pure tests there. Never run
  `scripts/tests/licence_client.php`: it writes `site_settings`.
- **This file:** keep it current (rule one).

## Live now (pushed)
Department leads (owner 2026-12-03): seven panel-*-lead agents, routing in .claude/DEPARTMENTS.md (72ef740).

Everything up to commit `5022fe1` is live:
- Billing: invoices, quotations, recurring, clients, reports, outbox, automations.
- Free trials: start, lengthen, shorten, end, convert, restart.
- Void and refund of payments.
- Prices follow the plan.
- Month ends stay month ends.
- Tidy form layout and tiled action boxes on the business page.
- HMS staff and permissions from the panel, and modules enforced in the hotels (commit `df258c0` plus the follow-up).
- The database has migrations up to **010** applied (009: the HMS staff tables; 010: the HMS staff-step error).

## SHIPPED DORMANT 2026-12-05 (Phase 1; Claude): Sales merge, ProManaged Proposals into the panel (FEATURE, owner)
- Owner 2026-12-04: bring the ProManaged Proposals sales app into the panel with the panel's look, sign-in and logic, one
  organisation; drop its billing. Owner answers: "Move in, then rebuild" (phase 1 = sales screens inside the panel, panel
  sign-in + sidebar + look, data stays in its JSON files; later phases move data to MySQL); keep Sales, Social, Brand,
  Insights + Audit; the automatic helpers keep working ("staff" meant "stuff"); panel Businesses stay the hotel installs,
  the sales brands become a separate "Brands we market" list; sales proposals / history / template and prices / online
  signing removed (won lead -> panel Client + Quotation).
- Owner 2026-12-04 (hard rule): "Do not mess anything we have already set up about our msp": the merge is additive; no
  change to existing panel behaviour, data, cp_ tables, sign-in, licensing, billing, emails, cron or .env names.
- Owner answers 2026-12-04 to the plan's questions: live sales copy on the same cPanel as the panel; no proposals waiting
  to be signed (signing stops at switch-over); only the owner / panel users use sales; keep the name "Insights".
- Plan: `.claude/SALES_MERGE_PLAN.md`. Never run the sales cron.php / run_agents / send_due / poll_run while testing
  (live mailboxes, WhatsApp, Facebook, AI spend).
- PHASE 1 SHIPPED DORMANT 2026-12-05 (S1-S12; reviewer-critical PASS on S3b, S4+S5, S6 and the S12 gate):
  sales/ (copy of Proposals b706853 + sales/vendor), sales/panel/entry.php + routes.php + image.php, 10 public entries
  (sales.php, sales-leads.php, sales-mailbox.php, sales-whatsapp.php, sales-targeting.php, social.php, brand.php,
  insights.php, sales-audit.php, sales-settings.php) + public/sales-image.php, public/assets/sales/ (sales.css scoped
  under .sales-app), sidebar Sales + Marketing + Sales settings (app/view.php $groups/$icons only: the ONLY existing
  panel code change). Panel sign-in only (fails closed), sales-only CSP (unsafe-inline until L4), billing screens hidden
  and their POSTs refused, Team editor hidden. DORMANT: no SALES_LIVE=1 in sales/.env = nothing sends, spends or spawns;
  sales cron.php 404. Suites: 25 existing + 9 sales (scripts/tests/sales_*_test.php), all 0 failed.
- Deploy check done 2026-12-06: the 10 existing panel pages read the same as the P0.3 baseline (only check-in/sign-in
  times and the billing@ setting from 752de8e differ); sales.php, sales-leads.php, social.php, sales-settings.php and
  sales.php?tab=proposal (Billing note) render inside the panel with the new sidebar; S13 docs done (map card, 2026-12-06).
- Owner 2026-12-06 (FEATURE): all sales storage moves into the panel database BEFORE Phase C: records, tasks (job
  queue, schedules, run state) AND pictures/PDFs/logos; no sales folder on the server. START FRESH (no import of the old
  copy's data). Owner: "You are going to use the same database as msp": sl_ tables in the panel's own DB through db(), no
  separate sales or test DB; tests are pure (fake PDO), any real-row test needs the owner's OK for that run. Plan section "PHASE D" in .claude/SALES_MERGE_PLAN.md (replaces L7).
- PHASE D IN PROGRESS 2026-12-06 (Claude): build plan D0-D16 in the plan (8602e58); D0 spec-check CHANGES, 6 blockers
  written into the plan (SPEC-CHECK D0). Owner answers: Q-D1 build the sales backup (D14); Q-D3 first sales page open may
  write default rows; Q-D2 (OK the 021 SQL) asked at D16. Building D1 (migration file + read-only check, nothing run)
  and D2 (storage core) next, then D3-D16 in order.
- Owner 2026-12-06 (FEATURE): one AI key + AI settings for the whole panel (Settings > AI; sales helpers use it; "We
  pay" businesses may use the panel key; existing hotel set-ups untouched until resent; panel model picker). Planned as
  "PHASE AI" in the plan: built in a fresh session AFTER Phase D, before Phase C.
- NEXT: (1) finish Phase D (owner OKs the exact SQL before it runs on the live DB); (2) Phase AI; (3) then Phase C (C1 public shims:
  must NOT inherit standalone admin; C2 re-decided since old ids will not exist), then the owner's steps (O3 dropped).
- LATER: DNS lookups run while dormant; index.php ~:652,658 wrong dormant reason; PM_DATA_DIR=/ becomes ''; poll_run.php
  mixed line endings; pm_image_pick refuses uppercase/80+ char names; pm_users() reads USER_ lines for Audit lists; a
  refused billing POST still writes one activity line; ?file= still serves old proposal PDFs; create-proposal buttons
  still show (refused); run_agents prepares proposals once live (L2); unscoped public/assets/sales/app.css ships unlinked;
  UI: panel button/.tabs rules may bleed in, Overview has a second h1, sign-out trips the busy overlay, sales.css link
  inside main; enquire.php:73 logo (C1).

## SHIPPED 2026-12-04 (PATCH, owner): billing emails from billing@, quote emails without the amount, modern email layout
- Owner 2026-12-04: "Bills should always come from billing@"; "do not state the quotation amount in the email body since we
  have quotation attached"; "email body fonting modern and well aligned"; "update the signature to a more billing signature";
  Settings "Always copy to" = billing@ + johnpaulchirwa@promanaged-it.com.
- New setting `billing_from_email` (default billing@promanaged-it.com, Settings field "Billing emails come from"): From +
  Reply-To of invoice/quote/reminder/receipt/statement/payment request/thank-you mails; welcome, trial, go-live and the test
  email stay on MAIL_FROM_EMAIL (info@). Envelope sender stays the SMTP user. Quote + quote-accepted emails show no amount.
- Live DB already set (owner asked): `always_cc`, `email_signature` = "Accounts Department / ProManaged IT / billing@...".
  Live test 2026-12-04: Q-1003 sent from billing@ to johnpaulchirwa@ via the SMTP host, accepted (cp_email_log 44).
- reviewer-critical PASS. LATER: billing_test warns `cost_price` undefined at app/recurring.php:70 (not this change).
  The signature is one setting, so welcome/trial/go-live mails also sign "Accounts Department".

## IN PROGRESS 2026-12-04 (Claude): billing lead account + editor Lines layout + no-price saved items
- Owner 2026-12-04: "Rosalyn is ready for their first real communication from us regarding billing"; then "I want our
  billing lead to have an account ... full privileges of anything I want it to do"; sign-in address chosen:
  billing@promanaged-it.com ("Billing Lead"). Owner adds it on Users > Add user with the temporary password in
  %LOCALAPPDATA%\msp-panel-billing\TEMP-PASSWORD.txt; then `node .claude/tools/panel-act.mjs setup` (sandbox off)
  finishes set-up and keeps password + code secret only in account.json there. Tool: `.claude/tools/panel-act.mjs`
  (text/shot/run; refuses posts to users/account/keys/logout; logs posts to actions.log). Agent rules in
  `.claude/agents/panel-billing-lead.md`: client emails, payments, voids, deletes only with the owner's OK per document.
  Revoke: Users > remove billing@promanaged-it.com, delete that folder.
  DONE 2026-12-04: owner added the user; set-up finished by the tool (TEMP-PASSWORD.txt deleted); sign-in and read checked.
- Rosalyn's first message (owner 2026-12-04: full system for life MWK 4,000,000 software only; domain paid by the hotel
  when ready to migrate; set-up + training included and given; support 6 months at no price): DRAFT quotation Q-1003
  made by Billing Lead (3 lines: lifetime item, description edited to match; set-up/training 0; support 6 months 0;
  notes; lifetime ticked). NOT SENT: waiting on the owner (Gym is listed but not licensed at Rosalyn's today; issue
  date shows 03/12/2026; personal note wording). Goes to the client's saved email + its saved copy address.
  Owner answers 2026-12-04: no personal note; contact = Dr Gerald Msukwa & Mrs Pamela Msukwa (client record + quote +
  business billing contact updated by Billing Lead); Gym stays on the list (they have no gym); date stays 03/12/2026 (the
  panel is right: it was still 3 Dec UTC; this PC's clock zone is UTC+11). Owner: "Not yet" to sending: Q-1003 stays a
  DRAFT until the owner says send.
- Live look 2026-12-04 (preview account): no invoices or quotations yet; next quote Q-1003, next invoice 170134; test
  mode OFF on the live panel (emails reach clients); Always CC empty; company phone empty; Rosalyn's client contact
  "Mr & Mrs Msukwa". First Rosalyn's message: type not yet chosen by the owner.
- Owner chose: saved items may have NO price ("Blank allowed, keep prices": 0 = no price, line left empty to type);
  Lines card "one toolbar + totals box" (VAT/discount inside the totals box). SHIPPED (see git log 2026-12-04):
  0 = "No price (typed on the document)"; picker leaves Unit price empty; an empty price on a named line is refused
  (typed 0 = free line); a recurring line following the monthly fee/discount may stay empty (price made at the run);
  Add licence subscription / plans / recurring never bill a no-price item ("Set a price on the saved item first"; the
  daily run rolls back, next_date unchanged). Live had no recurring schedules on 2026-12-04, so nothing stopped.
  reviewer-critical PASS; all 24 pure suites 0 failed (billing 230). Needs the owner's Update from Remote to go live.
  LATER: the 0 monthly-fee refusal on Add licence subscription is browser-only; pausing a schedule that follows a
  no-price item via the edit form is refused; .bill-adjust CSS unused; recurring editor lets a no-price line be set to
  "Follows the Catalog" on screen (save refuses); public/ai.php:158 still says "Catalog page". Old: a line following the monthly fee bills 0.00 when that fee is 0; billing.php ~715 reads RECURRING_FOLLOW without defined() (safe: only recurring posts follow).

## SHIPPED 2026-12-04 (Claude): HMS staff Sign out / Delete, check-in User column, Outbox Sent tab (FEATURE) - panel e2a5db1 + 9a459f6, Liwonde 477efd9, Rosalyn's fed77cf
Owner 2026-12-04: "Be able to log a user out from the msp control and show the user column in checkins. Also be able to
delete users and in history or somewhere else show correspondence that has gone out". Owner answers:
- Users = HOTEL staff (HMS staff page): "Sign out now" (can sign straight back in) and "Delete".
- Delete = remove, keep history: gone from staff lists, never signs in again, old records still show who did what; only
  once deactivated.
- Check-ins "User" column = the hotel staff member signed in whose visit triggered the check-in (blank for automatic).
- Sent emails = one full list on Outbox > Sent tab (search, filter by business/kind, 10 per page).
Plan: `.claude/STAFF_SIGNOUT_PLAN.md` (spec-check CHANGES: 3 blockers written into the plan; building: Liwonde H1-H4, panel P1-P4, panel P5 Sent tab, in parallel; nothing committed yet). Hotel side Liwonde first, then Rosalyn's. No
hotel DDL (two site_settings rows).
- Owner OK 2026-12-04 (exact): migration 020 on the LIVE panel DB
  `ALTER TABLE cp_licence_checks ADD COLUMN checked_by VARCHAR(255) NULL DEFAULT NULL AFTER result_status`, applied
  BEFORE the panel code ships. APPLIED 2026-12-04 (export before: database/cp-export-20261203-225421.sql, after: -225430).
- Owner 2026-12-04: a deleted hotel staff member's username and email stay reserved in that hotel.
- PANEL SIDE SHIPPED (reviewer-critical PASS incl. licensing + security sign-off; 25 pure suites 0 failed): Sign out now /
  Delete tools on HMS staff (shown only when the hotel reports the kinds), check-in User column, Outbox > Sent tab
  (newest 500 matching rows, then 10/25/50/All).
- PATCH (owner test 2026-12-04: "logged the test user out, but deactivate is not instant, taking a while"): the hotel
  ignores a nudge under 60 s after its last check (rh_licence_nudge), so a 2nd change waited for the hourly check.
  Panel now nudges, and if the business checked in under a minute ago nudges again once the minute is over
  (tenant_nudge_settled, after the reply is sent; staff page + business page). reviewer-critical PASS; hms_test 131/0.
  LATER: one sleeping worker per POST (could GET_LOCK one per business); tenant.php also waits after a failed save;
  sleep keys off the finish function existing, not its return value.
- LIWONDE SHIPPED 477efd9 (reviewer-critical PASS + security sign-off; licence_staff 114/0, licence_extras 145/0).
- ROSALYN'S SHIPPED fed77cf after the owner's Liwonde test ("Liwonde works", 2026-12-04); identical to Liwonde's reviewed files.
- LATER (panel review): licence_log could retry without checked_by if the insert fails; Sent search relies on `\` as
  LIKE escape (NO_BACKSLASH_ESCAPES would make % _ wildcards); the business filter matches l.tenant_id OR c.tenant_id but
  shows COALESCE, so disagreeing links can show another business; a rolled-back hotel keeps stale kinds until it reports.

## NEXT FEATURE (owner 2026-12-04, queued; one feature per session): business monitoring + system health page
Owner: "Using advanced analytics models be able to monitor business activity that can offer better insight regarding
issues or trends of sorts. Simple page that also monitors health of the business system thoroughly. Picking up issues on
the go in a friendly manner for a lifetime of issues and future issues". Owner answers:
- Watch BOTH each hotel's trading (bookings, occupancy, revenue, restaurant/bar sales, stock; summary numbers sent at
  check-in, no guest names) AND ProManaged's own billing (income, overdue, renewals, trials ending, clients at risk).
- Health checks: check-ins and licence; backups and updates; errors and problems (hotel PHP errors, failed emails,
  open problem reports, staff-change errors); unusual activity (drops/spikes, many voids/refunds, failed sign-ins).
- Alerts: a plain traffic-light page + one short morning email of new issues (panel's own SMTP).
- Analytics = plain statistics only (week-on-week, moving averages, "far from normal" flags in plain sentences); no
  paid AI, nothing sent outside.
- Overlaps "Task, not started: HMS security and system health" below (that one stays on the NON-work device for the
  security-sample parts); reuse its rule-id / alert-only design. Start with planner in a fresh session.

## 2026-12-04 (PATCH, owner "continue with the small gaps"): the 2026-12-03 LATER lines closed or ruled out
- FIXED: draft invoice/quote delete vs billing_send race: per-document MySQL named lock `cp_docmail_<id>`
  (billing_doc_mail_lock in app/billing.php; billing_send waits 10 s then sends, its old body is billing_send_now; the
  deletes ask with 0 s and refuse "being emailed right now"). terms_auto_accept is cleared (audited
  'terms_auto_accept_cleared') when the current version is already accepted. licence.php: rt_fit_answer in try/catch (a
  fault drops whats_new/terms/notices, the signed answer still goes). Problem report Send from the panel audited
  ('problem_report_emailed'). tenant.php version sticky "Array". cc-picker needs a dot in the domain. app.css:
  summary.button.small in the 36px phone tap-height rule. Pure tests: billing 206, report_terms 105, email 277,
  automation 108, pdf 82, vendor 84, security 50. The lock itself is proven by review only (no --db suites: live DB).
  reviewer-critical PASS. LATER: a second send of one document that gives up after 10 s sends without the lock; in
  both deletes beginTransaction sits outside the try (a throw there keeps the lock until the connection ends); with an
  outer transaction the lock is released before the outer commit (no caller does that today).
- RULED OUT, with reason: version match case-insensitive (cp_release_notes has UNIQUE version, so one note per version);
  "version with no valid date" (both version forms require a date; only a hand-edited DB row could do it); 017/018
  comments (applied migrations, left as applied); pdf.php:1006 (spare space at worst, risky to touch).
- SHIPPED 2026-12-04 (FEATURE, owner "add the column and the cron for unsent reports"): migration 019 APPLIED
  (cp_problem_reports.mail_started_at, PHP clock, stamped by the claim; exports before/after cp-export-20261203-183503 /
  -183506). Stuck send, delete window and DELETE guard count from COALESCE(mail_started_at, created_at). Cron
  scripts/report-mail.php (rt_report_cron_run): reports up to 7 days old, pending/no_address first, failed again only 1 h
  after its last start and while < 3 failed sends are in cp_email_log, 10 per run, GET_LOCK one run at a time, nothing
  claimed without a support email, --dry-run (ran on the live DB: "nothing to send"). reviewer-critical PASS;
  report_terms 130, billing 206, email 277, vendor 84, security 50, automation 108.
  OWNER: add the cPanel cron line (README item 9 / Guide 16d): every 15 min,
  cd /home/USER/msp-control-panel && /usr/local/bin/php scripts/report-mail.php >> logs/report-mail.log 2>&1
  LATER: a send that dies after SMTP took it leaves no email-log row, so it never counts toward the 3 (hourly retries
  until 7 days, about 168 at worst); the cron checks "due" before claiming, so a manual Send failing in between gets
  one extra immediate try.

## SHIPPED 2026-12-03 (reviewer-critical PASS): Delete on Outbox, problem reports, recurring schedules, draft invoices (FEATURE, owner 2026-12-03 "Also be able to delete things like outbox")
- Outbox (Waiting cards + History rows, `outbox_delete`): whole row incl. dedupe_key, refused while sending. Problem
  report page (`rt_report_delete`): refused while its email is sending (<10 min). Schedule page (`recurring_delete`):
  schedule only. Draft invoice (`billing_invoice_delete`, document.php `delete_invoice`): rules in BILLING.md Money rules.
  All: one transaction, row locked, conditional DELETE + rowCount, audited with the full row. Migration 018's "Nothing is
  ever deleted" comment is now out of date (left as applied). Pure tests: billing 196, automation 108, report_terms 101.
- Pushed; live after the owner's Update from Remote. Not tried in a browser before that (local .env = live DB).
- CLOSED 2026-12-04 (see top): billing_send could delete a draft between emailing it and setting sent_at (quote delete has the same gap).
  OWNER (see top): the problem-report delete window counts from created_at, not from when the send started (support inbox only).

## SHIPPED 2026-12-03: handover items 2-4 together (Report a problem, Licence terms, What's new + banners)
- Panel: app/report_terms.php, public/api/report.php (hotel -> panel, key+domain, 30/h IP, 20/h client, 16 KB), pages
  public/problems.php, public/terms.php, public/whatsnew.php, business page (report on/off + who, terms status,
  auto-accept), licence answer fields report_problem / terms / whats_new / notices + request field terms_accepted.
  Migration 018 APPLIED (exports cp-export-20261202-221900 / -221911). Starter terms seeded as an UNPUBLISHED draft:
  OWNER: read and edit it on Licence terms, then Publish. Rosalyn's (slug rosalyns) has terms_auto_accept=1: the first
  published version is recorded as accepted for them, then the flag clears.
- Report emails go to Settings > Supplier and version > support email after the reply is finished (fastcgi/litespeed
  finish); if the host can't, the report shows "Not sent yet" and has a Send button.
- reviewer-critical PASS (panel and hotel). Tests: report_terms 88, vendor 84, security 50, signing 24, email 277, hms 80.
- 2026-12-04 (see top) closed or ruled out: a cron to send "Not sent yet" reports (owner); terms_auto_accept stays 1 if that version was already accepted; wrap
  rt_fit_answer in try/catch; version match is case-insensitive; the Send email action is not audit-logged.
- SHIPPED same day (owner asked): panel-wide UI tidy in public/assets/app.css (32px controls, tighter cards/labels/action
  bar, short hints such as "Printed" are a small tag on the label line so grid fields line up) and Settings > Bank
  details tab (own form, action save_bank, only payment_details + thank_you; printed output unchanged). billing 168,
  pdf 82. Not browser-checked logged in: LATER owner eyeball settings, business, client, recurring, terms, whatsnew,
  problems, maintenance pages; a long label next to a hint tag could run under the tag on a very narrow column.

- Owner 2026-12-03 "font and look and layout is old school": full visual redesign (self-hosted Inter in
  public/assets/fonts, modern page headers with one primary action + "More" menu, facts grids via view_fact, soft
  pills, tab counts, topbar aligned, businesses list fits 1280 with version under Last check-in, sidebar scrolls with
  Sign out pinned). reviewer-critical PASS; billing 168, pdf 82, security 50. PUSHED 9a3467c with the owner's "push" after
  the screenshots (scratchpad preview, made from copied markup: the live pages were not seen signed in).
  CLOSED 2026-12-04: summary.button.small in the 36px phone tap-height rule (app.css ~547).

- Live screenshots (owner 2026-12-03 "full access to look at any screenshots / redesigns"): `node .claude/tools/panel-shot.mjs
  --width=1280 --out=DIR page.php ...` signs in as panel admin claude-preview@promanaged-it.com (id 2; password + code secret
  ONLY in %LOCALAPPDATA%\msp-panel-preview\account.json) inside headless Edge and blocks every non-GET request. Run it with
  the shell sandbox off (Edge needs the web). Revoke: delete that user on Users. No auth bypass was added (refused: live panel).
- Polish 206640f pushed (chevron disclosures, wider table text, nav "What's new", no gap above Draft/Publish). NOT live at
  10:02: the panel host had not pulled it; the owner updates the panel's live copy (pushing alone did not deploy it).

- Owner 2026-12-03 "better font and color palette": three looks previewed on the live pages (panel-shot --css-append);
  owner chose C: Manrope (self-hosted .ttf + OFL), warm grey neutrals, ProManaged navy sidebar + navy-blue accent, red
  logo mark (as on the invoices). Inter removed. Needs the owner's Update from Remote of the panel to go live.
- Owner 2026-12-03 "creating invoices, quotations, billing UI should also be just easy" (PATCH, layout only, no save
  logic): the invoice/quotation editor went from 5 cards to 3 (Client and dates, with the printed details folded away /
  Lines, with VAT + discount beside the totals / Notes and other details). The licence parts show only for a hosted client
  or while they hold a value; the recurring editor uses the same add row. The markup can only be screenshotted after
  Update from Remote (checked before that with a DOM-patch preview of the live page; see scratch, not in git).

### Was in progress (kept for the record)
- Owner 2026-12-03: "Do all these 3 in 1 session" (overrides one-feature-per-session). Owner answers: apply migration 018
  on the live panel DB (export before/after); Rosalyn's terms acceptance recorded automatically for the FIRST published
  version only; Report a problem default = all signed-in staff; starter terms text drafted UNPUBLISHED; What's-new card
  and banners dismissed per browser.
- Contract: `.claude/SPEC_2026-12-03_report-terms-whatsnew.md`. Panel built first and pushed before the hotels; then
  Liwonde, then port to Rosalyn's. Check `git status` here and in both hotel repos for uncommitted work if this session died.

## Hotel handover 2026-12-03 (.claude/HANDOVER_2026-12-03_hotel-about-version.md): item 1 SHIPPED, items 2-4 NEXT
- Owner 2026-12-03: "all these are controlled from the msp control panel db including the version".
- Item 1 SHIPPED 0449d86: supplier details + version in the signed licence answer (app/vendor.php, appended to the
  payload in public/api/licence.php; values the hotel would drop are never sent; phone always ""). Settings > Supplier
  and version (global, default 2026.12.1 / 2026-12-03); business page > Details and key: per-business override.
  Migration 017 (cp_tenants.system_version/system_released) APPLIED 2026-12-03 with owner OK; exports before/after
  cp-export-20261202-200105/-200107. --db suites not run (LIVE_TARGETS). reviewer-critical PASS; vendor_test 84;
  hotel cross-check (rh_system_info) 109/0.
- OWNER: at each hotel release, update Settings > Supplier and version: the panel value now overrides the hotels' own
  version constant. CLOSED/RULED OUT 2026-12-04: a version with no valid date shows the hotel's built-in date; 017 comment about semicolons
  is inaccurate; tenant.php sticky value shows "Array" for a posted array.
- NEXT, one per session in this order (owner chose all three 2026-12-03): (2) Report a problem, (3) Licence terms
  acceptance: OWNER: "automatically accept terms for Rosalyn's because they are live already", (4) What's new after
  an update. Each needs panel + hotel work; hotel repos have other live sessions: coordinate.
- Follow-ups SHIPPED same day (owner asked "do the small follow up"): every LATER of the four 2026-12-03 entries below
  fixed (tabs/breadcrumb/notes, cc-picker keys and click, quote delete counts only sent emails + pending/sent/held
  outbox, PDF Acceptance/closed-quote/statement currency, one-page invoice test, em_value no auto-link, BILLING.md).
  reviewer-critical PASS; billing 168, pdf 82, email 277. LATER: pdf.php:1006 details box measured before paddings
  reset (spare space at worst, ruled out 2026-12-04); cc-picker accepts "a@b" (CLOSED 2026-12-04).

## In progress 2026-11-23 (ClaudeWorkTwo): maintenance windows, Deployments page, backup review
**Owner asked (2026-11-23):** (1) put the HMS offline for maintenance (admin, guest site or both) on a scheduled window,
with a banner announcing it ahead of time, a default generic message to revert to, and back online automatically after
the window; (2) double-check the backup logic; (3) see every push to git (commit messages) in the panel and run cPanel
"Update from Remote" from the panel.
- **Maintenance:** migration 014 `cp_maintenance` (NOT applied yet), `app/maintenance.php`, `public/maintenance.php`,
  signed `maintenance` block in `public/api/licence.php`; hotels: `includes/licence-maintenance.php` (new), edits in
  `includes/licence.php`, `includes/licence-guard.php`, `config/database.php`. The hotel ends the window from its own
  clock (no check-in needed) and fails open on bad data. Ship order: Liwonde, port to Rosalyn's, then panel.
- **Deployments:** migration 015 `cp_deploy_targets` (NOT applied yet), `app/deploy.php`, `public/deploy.php`. GitHub
  commits (read-only token, sealed with `keys_derive('cp-deploy-v1')`). **Owner 2026-11-23: no cPanel API tokens, no
  cPanel credentials stored; use cron.** Update from Remote (2-step code) only records a request; a 5-minute cron on
  each cPanel account runs `scripts/deploy-check.php --want && uapi VersionControl update ...` and reports the result
  and live commit. Hotels get the request in the signed licence answer (hotel side: `.claude/DEPLOY_HOTEL_SPEC.md`,
  built after the maintenance work). The panel never pushes code.
- **Backup review (done 2026-11-23):** fixed (not yet committed):
  - (1, high) Liwonde's own backups held the panel's 19 `cp_` tables (shared DB): a Liwonde restore would roll the
    panel back, and a downloaded backup gave hotel admins the panel's password hashes. Hotel `includes/db-backup.php`
    now skips `cp_*` (PHP dumper + mysqldump `--ignore-table`), and restore skips `cp_` statements in older backups.
    Test `scripts/tests/db_backup_panel_tables.php` (33 pure); a real Liwonde backup checked: 171 tables, 0 `cp_`.
  - (3) Panel keeps the newest backup of each of the newest 14 days (was the newest 14 files, so a busy day pushed
    older days out): `backup_panel_prune_list()` in `app/backup.php`; `backup_users_test.php` 69/0.
  - LATER (owner's call): the panel's backups and signing key never leave its server (no off-site copy or reminder);
    hotel backups cover the database only, not uploaded images; no restore round-trip test on either side; the panel
    never flags an old off-site download.
- **State (2026-11-23): LIVE.** Both features reviewed by Opus (blockers fixed). Hotels pushed: Liwonde `46efbca`,
  Rosalyn's `974003a`. Migrations 014 + 015 applied to the live DB with the owner's OK (export before:
  `cp-export-20261123-022317.sql`, after: `cp-export-20261123-022826.sql`). `--db` tests: maintenance 92, deploy 162,
  hms 107, ai 144, clients 114, trials 270, all 0 failed; 20 pure suites pass. Panel pushed.
- **Next:** (1) owner: first maintenance window on Liwonde (tenant 2) only, short, once Liwonde's live copy has pulled
  `46efbca`; check "Seen by the hotel" fills in. (2) owner: GitHub read-only token on Deployments + the 5-minute cron
  for the panel (Guide section 18); first real uapi run is the test. (3) Hotel side of Deployments BUILT and pushed
  2026-11-23: Liwonde `3fccfba`, Rosalyn's `1bad20c` (`scripts/deploy-check.php`; no second pull while one runs).
  Owner adds the same 5-minute cron at each hotel (USER/SITE = Repository Path in cPanel Git Version Control);
  first Liwonde Update from Remote is the live test of the DB writes and uapi. LATER (review): scrub
  `https://user:pass@` in result messages (hotel + panel); a php-cgi cron `php` silently stops the feature.
  (4) Once live, Rosalyn's writes one new `site_settings` row (`licence_maintenance`) at its next check-in.
  (5) 2026-11-23 set-up with the owner: on this host cron's plain `php` is php-cgi (`/usr/bin/php`); the CLI is
  **`/usr/local/bin/php`** (8.1, same as the sites). Cron lines added for Liwonde (`/home/p601229/liwonde_sun_hotel`)
  and Rosalyn's (`/home/p601229/rosalyns_hotel`) with `/usr/local/bin/php`; `--want` tested from cron = exit 1.
  GitHub token saved; both live copies added and report their commit (up to date). First Liwonde request 11:49
  waiting on its run. Panel cron not added yet. Owner 2026-11-23: Update from Remote is one click, no password or code
  (signed-in + CSRF + audit log; it can only pull what is on GitHub), and nudges the hotel to check in straight
  away (`tenant_nudge`; the hotel ignores a nudge within 60 s of its last check, then the request waits for the next one).
  (6) 2026-11-24: first real Liwonde run proved the chain (nudge, pick-up, report) but uapi fails from cron on this host
  (CageFS: `Failed to execute /usr/local/cpanel/cpanel`). Switched to `/usr/bin/git pull --ff-only origin main` (proven
  from cron: git 2.43.7, public https remotes, fetch exit 0; sites run from the repo, no .cpanel.yml). Parser reads git
  output ending `exit=N` (old uapi JSON still read); scrub hides `scheme://cred@`. Reviewed PASS. Owner must edit the cron
  lines (guide section 18). Both live trees show ` M includes/visitor-tracker.php` (likely file mode/line endings; pending
  commits do not touch it; never reset it). LATER: a pull over 5 min lets the next `--report` read a partial file
  (flock); hotel "did not answer" path cuts before scrubbing; backup cron lines in guide/README use plain `php`. LATER: guide section 18 / spec / deploy-check
  comments still show plain `php`.
  (7) 2026-11-24: cron may run every minute (a running pull is waited for: Liwonde `797c01b`, Rosalyn's `6bcc01b`, panel
  `2fb9888`). Maintenance "Offline now" for N minutes/hours (`a382467`). Not yet seen on the live server.
  (8) 2026-11-24 UI pass 1 (owner: simple, compact, uniform): app.css only, `d472c92`. Pass 2 = page by page from the
  owner's screenshots; known: numeric th left over right-aligned .num (view_th needs a class), h1/flash order differs,
  audit.php has no 10/25/50/All picker, index.php and clients.php do not paginate.
  (9) 2026-11-24 modern look (owner approved the mockup): new app.css + grouped sidebar shell + view_page_head on 23
  pages, layout only, `c368327`. Not yet seen on the live server: owner pulls, then sends screenshots of anything off.
  Not approved/not built: Businesses search/tabs/Owed column, year-less maintenance dates.
  (10) 2026-11-24 maintenance emails to a business's administrators: 6 editable drafts (advance notice, reminder, starting
  now, times changed, back online, problem), compose per window, optional tick on Schedule / Offline now, Emailed column.
  Recipients only that tenant's active synced staff; MAIL_TEST_TO honoured. Not yet seen live (no real send tested).
  Gaps fixed 2026-11-24 (resend unticks people already sent; typed-text checks only; nudge before send; send errors
  caught; single placeholder fill; error flash when an email failed). LATER: the browser waits for nudges + emails.
- LATER (reviews): Deployments asks GitHub once per live copy on each page load (no failure cache); a uapi run over 5
  min can be read half-written; the cron line fixes `branch=main`; maintenance in a site-only window ends early only
  by the nudge (else up to ~1 h); admins cannot open the Licence page during an admin window.

## In progress: HMS staff and modules from the panel (owner 2026-11-10)
**What the owner asked for:**
- Manage which modules each HMS may use.
- Manage the HMS's users and permissions from the panel, including deactivating users, wherever the HMS is hosted.

**Owner decisions:**
- The hotel's staff list may be sent to the panel: name, username, email, role, active, last sign-in, and permission
  changes. Never passwords.
- The licence limits modules for hotel admins too. Rosalyn's is not licensed for Gym, so Gym switches off there.
  Liwonde has all 13 modules, so nothing changes.
- The hotel's own admin may undo a deactivation made from the panel.

**Shipped 2026-11-10** (owner OK'd the push). Order: the hotels first, then the panel.
- **Panel:**
  - `app/hms.php`
  - `public/staff.php` (the HMS staff page)
  - `public/api/hms-staff.php` (the HMS report endpoint)
  - `migrations/009_hms_staff.sql` (applied to the live DB)
  - `scripts/tests/hms_test.php` (54 pure / 81 with `--db`)
  - `public/api/licence.php` (signed `staff_commands`; only ids above the HMS's `staff_done_id`)
  - `public/tenant.php` card
  - Business form: tenants must now tick at least one module besides Finance (`app/tenants.php`)
  - Guide section 16 and README
- **Hotels** (both repos, the same change):
  - `includes/licence-staff.php` (new)
  - `scripts/tests/licence_staff.php` (50 pure tests)
  - Edits to `includes/licence.php`, `includes/licence-guard.php`, `config/database.php`, `admin/admin-init.php`,
    `admin/includes/permissions.php`, `includes/ai/ai-core.php`, `scripts/licence-check.php`, `admin/licence.php`,
    `admin/includes/staff-invite-lib.php`
- **Independent review findings, all fixed before the push:**
  - Invitation links now use the site's own `site_url`, never the request's Host header. The nudge is unauthenticated.
  - An empty module list limits nothing on the HMS, and the panel refuses to save one.
  - The check-in sends `staff_done_id`, so changes already run never crowd out newer ones.
  - Staff changes run only straight after a successful check-in, from an answer at most 10 minutes old.
  - A permissions change carries the role and is refused if the role changed in the hotel first.
  - New-user details are cleaned as on the PMS Users page, and panel usernames are limited to `[A-Za-z0-9._@-]{3,100}`.
  - The licence lock names are per database.
  - The licence ceiling no longer depends on the session still being open.

**Follow-up 2026-11-10, after the push:**
- **Liwonde (tenant 2):** working. It checked in on the new version, and its staff list (3 staff) and catalogue arrived at
  08:43 DB time.
- **Rosalyn's (tenant 1):** checks in on the new version (pms-20261110), but its staff report never reached the panel
  (no `hms-ip` / `hms-t` rate-limit hit). The code is identical to Liwonde's, so the cause is on Rosalyn's server.
  Reading Rosalyn's live DB from the laptop was refused by the permission check. Most likely causes:
  - a ModSecurity request-body limit: Rosalyn's stored a permission row per key per user, so its report is big;
  - a different `LICENCE_URL` in production;
  - an exception.
- **The fix, shipped as the second hotel commit and panel migration 010:**
  - The HMS now sends only real permission changes, so the report is much smaller.
  - It records why the staff step stopped (`licence_staff_error`) and sends that as `staff_error` with every check-in.
  - The panel stores it in `cp_tenants.hms_error` and shows it in red on `staff.php`.
  - **Result:** Rosalyn's list arrived (13 staff) at 08:57 DB time, once the smaller report was live. Both hotels now
    report.

**Next steps:**
1. After the push, watch each hotel's next check-in: `staff.php?id=1` / `staff.php?id=2` should fill with staff. The
   "Ask for a fresh staff list now" button nudges the hotel.
2. Rosalyn's: Gym is not licensed, so it is now off there (the owner approved this). To restore it, tick Gym on
   tenant 1's business page.
3. Optional: a cPanel cron on each hotel running `php scripts/licence-check.php` hourly. Hotels otherwise check in only
   when staff load pages or when the panel nudges them.
4. Not done yet, and possible later: modules limit the guest website too (today only the staff side is limited).

## Shipped 2026-11-10: view-only free trials (owner 2026-11-10)
- **Panel:**
  - migration 011 `cp_tenants.trial_view_only` (**applied**; existing rows are 0, so Liwonde's current trial is
    unaffected)
  - `trial_set_view_only()` / `trial_view_only_now()` in `app/trials.php`
  - licence payload `trial_view_only`
  - a "View only" tile on the trial card
  - a "View only during the trial" checkbox (ticked by default) on the start / restart / new-business forms
  - guide-sales note
  - tests: trials 188 pure / 270 `--db`
- **Hotels:** the `view_only` permission, plus `includes/view-only.php` (see each hotel's `STATUS.md`).
- Pushed with the owner's OK: the hotels first, then the panel. Another session also works in the hotel folders: stage
  by name only.
- **Follow-up, pushed with the owner's OK:** the owner found that Export and New booking were still clickable on Liwonde's
  view-only trial. The fix is in the hotels only (`includes/view-only.php` and its test, in both repos). Exports are now
  refused during a view-only trial, and the greying reaches page headers and every link. See Liwonde's `STATUS.md`. It
  went live in both hotels; the panel needs no change.

## In progress: the hotel's Super Admin on the panel (owner 2026-11-11)
**LIVE 2026-11-11 (panel `63d8220`, owner OK).** Migration 012 applied after an export (`cp-export-20261110-170152.sql`);
`hms_test.php --db` 107/0 after the push (pure 80/0). Hotel migration 080 applied at both hotels and account #1
is super admin at both. The hotels shipped the Super Admin
(`admin_users.is_super_admin`, hotel migration 080, role stays `admin`; commits `0578bae` Rosalyn's / `5e8645d` Liwonde).
- **Hotels (both, identical, pushed: Rosalyn's `fc467ab`, Liwonde `09ce502`):** `includes/licence-staff.php` adds `super_admin` 0|1 to each staff report row
  (0 before hotel migration 080); `scripts/tests/licence_staff.php` checks it (53 pure).
- **Panel:**
  - `migrations/012_hms_super_admin.sql`: `cp_hms_staff.is_super_admin` (additive). **Applied 2026-11-11.** It must be
    applied before the panel code goes live: the staff report INSERT writes the column and would fail without it.
  - `app/hms.php`: the cleaner reads `super_admin` (missing = 0); effective permissions: super admin = all, admin = all
    minus denies; every change to a super admin refused; a role change on a limited admin refused (same order and
    meaning as the hotel's own refusals); the admin-permissions refusal reworded.
  - `public/staff.php`: Super Admin badge, no changes offered for them (pointer to the hotel's Users page); a limited
    admin is marked Limited, shows the count and the list of what is off, and their role cannot be changed.
  - `scripts/tests/hms_test.php`: 80 pure. Guide section 16 and `README.md` updated.
- **Order:** apply 012 (then the `--db` tests and a fresh export), then push the panel. The hotels can go at any time:
  the panel live today ignores the new `super_admin` field.

## Shipped: the Assistant (AI) package from the panel (owner 2026-11-11)
**Owner asked:** manage each business's AI model and subscription from the panel (the Assistant comes as a package with
the HMS): enter their AI provider key and test it from the panel BEFORE sending it to the hotel. The hotel's own admins
may still override it afterwards (Assistant Settings in the HMS).

**Panel:**
- `migrations/013_ai_config.sql`: `cp_ai_config`, one row per business. **Applied to the live DB 2026-11-11** (additive;
  the live code ignores it). `--db` tests after it: ai 102/0, hms 107/0, clients 114/0, trials 270/0. Export refreshed
  (`database/cp-export-20261110-203633.sql`, laptop clock) and `database/README.txt` updated.
- `app/ai.php` (new; loaded by `app/bootstrap.php`): providers, key sealed at rest (`keys_derive('cp-ai-v1')`), the
  panel's own test (lists models, pings every chosen model; injectable transport), deploy rules, the hotel's report.
- `public/ai.php` (new page "Assistant (AI)"): Subscription (add-on in the licence on/off = the `ai_assistant` module;
  plan from the Catalog; who pays the provider; monthly aim US$; this month's usage from the hotel), Provider key and
  models (Save and test), Send to the hotel (only when the last test passed in the last 24 h for exactly this
  provider + key + models; optional "switch it on", which needs the add-on), At the hotel now (and what differs).
- `app/hms.php`: `hms_answer_fields(..., $licenceKey)` sends an `ai_setup` command with the AI key re-encrypted for that
  business (AES-256-GCM under `hash_hkdf` of the licence key it just sent, bound to the command id); a key the panel
  cannot open marks it failed; the sealed key is wiped from finished commands (`ai_wipe_finished`).
- `public/api/licence.php` passes `$keyIn`; `public/api/hms-staff.php` stores the report's `ai` block;
  `public/staff.php` hides `ai_setup` rows; `public/tenant.php` "Assistant (AI)" card; guide section 16b; README.
- `scripts/tests/ai_test.php`: 72 pure / 102 with `--db` (no network: fake provider).
- No catalog plan was created: the owner sets the price. Add an "Assistant add-on, monthly" item on the Catalog page,
  then choose it under Package and bill it with a recurring invoice.

**Hotels (both, identical; Liwonde `da9f64c`, Rosalyn's `bb323de`):** `includes/licence-ai.php` (new), `scripts/tests/licence_ai.php` (new, 30 pure;
shares a fixed encryption vector with the panel's test), `includes/licence-staff.php` (kind `ai_setup`; the report
carries `ai`). The hotel tests the key and every chosen model itself and changes NOTHING if that fails; then saves the
key the Assistant's usual way (`rh_ai_store_key`, needs `APP_ENCRYPTION_SALT`), refreshes models, sets the roles, the
monthly aim and (if asked) switches the Assistant on. No hotel schema change.

**Shipped with the owner's OK on 2026-11-11:** both hotels pushed first, then the panel (an old hotel would ignore an
`ai_setup` and leave it "Sent" until it lapses, so the hotels went first). All 18 pure panel suites pass. NOT yet run
against a real provider or a live hotel: the first real send is that test.

**First real use (owner):** on the live panel open a business > Manage the Assistant, paste the key, Save and test (the
best of the affordable models are picked and tested), Send. Watch "Sent" turn Done and "At the hotel now" fill in.

## Shipped 2026-12-02: automatic models, the best of the affordable ones (owner 2026-12-02)
**Owner refined the rule 2026-12-02 (verbatim):** "Not just the cheapest but the best of the cheapest. So prioritise
functionality then price." Built (uncommitted until the main session ships it; `app/ai.php` `ai_auto_assign` priced
branch + new `ai_model_is_light`, wording in `public/ai.php`, guide 16b, README, ai_test):
- Candidates = the same pool: priced, not big, not banned/special/excluded. The "within 15 of the bar" and "3 cheapest"
  steps are gone. Order = rank (the hotels' catalog) high first, then cost (price in + out) low first, then the newest.
- Fast = the best in that order among LIGHT models (family has the word haiku/mini/nano/lite/fast/small/tiny; "gemini"
  is not "mini"), else the cheapest (on a price tie the stronger). Fast is only filled with 2+ candidates or when
  Primary is not needed. Reading of the brief (reviewer to confirm): while Primary is needed, Fast never takes the
  strongest candidate (so a refused gpt-5 gives Primary gpt-5-mini, not gpt-5-nano; DeepSeek keeps the reasoner as
  Primary). Primary, then Fallback = the next in the order, skipping Fast's model. Partial roles and return shape kept.
- Picks on today's catalog: Anthropic P claude-sonnet-5-5 / F claude-haiku-5-5 / Fb claude-sonnet-5 (unchanged);
  OpenAI P gpt-5 / F gpt-5-mini / Fb gpt-5-nano (was F nano, Fb mini); Google P gemini-3.8-flash /
  F gemini-3.5-flash-lite / Fb gemini-3.6-flash (was P 3.6, F 3.1-flash-lite, Fb 3.5-flash-lite); xAI P grok-3-mini
  only; DeepSeek P deepseek-reasoner / F deepseek-chat (unchanged).
- This now DIFFERS from the hotel's own suggestion (`rh_ai_suggest_roles` is cheapest-first); the hotel still applies
  what the panel sends, so no hotel change. Page option renamed "Automatic (best value)".
- Tests: ai 155 pure (0 failed); billing, email, pwreset, totp, send_preview, key_mail pass. `--db` not run.

The first version of this rule (same day, replaced by the refinement above):
**Owner asked (verbatim):** "The AI settings should be able to automatically get the cheapest and fast model available
from the AI provider at the time the key is being tested and should align the primary, fallback etc accordingly. Avoid
heavy unnecessary models even though they should be available to pick." Panel only (`app/ai.php`, `public/ai.php`,
`scripts/tests/ai_test.php`, guide 16b, README); no migration, no hotel change.
- **Overrides the 2026-11-11 "always the newest" rule for Automatic roles.** Hand picks stay exactly as chosen (big
  models included, no move to a newer version).
- Each role (Primary / Fast / Fallback) is "Automatic (cheapest that does the job)" or chosen by hand. Which roles are
  Automatic is stored in `cp_ai_config.models_json` (key `auto`), no DDL. No flag (set-ups saved before this) = every
  role Automatic. A Save with the same provider keeps the flags (`ai_setup_models_json`); another provider resets
  models_json to NULL = every role Automatic. The test writes the flags back with the model list.
- (REPLACED by the refinement above; the rest of this list still holds.) Automatic roles are picked again at EVERY test
  with the hotel's own rule (port of `rh_ai_suggest_roles`, so panel and hotel agree): bar = best rank of any priced listed model; of the priced, non-big models ranked within 15 of it, the
  3 cheapest (price in + out; topped up with the next best); cheapest = Fast, strongest of the rest = Primary, next =
  Fallback. Unpriced models are never picked while any model has a price (a missing price is never US$0); with no
  prices at all, the hotel's rank-order fallback. Panel rules kept on top: Gemini 4 never listed, previews/aliases/special
  models never picked automatically, big = Opus/Fable/Pro/Ultra or US$15+/M out (plus an unpriced newer version of a
  big-by-price family). One model per role (a dated snapshot = its plain name). With some roles chosen by hand, the
  Automatic roles are picked from the models still free.
- A hand pick the provider no longer lists, or refuses to the key (404 / "not found"), makes that role Automatic again
  with a note on the page. A refused Automatic pick is replaced by the next pick (at most 3 test replies a role).
- `AI_HOTEL_RANKS` (new) and `AI_HOTEL_PRICES` copy the hotels' `model-catalog.json`; ai_test checks both for drift.
- Page: each role's dropdown starts with "Automatic (cheapest that does the job)", Fast/Fallback also "None"; big models
  are labelled "(large, costly)" but stay choosable; under each role: Automatic or Chosen by hand, the model and its
  price (US$ in / out a million tokens). The flash and test notes say what was picked, why and its price.
- Existing set-ups: at their next Save and test every role is Automatic, so their models may change (owner's rule).
- Known differences from the hotel: the hotel no longer bans Gemini 4 (`rh_ai_model_banned` returns false), so its own
  Google suggestion counts gemini-4-argon (rank 100) in the bar; the panel never lists Gemini 4. Rank estimates for
  ids the catalog lacks use the panel's family rule (gpt-4o counts as the gpt family). (Before the refinement the
  hotel-rule outcomes were Google Primary gemini-3.6-flash, xAI only grok-3-mini, DeepSeek Primary deepseek-reasoner.)
- Tests: ai 145 pure (0 failed); the `--db` part has new flag assertions, NOT run (live DB). Other pure suites pass.
- Review: reviewer-critical FAIL once (an OLDER unpriced member of a big-by-price family, grok-3 beside grok-4, counted
  as big, so grok-4 could be Primary); fixed (only a NEWER member counts) + tests; re-review PASS (14,692 random lists
  vs the hotel's logic: the only differences are lists with an unpriced grok-5, which the panel counts as big on purpose).
- LATER: a list where every model counts as big makes grok-4 Fast ("big only if nothing else"); the audit log does not
  record the Automatic flags; Google picks differ from the hotel while the hotel no longer bans Gemini 4.

## In progress: the sales showcase and its artifacts lead (owner 2026-11-12)
One organisation, one demo: an anonymised, interactive presentation of the product's core features, drawn like the
real screens, with a business-type picker at the start (the 7 types in `app/catalog.php`) and a "Managed for you"
track that shows this panel. The owner calls it the biggest selling point; it may go on the ProManaged IT website later.
- Agent: `.claude/agents/artifacts-lead.md` (identical in this repo and both hotel repos). Every department in all
  three repos knows about it: when a screen a slide mirrors changes, tell the artifacts lead (daily, only if needed).
- Source: `C:\Users\john-paul.chirwa\OneDrive\MSP\Showcase\` (private repo `papauri/promanaged-showcase`, pushed by the orchestrator): `index.html` shell, `hms.js` (product
  slides, hotel-repo lead), `panel.js` ("Managed for you" slides, this repo's lead), `SHOWCASE.md` (slide to source map).
- Rules: no real business, guest, staff or figure; read code only (never `--db`, `.env` or exports); show only what
  the code does today.
- State 2026-11-12: first tour published (9 product + 5 panel pages). Owner then asked for a full sales pitch: more
  pages, more interaction, "little space for questions". Now being built: about 10 more product pages (`hms-more.js`),
  pitch pages (`pitch.js`: opening, a day at the business, what you get, questions owners ask, how you get started,
  closing), chapters + Contents menu, and 4–5 more panel pages (`panel.js`).
- Built and published 2026-11-12 (private link in `Showcase\SHOWCASE.md` under "Published"; each publish makes a new link, owner's rule): panel track now 10 pages (added modules,
  billing schedule + outbox, statement, the Assistant package, audit trail). Not shown: a client-facing account page
  (none exists), our own reports, the Automations daily-job card, send the demo (not built).
- Link format: one link opens the tour on one business type for a named prospect ("Prepared for ..."). The exact
  format is in `Showcase\SHOWCASE.md` under "Link format". The tour's `#send` page builds it by hand for now.

- Proposal mode (owner 2026-11-12): the `~name` part of the link turns the tour into a proposal for that business: its
  name replaces the sample business on every page, no "sample" wording, a "How it works" explanation on every page, no
  provider names on show. Prospects get a link on our own web address, never a claude.ai link; the built page is
  `Showcase\dist\index.html`. So "Send the demo" below sends a proposal, and needs the prospect's business name.

### Task, not started: send the demo from the panel by business type (owner 2026-11-12)
The owner wants the demo sent from here, matched to the prospect's business type.
- On a client/prospect (`public/client.php`) and on a business (`public/tenant.php`): "Send the demo". Business type
  defaults from the record (the 7 types in `app/catalog.php`), editable; the email goes through the normal outbox
  with the link built from the Showcase link format and the prospect's business name; logged in the audit trail.
- One setting for the tour's public address (Settings page). Nothing is sent while it is empty.
- Blocked on the owner: where the public tour lives. Today it is a private claude.ai artifact whose link changes on
  every publish, which a prospect
  cannot open until it is shared or the tour is put on the ProManaged IT website.
- Until this ships, no showcase page may show "send a demo" as a panel feature.
- Showcase sync 2026-11-12 (Showcase be6e956, hotel commits 4cc94f4, 43a4318, e09e3a1, 37b62ef, a2b9e5f): bookings-phone
  matches the shipped phone rows; history shows email steps; documents start with Convert to invoice; new pages
  quote-invoice and emails-log. No panel pages changed. Not published yet (next publish makes a new link).

## Task, not started: HMS security and system health from the panel (owner 2026-11-11)
**Do this on the owner's NON-work device only.** A first build was started on the work laptop on 2026-11-11 and fully
undone at the owner's request (no files, no DB tables, nothing committed). The laptop's antivirus quarantined test files
holding web-shell samples, so: never write malware samples to disk, assemble them in memory only.

**Owner asked:** spot vulnerabilities and unusual activity in every HMS through the panel, strict rules plus AI when
available. Security leads and AI leads do everyday checks. Watch unusual sign-ins, geo (countries), changes to key details
in each business (bank / mobile-money / email / site address), "virus definitions" checked. Logic must last decades.

**Design worked out (reuse it):**
- Rules decide, with stable ids; AI only summarises for the leads (redact usernames / IPs, mark hotel text as data), never
  closes a finding. Alert only: nothing at a hotel is changed automatically.
- What ages is data: a versioned definitions file (sensitive-setting name patterns, known-bad code patterns, PHP support
  end dates, private paths to probe, review-by date), signed by the panel and fetched by each hotel when newer.
- Hotel side (both repos, new `includes/licence-security.php`, called after the staff step in `rh_licence_staff_after_check`
  and in `scripts/licence-check.php`; no DDL): hourly report of `admin_activity_log` rows after a cursor (login_success /
  failed / blocked, password resets, super_admin_changed, page_action), HMAC fingerprints of watched `site_settings` with a
  masked hint (never values), file integrity against `.git/index` (stat quick check hourly, full read daily; baseline list
  if no git), unknown runnable files (esp. in upload folders), pattern hits, PHP / disk / .env permission facts, ClamAV date.
- Panel side: migration for findings / events / state / daily sign-off / AI reviews / geo ranges; report endpoint with the
  same key + domain check; staff-list diffs (new admin, role raised, email changed); rules on `cp_licence_checks` (new server
  IP, refused check-ins, silence); outside probes of each site (cert, https redirect, headers, `.env` / `.git` / backups not
  readable); hourly cron with email to leads for High/Critical and a daily digest; geo from an offline DB-IP country list
  (no IP sent outside); a Security page with the daily sign-off.
- Note: `scripts/tests/security_test.php` already exists (another suite): pick a different name for new tests.

## Shipped 2026-12-01 (ClaudeWorkOne): panel on its own database p601229_msp_control_panel (owner 2026-12-01)
**Owner asked:** move the panel DB from the temporary Liwonde DB (`p601229_hotels`) to `p601229_msp_control_panel`, update
everything that said Liwonde, make sure of the connection, remove every trace in Liwonde; mail settings from Liwonde.
- LIVE on the new DB: owner switched the server `.env`; Liwonde check-in 13:38:40 landed in the new DB only.
- Data: 22 cp_ tables copied (final copy 13:38, row counts + CHECKSUM TABLE identical). Pre-drop exports (git-ignored):
  `storage/db-move/cp-old-20261201-124858.sql`, `-132919.sql`, `-133806.sql` (the last = final state of the old tables).
- Liwonde: the 22 cp_ tables DROPPED from `p601229_hotels` with the owner OK (199 -> 177 tables, no hotel table touched,
  no hotel foreign keys to them). Hotel code keeps its cp_ skip in backups/restores, so an old Liwonde backup can never
  put cp_ tables back.
- Mail: SMTP_* in `.env` (copied from Liwonde email_settings, never printed); SMTP login OK (465 ssl). The fallback that
  borrowed a hotel DB's email_settings is removed (`5f37564`). move-check `--smtp` fixed (it never loaded the mailer).
- Laptop `.env` backup before the edit: `storage/env-backups/.env.bak-20261201-move`.
- LATER: the server `.env` should have SMTP_* filled and no MAIL_SETTINGS_FROM_DB line (owner said it is updated; check
  Settings > email shows `settings from env` and send a test email). Copy scripts lived in the session scratchpad only.

## RESOLVED 2026-12-02 (ClaudeWorkOne): SIGNING KEY LOST ON THE SERVER -> new key (owner chose option 2)
- RESOLVED: cause of the post-key silence was the ADDRESS: hotels' LICENCE_URL pointed at an old temp panel host
  (vivacious-azure-beagle…cpanel.site) while the panel with the new key was at beautiful-magenta-anteater…cpanel.site.
  OWNER 2026-12-02: panel now has a permanent address https://licence.promanaged-it.com (subdomain, AutoSSL, APP_URL
  set, panel_base_url saved on sign-in 19:48 DB clock); both hotels' server LICENCE_URL =
  https://licence.promanaged-it.com/api/licence.php. Check-ins 19:51 DB clock: Liwonde (2) active, Rosalyn's (1) active.
  The laptop copies of the hotel .env files still name the old host (local only, not changed).
- STILL OWNER: steps (4)-(6) below; "Email me the signing key" for the offline copy; keep the old temp host about a
  week, then remove it. Offered, not ordered: hotels follow a signed panel address in the licence answer.
- What happened: the owner replaced the server panel folder with a copy of the laptop files (afternoon 2026-12-01).
  keys/ is git-ignored and was never on the laptop, so keys/licence-private.pem is gone from the server. Last proof it
  worked: admin sign-in 12:15, hotel check-ins 13:41 (DB clock). Since then every 6-digit code fails (secret sealed with
  the key) and no hotel gets a licence answer (hotels keep their last token; schedule only).
- Owner asked for no host backup restore: option 2 = new key.
- DONE: admin 2-step secret re-registered from the laptop (stored PLAIN; laptop has no key), instructions file for the
  owner in C:Usersjohn-paul.chirwaDownloadsPANEL-2FA-NEW-DELETE-ME.txt (not in git, not synced). Audited admin_2fa_reset.
- NEXT: (1) owner adds the new code to the app, signs in on the live panel, Signing key page > Create signing key
  (the key is made ON the server; once the 2026-12-02 key-email build ships, a copy is emailed to the signed-in
  admin on Create: check MAIL_TEST_TO is unset in the live .env first, else use "Email me the signing key" after
  removing it), sends the PUBLIC key. (2) Replace RH_LICENCE_PUBLIC_KEY in
  Liwonde includes/licence-public-key.php, push, port to Rosalyn's, push. (3) Owner: cPanel Git > Update from Remote on
  both hotels, then Licence page > Check now on each; confirm check-ins in cp_licence_checks. (4) Owner re-enters the AI
  provider key (Assistant page) and the GitHub token (Deployments): both were sealed with the old key. (5) Sign out and
  in once more: the 2-step secret is sealed with the new key. (6) Backups > Back up everything now; download the key offline.
- PROGRESS 2026-12-02: (1) done: signing_key_created 16:05:33 (DB clock), owner signed in 17:51. (2) done: Liwonde
  8a69acc / Rosalyn's de3b624 pushed with the new public key. Liwonde's API key regenerated 16:09:43 (rotation; must be
  pasted on Liwonde's Licence page). (3) OPEN: a hotel shows "could not be verified" (expected: old token, new key), but
  cp_licence_checks has NO row after 13:41 and cp_rate_limits no lic-* bucket after the 13:00 hour, so no Check now got
  past the key step (503 'unavailable' if PHP can't read PRIVATE_KEY_PATH) or reached the panel at all. Waiting for the
  hotel Licence page's last-error line to tell which.

## Shipped 2026-12-02 (ClaudeWorkOne): one look across the whole panel (owner 2026-12-02)
- Owner: "changes should be global including navbar etc uniform". Markup/CSS only, every public page: header +
  description + action, headed cards, aligned form grid, "?" helpers, 10/25/50/All pager, boxed empty states; sign-in
  pages one centred card under the brand; sidebar shows "Signed in as <email>" (plain SELECT by session admin id, not a
  second auth_current); @media print shows every paged row. reviewer-critical PASS; 6 pure suites pass.
- LATER: pager keeps no page number in the URL; .card.narrow lost its 4rem top margin; check forms inside cards
  (keys, backups, users, account) by eye on live data; document/staff/ai/statement not rendered with data.

## Shipped 2026-12-02 (491b187): signing key emailed to the admin (owner decision 2026-12-01)
- OWNER DECISION 2026-12-01 (made after an explicit warning): "Always send the MSP main admin an email of the signing
  key instead of storing it locally." Signing key emailed IN PLAIN (PEM attachment) to the admin's own address; the owner
  chose plain over an encrypted copy. The key still lives on the server (it signs every licence answer).
- app/key_mail.php: keys_email_private_key() sends with mail_send() directly to the signed-in admin only (cc empty; no
  always-cc, no Outbox, no cp_email_log row), refuses in test mode (MAIL_TEST_TO) and with no key, never throws; audit
  'signing_key_emailed' {to, reason, public_key_fingerprint} (move-check formula, app/keys.php keys_public_fingerprint).
  Attachments licence-private.pem + licence-public.pem; the body has no key text.
- public/keys.php: emailed automatically right after "Create signing key" (reason created); "Email me the signing key"
  button needs password + fresh 6-digit code (auth_reconfirm: single-use code, 5 tries / 15 min), reason requested.
- Test: scripts/tests/key_mail_test.php (pure, 38). All 22 pure suites pass.

## Shipped 2026-12-03 (Claude): full panel redesign, "sharp pro tool" (FEATURE, owner 2026-12-03)
- Owner: buttons "very web 1.0", pages hard to navigate, no AI look, "ultimate redesign without messing logic"; chose a
  Linear/Stripe-like direction. Layout only: app.css rewritten (buttons primary/secondary/ghost/danger + icons, tabs,
  sticky .actionbar, .state), app/view.php dark sidebar + `view_icon()` line icons + top bar, view_page_head 4th arg
  eyebrow; app.js Ctrl+K / "/" page palette (navigation only) + `[data-tabs]` helper (opens the tab holding the hash,
  a flash/error or data-tab-open; else last tab per page in sessionStorage). Tabs on tenant, client, maintenance, ai,
  staff, backups, deploy, document (Send / Payments / Email history), settings (Billing / Saved items / Email delivery).
- Proof: scratch logic guard (forms, fields, request keys, redirects, script hooks identical to HEAD), "?" helper and
  pager counts per page = HEAD, 21 pure suites pass, stub renders at 1280/390. reviewer escalated by risk-route ->
  reviewer-critical PASS. Not yet seen on the live server.
- LATER: ai.php:310 / deploy.php:228 error notes sit in a tab so that tab opens first; document.php lost the client
  breadcrumb and the top bar says "Billing / Billing"; recurring.php Cancel if/else gives the same URL; a malformed %
  in the hash stops the tabs script (all panels then stay visible); tab memory is per page, shared by every business;
  cc-picker.css could be merged into app.css.

## Shipped 2026-12-03 (Claude): delete a draft quotation (FEATURE, owner 2026-12-03 "get rid of draft quotations")
- "Delete draft" on a quotation (public/document.php action `delete_quote`) only when draft + never sent; the server
  (`billing_quote_delete` in app/billing.php) locks the row and refuses if any cp_email_log / cp_outbox / cp_payments
  row or an invoice (source_id) points at it; deletes the document first (rowCount 1, sent_at IS NULL) then its lines;
  audit `quote_deleted` keeps the row + lines. Invoices are never deleted (void them). reviewer-critical PASS; billing 163.
- LATER: failed/test email-log and skipped/failed outbox rows also block it (and the message says "emailed"); a direct
  send racing a delete can email a just-deleted quote (billing_send takes no lock).

## Shipped 2026-12-03 (Claude): professional quote/invoice/receipt/statement PDFs + emails (FEATURE, owner 2026-12-03)
- Owner: quotations "extremely professional detailing exactly what a user is getting"; quotes, emails, invoices "top notch".
- app/pdf.php: Prepared for / by, Total investment + Valid until summary, items with "What's included" bullets, totals,
  Terms, Acceptance (name/signature/date), footer "Quotation N · Page x of y". Invoices/receipts/statements same style;
  170133-style invoice still one page. app/email_templates.php: table-based layout + summary card (Outlook-safe).
- Settings > Terms: `quote_terms`, `invoice_terms` (4000, defaults in app/billing.php ~149; no migration). Figures,
  numbering, recipients, attachments, send flow unchanged. reviewer-critical PASS; pdf 70, email 274, billing 146 pass.
- OWNER TO CHECK: the default Terms wording now prints on every quote/invoice (Settings > Terms to edit).
- LATER: Acceptance says "the terms above" when Terms is empty; long quote's last page can hold only payment details;
  add a one-page test for the part-paid 170133 invoice; em_value links any whole http(s) value; accepted quote still
  prints "To accept..."; statement shows Currency twice; BILLING.md Template/Email design sections describe the old look.

## Shipped 2026-12-03 (Claude): Copy-to picker on every send form (FEATURE, owner 2026-12-03)
- Owner: "send to a few CC clients at once for the one billing"; chose pick-from-a-list chips.
- public/assets/cc-picker.js/.css on the 4 `name="cc"` forms (document send, document receipt, statement, client.php
  receipt). Groups: this client's copies, Always copy, panel admins (2FA set up), Other clients (search only, 2+ letters,
  never pre-ticked) + free address box. The plain `cc` box stays (hidden) and the server parsing is unchanged; no JS =
  the old box. Data: `client_cc_candidates()` in app/clients.php (pure shaper tested in clients_test).
- reviewer-critical PASS. LATER: held Backspace removes several chips (!ev.repeat); × click mid-typing can need 2
  clicks; document.php queries candidates even without a send form; JS email check stricter than the server's.
- Same day: redesign, PDFs/emails, draft-quote delete shipped (see entries above).

## Shipped 2026-12-02 (ClaudeWorkOne): UI pass on the billing screens + send preview + QR set-up (owner 2026-12-01)
- Owner: "a lot of empty boxes, misaligned, not in sections, no preview before sending".
- Send preview (bcd718d): Preview -> To / Copy to / subject / email in a sandboxed frame / PDF inline -> Send now once.
  View PDF on quotes and invoices. Statement emails were never sent before (form posted no client): fixed.
- QR code on the 2-step set-up page (2758de9), drawn on the server with TCPDF's QR encoder.
- UI pass (display only): quote/invoice page = header card (figures + grouped actions) then numbered sections
  1 Client 2 Details 3 Lines 4 Totals 5 Notes, then Send / Payments / Email history cards; Billing list, client page,
  business page (five groups + jump bar), Settings (grid everywhere) and the send preview tidied; "?" helpers added;
  tables paginate 10/25/50/All (client-side, app.js). Rendered with stub data in headless Edge at 1280 and 390 wide.
  Reviewer-critical PASS (every form name/action/csrf/hidden field unchanged; no nested forms).
- LATER: a row opened by the server (payment details after Back to edit) can sit on page 2 and stay hidden; Board
  "Due today" needs a due-today filter; the pager keeps no page in the URL; tenant.php:752 indentation.

## Shipped 2026-12-01 (ClaudeWorkOne): emailed links follow the address admins sign in on (FEATURE, owner 2026-12-01)
- Owner: reset links went to the temporary domain and should pick up the current one automatically. A reset request's
  own Host header is NEVER used (host-header poisoning). Instead every real sign-in (password + 6-digit code:
  auth_start_session <- login, setup, finished reset) saves https://<host><folder> as cp_settings `panel_base_url`
  (pwreset_remember_base; strict host/path checks; audited `panel_address_changed`). Links use it, else APP_URL
  (pwreset_link_base / pure pwreset_pick_link_base). Settings > email shows "Links in emails use".
- Owner removed MAIL_TEST_TO from the SERVER .env 2026-12-01: panel emails are real now (laptop .env keeps it on purpose).
- reviewer-critical (security): FAIL -> fixed (tests reached db(); PWRESET_SKIP_DB + pure picker) -> PASS.
- LATER: any admin or a phishing proxy picks the host on sign-in (a stolen link still needs the 6-digit code); an IP
  address passes as a host; signing in at /login.php/x saves a broken folder until the next sign-in; www vs bare
  domain flip the saved address.

## Shipped 2026-12-01 (ClaudeWorkOne): Always copy to (CC) on client emails (FEATURE, owner 2026-12-01)
- Settings > Email copies > "Always copy to (CC)" (setting `always_cc`, max 10 valid addresses, no migration). Added to every
  email sent to a client: automatic ones (thank-yous, reminders, recurring, trial emails, Outbox) through
  `billing_mail_recipients(..., billing_always_cc())`; Send forms (document, statement, client receipt) show them pre-filled
  in "Copy to" (client_recipients) so they can be removed for one email. Never duplicated, never the To address.
  MAIL_TEST_TO still sends only to the test address. Not added to: Settings test email, maintenance notices, password resets.
- reviewer-critical PASS; pure suites 0 failed (billing 142, email 266). "Copy to" boxes widened to 1500 characters.
- LATER: confirm with the owner that maintenance notices to hotel staff should NOT get the copy (by design today).

## Shipped 2026-12-01 (ClaudeWorkOne): lifetime licence type + HMS saved items (FEATURE, owner 2026-12-01)
**Owner asked:** "build a proper lifetime licence type, not just for Rosalyn's, any business. Add more saved items for our
HMS. For Rosalyn's I am charging MWK4,000,000 for the whole system, so make the item detailed."
**Owner decisions 2026-12-01:** lifetime = SOFTWARE ONLY (they own the system for life as it is; updates, support and
hosting are paid separately). One full-system lifetime saved item at MWK4,000,000 (owner types another price on a quote
when he wants). Add saved items, switched OFF with no price for the owner to price: set-up and installation; data import +
staff training; monthly support + updates plan and HMS hosting; Assistant add-on (monthly), extra display stations,
tablet / receipt-printer bundles. Saved items are generic (no customer name).
**Facts:** hotels accept any valid paid_until date (lv_valid_date), so the panel sends 2100-12-31 for lifetime and the
hotels need no code change in v1 (hotel Licence page wording "Paid until 31/12/2100" = LATER). Migration 016 needs the
owner's OK on the exact SQL before it is applied (live DB); `--db` suites only with the owner's OK.
**Owner decision 2026-12-01 (plan open question 2):** when a business becomes lifetime (lifetime invoice paid in full, or
Make lifetime by hand), its licence-fee recurring schedules are PAUSED automatically (audited, shown on the business
page); End lifetime does not resume them. Support / hosting schedules carry on.
**Plan:** `.claude/LIFETIME_PLAN.md` (planner; spec-checked, revised). **Migration 016 APPLIED 2026-12-01 with the owner OK** (export before: `database/cp-export-20261201-155715.sql`): 4 columns + 10 saved items (item 1 lifetime MWK 4,000,000 on; 2-10 off at 0). Build DONE: commit `e62f525` (tasks 3-9, 18 files): reviewer-critical PASS, final-review (strongest model) PASS, all 20 pure suites 0 failed, sample PDF `storage/tmp/sample-quote-lifetime.pdf` checked (tall row splits onto page 2).
**Pushed 2026-12-01** after the owner ran the rolled-back `--db` suites: billing 137, trials 300, clients 114, hms 107, ai 144, deploy 187, maintenance 190, all 0 failed.
LATER (final review): a second lifetime invoice for an already-lifetime business takes money and grants nothing, with no warning words; no `(tenant_id, is_active)` index on cp_recurring (FOR UPDATE at app/recurring.php:301 locks broadly, can deadlock with cron, rolls back cleanly); paid_until can be hand-set to 2100-12-31 without lifetime, then a month payment pushes it past 2100 (cap hand edits below BILLING_LIFETIME_UNTIL). Reviewer LATER: status_override hides lifetime info on the status card; void/refund text on the business page has no lifetime wording; tenant.php lifetime branch reads (string)$_POST["once"] (use the $str pattern). Flow: planner -> spec-check -> builder-critical -> reviewer-critical.

## Checked 2026-12-01 (ClaudeWorkOne): quotation + invoice logic before Rosalyn's quotes
- Code review of totals, tax, discount, numbering, quote statuses, quote -> invoice, zero-total invoices, send path and the
  quote PDF: no money defect found. Pure suites pass (billing 86, pdf 34, email 255, automation 97, clients 78, reports 143,
  catalog 98). Live data NOT checked (live DB read refused; exports are off-limits): owner checks Rosalyn's figures on screen.
- PATCH shipped: "Add licence subscription" refuses to add the monthly fee when the business's currency differs from the
  document's (the client's currency is never synced from the business). Reviewer-critical PASS.
- Owner 2026-12-01: Rosalyn's has a once-off "system for life" option. The panel has no lifetime licence (extend max 60
  months; no lifetime plan). Today: a once-off line with "extend licence" 0, then paid_until 2100-12-31 by hand once paid.
  Building a real lifetime type = FEATURE, owner's decision.
- LATER: recurring.php's add-sub has no currency guard; accepted/declined/expired quotes stay fully editable; convert is
  allowed from declined/expired; nothing marks quotes expired; with MAIL_TEST_TO set a quote still turns "Sent".

## Waiting on the owner
- The Assistant (AI): add a catalog plan for the add-on (price is the owner's call), then do the first real send
  (business > Manage the Assistant) and check "Sent" turns Done and "At the hotel now" fills in.
- Super Admin on the panel: look at the staff page after the hotels' next check-in.

## Plan prices (set 2026-11-10 at the owner's request, live data, audited; the owner can change them on the Catalog page)
| Plan | Price (MWK) |
|---|---|
| PMS licence, monthly | 150,000 a month |
| IT Support, monthly | 200,000 a month |
| Website hosting, monthly | 35,000 a month |
| Website maintenance, monthly | 75,000 a month |
| PMS licence, yearly | 1,500,000 a year (about 2 months free) |

The annual discount setting is still 0%.

## Tests
- Owner 2026-11-21: no guard on the panel's database connection (DB tests are needed always), so the panel has no
  `.claude/LIVE_TARGETS`.
- Pure, safe anywhere: `for f in scripts/tests/*_test.php; do php $f; done` (18 suites, all passing on 2026-11-11).
- On the live DB, in a single rolled-back transaction, `cp_*` tables only:
  - `php scripts/tests/clients_test.php --db` (114)
  - `php scripts/tests/trials_test.php --db` (270)
  - `php scripts/tests/hms_test.php --db` (107)
  - `php scripts/tests/ai_test.php --db` (144; never calls a real AI provider)

## How the HMS staff feature works (short)
1. The owner queues a change on `staff.php`. It goes into `cp_hms_commands`, and the panel nudges the HMS
   (`api/licence-ping.php` on the hotel).
2. The HMS checks in. The signed answer carries up to 10 pending changes. A change not picked up within 14 days lapses
   and is never applied late.
3. The HMS runs only change ids above `site_settings.licence_staff_done_id`, and only from an answer issued in the last
   2 hours. It protects the last active admin.
4. The HMS POSTs its results, the staff list and the roles/permissions catalogue to `api/hms-staff.php`. That endpoint
   uses the same tenant + key + domain check as the licence.
5. The page shows each change as Waiting → Sent → Done / Not done.
