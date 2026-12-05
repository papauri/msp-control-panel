# Plan: Sales department moves into the MSP control panel (2026-12-04)

GOAL: The ProManaged Proposals sales app (repo papauri/promanaged-marketing-engine, source commit b706853) runs inside the
licence panel: panel sign-in, panel sidebar, panel look, one organisation. Phase 1 moves the screens in with the data
still in JSON files. Later phases re-skin the screens one at a time, add the "Brands we market" list, turn a won lead into a
panel Client + Quotation, and move the JSON data into MySQL.

Labels: FEATURE (owner's words 2026-12-04: "add the promanaged proposals sales dept to be exactly like into the MSP
controller ... so it really feels like one organisation"). The owner's answers 1-4 of 2026-12-04 settle the depth,
departments, helpers and businesses (see the brief in the session).

## NON-NEGOTIABLE (owner 2026-12-04): "Do not mess anything we have already set up about our msp"
The merge is ADDITIVE to the panel.
- Nothing changes in the existing panel's behaviour, data, `cp_` tables, sign-in flow, users, licensing/API endpoints,
  billing, emails, Outbox, automations, cron, settings keys or `.env` names.
- Only two kinds of edit to existing panel files are allowed:
  1. The sidebar entries in `app/view.php` (the `$groups` and `$icons` arrays inside `view_head`, ~lines 118-130).
  2. CSS, added as a NEW file scoped under one wrapper class so it cannot restyle existing pages. `public/assets/app.css`
     is NOT edited.
- Every other edit goes in NEW files: the sales/ folder, the new public entry files, public/assets/sales/ and new tests.
- Each task's "Existing panel files touched" line says which existing files it changes. It is "none" for every task
  except S9.
- Each phase ends with a gate. All existing pure suites in `scripts/tests/` must pass. The command
  `git diff --name-only --diff-filter=M origin/main` must list only `app/view.php` (and the docs `STATUS.md` and
  `.claude/PROJECT.md`). The existing pages must render the same as the baseline taken before the deploy (task P0.3).
- Sales tables, when they come in Phase 6, use their own prefix `sl_` and their own new migration files. An existing
  `cp_` table is never altered.
- Existing panel functions such as `client_save` (`app/clients.php`:135) and `billing_doc_save` (`app/billing.php`:1001)
  may be CALLED by new sales code but never edited. If one does not fit, stop and ask the owner.

## Facts this plan rests on (checked 2026-12-04)
- Panel boot: `app/bootstrap.php` loads `.env` from the panel root only (`env_load(APP_ROOT . '/.env')`).
  `web_boot()` sends the CSP `default-src 'self'` (bootstrap.php:68), so it blocks inline `<script>`, `style=""` and
  `on*=` handlers.
- `auth_require()` (`app/auth.php`:361) redirects to `login.php` by a relative path, so sales entry files must sit at
  the top of `public/`.
- `view_head()` links the relative path assets/app.css (`public/assets/app.css`) and has no hook for an extra stylesheet.
- `view_nav_current()` takes the script basename and highlights only exact href matches. One entry FILE per sidebar link
  therefore highlights correctly with no change to that function.
- Sessions: the panel uses `mspcp_sid`, SameSite=Strict, `storage/sessions`. Only two sales session keys clash with the
  panel's:
  - `$_SESSION['flash']`: the panel keeps a list of `[type,msg]`; sales keeps one pair. They must be separated.
  - `$_SESSION['csrf']`: the same key and the same meaning, so it is shared through `csrf_token()`.
  No other sales key (abrand, draft, bwiz, who, pm_user, oauth2state ...) is used by the panel.
- No PHP function or class name clashes. Every sales function except a handful of JS names is `pm_*`; the only sales
  class is `PM_PDF`. Sales constants are `PM_*`.
- Duplicate libraries:
  - The sales app needs Composer: tcpdf, phpmailer, anthropic-ai/sdk. Its vendor folder is NOT in git (0 tracked files).
  - The panel vendors its own `lib/tcpdf` and `lib/phpmailer` and loads them lazily (`app/pdf.php`, `app/mailer.php`:125).
  - Loading both copies of TCPDF or PHPMailer in one request is a fatal error. Rule: a sales request never requires
    `app/pdf.php`, `app/mailer.php` or `app/billing_mail.php`, and a panel request never loads sales/vendor.
- Sales `.env`:
  - `pm_env()` reads PM_ROOT/.env (override `PM_ENV_FILE`). With the sales code at sales/, its secrets live in
    sales/.env, a separate file, so none of its names (SMTP_HOST, APP_URL, CRON_KEY, FB_*, ...) clash with the panel's.
  - `PM_DATA_DIR` / `PM_OUT_DIR` are read only through `getenv()`, and a missing folder silently falls back to the bundled
    data/ (`ProManaged Proposals/lib/store.php`:10-14). This must change.
- The sales `index.php` is one 2867-line file with its own `<!doctype>` (line 2485), topbar and rail (2498) and scripts
  (2856-2857). It has 49 literal `index.php` references in 30 files (`pm_redirect` included), 336 relative `?tab=`
  links (these keep working under any entry file name) and 12 assets/ references.
- Inline code in the sales screens: 158 `style="` attributes, 67 `on*=` handlers and 5 inline `<script>` blocks.
- Pages and buttons can start background runs with exec/popen/proc_open (`ProManaged Proposals/lib/agents.php`:2394-2408,
  `ProManaged Proposals/lib/engage.php`:1305, `ProManaged Proposals/lib/relearn.php`:67, `ProManaged Proposals/lib/swarm.php`:66,
  `ProManaged Proposals/lib/brand_launch.php`:229). A GET also writes data once (`pm_tm_fix_once`,
  `ProManaged Proposals/lib/tm_email.php`:386).
- Public no-sign-in endpoints: `wa.php`, `fb_connect.php`, `shop.php`, `enquire.php`, `media.php` (Instagram fetches),
  `doc.php` (links already sent in emails and WhatsApp), `sign.php` (dropped with billing) and `cron.php?key=`.
  `fb_connect.php` keeps its state in the data store, not the session, so the panel's Strict cookie does not break it.

## Safety for every task (all phases)
- The panel is LIVE, and this PC's panel `.env` points at the LIVE panel database (`.claude/DEPARTMENTS.md` Step 0).
  Do not run `php -S`, any script that calls `db()`, or `--db` suites. Use `php -l`, the pure suites and
  `.claude/tools/panel-act.mjs` text/shot (read-only GETs) after a deploy.
- Never run the sales cron, run_agents, send_due, poll_run, social_run or agent_worker. Never press a send / publish /
  "run the team" button. Never put real keys into a test env file.
- Every new sales test sets `PM_ENV_FILE` to an existing EMPTY temp file and `PM_DATA_DIR` / `PM_OUT_DIR` to existing
  temp folders. It asserts `PM_DATA` equals that temp folder BEFORE anything else runs (otherwise exit 1). With no keys,
  mail, WhatsApp, Facebook, X and AI calls are all off.
- On the live panel, Phase 1 ships DORMANT. sales/.env does not exist (or has no keys) and sales/data is empty until the
  owner's cut-over, so nothing in the sales area can send or spend.
- Never copy the sales data/, output/, .env, deploy/ (packages that hold `.env` and data) or `.claude/` into
  the panel repo. Never print the sales `.env`.

## DONE WHEN (Phase 1)
- [ ] Every sales screen except the billing ones opens only after the panel sign-in (cp_admins + 2-step code). The
      sales sign-in page and the sales accounts are gone from use.
- [ ] The panel sidebar shows a Sales group and a Marketing group, and Settings shows "Sales settings". Each link
      highlights when open, and the crumb shows "Sales / Leads" and so on.
- [ ] Sales screens render inside `view_head` / `view_foot` with the panel fonts and colours. Sales CSS is scoped
      under `.sales-app`.
- [ ] New proposal, History, Template and prices, and online signing cannot be reached.
- [ ] The sales secrets live in sales/.env. The data folder is set there and refuses to start if missing (no silent
      fallback).
- [ ] The gate passes: all 25 existing pure suites plus the new sales suites report 0 failed. The diff of existing files
      is only `app/view.php` and docs. The existing pages match the P0.3 baseline apart from the new sidebar links.

## PHASE 0: preparation (no code)
| # | What | Files (exact) | Risk | Owner | Depends | Proof (command -> expected) |
|---|---|---|---|---|---|---|
| P0.1 | Spec check of S4 (sign-in bridge), S5 (entry files + sales-only CSP) and S3 (data folder). Fable per RULES (auth build). Writes any blockers into this plan. | this plan; `app/auth.php`; `app/bootstrap.php`; `ProManaged Proposals/lib/auth.php`; `ProManaged Proposals/lib/store.php` | CRITICAL (access, security) | spec-check | none | the report says PASS or lists its blockers, and the blockers are written into S3-S5 |
| P0.2 | Read-only audit of what a sales GET does: which tabs/views write files, spawn (exec/popen/proc_open), self-curl, or call mail/WhatsApp/Facebook/AI on load. Also list every reader of pm_template(), PM_PDF, PM_REC and pm_sign_link, and every index.php / assets/ reference with file:line. List what requires the files S1 leaves out (ensure_server.php, router.php, sign.php, schedule_agents.*). Report only. | `ProManaged Proposals/index.php`; `ProManaged Proposals/lib/` | NORMAL (read only) | scout | none | the report lists file:line for each item; S6, S7 and S10 briefs carry it |
| P0.3 | Baseline of the existing pages BEFORE any deploy: save the read-only text of index.php, tenant.php, clients.php, invoices.php, reports.php, outbox.php, automations.php, settings.php, users.php and guide.php from the live panel into the session scratchpad (never into git). | `.claude/tools/panel-act.mjs` | NORMAL (read only, live GET) | main session | none | `node .claude/tools/panel-act.mjs text index.php invoices.php outbox.php settings.php users.php` -> page text printed, saved to scratch |

## PHASE 1: the sales screens live inside the panel (ships DORMANT; one feature)
Folder layout (all NEW; NEW paths are written without backticks in this plan):
- sales/: the sales library and screens from b706853, outside `public/`. The root `.htaccess` already sends every
  request into `public/`, so nothing in sales/ can be served. sales/.htaccess (Require all denied) is added as a second
  guard.
- sales/.env, sales/data/ and sales/output/: git-ignored by a NEW sales/.gitignore. The panel `.gitignore` is not
  edited.
- sales/panel/entry.php: the one front controller library that the public entry files require.
- Public entry files at the top of `public/`, so login.php and assets/app.css (`public/assets/app.css`) resolve. Each is
  3 lines (define the page key, require sales/panel/entry.php):
  - sales.php: Overview (tab=home)
  - sales-leads.php: Leads (tab=agents)
  - sales-mailbox.php: Mailbox
  - sales-whatsapp.php: WhatsApp
  - sales-targeting.php: Targeting and messages
  - social.php: Social department pages
  - brand.php: Brand department pages
  - insights.php: Insights department pages
  - sales-audit.php: the sales Audit department
  - sales-settings.php: the sales Operations sections plus "Add a business"
- public/assets/sales/: the web copies of the sales CSS/JS/fonts/logos. sales/assets stays for server-side reads (PDF and
  email logos).

| # | What | Files (exact) | Existing panel files touched | Risk | Owner | Depends | Proof (command -> expected) |
|---|---|---|---|---|---|---|---|
| S1 | Copy the sales code from `ProManaged Proposals` (commit b706853; record the hash in NEW sales/SOURCE.txt) into NEW sales/.<br>Copy: index.php, lib/, assets/, cron.php, wa.php, fb_connect.php, shop.php, enquire.php, media.php, doc.php, composer.json, composer.lock, MARKETING.md, UI.md.<br>Do NOT copy: data/, output/, vendor/, deploy/, plans/, .env, .claude/, sign.php, router.php, start.bat, schedule_agents.bat, schedule_agents.ps1 (no .ps1 on this device) or ensure_server.php.<br>Add NEW sales/.gitignore (data/, output/, .env, .env.*, *.lock, *.log, *.stamp, backup/, assets/*signature*) and NEW sales/.htaccess (Require all denied).<br>No code edits in this task. | NEW sales/ (whole folder) | none | CRITICAL (people's data, security: must not carry data or secrets) | builder-critical | P0.1 | "git status --porcelain sales" -> no path under sales/data, sales/output or sales/vendor, and no .env; `git diff --name-only --diff-filter=M origin/main` -> empty |
| S2 | Dependencies: "composer install --no-dev --no-scripts" in sales/ from the copied lock file, then commit sales/vendor (panel convention: no Composer on the host; cPanel deploys by pull). Take vendor/ out of sales/.gitignore for this.<br>NEW test sales_vendor_test.php:<br>- In one process, loading sales/vendor/autoload.php gives Anthropic\Client, PHPMailer and TCPDF.<br>- It greps that no sales file requires `app/pdf.php`, `app/mailer.php` or `app/billing_mail.php`.<br>- It greps that no app/ or public/ file outside the sales entries requires sales/vendor.<br>If the shared pre-commit check flags anything in vendor, never use --no-verify: stop and return to the owner (Q2). | NEW sales/vendor/; NEW scripts/tests/sales_vendor_test.php | none | CRITICAL (integrations: AI SDK, mail library) | builder-critical | S1 | "php scripts/tests/sales_vendor_test.php" -> "0 failed" |
| S3 | Sales config and data folder, in sales/lib/store.php (the copy of `ProManaged Proposals/lib/store.php`):<br>- Read PM_DATA_DIR / PM_OUT_DIR from sales/.env, then getenv.<br>- If one is set but the folder is missing, stop with a plain error page. Never fall back to the bundled data folder.<br>- When unset, use sales/data and sales/output, created 0700 with a deny .htaccess.<br>NEW sales/.env.example lists the key names only (no values). It notes that USER_* and APP_PASSWORD are no longer used and that APP_URL is the panel address (one base for every link; see C1).<br>NEW test sales_config_test.php checks:<br>- PM_DATA equals the temp folder.<br>- A missing folder is refused.<br>- The panel env() does not see a sales key, and pm_env() does not see a panel key (two temp env files). | sales/lib/store.php; NEW sales/.env.example; NEW scripts/tests/sales_config_test.php | none | CRITICAL (data integrity, state, security: secrets) | builder-critical | S1, P0.1 | "php scripts/tests/sales_config_test.php" -> "0 failed" |
| S4 | Sign-in bridge (panel mode = constant PM_PANEL, set by entry.php):<br>- pm_auth_gate() does nothing, because the entry already ran auth_require(db()).<br>- pm_user() returns the signed-in panel admin as name = email, role admin, all brands. So pm_user_is_admin() is true, pm_user_brands() is all brands and pm_auth_brand_gate() allows every brand.<br>- pm_user_write() and pm_auth_action() refuse, so nothing writes USER_ lines to any .env, and the sales sign-in page cannot be reached.<br>- In panel mode, the sales session_set_cookie_params / session_start (sales index.php lines 9-10) do not run; the panel session_boot() is the only session.<br>- $csrf = csrf_token() (the shared key).<br>- The sales $_SESSION['flash'] is renamed to $_SESSION['pm_flash'] in every use (4).<br>NEW test sales_auth_test.php: pure, with $_SESSION stubbed and no db(). | sales/lib/auth.php (copy of `ProManaged Proposals/lib/auth.php`); sales/index.php (top ~1-50); every sales file using the flash key; NEW scripts/tests/sales_auth_test.php | none | CRITICAL (access, security, state) | panel-security-lead | S3, P0.1 | "php scripts/tests/sales_auth_test.php" -> "0 failed" (asserts the admin mapping, write refused, no session_start, flash key is pm_flash, panel flash untouched) |
| S5 | Entry files, routing and sales-only CSP. NEW sales/panel/entry.php:<br>- Boot: require `app/bootstrap.php`; web_boot(); auth_require(db()); define PM_PANEL; point error_log at a sales log (logs/sales.log), so sales warnings stay out of the panel `logs/app.log` that the queued health page reads.<br>- Then send a sales-only CSP header that replaces the panel's for these pages only. The precedent is `app/send_preview.php`:110. Draft: script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; form-action 'self' (plus the Facebook connect hop if P0.2 finds that it posts and then redirects); frame-ancestors 'none'. panel-security-lead sets the final value. L4 brings it back to the panel's strict one.<br>- A route map: tab/view/section -> the entry file that owns it. A GET to a tab owned by another entry gets a 302 to that entry with the same query, so relative ?tab= links still highlight the right sidebar link.<br>NEW public entry files (list above).<br>NEW test sales_route_test.php: every pm_ui_nav() href outside the Proposals group maps to exactly one entry, and no entry name is already used in `public/`. | NEW sales/panel/entry.php; NEW public/sales.php, public/sales-leads.php, public/sales-mailbox.php, public/sales-whatsapp.php, public/sales-targeting.php, public/social.php, public/brand.php, public/insights.php, public/sales-audit.php, public/sales-settings.php; NEW scripts/tests/sales_route_test.php | none | CRITICAL (access, security) | panel-security-lead | S4 | "php scripts/tests/sales_route_test.php" -> "0 failed"; "php -l public/sales.php" -> no syntax errors |
| S6 | Links and assets:<br>- Replace the 49 literal index.php references (30 files; list from P0.2) with the owning entry file. pm_redirect uses the S5 route map.<br>- Links inside outgoing staff emails use APP_URL + the entry file.<br>- Move the 12 web assets/ references to assets/sales/, and copy the web files (app.js, ui.js, fonts, logos) into NEW public/assets/sales/.<br>- Server-side reads (PM_ROOT/assets) stay on sales/assets. | sales/ files from the P0.2 list; NEW public/assets/sales/ | none | CRITICAL (outbound messages: links in staff emails) | builder-critical | S5, P0.2 | "grep -rn index.php sales --include=*.php --include=*.js --exclude-dir=vendor" -> no match; "php scripts/tests/sales_route_test.php" -> "0 failed" |
| S7 | Page shell. In panel mode, the sales index.php output (lines ~2485-2500 and ~2856-2867) becomes:<br>1. view_head(department page title), then a stylesheet link to assets/sales/sales.css, then a div with class sales-app.<br>2. A page head (view_page_head) with the business switcher (pm_ui_biz_menu, all brands).<br>3. One in-page tab strip with that department's own pages from pm_ui_nav(). The sidebar holds only the department links.<br>4. The body, the sales JS, the closing div and view_foot().<br>The sales topbar and rail are dropped in panel mode.<br>The body is split from the shell (a pm_panel_body() function), so a test can render the body without db().<br>NEW test sales_render_test.php renders every non-billing tab/view body with an empty env and a temp data folder, and checks: no PHP warning, no doctype, no index.php link.<br>NEW test sales_shell_test.php loads only `app/view.php` (it has no requires) with stubs for db(), rt_open_count(), csrf_field() and flash_take(). It renders view_head for each sales entry name (shell + highlight + crumb) and catches type errors from the strict_types sales code calling panel functions. | sales/index.php; sales/lib/ui.php; NEW scripts/tests/sales_render_test.php; NEW scripts/tests/sales_shell_test.php | none | CRITICAL (live system; screens) | ui-builder | S6 | "php scripts/tests/sales_render_test.php" and "php scripts/tests/sales_shell_test.php" -> "0 failed" |
| S8 | Sales CSS on panel tokens. NEW public/assets/sales/sales.css is the sales app.css with:<br>- every rule scoped under .sales-app;<br>- colours, font, radii and spacing mapped to the custom properties already in `public/assets/app.css` (read only);<br>- the html/body/topbar/rail rules dropped;<br>- solid surfaces, one accent, no gradients or glows (RULES UI).<br>NEW test sales_css_scope_test.php: every selector starts with .sales-app; no html, body or :root rules; no gradient. | NEW public/assets/sales/sales.css; NEW scripts/tests/sales_css_scope_test.php | none (`public/assets/app.css` is NOT edited) | CRITICAL (live system; screens) | ui-builder | S7 | "php scripts/tests/sales_css_scope_test.php" -> "0 failed" |
| S9 | Sidebar, the only edit to existing panel code, in `app/view.php`:<br>- After the Billing group, insert two groups. "Sales": sales.php Overview, sales-leads.php Leads, sales-mailbox.php Mailbox, sales-whatsapp.php WhatsApp, sales-targeting.php Targeting and messages. "Marketing": social.php Social, brand.php Brand, insights.php Insights, sales-audit.php Sales audit (named so it is not confused with the panel's "Audit log").<br>- Add sales-settings.php "Sales settings" at the end of the Settings group.<br>- Icons use EXISTING view_icon names only.<br>No other line of view.php changes: not view_nav_current, not view_head's markup. | `app/view.php` ($groups / $icons only) | `app/view.php` | CRITICAL (live system: shared page shell) | ui-builder | S5 | `php -l app/view.php` -> no errors; `git diff -U0 origin/main -- app/view.php` -> only the $groups / $icons lines change; "php scripts/tests/sales_shell_test.php" -> "0 failed" (adds: for every EXISTING panel page name, every existing sidebar link is present in the same order with the same highlight and crumb) |
| S10 | Billing out (hide, not delete). In panel mode:<br>- The Proposals group (New proposal, History, Template and prices) leaves pm_ui_nav().<br>- A GET of tab=proposal/history/template shows a short note, "Proposals and quotations now live in Billing", linking to invoices.php.<br>- Every POST action for proposal send, template save, line wording and history remove is refused.<br>- The sign link (pm_sign_link) returns ''.<br>Library deletion waits for L2, after the P0.2 reader list (onepager uses PM_PDF; pm_template may feed emails). | sales/index.php; sales/lib/ui.php; sales/lib/store.php; scripts/tests/sales_route_test.php (from S5) | none | CRITICAL (money: proposal prices; outbound messages: proposal emails) | builder-critical | S7 | "php scripts/tests/sales_route_test.php" -> "0 failed" (adds: billing GET -> note, billing POST -> refused, no Proposals group) |
| S11 | Sales settings fold-in. sales-settings.php shows the sales Operations sections: Business details, Email, Connections, Health and backups, Currencies, plus "Add a business".<br>- The "Team" account editor is hidden and refused in panel mode (panel Users owns accounts).<br>- Check that Email and Connections save only to sales/.env or sales/data, never the panel `.env`.<br>- `public/settings.php` is NOT edited. | sales/lib/view_ops_team.php, sales/lib/settings_save.php, sales/lib/view_ops_connections.php, sales/lib/ui.php (copies of `ProManaged Proposals/lib/view_ops_team.php`, `ProManaged Proposals/lib/settings_save.php`, `ProManaged Proposals/lib/view_ops_connections.php`) | none | CRITICAL (security: secrets and accounts; integrations) | builder-critical | S4, S5 | "php scripts/tests/sales_auth_test.php" -> "0 failed" (adds: team actions refused; a settings save writes only under the temp sales folder) |
| S12 | Phase 1 gate and review:<br>1. reviewer-critical on the whole diff (risk-route.mjs).<br>2. All 25 existing pure suites (php scripts/tests/NAME.php each, none with --db) plus the 7 new sales suites.<br>3. Commit and push. Phase 1 ships DORMANT: no sales/.env on the host and an empty sales/data.<br>4. After the owner's Update from Remote, panel-act text of the P0.3 pages is compared with the baseline: only the new sidebar links differ. Text and shots of sales.php, social.php and sales-settings.php show the empty sales screens inside the panel. | all of the above | `app/view.php` | CRITICAL (live system) | reviewer-critical, then main session | S1-S11 | `git diff --name-only --diff-filter=M origin/main` -> `app/view.php` (+ docs); every suite "0 failed"; after deploy `node .claude/tools/panel-act.mjs text index.php invoices.php outbox.php settings.php users.php` -> same text as P0.3 apart from the sidebar |
| S13 | Docs:<br>- Add the sales area to `.claude/PROJECT.md` (critical areas for sales/) and to `STATUS.md` (a section for this merge with its next step).<br>- Add an index line to `../STATUS.md` (Proposals moving into the panel).<br>- Add a sales row to `.claude/DEPARTMENTS.md` routing only if the owner wants a sales lead (Q8). | `.claude/PROJECT.md`; `STATUS.md`; `../STATUS.md` | none (docs) | NORMAL | docs-keeper | S12 | `node ../AI-Setup/scripts/check-paths.mjs .claude/PROJECT.md` -> all found |

## PHASE D: all sales storage in the panel database (owner 2026-12-06; runs BEFORE Phase C; replaces L7)
Owner 2026-12-06: "I dont want tasks ad data saved locally but in our database istead. That way I dot have to migrate
data folders since they are sitting behind a db". FEATURE (owner's words). Owner answers 2026-12-06:
- Everything goes in the database: records (the 109 JSON stores via pm_load/pm_save/pm_update), tasks (job queue,
  schedules, run state, stamps, heartbeats), AND files: pictures, PDFs, uploaded logos/signatures/hero images
  (today in sales/data/*, sales/output/ (PM_OUT) and the run-time writes into sales/assets). No sales folder on the server.
- START FRESH: no import of the old copy's data. The panel's sales area starts empty; the old copy's data stays where it
  is as an archive. (So O3 is dropped; O4 still copies the .env keys; C2's doc/media redirects lose their purpose because
  old ids will not exist: re-decide C2 in Phase C.)
- Owner 2026-12-06: "You are going to use the same database as msp": the sales tables live in the panel's own database
  (the one db() opens from the panel .env), through the panel connection. No separate sales database, no sales DB
  settings in sales/.env, and no separate test database.
- Testing: the panel DB is LIVE. Builds are proven by pure suites (fake PDO / file backend in temp folders) and php -l.
  Any test that writes real rows (e.g. a locking check on MySQL) runs only with the owner's OK for that exact run, on
  throwaway rows/tables it removes; the first live use after the migration is a read-only smoke check.
Design (to be planned by planner, spec-checked before any build: migration build = Fable spec-check per RULES):
- Swap storage at the chokepoints: pm_load / pm_save / pm_update (sales/lib/store.php:57-160) on one generic table
  (e.g. sl_store: name PK, data LONGTEXT JSON, updated_at, version); a small file API (sl_files: path PK, mime, bytes
  LONGBLOB, size, updated_at) replacing every direct PM_DATA / PM_OUT / PM_ROOT.'/assets' write and read (grep: ~104
  PM_DATA uses in 34 files, 13 PM_OUT, asset writes listed in P0.2 section 1); named locks via GET_LOCK replacing flock.
- INVARIANT: pm_update keeps its no-lost-update guarantee (row lock in a transaction, or GET_LOCK; the row must exist
  before it is locked). Note pm_load writes defaults on a miss, so a GET inserts rows.
- A backend switch behind the chokepoints: the 9 pure suites keep the file backend in temp folders; a new DB suite runs
  against the declared test DB only.
- Daily JSON backups / archive (sales/data/backup, archive) are replaced by the panel's database backups.
- Media serving: sales-image.php / doc / media read from sl_files. Mind max_allowed_packet (no file today > 8 MB).
- New migration file(s) after 020 (CREATE TABLE only, sl_ prefix, no cp_ change); the owner sees the exact SQL and OKs it
  before it runs on the live DB; then `php scripts/export-db.php` (it exports cp_* only into the git-ignored database/;
  sl_ rows hold people's data and blobs: keep them out of that export unless the owner asks).
- Sizes: measure on the live copy only, never from this laptop's dev copy (its data/ is a dev copy: never import it).

### PHASE D build plan (planner 2026-12-06)
Ships DORMANT like Phase 1 and runs BEFORE Phase C. Where the Design bullets above differ, this build plan wins: there is
no test DB, and the DB suite uses a fake PDO. Line numbers are from HEAD 09e1b40 (2026-12-06). Builders re-grep
before they edit, because lines move. sales/index.php is 2524 lines now (not 2867).

DESIGN DECISIONS (D0 spec-check confirms or changes them before any build):
1. One way in: a stream wrapper.
   - 564 file calls in 69 sales files reach the data through paths built from PM_DATA / PM_OUT and helper folders
     (pm_social_dir, pm_ai_cache_dir, pm_talk_file, pm_kit_dir, pm_ta_dir, PM_REC ...). Rewriting each one by hand is
     too big and too easy to miss.
   - NEW sales/lib/storage.php registers a stream wrapper `sl://`. PM_DATA = 'sl://data', PM_OUT = 'sl://out', and a
     new PM_ASSETS = 'sl://assets' (the pictures written at run time).
   - Through it, these work unchanged: file_get_contents, file_put_contents, fopen (r/w/a/c/x and +), file(), is_file,
     is_dir, filemtime, filesize, touch, unlink, rename, copy, mkdir (does nothing), rmdir, scandir, readfile, sha1_file,
     getimagesize, imagepng/imagejpeg output and imagecreatefrom*. A pure probe on 2026-12-06 (PHP 8.3, in-memory
     wrapper, scratchpad only) checked each of them.
   - The probe also showed what does NOT work through a wrapper. Each such site is rewritten (see the CALL-SITE LIST):
     - glob() returns [] with no warning. Replace with pm_glob($pattern, $flags), which gives the same results on
       both backends and supports GLOB_BRACE.
     - file_put_contents(..., LOCK_EX) without FILE_APPEND fails ("Exclusive locks may only be set for regular
       files"), and with @ it fails silently. Drop LOCK_EX: a wrapper write is one atomic row write on close.
     - realpath() returns false. Use plain name checks instead.
     - flock(): each of the 35 becomes pm_lock() (decision 4). They are explicit, so a reviewer sees each one.
     - stream_lock is a no-op that returns true. file_put_contents(..., FILE_APPEND | LOCK_EX) needs it (agents.php:582,
       :648, sx_teamaudit.php:48): the probe showed that a refusing stream_lock makes those writes fail. An append is one
       atomic CONCAT and a whole write commits atomically on close, so nothing is lost. A missed flock() is caught by
       the lint rule flock, not at run time.
     - Folders are virtual. is_dir is true for the roots, for any prefix that holds a file, and for a folder this
       process made with mkdir. An empty folder does not outlive the process.
     - Code that needs a real file on disk:
       - PHPMailer addAttachment / addEmbeddedImage (it refuses scheme:// paths): use addStringAttachment /
         addStringEmbeddedImage.
       - CURLFile: use CURLStringFile (PHP 8.1+).
       - CURLOPT_FILE: download to php://temp, then write once.
       - TCPDF Image(path): use Image('@' . bytes). TCPDF Output(path, 'F'): use Output('', 'S'), then
         file_put_contents.
       - ZipArchive addFile: use addFromString.
       - move_uploaded_file: use pm_upload_store() (is_uploaded_file, then the bytes).
       - proc_open 'file' descriptors (the swarm worker log): a temp file in sys_get_temp_dir(), deleted at once.
       - RecursiveDirectoryIterator delete: use pm_rm_tree().
   - Process scratch that never outlives one request stays in the system temp folder. It is not a sales folder and is
     deleted after use: tempnam zips at index.php:242 and sx_campaign.php:1228, and the outbound.php:716 emergency
     log (written when recording a send fails).
2. Two tables (migration 021 below).
   - sl_store: one row per record store (pm_load / pm_save / pm_update; today data/NAME.json). The JSON is kept in
     LONGTEXT so phpMyAdmin can read it.
   - sl_files: every other file by its path (data/..., out/..., assets/...), with the bytes in LONGBLOB.
   - Routing rule, in the DB backend only: a path data/NAME.json directly inside data/ (NAME = [A-Za-z0-9_.-]+) is
     the sl_store row NAME. Everything else is an sl_files row. So code that reads PM_DATA . '/leads.json' directly
     (outbound.php:30, brand_delete.php:107, sx_bank.php:286 ...) sees the same row as pm_load('leads').
   - A rename across the two tables (temp file + rename, store.php:774) runs as one short transaction in the backend.
3. Backend switch (proposal and reasons).
   - pm_store_backend() is 'dir' ONLY when PHP_SAPI is 'cli' AND the process environment (getenv, never sales/.env)
     has PM_DATA_DIR. Every pure suite already sets exactly that. In every other case it is 'db'.
   - The dir backend keeps the files in the test's temp folders (PM_DATA_DIR, PM_OUT_DIR, and assets in
     PM_DATA_DIR/_assets) behind the same wrapper. So every suite runs the wrapper and the converted call sites.
   - Why not a constant set by entry.php and by each CLI script: sales code is entered from many places. These are
     entry.php, `public/sales-image.php`, sales/cron.php, the six public files (wa, fb_connect, shop, enquire, media,
     doc; C1 shims later) and seven CLI scripts (run_agents, send_due, poll_run, social_run, agent_worker, run_launch,
     run_relearn). One missed constant would silently write folders on the server. With DB as the default, a missed
     path fails closed with a plain stop (no table, or no db()). A web request can never pick the dir backend.
   - PM_DATA_DIR / PM_OUT_DIR in sales/.env are no longer read (if present, one line goes to logs/sales.log), and
     `sales/.env.example` drops them. In DB mode no folder is ever created under sales/: the mkdir in pm_store_dir()
     runs only for the dir backend.
4. Locks: pm_lock(string $name, int $wait): bool, pm_unlock($name) and pm_with_lock($name, $wait, $fn).
   - DB backend: GET_LOCK / RELEASE_LOCK on the panel connection. MySQL lock names are server-wide (every database on
     the host shares them), so the name is 'sl.' + DB_NAME + '.' + name, or its sha1 when longer than 64 characters.
     Dir backend: flock on PM_DATA_DIR/.locks/NAME.lock. Before the D12 switch, pm_lock flocks the same
     PM_DATA/NAME.lock file as today.
   - Name rule (keeps today's sharing): the lock file PM_DATA/X.lock becomes pm_lock('X'). pm_update($name) locks
     $name, so pm_leads_save ('leads', agents.php:223) and pm_log_push ($name, agents.php:282) still exclude a
     pm_update on the same store. A lock taken on a data file's own handle (the agenttalk day file, graph_guard.json,
     a ratelimit counter) becomes pm_lock('file:' + its path relative to the root).
   - Waits:
     - LOCK_EX|LOCK_NB becomes GET_LOCK(..., 0).
     - A blocking LOCK_EX waits at most 15 s on a web request and 60 s in CLI, then throws RuntimeException and
       nothing is written. pm_leads_save keeps its own 15 s.
     - Today some sites ignore flock's result (agenttalk.php:81, mail.php:124, outbound.php:40). Because pm_lock
       throws, none of them can carry on without the lock.
   - LOCK_SH reads (social.php:68) take no lock: a row read is atomic.
   - Order: the wrapper writes on fflush / fclose. In the c+ pattern (read, truncate, write), pm_unlock therefore
     comes AFTER fclose.
   - Long runs (run_agents, send_due, poll_run, the social due run, brand launch) hold GET_LOCK for the whole process.
     - GET_LOCK frees itself when the process or the connection dies, as flock does today.
     - The backend runs SET SESSION wait_timeout = 28800 on its first use in every process, CLI and web
       (pm_agents_run_here runs a whole run in a web shutdown function, agents.php:2400), so a long AI call does not
       drop the connection.
     - There is no silent reconnect. If the connection goes, the next DB call throws, the run stops and the next cron
       run carries on.
     - Every send takes the mail_send lock first (mail.php:123), so a run that lost its connection cannot send again.
     - A lease table (sl_locks) was considered and dropped: it leaves stale locks after a crash, and it needs
       heartbeat edits inside the send loops.
   - No transaction is ever left open on the shared panel connection. The only transaction is rename's short one.
5. The chokepoints (`sales/lib/store.php`:57-160).
   - pm_update = pm_with_lock($name, read, $fn, write). The INVARIANT is kept (no lost update), and the named lock
     needs no row to exist.
   - pm_load on a miss:
     - It builds the default, writes it only if absent (DB: INSERT IGNORE; dir: fopen 'x'), then reads it back.
     - Two first visits at the same time end on one row, and a pm_update that won the race is never overwritten by
       a default.
     - Inserts during a GET are accepted: they are the same empty defaults Phase 1 already wrote as files. The first
       live page open is owner question Q-D3.
   - pm_save:
     - One write: INSERT ... ON DUPLICATE KEY UPDATE data, version = version + 1, mtime.
     - The temp file + rename and the daily backup copies go (owner: backups are the database's).
     - A row with unreadable JSON stops with a plain error. There is no restore from a backup.
6. Limits.
   - One file is at most 8 MB (no file is bigger today). A bigger write throws a plain error before any SQL.
   - A store row is at most @@max_allowed_packet minus 1 MB (read once per process).
   - A path is at most 190 characters (the primary key).
   - D1's read-only check prints @@max_allowed_packet, @@wait_timeout and VERSION() before go-live. If the packet
     limit is under 16 MB, the file limit drops to the packet limit minus 1 MB and the owner is told.
7. Media.
   - `public/sales-image.php` serves the sl_files row assets/NAME first. If there is none, it serves the committed
     file in sales/assets (logo.png, travel_logo.png, travel_favicon.png: read-only, part of the code).
   - The row is read into memory (8 MB at most) and sent with Content-Length and the existing nosniff header. The name
     rules stay as they are today (no svg).
   - Downloads (index.php:383 PDF, doc.php, media.php) read through the wrapper (readfile works).
   - The fonts in sales/assets/fonts stay committed files, because imagettftext needs real paths.
8. Backups. The panel backups do NOT cover sales.
   - backup_panel_run (`app/backup.php`:272) dumps only the tables that dbexport_tables (`app/dbexport.php`:16,
     SHOW TABLES LIKE 'cp\_%') finds, and neither file may be edited.
   - With the daily sales JSON backups and the weekly archive gone, sales has no backup of its own until D14 (owner
     question Q-D1).
   - The weekly archive and "restore one file" in Sales settings > Health and backups are switched off in DB mode.
     They need folders and ZipArchive files.
9. db() for CLI and public entries.
   - In DB mode, when db() does not exist yet, storage_db.php requires `app/bootstrap.php`. It has no output and no
     session. `app/mailer.php` and `app/pdf.php` load lazily, so the vendor rule holds.
   - It then points error_log at logs/sales.log, as entry.php does, and sets the sales time zone again
     (Africa/Blantyre, `sales/lib/store.php`:7). bootstrap.php sets APP_TZ, and the send windows in outbound.php depend
     on the sales zone. Web requests are not affected: entry.php boots first.
   - No CLI script is edited for this.
10. Order on the live system.
   - The migration (owner OK) runs BEFORE the D12+ code is pushed.
   - If code is pushed before the tables exist, a sales page stops with the plain page "The sales storage tables are
     missing" (error 1146 is caught and logged). It never touches disk.
   - Commit per task. Push D2-D11 only together with D12, at D16, after the migration ran.

DONE WHEN (Phase D):
- [ ] migrations/021_sales_storage.sql (NEW) holds exactly the SQL below. The owner OKd it, and it ran on the live panel DB
      before the push. `php scripts/export-db.php` refreshed database/ (cp_ tables only, so its content is unchanged).
- [ ] With the db backend, no sales code path creates or writes a file under sales/ (data, output, assets) or any
      other sales folder. sales_storage_db_test and sales_store_lint_test prove it. Sales settings > Health shows
      "Storage: panel database".
- [ ] Every site in the PHASE D CALL-SITE LIST (end of this file) is done by its task.
      "php scripts/tests/sales_store_lint_test.php" -> "0 failed".
- [ ] pm_update keeps no lost update:
      - sales_storage_test races two processes on the dir backend (200 of 200 increments).
      - sales_storage_db_test checks the order lock -> read -> write -> release, and that the lock is released when
        the callback throws.
- [ ] The 25 existing pure suites, the 9 sales suites and the new D suites all report "0 failed". No `--db` suite
      was run.
- [ ] `git diff --name-only --diff-filter=M origin/main` lists nothing outside sales/, scripts/tests/sales_*,
      `public/sales-image.php` and the docs. No cp_ table changed. `app/dbexport.php`, `app/backup.php` and
      `scripts/export-db.php` are untouched.
- [ ] The owner answered Q-D1 (backups). If the answer is yes, D14 is built and its cron line is an owner step.
- [ ] After the owner's deploy, sales-store-check.php (SELECT only) shows both tables and the limits. Then the sales
      pages open (Q-D3).
- [ ] The owner removed the Phase 1 folders sales/data and sales/output on the host (after zipping them, D16 step 8),
      and no sales folder comes back after a sales page opens.

MIGRATION SQL. D1 writes exactly this as NEW migrations/021_sales_storage.sql. The owner OKs it before it runs.
```sql
-- Sales storage in the panel database (owner 2026-12-06, .claude/SALES_MERGE_PLAN.md PHASE D). Additive: two NEW sl_ tables.
-- No cp_ table is touched. scripts/export-db.php and the panel backups read cp_ tables only, so these rows are not in them.
-- sl_store: one row per sales record store (pm_load / pm_save / pm_update, until now sales/data/NAME.json). data = the JSON text.
-- sl_files: every other sales file by its path under data/, out/ or assets/ (pictures, PDFs, job files, logs, stamps,
-- uploaded logos, signatures and hero photos). bytes = the file, at most 8 MB each (the sales code refuses bigger ones).
-- mtime = the unix time PHP gave the write (what filemtime() returns to the sales code). updated_at is for people reading the table.
-- name and path compare byte for byte (utf8mb4_bin): Logo.png and logo.png are two files, as on the Linux host.
-- Apply this BEFORE the Phase D sales code goes live: without these tables every sales page stops with a plain error.
-- No semicolons in comments or values (scripts/migrate.php splits on every semicolon).

CREATE TABLE IF NOT EXISTS sl_store (
  name VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  data LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  mtime INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sl_files (
  path VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  mime VARCHAR(100) NOT NULL DEFAULT 'application/octet-stream',
  size INT UNSIGNED NOT NULL DEFAULT 0,
  bytes LONGBLOB NOT NULL,
  mtime INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (path)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ROLLBACK (not run by scripts/migrate.php: every line here is a comment). The owner runs it by hand, one line at a time,
-- after going back to code from before Phase D. It deletes every sales record and file held in the database, so take a
-- backup first (D14 or phpMyAdmin export of the two tables). Then also remove the row '021_sales_storage.sql' from
-- cp_schema_migrations so the file is not seen as applied.
--
-- DROP TABLE IF EXISTS sl_files
-- DROP TABLE IF EXISTS sl_store
-- DELETE FROM cp_schema_migrations WHERE filename = '021_sales_storage.sql'
```
Why CREATE TABLE IF NOT EXISTS: `scripts/migrate.php` tolerates only errors 1060/1061, so a re-run after a half-applied
file would otherwise fail on 1050. Why VARCHAR(190): it is the panel's key length (cp_schema_migrations) and fits the
767-byte index limit. Why DATETIME: it is the panel convention (`migrations/001_schema.sql`). LIKE prefix scans on the
utf8mb4_bin primary key use the index; the backend escapes _ and % (paths are full of _).

Files shared by tasks (run in this order, one builder at a time):
- sales/index.php: D8 (248-249), then D9 (2499), then D10 (1885-1895).
- `sales/lib/store.php`: D9 (PM_ASSETS next to PM_DATA, 212, 217), then D12 (the rest).
- `sales/lib/social.php`: D4 (52-72), D5 (2053-2112), D6 (193, 195, 2036), D7 (137).
- `sales/lib/agents.php`: D4, then D6.
- `sales/lib/brand_delete.php`: D6, then D10.
- `sales/lib/sx_ops.php`: D6 (209-215), then D11.
- `sales/lib/sx_campaign.php`: D6, then D8.
- `sales/lib/sx_studio.php`: D6, then D9.
- `sales/lib/sx_optimise.php`: D6, then D9.
- `sales/lib/social_actions.php`: D6, then D10.
- `sales/lib/sx_sitelook.php`: D6, then D10.

Tasks D4-D11 land while PM_DATA is still a folder. The storage.php helpers accept plain folder paths as well as sl://
paths, so every suite stays green after each task. D12 flips PM_DATA to sl:// last.

| # | What | Files (exact) | Existing panel files touched | Risk | Owner | Depends | Proof (command -> expected) |
|---|---|---|---|---|---|---|---|
| D0 | Spec check (Fable, per RULES: migration build) of decisions 1-10, the 021 SQL and the D2, D3 and D12 briefs. It writes any blockers into this section. | this plan; `sales/lib/store.php`; `scripts/migrate.php`; `app/db.php`; `app/backup.php`; `app/dbexport.php`; `app/bootstrap.php` | none | CRITICAL (data integrity, state/concurrency, live DDL) | spec-check | none | the report says PASS or lists blockers; the blockers are written in here before D1-D3 start |
| D1 | Migration and read-only check:<br>- NEW migrations/021_sales_storage.sql = exactly the SQL above.<br>- NEW scripts/sales-store-check.php: CLI only (404 on web, like `scripts/migrate.php`). It requires `app/bootstrap.php` and runs SELECT only: VERSION(), @@max_allowed_packet, @@wait_timeout, SHOW TABLES LIKE 'sl\_%', and COUNT(*) and SUM of sizes per table plus the largest row. It prints them and exits 1 if a table is missing.<br>- NEW pure test sales_migration_test.php: splits 021 the way migrate.php does (strip whole-line -- comments, split on ;). It checks: exactly 2 statements, each CREATE TABLE IF NOT EXISTS sl_...; no "cp_" in any statement; ENGINE=InnoDB and utf8mb4 in each; no ; in any comment line; the ROLLBACK lines are all comments. It also checks that sales-store-check.php contains no INSERT, UPDATE, DELETE, REPLACE, CREATE, ALTER, DROP, TRUNCATE, SET GLOBAL or GET_LOCK.<br>Never run migrate.php or the check script here (owner OK at D16). | NEW migrations/021_sales_storage.sql; NEW scripts/sales-store-check.php; NEW scripts/tests/sales_migration_test.php | none | CRITICAL (live DDL, data integrity) | db-builder (review: panel-operations-lead) | D0 | "php scripts/tests/sales_migration_test.php" -> "0 failed"; "php -l scripts/sales-store-check.php" -> "No syntax errors" |
| D2 | Storage core, no DB. NEW sales/lib/storage.php, standalone (it needs no other sales file, so sales-image.php can load it):<br>- The sl:// wrapper: stream_open (r/w/a/c/x, +), read, buffered write, commit on flush and close (a failed commit THROWS, never a silent false), seek/tell/eof/truncate/stat, url_stat (quiet flag), unlink, rename, mkdir (true, does nothing), rmdir, dir_opendir/readdir, stream_metadata touch (with a time). stream_lock returns true (decision 1). mkdir is remembered for this process.<br>- The backend interface (get, put, put_new, append, delete, rename, stat, list, touch, lock, unlock) and the dir backend.<br>- Helpers, each working on plain folder paths too: pm_store_backend(), pm_store_root(), pm_glob() (GLOB_BRACE), pm_lock / pm_unlock / pm_with_lock (decision 4), pm_rm_tree(), pm_upload_store($tmp, $dest) (is_uploaded_file, skipped only under PM_TEST).<br>- Path rules: roots data/out/assets only, no "..", at most 190 characters; the 8 MB file limit.<br>NEW sales_storage_test.php (dir backend in temp folders):<br>- Every operation from decision 1, plus exif_read_data, imagewebp, FILE_APPEND with LOCK_EX, mkdir then is_dir on an empty folder, file_get_contents with offset/length, FILE_APPEND, and the c+ read-truncate-rewind-write pattern.<br>- pm_glob with braces.<br>- A failing backend makes file_put_contents throw.<br>- Two child processes race pm_with_lock on one counter (100 increments each -> 200).<br>- An NB lock is refused while held; a wait times out and throws.<br>NEW sales_store_lint_test.php: greps sales/ (not vendor) by rule (flock, glob, lock_ex, realpath, curlfile, phpmailer_path, tcpdf_path, zip_addfile, move_uploaded, proc_file, rdi_delete, writable_check, root_assets, env_dirs). Each rule has an allow-list of the exact non-data lines: social_modules.php:6 (glob of code), auth.php:141 and social_manage.php:48 (the .env writers), the fonts. "--rule=NAME" runs one rule (repeatable); "--list" prints the open sites. | NEW sales/lib/storage.php; NEW scripts/tests/sales_storage_test.php; NEW scripts/tests/sales_store_lint_test.php | none | CRITICAL (data integrity, state/concurrency) | db-builder | D0 | "php scripts/tests/sales_storage_test.php" -> "0 failed"; "php scripts/tests/sales_store_lint_test.php --list" -> every rule printed with its open sites, no PHP error |
| D3 | DB backend. NEW sales/lib/storage_db.php implements the D2 interface on db():<br>- Routing as in decision 2.<br>- Prepared SQL:<br>  - get = SELECT.<br>  - put = INSERT ... ON DUPLICATE KEY UPDATE (sl_store: version = version + 1).<br>  - put_new = INSERT IGNORE.<br>  - append = INSERT ... ON DUPLICATE KEY UPDATE bytes = CONCAT(bytes, ?), size = size + ?.<br>  - delete.<br>  - rename = one short transaction (insert into the target table, delete the source; the target is replaced).<br>  - stat.<br>  - list = a primary-key prefix range with LIKE (_ and % escaped), merged with the sl_store names for data/.<br>  - touch = an upsert of mtime (an empty row when missing).<br>  - mime from the extension.<br>- Locks: GET_LOCK / RELEASE_LOCK with the decision 4 names, released in finally; a shutdown function releases any lock still held.<br>- Boot: decision 9, including the time zone reset. SET SESSION wait_timeout = 28800 on first use in every process.<br>- Errors: 1146 -> pm_store_stop('The sales storage tables are missing: run migration 021.'). The size limits throw before any SQL.<br>NEW sales_storage_db_test.php uses a fake PDO (records the SQL and parameters, returns scripted rows; no MySQL) and checks:<br>- the routing, each statement's SQL and parameter order, and the LIKE escaping;<br>- lock names (with DB_NAME, at most 64 characters);<br>- the pm_update order lock -> read -> write -> release, and the release when the callback throws;<br>- on a miss, put_new then read-back;<br>- a 9 MB put throws with no SQL sent;<br>- 1146 -> the plain stop;<br>- with the dir backend, db() (stubbed to throw) is never called;<br>- nothing is created under sales/ (folder listing before and after). | NEW sales/lib/storage_db.php; NEW scripts/tests/sales_storage_db_test.php | none | CRITICAL (data integrity, state/concurrency, live system) | db-builder | D2 | "php scripts/tests/sales_storage_db_test.php" -> "0 failed" |
| D4 | Short locks -> pm_lock, names by the decision 4 rule:<br>- agents.php 223-262: 'leads', with its own 15 s wait kept.<br>- agents.php 282-294: $name.<br>- agents.php 630-651: 'ai_usage', NB.<br>- agenttalk.php 81-92 and 234-243: 'file:agent_talk/DAY.json'; unlock after fclose.<br>- engage.php 1012-1023: 'inbox_unmatched'.<br>- social.php 52-72: graph_guard. The writer locks 'file:graph_guard.json'; the LOCK_SH reader takes no lock. | `sales/lib/agents.php`; `sales/lib/agenttalk.php`; `sales/lib/engage.php`; `sales/lib/social.php` | none | CRITICAL (state/concurrency, data integrity) | builder-critical | D2 | "php scripts/tests/sales_store_lint_test.php --rule=flock" -> no open site left in these 4 files; the 9 sales suites -> "0 failed" |
| D5 | Run guards (one process at a time) -> pm_lock NB:<br>- run_agents.php 37-41: 'run_' + brand.<br>- send_due.php 27-29: 'send_due'.<br>- poll_run.php 18-20: 'poll'.<br>- social.php 2058-2112: 'social'.<br>- brand_launch.php 46-63: pm_launch_busy probes 'launch_' + brand (try, then release).<br>- brand_launch.php 163-196: holds it for the run.<br>The lock stays held until the process ends, as now. sales_dormant_test switches from "no social.lock file" to a spy: no pm_lock('social') call while dormant. | `sales/lib/run_agents.php`; `sales/lib/send_due.php`; `sales/lib/poll_run.php`; `sales/lib/social.php`; `sales/lib/brand_launch.php`; `scripts/tests/sales_dormant_test.php` | none | CRITICAL (state/concurrency; outbound messages: a double run sends twice) | builder-critical | D4 | "php scripts/tests/sales_store_lint_test.php --rule=flock" -> only D7 sites (mail.php, outbound.php) left; "php scripts/tests/sales_dormant_test.php" -> "0 failed" |
| D6 | glob, realpath, LOCK_EX writes and tree deletes outside assets and messages. The full list of sites is under D6 in the CALL-SITE LIST: pm_glob for every data glob listed under D6, plain name checks for realpath (sx_cards.php 673-675; pm_hk_clear sx_ops.php 209-215), LOCK_EX dropped (agents.php 331, 448, 466; brand_delete.php 206; social.php 193), pm_rm_tree (brand_delete.php 150-160; sx_campaign.php 1188-1191). | `sales/lib/agents.php`; `sales/lib/agenttalk.php`; `sales/lib/brand_delete.php`; `sales/lib/social.php`; `sales/lib/social_actions.php`; `sales/lib/sx_campaign.php`; `sales/lib/sx_cards.php`; `sales/lib/sx_ops.php`; `sales/lib/sx_optimise.php`; `sales/lib/sx_sitelook.php`; `sales/lib/sx_studio.php`; `sales/lib/sx_teamaudit.php`; `sales/lib/view_social_kit.php` | none | CRITICAL (data integrity: deletes and housekeeping) | builder-critical | D5 | "php scripts/tests/sales_store_lint_test.php --rule=glob --rule=realpath --rule=lock_ex --rule=rdi_delete" -> open sites only in D9-D12 files; "php scripts/tests/sales_render_test.php" -> "0 failed" |
| D7 | Messages and outside services:<br>- mail.php 68 and 87: addStringEmbeddedImage.<br>- mail.php 114: addStringAttachment (same name and type).<br>- mail.php 123-137: pm_lock 'mail_send', blocking.<br>- mail.php 205-225: pm_lock 'notify_state'.<br>- outbound.php 38-45: 'outbound'.<br>- outbound.php 833-851: 'file:ratelimit/NAME'; unlock after fclose; a lock failure still refuses the hit.<br>- social.php 137 and wa_biz.php 331: CURLStringFile (same field name, mime and file name).<br>- sx_repost.php 90: CURLOPT_FILE to php://temp, then one write.<br>NEW sales_store_send_test.php: PHPMailer object only (no send() call, no SMTP). It checks that the attachment and embedded logo bytes equal the stored file, and that CURLStringFile carries the right bytes and name. | `sales/lib/mail.php`; `sales/lib/outbound.php`; `sales/lib/social.php`; `sales/lib/wa_biz.php`; `sales/lib/sx_repost.php`; NEW scripts/tests/sales_store_send_test.php | none | CRITICAL (outbound messages, external integrations, state/concurrency) | builder-critical (review: panel-messages-lead) | D6 | "php scripts/tests/sales_store_send_test.php" -> "0 failed"; "php scripts/tests/sales_store_lint_test.php --rule=flock --rule=curlfile --rule=phpmailer_path" -> "0 failed" |
| D8 | PDF, zip and worker boundaries:<br>- TCPDF Image('@' . bytes): onepager.php 119, pdf.php 303 and 694, sx_campaign.php 593, sx_explainer.php 858.<br>- Output('', 'S') + file_put_contents: onepager.php 214-218, pdf.php 580-584, sx_campaign.php 594, sx_explainer.php 859.<br>- ZipArchive addFromString: index.php 248-249, sx_campaign.php 1232.<br>- swarm.php 70: the worker's stdout/stderr go to a temp file in sys_get_temp_dir(), read and deleted as now. The job and .out.json files stay under PM_DATA/agent_jobs, through the wrapper; agent_worker.php loads store.php, so it sees the same storage. | `sales/lib/onepager.php`; `sales/lib/pdf.php`; `sales/lib/sx_campaign.php`; `sales/lib/sx_explainer.php`; `sales/lib/swarm.php`; `sales/index.php` (248-249 only) | none | CRITICAL (data integrity; live system) | builder-critical | D6 | "php scripts/tests/sales_store_lint_test.php --rule=tcpdf_path --rule=zip_addfile --rule=proc_file" -> "0 failed"; "php scripts/tests/sales_render_test.php" -> "0 failed" |
| D9 | Run-time pictures, read side, and the image server:<br>- store.php: define PM_ASSETS next to PM_DATA (PM_DATA . '/_assets' until D12 makes it 'sl://assets').<br>- brands.php: NEW pm_asset_file($rel) returns PM_ASSETS/NAME when it exists, else the committed PM_ROOT/assets/NAME. pm_asset_url's mtime (150) uses it.<br>- Every read via PM_ROOT . '/' . pm_brand_asset() or PM_ROOT . '/assets/' becomes pm_asset_file(): store.php 212 and 217; social_platforms.php 196 and 215; sx_photodesk.php 166; sx_optimise.php 566; sx_studio.php 782; ui.php 296 and 381; view_ops_business.php 56, 120 and 128; auth.php 213; index.php 2499.<br>- sales/panel/image.php: pm_image_pick keeps its name rules but drops realpath, and reads through pm_asset_file().<br>- public/sales-image.php: sends the bytes with Content-Length and nosniff, as decision 7 says.<br>- sales_image_test: adds that a picture in PM_ASSETS wins over the committed one, that a bad name is 404, and that sales/assets is unchanged. | `sales/lib/store.php` (PM_ASSETS, 212, 217); `sales/lib/brands.php`; `sales/lib/social_platforms.php`; `sales/lib/sx_photodesk.php`; `sales/lib/sx_optimise.php`; `sales/lib/sx_studio.php`; `sales/lib/ui.php`; `sales/lib/view_ops_business.php`; `sales/lib/auth.php`; `sales/index.php` (2499 only); `sales/panel/image.php`; `public/sales-image.php`; `scripts/tests/sales_image_test.php` | none | CRITICAL (security: a signed-in file server; data integrity) | builder-critical (review: panel-security-lead) | D8 | "php scripts/tests/sales_image_test.php" -> "0 failed"; "php -l public/sales-image.php" -> "No syntax errors" |
| D10 | Run-time pictures, write side, and uploads. Every write, delete or glob on PM_ROOT/assets goes to PM_ASSETS:<br>- index.php 1885-1895 (hero upload: pm_upload_store and pm_glob).<br>- settings_save.php 66-75 and 257.<br>- sx_photodesk.php 398-401.<br>- sx_sitelook.php 442-444.<br>- brand_delete.php 142.<br>The other move_uploaded_file sites use pm_upload_store: sharekit.php 118, social_actions.php 49, sx_shop.php 486. A remove never deletes a committed file (logo.png stays). | `sales/index.php` (1885-1895 only); `sales/lib/settings_save.php`; `sales/lib/sx_photodesk.php`; `sales/lib/sx_sitelook.php`; `sales/lib/brand_delete.php`; `sales/lib/sharekit.php`; `sales/lib/social_actions.php`; `sales/lib/sx_shop.php`; `scripts/tests/sales_auth_test.php` (settings-save case) | none | CRITICAL (data integrity; security: uploads) | builder-critical | D9 | "php scripts/tests/sales_store_lint_test.php --rule=root_assets --rule=move_uploaded" -> "0 failed"; "php scripts/tests/sales_auth_test.php" -> "0 failed" (a logo save lands in the temp assets root, never in sales/assets) |
| D11 | Health, backups and archive in DB mode:<br>- sx_ops.php 67: "Folders PHP can write" becomes "Storage: panel database" (both tables answer, from the backend; the dir backend reports its folders).<br>- sx_ops.php 256-360 (weekly archive) and 455-560 (read and restore one file): in DB mode they do nothing and show "Sales data is in the panel database; backups: see D14 / Q-D1".<br>- localcur.php 166-169: no before-change copy in DB mode.<br>- view_audit.php 66: the "cannot be saved" warning uses the backend check. | `sales/lib/sx_ops.php`; `sales/lib/localcur.php`; `sales/lib/view_audit.php` | none | CRITICAL (data integrity: backups) | builder-critical (review: panel-operations-lead) | D10 | "php scripts/tests/sales_store_lint_test.php --rule=writable_check" -> "0 failed"; "php scripts/tests/sales_render_test.php" -> "0 failed" (sales-settings Health renders with no warning) |
| D12 | THE SWITCH, in `sales/lib/store.php`:<br>- The top (1-55): require storage.php, plus storage_db.php in DB mode. PM_DATA / PM_OUT / PM_ASSETS = sl://data, sl://out, sl://assets on both backends. pm_store_dir() and its mkdir run only for the dir backend. PM_DATA_DIR / PM_OUT_DIR in sales/.env are ignored and logged once.<br>- pm_load (57-87): put_new and read-back on a miss. An empty row (2 bytes or less, e.g. made by touch) gives the default, as today. Other bad JSON gives a plain error.<br>- pm_backups (90-94) returns [].<br>- pm_save (96-137): one write, keeping the smtp scrub and the encode checks.<br>- pm_update (140-160): pm_with_lock.<br>- 238 (template.json read), 672 (PM_REC): no edit beyond checking. 774: drop LOCK_EX.<br>- `sales/.env.example`: drop PM_DATA_DIR / PM_OUT_DIR; say storage is the panel database.<br>- Every suite guard "PM_DATA === $tmp . '/data'" becomes pm_store_backend() === 'dir' && pm_store_root('data') === $tmp . '/data' (and the same for out).<br>- sales_config_test adds: PM_DATA_DIR in an env FILE does not pick the dir backend; a non-cli SAPI never picks dir. | `sales/lib/store.php`; `sales/.env.example`; `scripts/tests/sales_auth_test.php`; `scripts/tests/sales_config_test.php`; `scripts/tests/sales_dormant_test.php`; `scripts/tests/sales_image_test.php`; `scripts/tests/sales_page_child.php`; `scripts/tests/sales_render_test.php`; `scripts/tests/sales_route_test.php`; `scripts/tests/sales_shell_test.php`; `scripts/tests/sales_vendor_test.php` | none | CRITICAL (data integrity, state/concurrency) | db-builder | D3, D7, D11 | the 9 sales suites, sales_storage_test and sales_storage_db_test -> "0 failed"; "php scripts/tests/sales_store_lint_test.php --rule=env_dirs" -> "0 failed" |
| D13 | Sweep. Check every CALL-SITE LIST line marked D13 ("wrapper, no edit") by reading it. Fix only what does not work through the wrapper; a fix found here goes back as a row in the list. Then:<br>- the full lint;<br>- sales_render_test renders every tab with the dir backend, and adds: no file is created anywhere under sales/ (scan before/after) and no PHP warning. | the D13 files in the CALL-SITE LIST (read; edit only if broken); `scripts/tests/sales_render_test.php` | none | CRITICAL (data integrity) | builder-critical | D12 | "php scripts/tests/sales_store_lint_test.php" -> "0 failed"; "php scripts/tests/sales_render_test.php" -> "0 failed" |
| D14 | ONLY if the owner says yes to Q-D1. Sales backup:<br>- NEW sales/lib/db_backup.php writes the two sl_ tables as SQL (bytes as hex, one row at a time, like `app/dbexport.php` but for sl_ only; that file is not edited).<br>- NEW scripts/sales-backup.php (CLI only) seals the SQL with the existing backup_seal_stream and keys_derive('sl-backup-v1') into storage/backups/sales-YYYYMMDD-HHMMSS.slbk, keeps 7, and refuses with a plain line when the sl_ total is over half of ini_get('memory_limit'). The seal holds the compressed copy in memory, and pictures and PDFs barely compress. The panel's prune matches only panel-*.cpbk, so the two never touch.<br>- "--open NAME" prints the SQL for a restore through phpMyAdmin.<br>- NEW pure test with a fake PDO and a test key.<br>- Its cron line is an owner step. | NEW sales/lib/db_backup.php; NEW scripts/sales-backup.php; NEW scripts/tests/sales_backup_test.php | none (it CALLS `app/backup.php` functions, edits none) | CRITICAL (data integrity, people's data, security: encryption key) | db-builder (review: panel-operations-lead) | D12, Q-D1 | "php scripts/tests/sales_backup_test.php" -> "0 failed" (a sealed backup opens back to the same rows; no cp_ table in it) |
| D15 | Docs:<br>- `.claude/PROJECT.md`: sales storage = panel DB tables sl_store / sl_files; storage.php and storage_db.php added to the critical areas; PM_DATA_DIR removed.<br>- `STATUS.md`: the Phase D state and its next step.<br>- this plan: Phase C notes (O3 is gone; C1 needs no storage work).<br>- `sales/SOURCE.txt`: note that storage is changed from b706853. | `.claude/PROJECT.md`; `STATUS.md`; `.claude/SALES_MERGE_PLAN.md`; `sales/SOURCE.txt` | none (docs) | NORMAL | docs-keeper | D13 | "node ../AI-Setup/scripts/check-paths.mjs .claude/PROJECT.md" -> all found |
| D16 | Gate, in this order:<br>1. reviewer-critical on the whole Phase D diff (risk-route.mjs), then a Fable final review (a high-risk diff after Opus passed).<br>2. Every suite: the 25 existing pure suites, the 9 sales suites, and sales_migration, sales_storage, sales_storage_db, sales_store_lint, sales_store_send (and sales_backup); none with --db.<br>3. The owner OKs the 021 SQL (Q-D2).<br>4. The main session runs "php scripts/migrate.php", then "php scripts/sales-store-check.php" (SELECT only), then "php scripts/export-db.php" (cp_ only).<br>5. Commit and push. Phase D ships dormant.<br>6. After the owner's Update from Remote: panel-act text of the P0.3 pages (unchanged). With Q-D3 yes, open sales.php, sales-leads.php and sales-settings.php: they render, and Health shows "Storage: panel database".<br>7. sales-store-check.php again: the rows now exist.<br>8. OWNER ONLY (agents never delete on the live host): the Phase 1 deploy opened sales pages, so sales/data and sales/output (with .htaccess) almost certainly exist on the host, holding dormant defaults. In cPanel File Manager, zip them as a backup, then remove both folders (START FRESH: nothing in them is kept). Then reopen sales.php: no folder comes back. | all of the above | none | CRITICAL (live DDL, live system) | reviewer-critical, then main session | D1-D15 | "git diff --name-only --diff-filter=M origin/main" -> nothing outside sales/, scripts/tests/sales_*, public/sales-image.php and docs; every suite "0 failed"; "php scripts/sales-store-check.php" -> both tables listed, exit 0 |

SPEC-CHECK D0 (2026-12-06): CHANGES, 6 blockers. The main session wrote them in here. Builders MUST apply them; they
win over the decisions and briefs above.
- B1 (D2) Stat cache: PHP caches stat results for wrapper paths too, and only the plain file handler clears them. The
  wrapper calls clearstatcache() after every commit, unlink, rename, mkdir, rmdir and touch. sales_storage_test covers
  each case (is_file / filemtime / filesize right after the change; stamp files, social.php:2053).
- B2 (D4, D7) Lock leak: a GET_LOCK is not freed by an exception the way flock is (that one dies with its handle). Every
  SHORT lock uses pm_with_lock (try/finally), including agents.php:223-264 (a throw at 259), agents.php:282-296 and
  outbound.php:38-47. Only the D5 run guards may stay bare (held for the whole process).
- B3 (D3) Lock nesting: mail.php:123 holds mail_send and then maillog.php:26 runs pm_update('mail_log'). On MySQL before
  5.7.5 or an old MariaDB, a second GET_LOCK frees the first one. pm_lock keeps its own count per name (re-entrant).
  Only the first call runs GET_LOCK and only the last pm_unlock runs RELEASE_LOCK. A NULL result is a failure. The busy
  probe (brand_launch.php:57-63) must report "busy" to the process that holds the lock. D3 tests the nesting.
- B4 (D3) Appends: CONCAT returns NULL when the result is over max_allowed_packet, and a non-strict sql_mode stores ''
  in the NOT NULL column. Append = UPDATE sl_files SET bytes = CONCAT(bytes, ?), size = size + ? WHERE path = ? AND
  size + ? <= limit. Check rowCount: if 0, insert it when the row is missing, else throw. Every INSERT binds data/bytes
  explicitly. put_new = INSERT ... ON DUPLICATE KEY UPDATE name = name (not INSERT IGNORE, which hides other errors).
  sl_store writes refuse invalid UTF-8. D1's check script also prints @@sql_mode.
- B5 (decision 3) Live data split: the old app read PM_DATA_DIR from the process environment, so an old cron line can
  carry it. The dir backend needs PHP_SAPI cli AND getenv('PM_DATA_DIR') AND getenv('PM_TEST') (every suite sets PM_TEST,
  e.g. sales_config_test.php:33).
- B6 (D12) Tests must never reach the live DB: sales_config_test.php children at :85 and :109 run without PM_DATA_DIR,
  so they would be DB mode, and this laptop's .env is the LIVE DB (the tables exist after D16). Fix:
  - the backend choice is a pure function pm_store_backend_pick(string $sapi, array $env), tested in-process;
  - store.php makes no DB call when it loads;
  - any DB-mode child defines a db() that throws before store.php loads;
  - rewrite the :85 and :109 cases.
- Notes (not blockers; builders apply where cheap):
  - N1 A commit on flush empties the buffer (or close appends it again in 'a' mode). ftruncate alone never commits: the
    unlocked reader at social.php:67-69 would see an empty row. Write handles are closed explicitly.
  - N2 The rename transaction rolls back in finally and refuses to start if a transaction is already open.
  - N3 D16 step 4: migrate.php runs every unapplied file. First confirm 001-020 are recorded in cp_schema_migrations
    (SELECT only).
  - N4 agents.php:582: @ does not stop exceptions, and the line runs after a paid AI call outside the try at 583. Wrap
    it (D4).
  - N5 D15: MOVING.md and EMERGENCY.md say the panel export and move-check cover cp_ tables only (dbexport.php:16,
    move-check.php:58), and how to move sl_ tables.
Verified by D0 (no change): 021 goes through migrate.php:32-33; CREATE TABLE IF NOT EXISTS gives a note, not an
exception (db.php:13); prepares are not emulated; VARCHAR(190) utf8mb4 fits the index; no panel code lists all tables;
bootstrap.php has no output or session and is safe to require from a function; all sales functions are pm_*; the panel
mailer/PDF load lazily; swarm.php:70 passes its env to the worker.

RISKS (Phase D):
- Speed: each pm_load is one query now, and big stores (leads) travel as one row. Measure at D16 step 6. A per-request
  read cache is LATER, not part of this build.
- Connections: each swarm worker opens its own DB connection. If the host's max_user_connections is low, keep the worker
  "parallel" setting under it (D16 step 4 shows the limits).
- An 8 MB row needs InnoDB redo space (about 10 times the largest row on old MySQL). The check prints VERSION() so
  D0 / the owner can confirm.
- exif_read_data through the wrapper is not proven yet. If sales_storage_test (D2) fails on it, D13 reads the bytes
  through php://memory instead.
- fclose ignores a wrapper's close result. The wrapper therefore throws on a failed commit (D2 test), so a write is never
  silently lost.

OWNER ANSWERS (Phase D, 2026-12-06): Q-D1 = (a) build D14, the sales backup. Q-D3 = yes, the first sales page open may
write its default rows. Q-D2 (the SQL) is asked at D16, after the spec check and review.

OPEN QUESTIONS FOR THE OWNER (Phase D):
- Q-D1 Backups. Your panel backups (daily encrypted, and the Backups page download) cover only the cp_ tables, so
  sales data in the database would have NO backup, and the old daily JSON copies and weekly archive go away.
  - (a) Build D14: its own encrypted daily sales backup next to the panel's in storage/backups, plus one cron line you add.
  - (b) Rely on your cPanel account backups only.
  - Recommended: (a), and also check that cPanel takes daily database backups as a second copy.
- Q-D2 The exact SQL above. OK to run it on the live panel database? The main session runs `php scripts/migrate.php`,
  then the read-only sales-store-check.php, then `php scripts/export-db.php`, from this laptop (its .env is the live
  panel DB), once, just before the push. Recommended: yes.
- Q-D3 Opening a sales page for the first time writes its empty default rows (pm_load on a miss, the one-time draft fix,
  the page-view log). After the read-only check, may the first sales page open write those rows? Recommended: yes. They
  are the same empty defaults the Phase 1 screens already wrote as files.

## PHASE AI: one AI key and one set of AI settings for the whole panel (owner 2026-12-06; after Phase D, before Phase C)
Owner 2026-12-06: "Use the same AI key and AI settings in the whole MSP panel". FEATURE (owner's words). Owner answers
2026-12-06:
- Scope: ONE panel AI settings page (Settings > AI): one sealed key per provider (Anthropic for writing, Google for
  pictures, any other provider the panel supports) and the models. The Sales and Marketing helpers use it, so no AI keys
  stay in sales/.env (ANTHROPIC_API_KEY, ANTHROPIC_BASE_URL, AGENT_MODEL, GEMINI_API_KEY, GEMINI_MODEL, IMAGE_MODEL
  move out). On a business's Assistant page (public/ai.php), a "We pay" business may choose "Use the panel's key"
  instead of pasting one. Existing hotel Assistant set-ups stay exactly as they are until the owner sends again (no
  automatic resend: the "do not mess" rule).
- Models: the sales helpers follow the panel's automatic model picker (app/ai.php ai_auto_assign: newest affordable,
  heavy models never), with roles Primary / Fast / Fallback plus a Pictures model, each Automatic or chosen by hand.
  The code-fixed models in sales/lib/agents.php:375, :706 and sales/lib/sx_aiimage.php:85 go.
- Timing: planned and built in a fresh session AFTER Phase D ships. Sales stays dormant, so nothing waits on it.
Facts for the planner (2026-12-06): panel per-business AI = app/ai.php + public/ai.php + cp_ai_config (migration 013;
key sealed under keys_derive('cp-ai-v1'), last 4 in clear). Sales readers of the AI env keys: sales/lib/agents.php (10
lines), sx_aiimage.php (6), sx_photopost.php (3), brands.php (2), sx_learn.php (2). The panel key must be stored sealed
in the database (never in a .env, never logged or shown); app/ai.php and cp_ai_config may only be CALLED, not edited,
unless the owner OKs the exact change (the business "Use the panel's key" choice will need one: planner asks).
Steps: planner -> spec-check (security: keys) -> builder-critical -> reviewer-critical (panel-hms-lead + panel-security-lead).

## PHASE C: cut-over to ONE live copy
Build tasks (they ship dormant, before the owner's steps):

| # | What | Files (exact) | Existing panel files touched | Risk | Owner | Depends | Proof (command -> expected) |
|---|---|---|---|---|---|---|---|
| C1 | No-sign-in endpoints at the top of `public/` (none of these names exist there today): NEW public/wa.php, public/fb_connect.php, public/shop.php, public/enquire.php, public/media.php, public/doc.php and public/sales-cron.php (the sales cron.php):<br>- Each is a shim that requires the sales/ file of the same name. None calls auth_require or the sales CSP.<br>- Each keeps its own checks: the WhatsApp verify token, the one-time Facebook state, the shop feed key, CRON_KEY (404 without one), and the random doc/media ids.<br>- ONE base for every link: APP_URL in sales/.env = the panel address (the folder served from public/). Staff links go to APP_URL/sales-*.php and public links to APP_URL/wa.php etc., with no second base.<br>- Facebook return: the panel cookie is SameSite=Strict, so the owner coming back from Facebook is not signed in. fb_connect.php ends on a plain "Connected, go back to Sales settings" page; the cookie is NOT loosened (panel-security-lead). | NEW public/wa.php, public/fb_connect.php, public/shop.php, public/enquire.php, public/media.php, public/doc.php, public/sales-cron.php; sales/wa.php, sales/enquire.php, sales/shop.php (asset/link paths only; copies of `ProManaged Proposals/wa.php`, `ProManaged Proposals/enquire.php`, `ProManaged Proposals/shop.php`); NEW scripts/tests/sales_public_test.php | none | CRITICAL (outbound messages, people's data, integrations, security) | panel-messages-lead (security review: panel-security-lead) | S12 | "php scripts/tests/sales_public_test.php" -> "0 failed" (with an empty sales env: cron.php 404, wa.php refuses an unsigned/unknown post, doc.php/media.php 404 on a bad id, nothing sent; mail/HTTP functions stubbed) |
| C2 | Redirect shims in the OLD app (repo papauri/promanaged-marketing-engine, deployed by that repo's own flow):<br>- enquire.php, doc.php, shop.php and media.php answer GET with a 301 to the same file name on the panel address (base read from its .env).<br>- wa.php and fb_connect.php stay as they are until the owner re-registers them.<br>- sign.php follows owner answer Q4.<br>Built now; deployed only at owner step O7. | `ProManaged Proposals/enquire.php`; `ProManaged Proposals/doc.php`; `ProManaged Proposals/shop.php`; `ProManaged Proposals/media.php` | none (other repo) | CRITICAL (people's data, integrations, live system) | panel-messages-lead | C1 | php -l on each -> no errors; a pure check that each returns 301 to the configured base with the query kept |

OWNER-ONLY steps (agents never do these; they touch live mailboxes, WhatsApp, Facebook and the hosts):
- O1. Say which copy of the sales app is live, on which host / cPanel account, and its path (Q1).
- O2. FREEZE: in cPanel, remove ALL the old copy's cron lines (the cron.php curl, run_agents x2, send_due, poll_run; README
  "Scheduling on a server") on every host that has a copy. From here nothing sends from either copy.
- O3. Back up the old copy's data/ and output/ (zip, kept off git). Put them on the panel host: either copy them to
  <panel>/sales/data and sales/output, or set PM_DATA_DIR / PM_OUT_DIR in sales/.env to their path (same account only).
- O4. Create sales/.env on the panel host from the old .env, with a backup first. Copy every key EXCEPT the USER_* lines
  and APP_PASSWORD. Set APP_URL to the panel address (the same one used to sign in to the panel; C1 rule: one base). Turning the AI keys on means the helpers spend money
  from the panel host, so this is the owner's decision.
- O5. Sign in to the panel and open Sales > Leads, Mailbox and WhatsApp. Check that the counts match the old copy.
- O6. Re-register the endpoints that cannot follow redirects:
  - In Meta, set the WhatsApp webhook to <panel address>/wa.php (Meta does not follow redirects on webhook POSTs).
  - In the Facebook app, add <panel address>/fb_connect.php as a valid OAuth redirect URI.
  - In Commerce Manager, change the feed URL to <panel address>/shop.php?feed=...
- O7. Deploy C2 on the old copy, so links already out there (landing pages in ads/posts, doc links in sent emails, shop
  feed) land on the panel.
- O8. Add the new cron lines on the panel host, pointing at <panel address>/sales-cron.php?key=... and
  `php <panel>/sales/lib/run_agents.php` (and travel), <panel>/sales/lib/send_due.php and <panel>/sales/lib/poll_run.php.
  Check that Sales settings > Health and backups turns green.
- O9. After about a week with no problems, retire the old copy: keep its data backup and the C2 redirect shims, and
  remove the rest. Until O9, never run the old copy's crons again (only ONE copy sends).

## LATER PHASES (each its own session; one feature per session)
| # | What | Files (exact) | Existing panel files touched | Risk | Owner | Depends | Proof (command -> expected) |
|---|---|---|---|---|---|---|---|
| L1 | Wording sweep (RULES UI). Remove from the sales labels and buttons:<br>- the visible words "AI", "Smart", "insight(s)"* and "powered by";<br>- sparkle, wand, robot and brain icons.<br>Examples: "AI auditor" -> "Work checker"; "AI image" -> "Picture maker".<br>(*"Insights" is the owner's own department name, answer 2: keep it unless the owner says otherwise, Q7.) | sales/lib/ui.php and the sales view files the grep finds | none | NORMAL | ui-builder | S12 | grep -rniE "(AI|Smart|powered by)" on the visible labels in sales/lib -> none left (code identifiers are fine) |
| L2 | Billing code removal, after the P0.2 reader list. Delete the proposal/history/template handlers and screens and the sign-link code from sales/index.php and sales/lib. Keep PM_PDF only if onepager / one-page ad still use it. | sales/index.php; sales/lib/store.php; sales/lib/pdf.php; sales/lib/leadoffers.php | none | CRITICAL (money) | builder-critical | S12 | "php scripts/tests/sales_render_test.php" and "php scripts/tests/sales_route_test.php" -> "0 failed" |
| L3 | Per-screen re-skin, one screen per task. Order: Leads, Mailbox, WhatsApp, Targeting, Overview, then Social (14 pages), Brand (6), Insights (3), Sales audit (4) and Sales settings (5).<br>Each screen uses the panel parts:<br>- view_page_head;<br>- view_th with a "?" on every column, and view_q on figure cards;<br>- lists of 10 per page with 10/25/50/All;<br>- filter cards that jump to the rows;<br>- tabs in the data-tabs pattern.<br>Inline styles and handlers move into public/assets/sales/sales.css and a sales JS file. | per screen: its sales/lib/view_*.php | none | NORMAL (screens), or CRITICAL where the screen sends (Mailbox, WhatsApp: panel-messages-lead reviews) | ui-builder | L1 | "php scripts/tests/sales_render_test.php" -> "0 failed"; a panel-act shot of that screen |
| L4 | Strict CSP back. Once L3 has removed every inline script, handler and style, sales/panel/entry.php drops its own CSP and keeps the panel's. | sales/panel/entry.php | none | CRITICAL (security) | panel-security-lead | L3 | "php scripts/tests/sales_render_test.php" -> "0 failed" with a new check: no inline script, no on*= handler, no style attribute |
| L5 | "Brands we market". NEW public/brands.php:<br>- lists the sales brands (ProManaged IT, Travel Malawi, custom), styled like the panel Businesses list;<br>- "Add a brand" replaces the sales "+ Add a business";<br>- the data stays in the sales settings JSON for now;<br>- one sidebar link goes in the Marketing group.<br>The panel "Businesses" (licensed hotel installs) is unchanged. | NEW public/brands.php; sales/lib/brands.php; `app/view.php` (one sidebar link) | `app/view.php` | NORMAL (screens) | ui-builder | L3 | "php -l public/brands.php"; panel-act text of brands.php -> lists the brands |
| L6 | Won lead -> panel Client + DRAFT Quotation. spec-check FIRST (money).<br>- A "Mark won" action on a lead calls the existing `client_save()` (`app/clients.php`:135) and `billing_doc_save()` (`app/billing.php`:1001): kind quote, status draft, no line priced by sales code.<br>- The client id and quote id are stored on the lead.<br>- Nothing is sent. The quotation is finished and sent only from the panel's existing Billing screens.<br>- The action never loads `app/pdf.php` or `app/billing_mail.php`.<br>- The sales store.php sets the Africa/Blantyre timezone after the panel boot. Before billing_doc_save, put the panel APP_TZ back; the test checks the issue date.<br>If either function does not fit, stop and ask. | NEW sales/lib/panel_won.php; sales/lib/contacts.php | none (it only CALLS `app/clients.php` / `app/billing.php`) | CRITICAL (money, people's data, data integrity) | spec-check, then panel-billing-lead | L3 | "php scripts/tests/sales_won_test.php" (NEW, pure, stubbed PDO) -> "0 failed"; the first live use is the owner's, on one lead |
| L7 | JSON -> MySQL, one store/screen per task (leads first):<br>- Each store gets its own sl_ tables in a NEW migration file numbered after the latest (`migrations/020_licence_check_user.sql`). CREATE TABLE only; no cp_ change.<br>- Each migration needs the owner's OK for that exact SQL before it runs on the live DB.<br>- The import script defaults to a dry run and prints counts per store.<br>- A screen switches to SQL only after the counts match.<br>- JSON stays as the backup until the owner retires it.<br>- `php scripts/export-db.php` runs after each migration (panel rule). | NEW migrations/021_sales_NAME.sql (and later); NEW scripts/sales-import.php; the sales/lib store files per screen | none (new sl_ tables only) | CRITICAL (data integrity, people's data, live DDL) | spec-check, then db-builder | L3 | "php scripts/sales-import.php --dry-run" -> counts per store equal to the JSON counts; the migration is applied only after the owner's OK |
| L8 | Guide pages. NEW public/guide-marketing.php explains how Sales, Marketing and Sales settings work and what needs a person's approval (MARKETING.md §2). One Help sidebar link is added. The existing `public/guide-sales.php` (selling the HMS) is unchanged. | NEW public/guide-marketing.php; `app/view.php` (one Help link) | `app/view.php` | NORMAL | docs-keeper (wording review: panel-support-lead) | L3 | "php -l public/guide-marketing.php"; panel-act text of guide-marketing.php |

Every later phase ends with the same gate as S12: the existing suites pass, the diff of existing files is `app/view.php`
plus docs only, and panel-act text of the P0.3 pages is unchanged.

## RISKS
- CSP: S5 loosens the panel's CSP for the sales pages only, until L4. This is a real security trade, and
  panel-security-lead signs it off. The panel pages keep the strict policy.
- Duplicate TCPDF/PHPMailer: one request loading both copies is fatal. S2 and L6 guard this.
- Two copies sending: until O2 is done, the panel copy must stay dormant (no sales/.env keys).
- The 2867-line sales/index.php is edited by S4, S7 and S10. Run them in sequence (not in parallel) with one builder
  per task.
- Session: sales pages now use the panel's idle timeout and session lifetime. Long sales drafts can expire with the panel
  session.

## SPEC-CHECK P0.1 (2026-12-04): CHANGES, 3 blockers (written in by the main session; builders MUST apply)
- B1 (S4) the bridge must fail CLOSED. Sales lib/auth.php:86, :94, :240 treat pm_user()===null as admin + all brands.
  Fix: entry.php stores auth_require()'s returned array in $GLOBALS['PM_PANEL_ADMIN']. In panel mode pm_auth_gate()
  exits 403 unless that array is set and its id === $_SESSION['admin_id']; pm_user() never returns null in panel mode.
  sales_auth_test asserts both (gate with no admin -> 403; pm_user never null).
- B2 (S4) pm_user() returns ALL keys callers read (index.php:44, sx_teamaudit.php:27, view_ops_team.php:5, auth.php:282,
  357-375): ['username'=>email,'name'=>email,'role'=>'admin','on'=>true,'brands'=>['*'],'hash'=>''].
- B3 (S5) the sales CSP keeps the panel base (header() replaces bootstrap.php:68's): default-src 'self'; base-uri 'self';
  object-src 'none'; form-action 'self'; frame-ancestors 'none'; then ONLY script-src 'self' 'unsafe-inline'; style-src
  'self' 'unsafe-inline'; img-src 'self' data: https:. Built in a pure function that sales_route_test asserts.
- Notes to apply: entry.php requires sales/index.php at GLOBAL scope (lib reads $GLOBALS['csrf'], sx_ops.php:120). S5's
  302 only to targets in the fixed route map, query via http_build_query. pm_env_set (social_manage.php:32) writes
  PM_ROOT/.env: point it at the sales env file (sales/.env). A sales ?logout=1 link goes to the panel POST logout.php.
  Sales code needs PHP >= 8.1 (`never`); host is 8.3.
- Accepted risks (owner-visible, LATER): 'unsafe-inline' on sales pages until L4; runstatus polling every 2 s keeps the
  panel session alive while a run shows (12 h cap still applies); expired session -> JSON fetches get a 302; a long sales
  POST holds the session lock.

## DORMANT SWITCH (from P0.2, main session 2026-12-04): new task S3b, builder-critical, with S3
- P0.2 found every sales GET does live work: index.php:29-31 pm_tm_fix_once (data writes), :273-286 pm_social_due
  (publishes due posts, lib/social.php:2047), :289 pm_inbox_kick (spawns poll_run.php, lib/engage.php:1286-1309).
- S3b: one switch SALES_LIVE in sales/.env (absent = off). While off, in panel mode: no pm_social_due, no pm_inbox_kick,
  no process spawn, no outbound send of any kind (mail, WhatsApp, Facebook, X), no AI call, and sales-cron.php (C1) answers
  404. Screens still render and read. Test sales_dormant_test.php asserts each (functions stubbed / spies).
- Plan corrections from P0.2: the sign function is pm_sign_url (lib/store.php:661; readers index.php:512, :550), not
  pm_sign_link. pm_template() has 14 readers (agent prompts, package prices): L2 must NOT delete it. Logos / signatures /
  hero images are written to assets/ at run time: the panel serves them from sales/assets through a small read-only image
  entry (or the C1 media.php), not from a one-off copy in public/assets/sales.
- O2 addition: removing the old copy's crons is not enough; any GET on the old copy publishes posts (index.php:276-287). At
  O2 the old copy's index.php must also be closed (C2 adds an index.php redirect to the panel).

## REVIEW NOTES (2026-12-05, S3b and S4+S5 reviewer-critical PASS)
- C1 MUST: the public shims do not define PM_PANEL, so in them pm_user() is null and pm_user_is_admin() is true (standalone
  semantics). Each C1 shim must refuse any admin-only path, or define a "public" mode where pm_user_is_admin() is false.
- S6: pm_redirect and index.php:30's moved-page redirect still point at index.php (the panel dashboard).
- LATER: pm_env_set ignores PM_ENV_FILE; DNS lookups run while dormant; index.php:652,658 wrong dormant reason;
  PM_DATA_DIR=/ becomes ''.

## OWNER ANSWERS (2026-12-04)
- Q1: the live sales copy is on the SAME cPanel account as the panel (path still to confirm at O3; PM_DATA_DIR may point at it).
- Q4: no proposals waiting to be signed: signing stops at switch-over (C2: old sign.php answers "no longer available").
- Q6: only the owner / panel users use sales: every panel account sees Sales and Marketing; no limited accounts needed.
- Q7: keep the name "Insights" (owner exception to the wording rule for this one name).
- Q2, Q3, Q5, Q8: plan defaults (vendor committed in sales/vendor; Sales + Marketing + Sales settings; no username mapping;
  shared builders).

## OPEN QUESTIONS FOR THE OWNER (answered above)
1. Which copy of the sales app is live, on which host / cPanel account and path? Is it the same account as the panel?
   This decides between copying the data and pointing PM_DATA_DIR at it.
2. Dependencies: is it OK to commit sales/vendor (tcpdf, phpmailer, Anthropic SDK; several MB) into the panel repo
   (default), or should Composer run on the host?
3. Sidebar: "Sales" (Overview, Leads, Mailbox, WhatsApp, Targeting and messages) + "Marketing" (Social, Brand, Insights,
   Sales audit) + "Sales settings" under Settings (default), or one sidebar heading per department?
4. sign.php: are any proposals sent but not yet signed? Should the old copy keep sign.php working until a date you set
   (default), or should it stop now?
5. Old sales records name people by their sales username, and new work will show the panel email. Should there be a
   mapping (username -> panel email) or not?
6. Are there other people with sales accounts (USER_* lines) today? The panel has no roles: a panel account sees
   Billing, Signing key and everything else. Per-brand limits are gone.
7. Keep the department name "Insights"? The UI rule bans "insight" wording; it is your own word from answer 2.
8. Do you want a sales department lead agent (like panel-messages-lead) for the sales area, or should sales tasks go to
   the shared builders?

## P0.2 AUDIT (2026-12-04)
Read-only scout audit of `ProManaged Proposals` (index.php 2867 lines, lib/). Paths below are relative to that folder.

### 1. What a sales GET does on load
- Every GET (not only tabs): index.php:29-31 `pm_template()` + `pm_tm_fix_once()` (lib/tm_email.php:386) runs one-time draft migrations that WRITE data (pm_update 'migrations', tm_email.php:394,398).
- index.php:273-286 (every GET): `pm_social_due()` (lib/social.php:2047) when the scheduler heartbeat is over 300 s old. It touches PM_DATA/social_due.stamp (:2053), opens social.lock, runs housekeeping, token rechecks (Facebook Graph, :2065) and PUBLISHES due scheduled posts (Facebook/Instagram/X via curl, social.php:129). It sends from a page load, throttled to 1 per 240 s. This is the "sends while the app is open" path.
- index.php:289 `pm_inbox_kick()` (lib/engage.php:1286-1309): if a mailbox is stale >20 min, SPAWNS lib/poll_run.php in the background (popen `start /B` engage.php:1305, exec `... &` :1307). It writes poll_state.json. poll_run reads IMAP and emails alerts (poll_run.php:66). No AI in the page itself.
- index.php:500-ish `pm_ta_view()` (lib/sx_teamaudit.php:119, called at index.php ~2483): writes the activity log per page view (once per 15 min per page).
- index.php:262-277 `?names=` / `?suggest=` GET: JSON search, calls web search/AI (`pm_suggest_web`, lib/suggest.php); no write besides cache.
- index.php:2493, :2856-2857 asset links; no writes. Other GET-time work inside tab views was not traced file by file (lib/view_*.php use `pm_load` reads; the `?tab=social` views touch media ping, lib/social.php:521 curl to media.php?ping=1).
- Spawners (POST-triggered, not on load): lib/agents.php:2394-2408 (`pm_agents_launch`; with no spawn it runs `pm_agents_run_here` in a shutdown function :2400), lib/brand_launch.php:229-231, lib/relearn.php:67-69, lib/swarm.php:66 (proc_open), lib/run_agents.php:23 (passthru). index.php:944 and :992 set ignore_user_abort for long batches. lib/agents.php:2364 fastcgi_finish_request.
- Outbound calls (all on POST or scheduler): Anthropic/Gemini lib/agents.php:718,829,888; WhatsApp lib/wa_biz.php:110,292,329,362,387; Facebook lib/social_manage.php:77, lib/fb_oauth.php:117, lib/sx_optimise.php:274. PHPMailer send in lib/mail.php.
- Writes outside data/: runtime image writes into assets/ (logos, signature, `*_hero.*`): index.php:1887-1893, lib/settings_save.php:66-75,257, lib/sx_photodesk.php:398-401, lib/sx_sitelook.php:442-444, lib/brand_delete.php:142. Writes `.env` + `.env.bak`: lib/social_manage.php:32-34, lib/auth.php:19 (USER_ lines).

### 2. Readers
- `pm_template()`: defined lib/store.php:355. Callers: index.php:29; lib/agents.php:77,1067,1089,1249; lib/director.php:38; lib/engage.php:108; lib/firm.php:38; lib/run_agents.php:435,796; lib/sx_bank.php:339; lib/sx_explainer.php:142; lib/sx_gbp.php:104; lib/sx_harvest.php:96; lib/sx_insights.php:44; lib/sx_manual.php:339; lib/sx_progress.php:22,42. So it feeds agent prompts, package prices (`packages[].name`, lead `package` index, run_agents.php:435) and pain points: NOT only proposals. L2 cannot delete it.
- `PM_PDF` (lib/pdf.php:4): used lib/pdf.php:58-782 helpers, :280 (proposal builder), lib/onepager.php:100 (onepager). Only pdf.php + onepager.
- `PM_REC` (lib/store.php:633 = PM_DATA/proposals): store.php:672,682-687 (`pm_record_load/save`); sign.php:88,152,217-227; index.php:554,583,586 (save/load). Nothing else.
- `pm_sign_link` DOES NOT EXIST. The function is `pm_sign_url()` (lib/store.php:661; builds APP_URL + `/sign.php?t=`). Callers: index.php:512 and :550 only. S10 must target `pm_sign_url`.
- Proposal tab: GET view index.php:2508 (`$tab==='proposal'`); POST `$action==='proposal'` index.php:461-606 (builds PDF, emails via mail.php:576, history save :594/:604, funnel mark :588/:606); `reuse` :1637-1648; `clear` :1651-1653; lead->proposal :1623-1628; AI-found lead -> proposal :730-731,:793-810.
- History tab: GET view is the final else branch index.php:~2827-2850 (`pm_ui_strip('history')` :2829, remove button :2846); `admin_delete what=proposal` :454 (`pm_adm_delete_proposal`, lib/sx_admin.php).
- Template tab: GET index.php:2727; POST `template` :1656; POST `lines` :2213 (line wording; redirects to 'template'). Gate card for brands without proposals :2503. Redirect whitelist includes proposal/history/template :2163.

### 3. References that break after a move
- 49 literal `index.php` across 30 files by count: index.php:2 (`header Location: index.php?tab=` at :49 and pm_redirect :60), lib/auth.php:6, lib/fb_oauth.php:2, outbound.php:2, poll_run.php:2, social_actions.php:2, sx_inbound.php:2, sx_teamaudit.php:2, and 1 each in social_modules, suggest, sx_admin, sx_explainer, sx_shop, ui, view_agents, view_business, view_drafts, view_mailbox, view_social_campaign/explainer/gads/leadposts/leads/relearn/scout/shop, view_whatsapp (poll_run.php:2 and outbound.php:2 are in emails/CLI text = need APP_URL + entry).
- Relative `?tab=` / `?tab=...&section=` links are everywhere (sample: lib/view_ops_email.php:86, view_sales_targeting.php:62, view_ops_connections.php:135); all need the S5 route map. `pm_ui_moved()` redirect index.php:48-50.
- Web assets/ refs (relative URLs): index.php:2492 (app.css), :2856-2857 (app.js, ui.js), lib/auth.php:130,132 (logo, fonts), lib/brands.php:134,137,139 (`pm_brand_asset` returns assets/... used as BOTH a PM_ROOT file path and an img src: lib/ui.php:291,375; view_ops_business.php:56,90-91,120,128; store.php:173,178), lib/view_ops_business.php:90-91.
- PM_ROOT uses (server-side, stay in sales/): store.php:9 (`dirname(__DIR__)`), :13-14 (PM_DATA/PM_OUT defaults), :131 and auth.php:19 (.env path), mail.php:2 and pdf.php:2 (PM_ROOT/vendor/autoload.php), social.php:1210,1235, sx_cards.php:76 (fonts), sx_ops.php:67-69 (writable check of data/output/assets + vendor), social_manage.php:32-34 (.env write), plus the asset writes listed in section 1.
- RISK for S6: hero/logo/signature images are WRITTEN to assets/ at runtime but a copied `public/assets/sales/` would serve a stale copy; uploads from the Settings screens will not appear on the web side unless the write target (or a serving path) is handled. Also the plan's "12 web assets references" matches the list above only partly (about 12 URL sites: index.php:2492,2856,2857; auth.php:130,132; view_ops_business.php:56,90-91,120,128; ui.php:291,375).
- sign.php:180,280 redirect to `sign.php?t=`; store.php:664 builds it. Not copied (S1), so S10 must make `pm_sign_url` return ''.

### 4. Who needs the files S1 leaves out
- ensure_server.php: no PHP requires it (README/start flow only; ensure_server.php:20 starts `php -S ... router.php`). .htaccess:24 blocks it. Safe to leave out.
- router.php: required by nothing in lib/index; used by start.bat:7 and ensure_server.php:20; router.php:14-15 requires sign.php. Safe to leave out.
- sign.php: required by nothing; reached by the client link only (store.php:664) and router.php:15. It requires store/pdf/mail/engage (sign.php:7-11) and writes PM_REC + `_signature.png`.
- schedule_agents.bat/.ps1: required by no code; only text hints: lib/poll_run.php:66, send_due.php:3, sx_ops.php:40,58, view_ops_email.php:86, view_sales_targeting.php:62 (message wording to update). The scheduler entry in the panel is cron.php (copied) plus poll_run.php/send_due.php/run_agents.php.
- start.bat: referenced only in the index.php:5 comment.

### 5. Clashes with the panel
- Function names: compared 793 panel functions (`^function` in app/*.php) with every sales function (index.php, lib/*.php, cron/doc/enquire/fb_connect/sign): ZERO identical names. Sales uses a `pm_` prefix throughout (`addRow` in index.php is JavaScript inside a script tag, not PHP).
- Constants: panel `define` in app/ and public/: APP_ROOT, MAIL_LOGO_CID. Sales constants all start `PM_`. No clash.
- Classes: sales `PM_PDF` (lib/pdf.php:4) vs panel `PmPdf` (app/pdf.php); different names, both extend TCPDF: no clash (S2 test already forbids loading both).
- Globals to watch, not clashes: sales top-level script variables `$csrf`, `$settings`, `$tpl`, `$tab`, `$flash`, `$section`, `$vb`, `$h`, `$p` (index.php:23-31+) share the global scope with a panel entry; `$_SESSION['flash']` vs panel flash is in S4; sales `session_start` at index.php:9-10; `declare(strict_types=1)` in sales files vs panel type calls (S7 test).
- `public/` name collisions: none of sales.php, sales-*.php, social.php, brand.php, insights.php exists in `public/` today.

## PHASE D CALL-SITE LIST (planner 2026-12-06, HEAD 09e1b40)
Sources:
- grep -rnE "PM_DATA|PM_OUT" sales --include=*.php --exclude-dir=vendor (114 lines in 38 files)
- grep -rn "flock(" (35)
- PM_ROOT . '/assets' (24) and PM_ROOT . '/' . pm_brand_asset() reads (12)
- the wrapper-breaking calls from decision 1 (glob, realpath, LOCK_EX, CURLFile, PHPMailer paths, TCPDF paths, ZipArchive
  addFile, move_uploaded_file, proc_open file, RecursiveDirectoryIterator, writable checks)

Each line belongs to exactly one task. "wrapper" = the path goes through sl:// unchanged; D13 reads it and edits only if
it breaks. Paths are under sales/.

- index.php: 242 tempnam in the system temp folder (D13, no change); 248-249 ZipArchive addFile (D8); 383 PM_OUT PDF
  download, readfile (D13 wrapper); 1888, 1891, 1894 hero glob + move_uploaded_file into PM_ROOT/assets (D10); 2499
  favicon is_file(PM_ROOT . '/' . pm_brand_asset) (D9).
- lib/agents.php: 223, 226, 262 leads lock (D4); 282, 284, 294 "$name" log lock (D4); 329 run-state path (D13 wrapper);
  331 LOCK_EX write (D6); 347 run-state folder (D13 wrapper); 435 ai_cache folder (D13 wrapper); 448, 466 LOCK_EX writes
  (D6); 468 glob (D6); 510 ai_usage.log path (D13 wrapper); 582, 648 FILE_APPEND | LOCK_EX appends (D13 wrapper; D2 proves
  append + lock); 630, 631, 651 ai_usage lock (D4); 665 ai_usage_daily.json
  (D13 wrapper); 677 social_goals.json (D13 wrapper).
- lib/agenttalk.php: 61 day file path (D13 wrapper); 72 folder + mkdir (D13 wrapper); 81, 92 lock on the day file (D4);
  159 glob (D6); 234, 243 lock on the day file (D4).
- lib/board.php: 140 data file read (D13 wrapper).
- lib/brands.php: 33 brands.json (D13 wrapper); 134-139 pm_brand_asset relative names (D9, kept as names); 143-144 the doc comment (D9); 150
  pm_asset_url filemtime(PM_ROOT . '/assets/') (D9).
- lib/brand_delete.php: 68 glob (D6); 107 direct .json reads (D13 wrapper); 139 link/run-state files (D13 wrapper); 142
  glob thumbs + glob PM_ROOT/assets brand_ files (D10); 146 glob (D6); 150 + 159 kit folders, RecursiveDirectoryIterator
  delete (D6, pm_rm_tree); 180 run-state file (D13 wrapper); 202 deleted/ folder (D13 wrapper); 206 LOCK_EX write (D6).
- lib/brand_launch.php: 46 launch lock path (D5); 61, 63 lock probe (D5); 163, 196 run lock (D5).
- lib/engage.php: 1012, 1014, 1023 inbox_unmatched lock (D4); 1039 inbox_unmatched.json (D13 wrapper); 1305
  poll_state.json (D13 wrapper).
- lib/links.php: 26 thumb path, 27 link meta path, 95 thumbs mkdir (D13 wrapper).
- lib/localcur.php: 166 store file (D13 wrapper); 168, 169 before-change backup copy (D11); 228, 247 is_file checks (D13
  wrapper).
- lib/mail.php: 68, 87 addEmbeddedImage (D7); 114 addAttachment (D7); 123, 124, 137 mail_send lock (D7); 205, 207, 225
  notify_state lock (D7); 210 notify_state.json (D13 wrapper).
- lib/onepager.php: 119 TCPDF Image (D8); 214, 215, 217, 218 PM_OUT + Output 'F' (D8).
- lib/outbound.php: 30 direct .json read (D13 wrapper); 38, 40, 45 outbound lock (D7); 716 system-temp emergency log (D13,
  no change); 791, 793, 794 enquire_secret.txt (D13 wrapper); 833, 841, 851 ratelimit counter lock (D7).
- lib/page_body.php: 356, 357 is_file(PM_OUT ...) (D13 wrapper).
- lib/pdf.php: 303 TCPDF Image logo (D8); 580, 581, 583, 584 PM_OUT + Output 'F' (D8); 694 TCPDF Image signature (D8).
- lib/poll_run.php: 18, 19 poll run lock (D5).
- lib/run_agents.php: 37 mkdir PM_DATA (D13 wrapper); 38, 39 run lock (D5); 65 agent_jobs folder (D13 wrapper).
- lib/send_due.php: 27, 28 send_due run lock (D5).
- lib/settings_save.php: 66, 67, 69, 70 remove signature (is_file + unlink in PM_ROOT/assets) (D10); 72, 73, 74, 75
  pm_settings_image writes of signatures and logos into PM_ROOT/assets (D10); 257 a custom brand logo write via
  PM_ROOT . '/' . pm_brand_asset (D10).
- lib/sharekit.php: 48 share folder, 72 share file (D13 wrapper); 118 move_uploaded_file (D10).
- lib/social.php: 52 graph_guard path (D13 wrapper); 55, 59, 68, 70 graph_guard locks (D4); 84 graph_cache folder (D13
  wrapper); 137 CURLFile (D7); 193 LOCK_EX write (D6); 195 glob (D6); 273 social folder (D13 wrapper); 1210, 1235 fonts in
  PM_ROOT/assets/fonts (D13, committed, no change); 1617 exif_read_data (D13, see RISKS); 2036 glob (D6); 2053 stamp
  touch/filemtime (D13 wrapper); 2058, 2059, 2112 social run lock (D5).
- lib/social_actions.php: 49 move_uploaded_file (D10); 52, 177, 225 glob (D6).
- lib/social_growth.php: 565 agent_jobs folder (D13 wrapper).
- lib/social_jobs.php: 18 cron_heartbeat.json (D13 wrapper).
- lib/social_platforms.php: 185 brandkit folder (D13 wrapper); 196 hero read PM_ROOT/assets (D9); 215 logo read (D9).
- lib/store.php: 9-14 PM_ROOT/PM_DATA/PM_OUT definitions (D12; D9 adds PM_ASSETS beside them); 27, 52 messages (D12); 59,
  77, 78 pm_load (D12); 91 pm_backups glob (D12); 96-137 pm_save incl. the 112 LOCK_EX tmp write (D12); 142, 143, 145, 146, 157 pm_update
  lock (D12); 212 signature read, 217 logo read (D9); 238 template.json (D12); 672 PM_REC (D12); 774 LOCK_EX tmp write
  (D12).
- lib/swarm.php: 70 proc_open 'file' descriptors (D8).
- lib/sx_aiimage.php: 48 aiimg folder (D13 wrapper).
- lib/sx_assets.php: 15 social/assets folder (D13 wrapper); 188 exif_read_data (D13, see RISKS).
- lib/sx_bank.php: 286 direct .json read (D13 wrapper).
- lib/sx_campaign.php: 25 glob (D6); 113 campaign folder (D13 wrapper); 593 TCPDF Image, 594 Output 'F' (D8); 609 campaign
  folder (D13 wrapper); 1188 glob + 1191 rmdir (D6); 1228 tempnam in the system temp folder (D13, no change); 1232
  ZipArchive addFile (D8).
- lib/sx_cards.php: 76 fonts (D13, committed, no change); 673, 674, 675 realpath(PM_DATA) check (D6); 813 social folder
  (D13 wrapper).
- lib/sx_explainer.php: 79, 91 explainers folder/file (D13 wrapper); 858 TCPDF Image, 859 Output 'F' (D8).
- lib/sx_ops.php: 67, 69 writable check of data/output/assets + vendor (D11); 209, 214, 215 pm_hk_clear realpath + glob
  (D6); 232, 234, 235 housekeeping folders (D13 wrapper); 256 archive keep days (D11); 278 glob of data/*.json (D11); 290
  archive folder (D11); 309-325 ZipArchive/gz archive write + LOCK_EX (D11); 336 glob archives (D11); 359 archive prune
  (D11); 463-467 archive read (D11); 533, 536 restore one file + backup copy (D11).
- lib/sx_optimise.php: 566 logo is_file (D9); 1343 glob (D6).
- lib/sx_photodesk.php: 166 hero read (D9); 398 glob, 401 hero write (D10).
- lib/sx_report.php: 236 ai_usage_daily.json (D13 wrapper).
- lib/sx_scorecard.php: 29 direct .json read (D13 wrapper).
- lib/sx_shop.php: 80 shop folder (D13 wrapper); 486 move_uploaded_file (D10).
- lib/sx_sitelook.php: 18 brandkit site folder (D13 wrapper); 337 glob (D6); 442, 444 hero unlink + copy into
  PM_ROOT/assets (D10).
- lib/sx_studio.php: 782 logo read (D9); 1319, 1490, 1614 glob (1490 and 1614 with GLOB_BRACE) (D6).
- lib/sx_teamaudit.php: 19 audit folder (D13 wrapper); 48 FILE_APPEND | LOCK_EX append (D13 wrapper); 167, 557 glob (D6).
- lib/sx_wacampaign.php: 471 data file by relative path (D13 wrapper).
- lib/ui.php: 287, 376 logo name; 296, 381 logo is_file(PM_ROOT . '/' . $logo) (D9).
- lib/view_audit.php: 66 is_writable(PM_DATA) (D11).
- lib/view_ops_business.php: 25, 91 logo/signature names; 56, 120, 128 logo/signature is_file(PM_ROOT . '/' ...) (D9).
- lib/view_social_kit.php: 12 glob (D6); 163 photo is_file (D13 wrapper); 185 hero path prefix check (D13 wrapper).
- lib/wa_biz.php: 331 CURLFile (D7).
- lib/sx_repost.php: 90 CURLOPT_FILE (D7).
- lib/auth.php: 141 writes the sales .env (no change, not data, lint allow-list); 213 logo is_file (D9).
- lib/social_manage.php: 32, 48 writes the sales .env (no change, not data, lint allow-list).
- lib/social_modules.php: 6 glob of the sx_*.php code files (no change, lint allow-list).
- panel/image.php: 23, 27 realpath on sales/assets (D9).
- public/sales-image.php (panel root): pm_image_pick + readfile on APP_ROOT/sales/assets (D9).
- panel/entry.php: 28 is_writable of the panel logs folder (no change, not sales data).
- enquire.php: 59 logo name for the public page (D13; how a public page shows a stored picture is C1 work, the
  panel image server needs a sign-in).
- cron.php, doc.php, media.php, wa.php, enquire.php, shop.php, fb_connect.php and the CLI scripts reach storage only through
  store.php and lib helpers (D13 wrapper; decision 9 gives them db()).

Counts: every flock( line (35) is in D4, D5, D7 or D12. Every PM_DATA/PM_OUT line (114) is listed above under one task.
The D13 builder re-runs the three greps and adds any line missing here before closing.
