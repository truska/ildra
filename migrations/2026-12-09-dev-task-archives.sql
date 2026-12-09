-- Equivalent to ensureDevTaskTables(); run before archive transactions.
ALTER TABLE dev_tasks MODIFY COLUMN status ENUM('open','completed','future','closed','on_hold','archived') NOT NULL DEFAULT 'open';
ALTER TABLE dev_tasks ADD COLUMN IF NOT EXISTS archived_from_status VARCHAR(32) DEFAULT NULL;
