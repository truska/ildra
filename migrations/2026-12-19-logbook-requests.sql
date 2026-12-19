CREATE TABLE IF NOT EXISTS horse_logbook_requests (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_key CHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    requested_by_user_id INT UNSIGNED NOT NULL,
    requested_by_name VARCHAR(255) NOT NULL,
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY unique_request_key (request_key)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS horse_logbook_request_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id INT UNSIGNED NOT NULL,
    purchase_id INT UNSIGNED NOT NULL,
    horse_id INT UNSIGNED NOT NULL,
    owner_user_id INT UNSIGNED DEFAULT NULL,
    snapshot_json LONGTEXT NOT NULL,
    UNIQUE KEY one_request_per_purchase (purchase_id),
    INDEX (request_id),
    INDEX (horse_id),
    INDEX (owner_user_id)
) ENGINE=InnoDB;
