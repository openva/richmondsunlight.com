-- Indexes video_transcript.date_modified and video_index.date_modified, so that search's five-minute
-- rebuild of videos_delta (deploy/manticore.conf, deploy/video-documents.php --since) finds the
-- videos whose transcripts or chyrons have just changed, without reading every line (about 3
-- million) and every chyron (about 1.25 million). Run this in production before deploying video
-- search: it works without these, but each rebuild would read both tables in full.
--
-- BEFORE RUNNING: look for long-running queries on `video_transcript` or `video_index` (a backup,
-- an export, rs-video-processor), and wait for them to finish:
--
--     SELECT id, user, time, state, LEFT(info, 100) AS query
--     FROM information_schema.processlist WHERE command <> 'Sleep' ORDER BY time DESC;
--
-- Why: changing a table's definition has to wait for every running query on it to finish, and every
-- query that starts in the meantime waits behind the change. A long query can therefore back up the
-- whole site. MariaDB will wait for a table's lock for a day by default, so the first statements
-- below make this give up after 5 seconds instead. If a statement fails with "Lock wait timeout
-- exceeded," nothing has changed; wait a minute and run it again.
--
-- Every statement can be run again safely, and the steps are independent, so they can be run one at
-- a time. (phpMyAdmin's Import stops at the first error, so a failure doesn't run the later steps.)

SET SESSION lock_wait_timeout = 5;
SET SESSION innodb_lock_wait_timeout = 5;

-- 1. Each index is built without locking its table against reads or writes, though building it
--    reads the whole table, so it can take a minute or so, and is best done at a quiet time.
ALTER TABLE `video_transcript`
    ADD INDEX IF NOT EXISTS `date_modified` (`date_modified`),
    ALGORITHM=INPLACE, LOCK=NONE;

ALTER TABLE `video_index`
    ADD INDEX IF NOT EXISTS `date_modified` (`date_modified`),
    ALGORITHM=INPLACE, LOCK=NONE;

-- 2. What that did: each should list a `date_modified` index.
SHOW INDEX FROM `video_transcript` WHERE Key_name = 'date_modified';
SHOW INDEX FROM `video_index` WHERE Key_name = 'date_modified';
