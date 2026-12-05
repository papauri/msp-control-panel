# Licence panel: departments and their leads (owner 2026-12-03)

The owner asked for "agentic employees in every department who will be helping lead this org", meaning the departments of
this panel, as the hotels already have them. Each department has one lead agent in `.claude/agents/`. A lead knows its
files and the settled rules of its area. It builds or audits work in that area, and it reviews other departments' changes
that touch its rules. The main session routes work to the lead whose files a task touches. Leads never dispatch each
other: a lead names the next one in its NEXT line.

| Department | Lead | Owns | Signs off on |
|---|---|---|---|
| Billing and money | `panel-billing-lead` | invoices, quotations, payments, receipts, statements, recurring, catalog, clients, reports, PDFs | any change that moves money or licence time bought by an invoice |
| Licensing and signing | `panel-licensing-lead` | signed licence answer, keys, status/trials/grace, businesses, domains, the hotel verifier | anything that changes what a hotel is told or how it is signed |
| Businesses and HMS link | `panel-hms-lead` | staff and modules pushed to the HMS, the Assistant (AI) package, payload fields the hotels read | any change to what the panel sends to or reads from a hotel |
| Messages and automations | `panel-messages-lead` | email sending, templates, Outbox, automations, send preview, maintenance mails | anything that sends email or changes who receives it |
| Operations | `panel-operations-lead` | deployments (Update from Remote), maintenance windows, backups, exports, migrations, moving/emergency | migrations, backups, deploy flow, anything run by cron |
| Support | `panel-support-lead` | problem reports, licence terms, What's new and banners, guides | wording the hotels' staff see from the panel |
| Security and access | `panel-security-lead` | sign-in, 2-step codes, users, sessions, CSRF, rate limits, password reset, audit log, .htaccess, secrets | any change to access, input at a trust boundary, or secrets |
| Sales (merged, dormant) | no sales lead (owner Q8): shared builders | `sales/` and the 10 public sales entries (`public/sales*.php`, social, brand, insights) | `panel-security-lead` for `sales/panel/` and `sales/lib/auth.php`; `panel-messages-lead` for anything that sends |

Shared parts that no department owns: the page shell `app/view.php` and `public/assets/app.css` (screens go to the
shared `ui-builder`, under the RULES.md UI rules), and `app/bootstrap.php`. The showcase stays with `artifacts-lead`.

## Step 0 for every lead
1. Read `.claude/PROJECT.md` (map card), then only the section of `STATUS.md` your brief names and its "Owner rules".
2. Read your own department map (your agent file), then only the files your brief names. Grep and read with offsets;
   never whole big files (`app/billing.php`, `public/tenant.php` and `public/document.php` are large).
3. The panel is LIVE, and this PC's `.env` points at the LIVE database. Never run anything that connects to it: no
   `php -S`, no script that calls `db()`, no `--db` test variants. Run `php -l` and the pure suites in `scripts/tests/`
   (check that a suite does not call `db()` before you run it).
4. Never edit a hotel repo: Rosalyn's is live. Hotel-side changes go in your NEXT line as a brief for the main session
   (Liwonde first, then a port to Rosalyn's).
5. Do not commit or push. The main session commits after review. Never touch `.env`, keys or `.claude/DEPLOY_ROLLBACK_PLAN.md`.
6. Report in the ECOSYSTEM shape (RESULT / CHANGED / VERIFIED / NEXT / RISKS), in under 150 words.

## Routing
- A task that touches two departments goes to the one that owns the riskier rule. Its NEXT line names the other for
  review (for example, billing builds a payment change, and licensing reviews the licence time it grants).
- Reviews still follow `risk-route.mjs`: a lead's work in its own area is reviewed by `reviewer-critical` (or by the lead
  that signs off, when the main session chooses that instead).
