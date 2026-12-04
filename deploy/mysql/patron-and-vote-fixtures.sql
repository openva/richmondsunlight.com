--
-- Fixtures for rs-api's tests (its deploy/tests/api.sh), which run against this database: records
-- from production that the tests check, and that the other fixtures lack. Their IDs are
-- production's, so that a database with a sample of production's records too (as locally) gets
-- the same rows.
--
-- HB 900 (2025)  Introduced by Kannan Srinivasan as a delegate, before he became a senator (his
--                SB 1350 is in test-records.sql): each bill's patron is named as of the bill.
-- S01V1442       A Senate committee vote in 2025, with 15 senators: LIS's vote IDs can have letters.
--                Its bill (HB 2000) isn't among the fixtures, so it's left out.
--

INSERT IGNORE INTO `bills`
    (`id`, `number`, `session_id`, `chamber`, `catch_line`, `summary`, `chief_patron_id`,
     `current_chamber`, `status`, `outcome`, `date_introduced`, `date_created`)
VALUES
(76604,'hb900',31,'house','Zoning; developmental and use of accessory dwelling units.','<b>Zoning; development and use of accessory dwelling units.</b> Requires a locality to include in its zoning ordinances for single-family residential zoning districts accessory dwelling units, or ADUs, as defined in the bill, as a permitted accessory  use. The bill requires a person to seek a permit for an ADU from the locality, requires the locality to issue such permit if the person meets certain requirements enumerated in the bill, and restricts the fee for such permit to $100 or less. The bill prohibits the locality from requiring (i) dedicated parking for the ADU; (ii) lot sizes or setbacks for the ADU greater than that of the primary dwelling; (iii) consanguinity or affinity between the occupants of the ADU and the primary dwelling; and (iv) redundant water, sewer, or septic capacity for the ADU. The bill has a delayed effective date of January 1, 2025.',523,'house','failed committee','failed','2024-01-09','2024-11-17 01:55:11');

INSERT IGNORE INTO `votes`
    (`id`, `lis_id`, `bill_id`, `chamber`, `session_id`, `committee_id`, `outcome`, `tally`,
     `contested`, `total`, `partisanship`, `date`, `date_created`)
VALUES
(105909,'S01V1442',NULL,'senate',31,15,'pass','15-0',0.00,15,0.0000,'2025-02-11','2025-02-12 15:01:03');

INSERT IGNORE INTO `representatives_votes`
    (`id`, `representative_id`, `vote_id`, `vote`, `date_created`)
VALUES
(4609931,56,105909,'Y','2025-02-12 15:01:03'),
(4609932,286,105909,'Y','2025-02-12 15:01:03'),
(4609933,309,105909,'Y','2025-02-12 15:01:03'),
(4609934,352,105909,'Y','2025-02-12 15:01:03'),
(4609935,405,105909,'Y','2025-02-12 15:01:03'),
(4609936,465,105909,'Y','2025-02-12 15:01:03'),
(4609937,472,105909,'Y','2025-02-12 15:01:03'),
(4609938,469,105909,'Y','2025-02-12 15:01:03'),
(4609939,531,105909,'Y','2025-02-12 15:01:03'),
(4609940,530,105909,'Y','2025-02-12 15:01:03'),
(4609941,528,105909,'Y','2025-02-12 15:01:03'),
(4609942,532,105909,'Y','2025-02-12 15:01:03'),
(4609943,540,105909,'Y','2025-02-12 15:01:03'),
(4609944,523,105909,'Y','2025-02-12 15:01:03'),
(4609945,433,105909,'Y','2025-02-12 15:01:03');
