-- Adds what bluesky_posts needs for posts about single bills (see htdocs/includes/class.BillPosts.php
-- and docs/bluesky.md): each run of rs-machine's bill_posts task stores every candidate it scored,
-- posted or passed over, with the action it's about, its step and score, why it was passed over,
-- and the whole candidate, as JSON, for tuning the score and for carrying a candidate to the next
-- run. Run this in production before deploying that task.
--
-- bluesky_posts is small, so this is quick, and running it again does nothing.

ALTER TABLE `bluesky_posts`
  MODIFY `date` date NOT NULL COMMENT 'The legislative day it''s about; for a post about one bill, the day of the run',
  ADD COLUMN IF NOT EXISTS `run` datetime DEFAULT NULL COMMENT 'For a post about one bill, the run of bill_posts that chose it, or passed it over' AFTER `date`,
  ADD COLUMN IF NOT EXISTS `bills_status_id` int(10) unsigned DEFAULT NULL COMMENT 'For a post about one bill, the action it''s about' AFTER `bill_id`,
  ADD COLUMN IF NOT EXISTS `step` varchar(32) DEFAULT NULL COMMENT 'For a post about one bill, the step it''s about (a key of BillPosts::STEPS), so a bill''s step is posted once' AFTER `bills_status_id`,
  ADD COLUMN IF NOT EXISTS `score` decimal(8,2) DEFAULT NULL COMMENT 'For a post about one bill, its score (BillPosts::score())' AFTER `step`,
  ADD COLUMN IF NOT EXISTS `why` varchar(64) DEFAULT NULL COMMENT 'For a candidate passed over (status skipped), why (from BillPosts::choose())' AFTER `score`,
  ADD COLUMN IF NOT EXISTS `candidate` mediumtext DEFAULT NULL COMMENT 'For a post about one bill, the candidate as BillPosts::choose() gave it, as JSON: its bill, action, and the score''s reasons' AFTER `why`,
  MODIFY `status` enum('dry-run','posting','posted','failed','skipped') NOT NULL COMMENT 'dry-run: not posted, since BLUESKY_POST is dry-run; posting: being posted, or it stopped midway, and needs checking; skipped: a candidate for a bill post, passed over',
  ADD INDEX IF NOT EXISTS `run` (`kind`,`run`);
