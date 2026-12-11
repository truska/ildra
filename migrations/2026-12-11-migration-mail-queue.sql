-- Reviewed migration mail runs. Creates empty tables only. Never sends or enrols accounts.
CREATE TABLE IF NOT EXISTS migration_mail_runs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 actor_user_id INT UNSIGNED NOT NULL, actor_role VARCHAR(30) NOT NULL,
 campaign_revision INT UNSIGNED NOT NULL, environment_host VARCHAR(255) NOT NULL,
 environment_origin VARCHAR(255) NOT NULL, redirect_to VARCHAR(255) NOT NULL DEFAULT '',
 status VARCHAR(20) NOT NULL DEFAULT 'queued', next_batch_at DATETIME NOT NULL,
 last_message TEXT NULL, created_at DATETIME NOT NULL, completed_at DATETIME NULL,
 INDEX idx_migration_mail_due (status,next_batch_at)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS migration_mail_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, run_id BIGINT UNSIGNED NOT NULL,
 user_id INT UNSIGNED NOT NULL, email VARCHAR(255) NOT NULL,
 operation VARCHAR(30) NOT NULL, recipient_snapshot CHAR(64) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'pending', result TEXT NULL,
 attempted_at DATETIME NULL, completed_at DATETIME NULL,
 UNIQUE KEY uniq_migration_mail_user (run_id,user_id),
 INDEX idx_migration_mail_pending (run_id,status,id)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
