-- Merge the duplicate accounts of people who comment without logging in.
--
-- Commenting without a session creates a users row each time (create_user(), in
-- process-comments.php), so somebody who has commented a dozen times over a few years has a dozen
-- rows. This merges each set of rows that have no password and the same name and email (trimmed,
-- and case ignored) into the newest of them, which keeps its own fields but the earliest
-- date_created. It moves everything that refers to the others to that row, and then deletes them.
--
-- It leaves alone any set that includes a row that is trusted, is a legislator's
-- (representative_id), or has Photosynthesis (dashboard_user_data, dashboard_portfolios) or daily
-- email data, whose rows would be deleted with it (ON DELETE CASCADE). It doesn't touch accounts with
-- a password, even ones with the same name and email: a commenter's name and email are whatever they
-- typed, so they don't show that the commenter owns the account.
--
-- One poll vote per bill per user is allowed (polls.one_vote), so where a person voted on the same
-- bill from more than one of these rows, it keeps the earliest vote and deletes the rest.
--
-- It all happens in one transaction, which it leaves open: it never commits. The last SELECT reports
-- what it did (remaining_duplicates must be 0), and the temporary tables stay for a look at the sets
-- (merge_groups) and the rows they're made of (merge_map). So:
--
-- - Piped to the client, it's a dry run: when the client exits, the transaction is rolled back.
--     mariadb --defaults-group-suffix=_rdsadmin < deploy/merge-anonymous-users.sql
-- - To merge, run it in the client, check the summary, and then COMMIT (or ROLLBACK). Don't wait
--   long: until then, the rows it reads and changes are locked, and the site waits on them.
--     mariadb --defaults-group-suffix=_rdsadmin
--     > source deploy/merge-anonymous-users.sql
--     > COMMIT;
--
-- If a statement fails, the client stops, and nothing has changed (interactively, ROLLBACK). It's
-- safe to run again, and finds nothing more to do once done (until people comment again).

SET SESSION lock_wait_timeout = 5;
SET SESSION innodb_lock_wait_timeout = 5;

START TRANSACTION;

-- Every row with no password, a name and an email, and whether it must be left alone.
CREATE TEMPORARY TABLE merge_candidates AS
    SELECT u.id, TRIM(u.name) AS n, LOWER(TRIM(u.email)) AS e, u.date_created,
        (u.trusted = 'y' OR u.representative_id IS NOT NULL
            OR EXISTS (SELECT 1 FROM dashboard_user_data d WHERE d.user_id = u.id)
            OR EXISTS (SELECT 1 FROM dashboard_portfolios p WHERE p.user_id = u.id)
            OR EXISTS (SELECT 1 FROM daily_email de WHERE de.user_id = u.id)) AS special
    FROM users u
    WHERE (u.password IS NULL OR u.password = '')
        AND TRIM(COALESCE(u.name, '')) <> ''
        AND TRIM(COALESCE(u.email, '')) <> ''
    FOR UPDATE;

-- Each set to merge, and the row it's merged into.
CREATE TEMPORARY TABLE merge_groups AS
    SELECT n, e, MAX(id) AS keep_id, MIN(date_created) AS first_created
    FROM merge_candidates
    GROUP BY n, e
    HAVING COUNT(*) > 1 AND SUM(special) = 0;

-- Every row in those sets (the kept ones too, which map to themselves), and the row it becomes.
CREATE TEMPORARY TABLE merge_map (PRIMARY KEY (id)) AS
    SELECT c.id, g.keep_id
    FROM merge_candidates c
    JOIN merge_groups g ON g.n = c.n AND g.e = c.e;

-- Poll votes that would be a second vote by the same person on the same bill.
CREATE TEMPORARY TABLE merge_poll_dupes (PRIMARY KEY (id)) AS
    SELECT id FROM (
        SELECT p.id, ROW_NUMBER() OVER (PARTITION BY p.bill_id, m.keep_id
            ORDER BY p.date_created, p.id) AS vote_number
        FROM polls p
        JOIN merge_map m ON m.id = p.user_id
    ) votes
    WHERE vote_number > 1;

DELETE polls FROM polls JOIN merge_poll_dupes d ON d.id = polls.id;

UPDATE comments x JOIN merge_map m ON m.id = x.user_id AND m.id <> m.keep_id SET x.user_id = m.keep_id;
UPDATE tags x JOIN merge_map m ON m.id = x.user_id AND m.id <> m.keep_id SET x.user_id = m.keep_id;
UPDATE polls x JOIN merge_map m ON m.id = x.user_id AND m.id <> m.keep_id SET x.user_id = m.keep_id;
UPDATE blacklist x JOIN merge_map m ON m.id = x.user_id AND m.id <> m.keep_id SET x.user_id = m.keep_id;
UPDATE comments_subscriptions x JOIN merge_map m ON m.id = x.user_id AND m.id <> m.keep_id SET x.user_id = m.keep_id;
UPDATE email_log x JOIN merge_map m ON m.id = x.user_id AND m.id <> m.keep_id SET x.user_id = m.keep_id;
UPDATE dashboard_bills x JOIN merge_map m ON m.id = x.user_id AND m.id <> m.keep_id SET x.user_id = m.keep_id;
UPDATE dashboard_watch_lists x JOIN merge_map m ON m.id = x.user_id AND m.id <> m.keep_id SET x.user_id = m.keep_id;
-- bills_views.date is ON UPDATE CURRENT_TIMESTAMP, so it's set to itself, to keep it.
UPDATE bills_views x JOIN merge_map m ON m.id = x.user_id AND m.id <> m.keep_id
    SET x.user_id = m.keep_id, x.date = x.date;

UPDATE users u JOIN merge_groups g ON g.keep_id = u.id SET u.date_created = g.first_created;

DELETE users FROM users JOIN merge_map m ON m.id = users.id AND m.id <> m.keep_id;

SELECT
    (SELECT COUNT(*) FROM merge_groups) AS merged_sets,
    (SELECT COUNT(*) FROM merge_map WHERE id <> keep_id) AS deleted_users,
    (SELECT COUNT(*) FROM merge_poll_dupes) AS deleted_poll_votes,
    (SELECT COUNT(*) FROM (
        SELECT 1 FROM users u
        WHERE (u.password IS NULL OR u.password = '')
            AND TRIM(COALESCE(u.name, '')) <> '' AND TRIM(COALESCE(u.email, '')) <> ''
        GROUP BY TRIM(u.name), LOWER(TRIM(u.email))
        HAVING COUNT(*) > 1
            AND SUM(u.trusted = 'y' OR u.representative_id IS NOT NULL
                OR EXISTS (SELECT 1 FROM dashboard_user_data d WHERE d.user_id = u.id)
                OR EXISTS (SELECT 1 FROM dashboard_portfolios p WHERE p.user_id = u.id)
                OR EXISTS (SELECT 1 FROM daily_email de WHERE de.user_id = u.id)) = 0
        ) z) AS remaining_duplicates;

-- Now COMMIT, or ROLLBACK.
