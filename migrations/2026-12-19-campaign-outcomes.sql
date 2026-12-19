-- Apply after the existing campaign and onboarding queue tables are installed.
-- Shared schema helpers apply the same additive changes before processing.
ALTER TABLE email_campaigns
 MODIFY status ENUM('draft','scheduled','sending','sent','paused','cancelled','failed','completed_with_errors') NOT NULL DEFAULT 'draft',
 ADD COLUMN IF NOT EXISTS last_error TEXT NULL;
ALTER TABLE email_campaign_recipients
 MODIFY status ENUM('pending','sending','sent','failed','skipped','unsubscribed','uncertain','needs_review') NOT NULL DEFAULT 'pending';
ALTER TABLE migration_mail_runs MODIFY status VARCHAR(32) NOT NULL DEFAULT 'queued';
ALTER TABLE migration_mail_items
 ADD COLUMN IF NOT EXISTS email_log_id INT UNSIGNED NULL,
 ADD COLUMN IF NOT EXISTS invitation_id BIGINT UNSIGNED NULL;
