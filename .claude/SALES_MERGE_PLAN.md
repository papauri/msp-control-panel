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
- B1 (S4) the bridge must fail CLOSED. Sales `lib/auth.php`:86, :94, :240 treat pm_user()===null as admin + all brands.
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
- index.php:289 `pm_inbox_kick()` (lib/engage.php:1286-1309): if a mailbox is stale >20 min, SPAWNS `lib/poll_run.php` in the background (popen `start /B` engage.php:1305, exec `... &` :1307). It writes poll_state.json. poll_run reads IMAP and emails alerts (poll_run.php:66). No AI in the page itself.
- index.php:500-ish `pm_ta_view()` (lib/sx_teamaudit.php:119, called at index.php ~2483): writes the activity log per page view (once per 15 min per page).
- index.php:262-277 `?names=` / `?suggest=` GET: JSON search, calls web search/AI (`pm_suggest_web`, lib/suggest.php); no write besides cache.
- index.php:2493, :2856-2857 asset links; no writes. Other GET-time work inside tab views was not traced file by file (lib/view_*.php use `pm_load` reads; the `?tab=social` views touch media ping, lib/social.php:521 curl to media.php?ping=1).
- Spawners (POST-triggered, not on load): lib/agents.php:2394-2408 (`pm_agents_launch`; with no spawn it runs `pm_agents_run_here` in a shutdown function :2400), lib/brand_launch.php:229-231, lib/relearn.php:67-69, lib/swarm.php:66 (proc_open), lib/run_agents.php:23 (passthru). index.php:944 and :992 set ignore_user_abort for long batches. lib/agents.php:2364 fastcgi_finish_request.
- Outbound calls (all on POST or scheduler): Anthropic/Gemini lib/agents.php:718,829,888; WhatsApp lib/wa_biz.php:110,292,329,362,387; Facebook lib/social_manage.php:77, lib/fb_oauth.php:117, lib/sx_optimise.php:274. PHPMailer send in lib/mail.php.
- Writes outside data/: runtime image writes into `assets/` (logos, signature, `*_hero.*`): index.php:1887-1893, lib/settings_save.php:66-75,257, lib/sx_photodesk.php:398-401, lib/sx_sitelook.php:442-444, lib/brand_delete.php:142. Writes `.env` + `.env.bak`: lib/social_manage.php:32-34, lib/auth.php:19 (USER_ lines).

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
- Web `assets/` refs (relative URLs): index.php:2492 (app.css), :2856-2857 (app.js, ui.js), lib/auth.php:130,132 (logo, fonts), lib/brands.php:134,137,139 (`pm_brand_asset` returns `assets/...` used as BOTH a PM_ROOT file path and an img src: lib/ui.php:291,375; view_ops_business.php:56,90-91,120,128; store.php:173,178), lib/view_ops_business.php:90-91.
- PM_ROOT uses (server-side, stay in sales/): store.php:9 (`dirname(__DIR__)`), :13-14 (PM_DATA/PM_OUT defaults), :131 and auth.php:19 (.env path), mail.php:2 and pdf.php:2 (`PM_ROOT/vendor/autoload.php`), social.php:1210,1235, sx_cards.php:76 (fonts), sx_ops.php:67-69 (writable check of data/output/assets + vendor), social_manage.php:32-34 (.env write), plus the asset writes listed in section 1.
- RISK for S6: hero/logo/signature images are WRITTEN to `assets/` at runtime but a copied `public/assets/sales/` would serve a stale copy; uploads from the Settings screens will not appear on the web side unless the write target (or a serving path) is handled. Also the plan's "12 web assets references" matches the list above only partly (about 12 URL sites: index.php:2492,2856,2857; auth.php:130,132; view_ops_business.php:56,90-91,120,128; ui.php:291,375).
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
