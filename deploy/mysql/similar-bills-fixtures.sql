--
-- Hand-maintained fixture for similar bills from past years (SimilarBills), which rs-machine chooses.
-- 2025's SB738 (cell phones in schools) is given 2024's SB28, on the same subject, so that its page
-- and its API record have one (BillRecordTest, and similar-bills.spec.js).
--

INSERT IGNORE INTO `bills_similar` (`bill_id`, `similar_id`, `score`, `date_created`) VALUES
(76873, 72980, 0.750, '2025-01-15 05:05:00');
