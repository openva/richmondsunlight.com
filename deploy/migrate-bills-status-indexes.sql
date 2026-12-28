-- bills_status's indexes. The site doesn't depend on this, so it can be run in production before or
-- after the code is deployed, at a quiet time.
--
-- 1. Drop three indexes that repeat others, and so only take up memory and slow down writes:
--    - combo: the same columns as bills_status_unique (which still keeps an event from being stored
--      twice).
--    - bill_id: the first column of bills_status_unique.
--    - chamber: despite its name, it's on id, the primary key.
-- 2. Add latest_translation, with everything that's needed to find a bill's latest status, as every
--    bill's page does several times (see Bill2::fetchBasicInfo() and Bill2::related()).
--
-- The table has about a million rows. It isn't locked while the index is built (LOCK=NONE), so the
-- site and rs-machine carry on; if the server can't do it that way, it stops with an error rather
-- than lock the table.
--
-- If it fails with "Lock wait timeout exceeded," nothing has changed; wait a minute and run it again.
-- It can be run again safely.

SET SESSION lock_wait_timeout = 5;

ALTER TABLE bills_status
    DROP INDEX IF EXISTS combo,
    DROP INDEX IF EXISTS bill_id,
    DROP INDEX IF EXISTS `chamber`,
    ADD INDEX IF NOT EXISTS latest_translation (bill_id, date, id, translation),
    ALGORITHM=INPLACE,
    LOCK=NONE;
