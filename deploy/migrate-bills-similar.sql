-- Bills like each bill from past years (see SimilarBills). Run this in production before the code that
-- uses it is deployed: Bill2 reads this table for every bill, here and in rs-api. It's empty until
-- rs-machine's similar_bills task runs. It can be run again safely.

CREATE TABLE IF NOT EXISTS bills_similar (
    bill_id mediumint(8) unsigned NOT NULL,
    similar_id mediumint(8) unsigned NOT NULL,
    score decimal(4,3) unsigned NOT NULL COMMENT 'How alike the summaries are, up to 1',
    date_created datetime NOT NULL,
    PRIMARY KEY (bill_id, similar_id),
    KEY similar_id (similar_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci
    COMMENT='Bills like each bill from past years, chosen by SimilarBills, from rs-machine''s similar_bills task';
