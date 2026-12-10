-- Copyright © 2026 shawware.com.au

ALTER TABLE tasks
    MODIFY status ENUM('not_started', 'in_progress', 'done', 'paused') NOT NULL DEFAULT 'not_started';
