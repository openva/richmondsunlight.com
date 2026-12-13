-- The daily email (see htdocs/includes/class.DailyEmail.php). Run this in production BEFORE deploying
-- it (here, and then rs-machine, whose daily_email task reads these). The code before it doesn't
-- read them, so running it early does no harm.
--
-- 1. users.daily_news: whether the user has signed up for the daily email ("y" or "n").
-- 2. users.confirmed: whether the user has confirmed their email address, by following the link in
--    the confirmation email (or by signing up while logged in to their account). The email goes
--    only to users with both.
-- 3. An index on users.email, by which signing up finds an existing account. users has about
--    90,000 rows, so this takes a few seconds. It doesn't lock the table (LOCK=NONE), so the site
--    carries on.
-- 4. daily_email: what sending the email, and its links, need to know about each user who has
--    signed up (and no one else), deleted with the user:
--    - hash: the token in the links in their confirmation email and in each daily email (to
--      confirm, and to unsubscribe). It never changes, so old links keep working.
--    - requested: when they last asked for a confirmation email: its link expires a week later,
--      and another isn't sent within 10 minutes of it. It's emptied when they confirm or
--      unsubscribe, so that an old confirmation link can't sign them up again.
--    - sent: the day whose email they were last sent, so that no one gets a day twice.
--
-- If a statement fails with "Lock wait timeout exceeded," nothing has changed; wait a minute and run
-- it again. Every statement can be run again safely.

SET SESSION lock_wait_timeout = 5;
SET SESSION innodb_lock_wait_timeout = 5;

-- 1, 2, and 3.
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS daily_news ENUM('y','n') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'n' AFTER mailing_list,
    ADD COLUMN IF NOT EXISTS confirmed ENUM('y','n') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'n' AFTER daily_news,
    ADD INDEX IF NOT EXISTS email (email),
    ALGORITHM=INPLACE, LOCK=NONE;

-- 4.
CREATE TABLE IF NOT EXISTS daily_email (
    user_id INT UNSIGNED NOT NULL,
    hash CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    requested DATETIME DEFAULT NULL,
    sent DATE DEFAULT NULL,
    date_created DATETIME NOT NULL,
    PRIMARY KEY (user_id),
    UNIQUE KEY hash (hash),
    CONSTRAINT daily_email_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
