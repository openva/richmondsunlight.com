-- Smart portfolios' keywords (see Portfolio::CRITERIA). Run this in production before the code that
-- uses it is deployed: that code reads this column for every smart portfolio, here, in rs-api, and in
-- rs-machine. The code before it ignores the column. It can be run again safely.

SET SESSION lock_wait_timeout = 5;

ALTER TABLE dashboard_watch_lists
    ADD COLUMN IF NOT EXISTS keywords varchar(120) DEFAULT NULL
        COMMENT 'Words that a bill''s title, summary, or tags must have.' AFTER committee_id;
