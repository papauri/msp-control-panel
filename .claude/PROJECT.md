# MSP control panel: map card (updated 2026-12-06)
WHAT: Private PHP panel that licenses and bills the owner's hotel PMS/HMS installs (signed licence answers, trials, invoices, ProManaged billing).
STACK: PHP 7.4+ (8.3 used), MySQL (tables prefixed cp_), openssl, vendored PHPMailer and TCPDF in lib/, cPanel hosting, GitHub (main).
LIVE SYSTEM: yes   (details: see STATUS.md and README.md, never copied here)
RUN / TEST / LINT: no run script or Composer/npm file found. Deploy: cPanel pulls main. Migrate: `php scripts/migrate.php`.
  Pure tests (no DB): `php scripts/tests/<name>.php` (e.g. status_test.php, signing_test.php, backup_users_test.php).
  `--db` test variants touch the live DB: do not run them without the owner's OK. LINT: none found.
CRITICAL AREAS:
- money -> app/billing.php, app/billing_mail.php, app/recurring.php, app/reports.php, app/pdf.php, app/xlsx.php, public/invoices.php, public/statement.php, public/recurring.php, public/reports.php, public/assets/billing.js
- quantities -> app/catalog.php, public/recurring.php
- time -> app/trials.php, app/recurring.php, app/maintenance.php, app/status.php, app/automation.php
- access -> app/auth.php, app/users.php, app/totp.php, app/csrf.php, app/ratelimit.php, public/login.php, public/logout.php, public/users.php, public/staff.php, public/setup.php
- security -> app/keys.php, app/signing.php, app/env.php, app/audit.php, app/pwreset.php, public/forgot.php, public/reset.php, public/keys.php, public/account.php, .htaccess, public/.htaccess
- data -> app/backup.php, app/dbexport.php, app/db.php, app/tenants.php, app/clients.php, app/deploy.php, public/backups.php, public/deploy.php, scripts/backup-all.php, scripts/export-db.php, scripts/deploy-check.php
- messages -> app/mailer.php, app/billing_mail.php, app/email_templates.php, public/outbox.php, lib/phpmailer/
- decision -> app/status.php, app/trials.php, app/hms.php, app/domain.php, client/licence-verify.php, public/api/licence.php
- state -> app/maintenance.php, public/maintenance.php, migrations/, scripts/migrate.php, database/
- integrations -> public/api/licence.php, public/api/hms-staff.php, app/hms.php, app/ai.php, public/ai.php, app/deploy.php, client/licence-verify.php
- sales (dormant, Phase 1 shipped 2026-12-05) -> sales/ (copy of ProManaged Proposals b706853, see sales/SOURCE.txt; sales/vendor committed), sales/.htaccess, sales/composer.json, sales/panel/entry.php (front controller: panel sign-in, sales CSP, route redirect), sales/panel/routes.php (route map, CSP, billing-POST refusal), sales/panel/image.php + public/sales-image.php (signed-in image server), sales/lib/auth.php (sign-in bridge, fails closed), sales/lib/store.php (data folders PM_DATA_DIR/PM_OUT_DIR; dormant switch pm_live/SALES_LIVE; pm_curl_exec), sales/lib/mail.php, sales/lib/engage.php, sales/cron.php (404 while dormant), sales/lib/run_agents.php, send_due.php, poll_run.php, social_run.php, agent_worker.php (CLI, exit while dormant), public/assets/sales/ (sales.css scoped .sales-app), app/view.php sidebar groups
- sales messages/money -> sales/lib/mail.php, sales/lib/engage.php, sales/lib/run_agents.php, sales/lib/send_due.php, sales/lib/social_run.php (any sales send or spend: messages + money rules)
- sales secrets -> sales/.env (never committed; sales/.gitignore covers data/, output/, .env), sales/.env.example (names only)
KEY FILES:
- README.md - setup on cPanel, security notes
- BILLING.md - billing design
- STATUS.md - live state, in-progress work, owner decisions
- EMERGENCY.md / MOVING.md - recovery and moving the database
- app/bootstrap.php - app boot and loading
- public/api/licence.php - signed licence endpoint called by each HMS
- client/licence-verify.php - licence verifier copy for hotels
- app/signing.php - licence signing with the private key
- app/keys.php - key handling
- migrations/ - schema, applied in order by scripts/migrate.php
- scripts/tests/ - test suites (_harness.php shared)
- .claude/DEPLOY_HOTEL_SPEC.md - hotel side of Update from Remote
- scripts/tests/sales_*_test.php - 9 sales suites (pure; keep them dormant, no live sends)
- public/sales.php, sales-leads.php, sales-mailbox.php, sales-whatsapp.php, sales-targeting.php, social.php, brand.php, insights.php, sales-audit.php, sales-settings.php - 10 sales screens (inside the panel)
- .claude/SALES_MERGE_PLAN.md - sales merge plan (Phase C and later still to do)
CONVENTIONS: no Composer, no sodium, no build step; migrations applied by the agent, then `php scripts/export-db.php` refreshes database/ (git-ignored).
DEEPER MAPS: BILLING.md (billing design) | STATUS.md (live state) | .claude/DEPARTMENTS.md (department leads: panel-billing/licensing/hms/messages/operations/support/security-lead, 2026-12-03)
