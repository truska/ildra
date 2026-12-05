-- Additive archive flags. Existing content remains active.
-- Run only if each column is absent; application setup also adds these columns.
ALTER TABLE news_articles ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE faqs ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0;
-- Preserve publication of existing FAQs; new FAQs are saved with explicit status.
ALTER TABLE faqs ADD COLUMN is_published TINYINT(1) NOT NULL DEFAULT 1;
