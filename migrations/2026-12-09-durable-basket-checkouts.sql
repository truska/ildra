CREATE TABLE IF NOT EXISTS basket_checkouts (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    booking_ref VARCHAR(64) NOT NULL UNIQUE,
    user_id INT UNSIGNED NOT NULL,
    payload LONGTEXT NOT NULL,
    payload_sha CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    currency CHAR(3) NOT NULL,
    livemode TINYINT(1) NOT NULL,
    due_pence BIGINT NOT NULL,
    credit_pence BIGINT NOT NULL DEFAULT 0,
    coupon_id INT UNSIGNED NULL,
    state VARCHAR(20) NOT NULL DEFAULT 'creating',
    stripe_session_id VARCHAR(255) NULL UNIQUE,
    stripe_payment_intent VARCHAR(255) NULL UNIQUE,
    fulfilled_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_basket_checkout_user_state(user_id,state),
    INDEX idx_basket_checkout_coupon_state(coupon_id,state)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS basket_checkout_mail (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    checkout_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    delivery_key VARCHAR(80) NOT NULL,
    state VARCHAR(20) NOT NULL DEFAULT 'pending',
    attempted_at DATETIME NULL,
    finished_at DATETIME NULL,
    UNIQUE KEY uniq_basket_checkout_delivery(checkout_id,delivery_key),
    INDEX idx_basket_checkout_mail_state(state)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
