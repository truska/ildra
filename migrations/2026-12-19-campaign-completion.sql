CREATE TABLE IF NOT EXISTS campaign_completions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 source_kind VARCHAR(20) NOT NULL, source_id BIGINT UNSIGNED NOT NULL,
 payload_json LONGTEXT NOT NULL,
 notification_status VARCHAR(20) NOT NULL DEFAULT 'pending',
 notification_error TEXT NULL, email_log_id INT UNSIGNED NULL,
 notification_attempts INT UNSIGNED NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, notified_at DATETIME NULL,
 UNIQUE KEY one_completion (source_kind,source_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS campaign_delivery_reviews (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 source_kind VARCHAR(20) NOT NULL, source_id BIGINT UNSIGNED NOT NULL,
 recipient_id BIGINT UNSIGNED NULL, actor_user_id INT UNSIGNED NOT NULL,
 action VARCHAR(40) NOT NULL, reason TEXT NOT NULL, detail_json LONGTEXT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX (source_kind,source_id,recipient_id)
) ENGINE=InnoDB;
