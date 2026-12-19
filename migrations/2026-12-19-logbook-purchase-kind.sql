-- Existing/imported purchases remain NULL: their classification was not recorded.
-- The shared schema helper also applies this additive change before transactions.
ALTER TABLE horse_logbook_purchases
    ADD COLUMN IF NOT EXISTS purchase_kind VARCHAR(10) DEFAULT NULL AFTER valid_year;
