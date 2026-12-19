-- Optional manual equivalent; the finance writer prepares this before its transaction.
CREATE TABLE IF NOT EXISTS finance_submission_claims (
    submission_key VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
