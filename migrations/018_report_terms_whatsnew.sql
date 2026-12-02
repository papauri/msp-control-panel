-- Report a problem, licence terms acceptance, What's new and banners (owner 2026-12-03, app/report_terms.php). Additive.
-- Contract with the hotels: .claude/SPEC_2026-12-03_report-terms-whatsnew.md sections 1-4.
-- cp_tenants.report_enabled / report_who: the business's Report a problem button (on by default, all signed-in staff).
-- cp_tenants.terms_auto_accept: 1 = record acceptance of the next published terms automatically (once, then back to 0).
-- cp_problem_reports: what a business's staff reported (public/api/report.php). Nothing is ever deleted.
-- cp_terms_versions: the licence terms. version NULL = the one draft. Published rows are never edited.
-- cp_terms_acceptances: one row per business per version (the first acceptance wins).
-- cp_release_notes: What's new per system version (shown when it equals the business's system version and show = 1).
-- cp_notices: banners at the top of the businesses' admin pages (tenant_id NULL = every business).
-- Times in created_at / recorded_at etc. are written by PHP (APP_TZ): the database clock differs on the host.
-- No semicolons in comments or values (scripts/migrate.php splits on every semicolon).

ALTER TABLE cp_tenants
  ADD COLUMN report_enabled TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN report_who VARCHAR(10) NOT NULL DEFAULT 'all',
  ADD COLUMN terms_auto_accept TINYINT(1) NOT NULL DEFAULT 0;

-- Rosalyn's was live before any terms were published (owner 2026-12-03): its acceptance of the FIRST published version is
-- recorded automatically. By slug, never by id.
UPDATE cp_tenants SET terms_auto_accept = 1 WHERE slug = 'rosalyns';

CREATE TABLE IF NOT EXISTS cp_problem_reports (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  subject VARCHAR(120) NOT NULL,
  message TEXT NOT NULL,
  page VARCHAR(255) NOT NULL DEFAULT '',
  browser VARCHAR(255) NOT NULL DEFAULT '',
  reporter_name VARCHAR(120) NOT NULL DEFAULT '',
  reporter_username VARCHAR(60) NOT NULL DEFAULT '',
  reporter_role VARCHAR(40) NOT NULL DEFAULT '',
  reporter_email VARCHAR(120) NOT NULL DEFAULT '',
  version VARCHAR(20) NOT NULL DEFAULT '',
  errors_json TEXT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  status ENUM('open','closed') NOT NULL DEFAULT 'open',
  note VARCHAR(1000) NULL,
  mail_status VARCHAR(20) NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  closed_at DATETIME NULL,
  closed_by INT UNSIGNED NULL,
  PRIMARY KEY (id),
  KEY idx_reports_status (status, id),
  KEY idx_reports_tenant (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cp_terms_versions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  version INT UNSIGNED NULL,
  title VARCHAR(120) NOT NULL,
  body MEDIUMTEXT NOT NULL,
  status ENUM('draft','published') NOT NULL DEFAULT 'draft',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by INT UNSIGNED NULL,
  published_at DATETIME NULL,
  published_by INT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_terms_version (version),
  KEY idx_terms_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cp_terms_acceptances (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  version INT UNSIGNED NOT NULL,
  accepted_by VARCHAR(120) NOT NULL,
  accepted_at DATETIME NOT NULL,
  source ENUM('hotel','auto','panel') NOT NULL,
  recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_terms_acc (tenant_id, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cp_release_notes (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  version VARCHAR(20) NOT NULL,
  title VARCHAR(120) NOT NULL,
  body TEXT NOT NULL,
  released DATE NULL,
  `show` TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_release_version (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cp_notices (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  message VARCHAR(300) NOT NULL,
  link VARCHAR(255) NOT NULL DEFAULT '',
  starts_on DATE NOT NULL,
  ends_on DATE NULL,
  tenant_id INT UNSIGNED NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by INT UNSIGNED NULL,
  PRIMARY KEY (id),
  KEY idx_notices_active (active, starts_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The starter terms (spec section 7) as the one DRAFT: hotels see nothing until the owner publishes it on Licence terms.
-- Skipped when any terms row exists already. CHAR(13) is removed in case this file was saved with Windows line ends.
INSERT INTO cp_terms_versions (version, title, body, status)
SELECT NULL, 'Software licence terms', REPLACE('These terms apply to the hotel management system supplied by ProManaged IT ("we") to your business ("you").

1. Licence. We grant you a non-exclusive, non-transferable licence to use the system for your own business, at the sites and for the modules on your licence, while your subscription is paid up or your licence is otherwise valid.
2. Accounts. You decide who on your staff gets access and what they may do. You keep passwords private and tell us straight away if you think an account has been misused.
3. Your data. The bookings, guests, sales, stock and other records you enter belong to you. We process them only to provide, support and back up the system, as set out in our data processing agreement.
4. Payment. Fees are as set out in your quotation or invoice. If payment is late, the system may first show reminders, then become view-only, and then stop, as described on your licence page. Your data is not deleted because of late payment.
5. Updates and support. We may update the system to fix faults, improve security or add features. We announce planned maintenance in the system beforehand where we can. Support is by email to the support address shown on your licence page.
6. Acceptable use. You will not copy, resell, reverse engineer or try to get around the licence checks of the system, and you will not use it for anything unlawful.
7. Availability. We work to keep the system available and your data backed up, but we cannot promise it will never be interrupted. Keep your own copies of anything you must not lose, such as reports you need for tax.
8. Liability. Our total liability to you in any year is limited to the fees you paid us in that year. We are not liable for indirect losses such as lost profits.
9. Ending the licence. Either side may end the licence with 30 days'' written notice. When it ends, we will give you an export of your data on request.
10. Changes to these terms. If we change these terms, the new version will be shown to your administrator to accept.
11. Law. These terms are governed by the laws of Malawi.', CHAR(13), ''), 'draft'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM cp_terms_versions);

-- ROLLBACK (not run by scripts/migrate.php: every line here is a comment). The owner runs it by hand. It drops the problem
-- reports, terms, acceptances, release notes and banners. Then also remove the row '018_report_terms_whatsnew.sql' from
-- cp_schema_migrations so the file is not seen as applied.
--
-- DROP TABLE cp_notices, cp_release_notes, cp_terms_acceptances, cp_terms_versions, cp_problem_reports
-- ALTER TABLE cp_tenants DROP COLUMN terms_auto_accept, DROP COLUMN report_who, DROP COLUMN report_enabled
-- DELETE FROM cp_schema_migrations WHERE filename = '018_report_terms_whatsnew.sql'
