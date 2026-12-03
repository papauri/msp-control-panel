-- Which hotel staff member's page visit made a check-in (owner 2026-12-04, .claude/STAFF_SIGNOUT_PLAN.md design 7). Additive, nullable.
-- cp_licence_checks.checked_by: "Full name (username)" or "username" from the hotel's optional request field user
-- {username, name}, cleaned by hms_checkin_user (app/hms.php). Written only on the authenticated log row in
-- public/api/licence.php, never on a denied one. Stored as text, because a deleted person drops out of cp_hms_staff.
-- NULL = an automatic check (the panel's nudge, a cron script), an older hotel system, or a row from before this file.
-- Shown as the "User" column of Recent check-ins on the business page (public/tenant.php).
-- Apply this BEFORE the panel code that writes it goes live: licence_log swallows errors, so code ahead of the column
-- would silently lose every check-in a staff page visit made (rows without a user leave the column out and still log).
-- No semicolons in comments or values (scripts/migrate.php splits on every semicolon).

ALTER TABLE cp_licence_checks
  ADD COLUMN checked_by VARCHAR(255) NULL DEFAULT NULL AFTER result_status;

-- ROLLBACK (not run by scripts/migrate.php: every line here is a comment). The owner runs it by hand, after going back to
-- code from before this file. It drops only the check-in user names. Then also remove the row '020_licence_check_user.sql'
-- from cp_schema_migrations so the file is not seen as applied.
--
-- ALTER TABLE cp_licence_checks DROP COLUMN checked_by;
-- DELETE FROM cp_schema_migrations WHERE filename = '020_licence_check_user.sql';
