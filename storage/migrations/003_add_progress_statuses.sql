-- Copyright © 2026 shawware.com.au

ALTER TABLE tasks
    MODIFY status ENUM('open', 'not_started', 'in_progress', 'done') NOT NULL DEFAULT 'not_started',
    ADD COLUMN started_at DATETIME NULL AFTER created_at;
