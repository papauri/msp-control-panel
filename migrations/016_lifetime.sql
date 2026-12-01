-- Lifetime licence type and HMS saved items (owner 2026-12-01, plan .claude/LIFETIME_PLAN.md). Additive.
-- A lifetime licence = cp_tenants.paid_until set to 2100-12-31 (BILLING_LIFETIME_UNTIL) plus lifetime_at set.
-- cp_documents.lifetime: 1 = paying this invoice in full grants a lifetime licence (a quote copies it to its invoice).
-- cp_catalog_items.lifetime: 1 = picking this saved item ticks the lifetime box on the document.
-- cp_tenants.lifetime_at: when the business became lifetime (NULL = not lifetime).
-- cp_tenants.lifetime_before: paid_until before it became lifetime (where a take-back or End lifetime returns to).
-- cp_tenants.lifetime_payment_id: the payment that granted it (NULL when set by hand).
-- cp_payments.lifetime: 1 = this payment granted the lifetime licence (its months stay 0).
-- The saved items below are added only when no saved item with the same name exists, so a re-run adds nothing.
-- Item 1 is active at MWK 4,000,000. Items 2-10 are switched off at 0.00 for the owner to price on Settings > Saved items.
-- Descriptions hold no semicolons and no apostrophes (scripts/migrate.php splits on every semicolon).

ALTER TABLE cp_documents
  ADD COLUMN lifetime TINYINT(1) NOT NULL DEFAULT 0 AFTER extend_months;

ALTER TABLE cp_catalog_items
  ADD COLUMN lifetime TINYINT(1) NOT NULL DEFAULT 0 AFTER billing_interval;

ALTER TABLE cp_tenants
  ADD COLUMN lifetime_at DATETIME NULL AFTER paid_until,
  ADD COLUMN lifetime_before DATE NULL AFTER lifetime_at,
  ADD COLUMN lifetime_payment_id INT UNSIGNED NULL AFTER lifetime_before;

ALTER TABLE cp_payments
  ADD COLUMN lifetime TINYINT(1) NOT NULL DEFAULT 0 AFTER months;

INSERT INTO cp_catalog_items (category, item, description, unit_price, unit, currency, is_active, sort, billing_interval, lifetime)
  SELECT 'licence', 'Hotel Management System - Full system, lifetime licence (once-off)',
'A permanent licence to the full hotel management system, paid once. It never expires and has no monthly licence fee. It covers the software exactly as it is on the day of purchase. Updates, support, hosting, set-up, data import and training are separate paid items.

Modules included:
- Bookings & Reservations: availability, rates, packages and discounts, the room calendar, room assignment, check-in and check-out.
- Housekeeping: the cleaning status of every room, kept up to date by the team.
- Point of Sale (till): restaurant and bar orders, tables, open tabs, charges to a room and receipts.
- Stock & Inventory: stock received and used (first in, first out), recipes, wastage, suppliers, purchase orders and reorder levels.
- Conference & Events: venue enquiries and bookings with their payments, guarded against double booking.
- Gym & Fitness: membership packages with fees and expiry dates, member check-in and classes.
- Finance & Payments: invoices, receipts, quotations, credit notes, payments, refunds, shift close and end-of-day reports, with VAT.
- Website & CMS: change the pages, photos, deals and reviews of the guest website without a developer.
- Kitchen Display: food orders appear on a kitchen screen as they are placed.
- Bar Display: drinks orders appear on a bar screen.
- Coffee Bar Display: coffee orders appear on a counter screen.
- Room Service Station: room service orders on their own station screen.

Also included: the guest website with its online booking engine (live room availability and booking confirmation), guest emails (booking confirmation, before arrival, review request after the stay), staff accounts with roles and page permissions (no limit on the number of staff users), activity logs and database backups.

Not included: the Assistant add-on, hardware (screens, tablets, printers), hosting, the domain name, updates and support.',
    4000000.00, NULL, 'MWK', 1, 1, NULL, 1
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM cp_catalog_items WHERE item = 'Hotel Management System - Full system, lifetime licence (once-off)');

INSERT INTO cp_catalog_items (category, item, description, unit_price, unit, currency, is_active, sort, billing_interval, lifetime)
  SELECT 'service', 'Set-up and installation',
'Setting up the hotel management system for your business: installing it on your hosting and domain, entering your company details, taxes and payment methods, creating the staff accounts with their roles, and a final check that bookings, the till and the reports work. Hosting and the domain name are separate items.',
    0.00, NULL, 'MWK', 0, 2, NULL, 0
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM cp_catalog_items WHERE item = 'Set-up and installation');

INSERT INTO cp_catalog_items (category, item, description, unit_price, unit, currency, is_active, sort, billing_interval, lifetime)
  SELECT 'service', 'Data import',
'Bringing your existing records into the system from Excel or CSV files: rooms and rates, menu items and prices, stock items with opening quantities, suppliers and upcoming bookings. Every import is checked with you before it goes in. Staff accounts are set up by hand, not imported.',
    0.00, NULL, 'MWK', 0, 3, NULL, 0
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM cp_catalog_items WHERE item = 'Data import');

INSERT INTO cp_catalog_items (category, item, description, unit_price, unit, currency, is_active, sort, billing_interval, lifetime)
  SELECT 'service', 'Staff training (per day)',
'One day of on-site training for your team, by department: front desk (bookings, check-in and check-out), restaurant and bar (till, tables and order screens), stores (stock and purchase orders) and managers (payments, reports and end of day). Includes the manager guides as PDF.',
    0.00, 'day', 'MWK', 0, 4, NULL, 0
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM cp_catalog_items WHERE item = 'Staff training (per day)');

INSERT INTO cp_catalog_items (category, item, description, unit_price, unit, currency, is_active, sort, billing_interval, lifetime)
  SELECT 'service', 'HMS support and updates plan (monthly)',
'Monthly support and updates for the hotel management system: help by phone and email during working hours, fixes for faults in the system, and the new versions we release while the plan runs. Hosting, hardware and new custom features are not included.',
    0.00, 'month', 'MWK', 0, 5, 1, 0
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM cp_catalog_items WHERE item = 'HMS support and updates plan (monthly)');

INSERT INTO cp_catalog_items (category, item, description, unit_price, unit, currency, is_active, sort, billing_interval, lifetime)
  SELECT 'hosting', 'HMS hosting (monthly)',
'Monthly hosting for the hotel management system and the guest website: secure (https) web hosting, the database and regular backups. The domain name is a separate item.',
    0.00, 'month', 'MWK', 0, 6, 1, 0
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM cp_catalog_items WHERE item = 'HMS hosting (monthly)');

INSERT INTO cp_catalog_items (category, item, description, unit_price, unit, currency, is_active, sort, billing_interval, lifetime)
  SELECT 'software', 'Assistant add-on (monthly)',
'Monthly add-on: the Assistant inside the hotel management system. Staff ask questions in plain words and get answers from the hotel data they are allowed to see, for example arrivals for today, sales or stock running low.',
    0.00, 'month', 'MWK', 0, 7, 1, 0
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM cp_catalog_items WHERE item = 'Assistant add-on (monthly)');

INSERT INTO cp_catalog_items (category, item, description, unit_price, unit, currency, is_active, sort, billing_interval, lifetime)
  SELECT 'hardware', 'Extra display station (kitchen, bar or coffee)',
'One more order display screen for the kitchen, bar or coffee counter: the screen, set-up on your network and connection to the system so orders from the till appear on it. The matching display module (Kitchen, Bar or Coffee Bar Display) must be on your licence.',
    0.00, NULL, 'MWK', 0, 8, NULL, 0
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM cp_catalog_items WHERE item = 'Extra display station (kitchen, bar or coffee)');

INSERT INTO cp_catalog_items (category, item, description, unit_price, unit, currency, is_active, sort, billing_interval, lifetime)
  SELECT 'hardware', 'Tablet bundle',
'A tablet set up for staff with the system installed as an app on the home screen, for taking orders at the table, housekeeping room updates or the front desk. Includes set-up.',
    0.00, NULL, 'MWK', 0, 9, NULL, 0
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM cp_catalog_items WHERE item = 'Tablet bundle');

INSERT INTO cp_catalog_items (category, item, description, unit_price, unit, currency, is_active, sort, billing_interval, lifetime)
  SELECT 'hardware', 'Receipt printer bundle',
'A receipt printer connected to the till for printing customer receipts, with set-up.',
    0.00, NULL, 'MWK', 0, 10, NULL, 0
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM cp_catalog_items WHERE item = 'Receipt printer bundle');

-- ROLLBACK (not run by scripts/migrate.php: every line here is a comment). The owner runs it by hand, and only before
-- any lifetime licence was granted (afterwards the lifetime columns hold real state). Then also remove the row
-- '016_lifetime.sql' from cp_schema_migrations so the file is not seen as applied.
-- Note: the DELETE checks cp_document_items only. cp_recurring.items_json can also name a catalog_item_id: check it first.
--
-- DELETE FROM cp_catalog_items
--   WHERE item IN ('Hotel Management System - Full system, lifetime licence (once-off)', 'Set-up and installation',
--     'Data import', 'Staff training (per day)', 'HMS support and updates plan (monthly)', 'HMS hosting (monthly)',
--     'Assistant add-on (monthly)', 'Extra display station (kitchen, bar or coffee)', 'Tablet bundle', 'Receipt printer bundle')
--   AND id NOT IN (SELECT catalog_item_id FROM cp_document_items WHERE catalog_item_id IS NOT NULL);
-- ALTER TABLE cp_payments DROP COLUMN lifetime;
-- ALTER TABLE cp_tenants DROP COLUMN lifetime_payment_id, DROP COLUMN lifetime_before, DROP COLUMN lifetime_at;
-- ALTER TABLE cp_catalog_items DROP COLUMN lifetime;
-- ALTER TABLE cp_documents DROP COLUMN lifetime;
-- DELETE FROM cp_schema_migrations WHERE filename = '016_lifetime.sql';
