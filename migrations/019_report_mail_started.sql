-- When the email of a problem report was last started (owner 2026-12-04, app/report_terms.php). Additive, nullable.
-- cp_problem_reports.mail_started_at: set (PHP clock) each time a send claims the report (mail_status -> 'sending').
-- A send stuck in 'sending' counts as stuck 10 minutes after THIS time, and a report cannot be deleted for those
-- 10 minutes. Before, both counted from created_at, so a second Send on an older report could email it twice.
-- The cron scripts/report-mail.php retries unsent reports and spaces failed tries from this time.
-- Rows sent before this file have NULL here: the code then falls back to created_at (COALESCE).
-- No semicolons in comments or values (scripts/migrate.php splits on every semicolon).

ALTER TABLE cp_problem_reports
  ADD COLUMN mail_started_at DATETIME NULL DEFAULT NULL AFTER mail_status;

-- ROLLBACK (not run by scripts/migrate.php: every line here is a comment). The owner runs it by hand, after going back to
-- code from before this file. It drops only the send times. Then also remove the row '019_report_mail_started.sql' from
-- cp_schema_migrations so the file is not seen as applied.
--
-- ALTER TABLE cp_problem_reports DROP COLUMN mail_started_at;
-- DELETE FROM cp_schema_migrations WHERE filename = '019_report_mail_started.sql';
