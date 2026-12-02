-- Per-business system version override (owner 2026-12-03, app/vendor.php). Additive, both columns nullable.
-- The version every business shows is global (cp_settings system_version and system_released, set on Settings > Supplier and
-- version). These two columns let one business show its own version instead (Businesses > a business > Details and key).
-- cp_tenants.system_version: the override version, for example 2026.12.1 (NULL = use the global version).
-- cp_tenants.system_released: the release date of that override version (NULL when there is no override).
-- Both are sent in the signed licence answer (public/api/licence.php). The code works before this file is applied: it then
-- uses the global version and shows the override form switched off.
-- No semicolons in comments or values (scripts/migrate.php splits on every semicolon).

ALTER TABLE cp_tenants
  ADD COLUMN system_version VARCHAR(20) NULL DEFAULT NULL,
  ADD COLUMN system_released DATE NULL DEFAULT NULL;

-- ROLLBACK (not run by scripts/migrate.php: every line here is a comment). The owner runs it by hand. It drops only the
-- overrides set on business pages. Then also remove the row '017_system_version.sql' from cp_schema_migrations so the file
-- is not seen as applied.
--
-- ALTER TABLE cp_tenants DROP COLUMN system_released, DROP COLUMN system_version;
-- DELETE FROM cp_schema_migrations WHERE filename = '017_system_version.sql';
