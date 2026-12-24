-- openai_usage: each Whisper request rs-video-processor sends to OpenAI, with the seconds of audio
-- it sent (which OpenAI bills for) and their cost. rs-video-processor's OpenAIBudget sums this
-- month's rows: once they reach its monthly budget, videos without captions wait for next month,
-- while videos with captions go on being processed. Run this in production before deploying that
-- change to rs-video-processor (and to rs-machine, whose PendingWork reads it). Until the table
-- exists, rs-video-processor counts nothing and works as it did before the budget.
--
-- This only creates a new table, so it locks nothing in use, and can be run again safely.

CREATE TABLE IF NOT EXISTS `openai_usage` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `seconds` decimal(9,2) NOT NULL COMMENT 'Seconds of audio sent, which OpenAI bills for',
  `dollars` decimal(8,4) NOT NULL COMMENT 'Their cost at the price of the time',
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `date_created` (`date_created`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Used by rs-video-processor: each Whisper request sent to OpenAI, for its monthly budget (OpenAIBudget). Timestamps are UTC, written by PHP.';
