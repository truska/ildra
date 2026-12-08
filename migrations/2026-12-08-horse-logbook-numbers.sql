-- Run the ALTER only when horses.logbook_number is absent.
-- No backfill: allocate on the next successful logbook purchase/renewal.
ALTER TABLE horses ADD COLUMN logbook_number INT UNSIGNED NULL UNIQUE;
INSERT IGNORE INTO site_settings (setting_key, setting_value, updated_at)
VALUES ('next_horse_logbook_number', '1001', NOW());
