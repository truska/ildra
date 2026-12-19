-- Additive only. The separate reviewed CLI reconciler handles historical data.
ALTER TABLE migration_enrolments
 ADD COLUMN IF NOT EXISTS password_recovered_at DATETIME NULL,
 ADD COLUMN IF NOT EXISTS completion_method VARCHAR(40) NULL;
