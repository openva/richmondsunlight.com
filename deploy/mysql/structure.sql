/*M!999999\- enable the sandbox mode */ 
-- MariaDB dump 10.19  Distrib 10.11.14-MariaDB, for debian-linux-gnu (x86_64)
--
-- Host: richmondsunlight.crok4xr9pagp.us-east-1.rds.amazonaws.com    Database: richmondsunlight
-- ------------------------------------------------------
-- Server version	11.4.7-MariaDB-log

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Dumping routines for database 'richmondsunlight'
--
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ENGINE_SUBSTITUTION' */ ;
/*!50003 DROP FUNCTION IF EXISTS `LEVENSHTEIN` */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb3 */ ;
/*!50003 SET character_set_results = utf8mb3 */ ;
/*!50003 SET collation_connection  = utf8mb3_general_ci */ ;
DELIMITER ;;
CREATE DEFINER=`ricsun`@`%` FUNCTION `LEVENSHTEIN`(s1 VARCHAR(255) CHARACTER SET utf8, s2 VARCHAR(255) CHARACTER SET utf8) RETURNS int(11)
    DETERMINISTIC
BEGIN
    DECLARE s1_len, s2_len, i, j, c, c_temp, cost INT;
    DECLARE s1_char CHAR CHARACTER SET utf8;
    
    DECLARE cv0, cv1 VARBINARY(256);

    SET s1_len = CHAR_LENGTH(s1),
        s2_len = CHAR_LENGTH(s2),
        cv1 = 0x00,
        j = 1,
        i = 1,
        c = 0;

    IF (s1 = s2) THEN
      RETURN (0);
    ELSEIF (s1_len = 0) THEN
      RETURN (s2_len);
    ELSEIF (s2_len = 0) THEN
      RETURN (s1_len);
    END IF;

    WHILE (j <= s2_len) DO
      SET cv1 = CONCAT(cv1, CHAR(j)),
          j = j + 1;
    END WHILE;

    WHILE (i <= s1_len) DO
      SET s1_char = SUBSTRING(s1, i, 1),
          c = i,
          cv0 = CHAR(i),
          j = 1;

      WHILE (j <= s2_len) DO
        SET c = c + 1,
            cost = IF(s1_char = SUBSTRING(s2, j, 1), 0, 1);

        SET c_temp = ORD(SUBSTRING(cv1, j, 1)) + cost;
        IF (c > c_temp) THEN
          SET c = c_temp;
        END IF;

        SET c_temp = ORD(SUBSTRING(cv1, j+1, 1)) + 1;
        IF (c > c_temp) THEN
          SET c = c_temp;
        END IF;

        SET cv0 = CONCAT(cv0, CHAR(c)),
            j = j + 1;
      END WHILE;

      SET cv1 = cv0,
          i = i + 1;
    END WHILE;

    RETURN (c);
  END ;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `bills`
--

DROP TABLE IF EXISTS `bills`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bills` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(7) NOT NULL,
  `session_id` tinyint(3) unsigned NOT NULL,
  `chamber` enum('senate','house') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'house',
  `catch_line` varchar(350) DEFAULT NULL,
  `chief_patron_id` smallint(5) unsigned NOT NULL,
  `summary` text DEFAULT NULL,
  `full_text` mediumtext DEFAULT NULL,
  `impact_statement_id` varchar(16) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci DEFAULT NULL,
  `last_committee_id` smallint(5) unsigned DEFAULT NULL,
  `current_chamber` enum('house','senate') CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `status` varchar(60) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `outcome` enum('passed','failed') CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `identical` varchar(120) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `summary_hash` char(32) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `interestingness` smallint(5) unsigned DEFAULT NULL COMMENT 'How much interest there was in this bill throughout the session.',
  `hotness` smallint(5) unsigned DEFAULT NULL COMMENT 'For ranking bills by popularity.',
  `copatrons` tinyint(3) unsigned DEFAULT NULL COMMENT 'Number',
  `incorporated_into` mediumint(8) unsigned DEFAULT NULL COMMENT 'The ID of the bill.',
  `dls_prepared` tinyint(1) DEFAULT NULL,
  `lis_id` mediumint(9) DEFAULT NULL,
  `date_introduced` date DEFAULT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `date_created` datetime NOT NULL,
  `places_checked` datetime DEFAULT NULL COMMENT 'When the bill was last checked for the places it names (see bills_places). NULL means it needs checking.',
  PRIMARY KEY (`id`),
  UNIQUE KEY `bills` (`number`,`session_id`),
  UNIQUE KEY `lis_id` (`lis_id`),
  KEY `number` (`number`),
  KEY `session_id` (`session_id`),
  KEY `chief_patron_id` (`chief_patron_id`),
  KEY `summary_hash` (`summary_hash`),
  KEY `hotness` (`hotness`),
  KEY `outcome` (`outcome`),
  KEY `incorporated_into` (`incorporated_into`),
  KEY `copatrons` (`copatrons`),
  KEY `duplicates` (`session_id`,`summary_hash`,`id`),
  KEY `interestingness` (`interestingness`),
  KEY `dls_prepared` (`dls_prepared`),
  KEY `places_checked` (`places_checked`),
  KEY `date_modified` (`date_modified`)
) ENGINE=InnoDB AUTO_INCREMENT=86314 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bills_copatrons`
--

DROP TABLE IF EXISTS `bills_copatrons`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bills_copatrons` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `legislator_id` smallint(5) unsigned NOT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `bill_legislator` (`bill_id`,`legislator_id`),
  KEY `bill_id` (`bill_id`),
  KEY `legislator_id` (`legislator_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2749716 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bills_full_text`
--

DROP TABLE IF EXISTS `bills_full_text`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bills_full_text` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `number` varchar(10) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `session_id` tinyint(3) unsigned NOT NULL,
  `date_introduced` date NOT NULL,
  `text` mediumtext DEFAULT NULL,
  `pdf_url` varchar(255) DEFAULT NULL,
  `failed_retrievals` tinyint(3) unsigned NOT NULL DEFAULT 0 COMMENT 'Number of times we''ve queried this text.',
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `bill_id_2` (`bill_id`,`number`),
  KEY `bill_id` (`bill_id`),
  KEY `monitor_attempts` (`failed_retrievals`,`text`(1)),
  KEY `text_nullness` (`text`(1)),
  KEY `pdf_url` (`pdf_url`),
  KEY `session_bill` (`session_id`,`number`)
) ENGINE=InnoDB AUTO_INCREMENT=1246610 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bills_places`
--

DROP TABLE IF EXISTS `bills_places`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bills_places` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `placename` varchar(128) NOT NULL,
  `latitude` float NOT NULL,
  `longitude` float NOT NULL,
  `coordinates` point DEFAULT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `bill_place` (`bill_id`,`placename`),
  KEY `bill_id` (`bill_id`,`latitude`,`longitude`),
  KEY `placename` (`placename`,`bill_id`)
) ENGINE=InnoDB AUTO_INCREMENT=13513 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bills_news`
--

DROP TABLE IF EXISTS `bills_news`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bills_news` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `url` varchar(256) NOT NULL,
  `title` varchar(256) NOT NULL,
  `publication` varchar(100) NOT NULL,
  `date` date NOT NULL,
  `date_created` datetime NOT NULL,
  `image` varchar(256) DEFAULT NULL COMMENT 'The URL of the article''s picture, as a card on bill pages shows it: a copy, on downloads.richmondsunlight.com (see rs-machine''s ArticleCards)',
  `description` varchar(400) DEFAULT NULL COMMENT 'The article''s description, from its Open Graph tags or its feed',
  PRIMARY KEY (`id`),
  UNIQUE KEY `url_bill` (`url`,`bill_id`),
  KEY `bill_id` (`bill_id`)
) ENGINE=InnoDB AUTO_INCREMENT=28084 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bills_related`
--

DROP TABLE IF EXISTS `bills_related`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bills_related` (
  `bill_id` mediumint(8) unsigned NOT NULL,
  `related_id` mediumint(8) unsigned NOT NULL,
  `score` float(7,2) NOT NULL,
  `reason` varchar(320) NOT NULL COMMENT 'Why, such as "Also amends § 46.2-694", or "Shares tags: tenant and landlord"',
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`bill_id`,`related_id`),
  KEY `related_id` (`related_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci COMMENT='Each bill''s related bills, chosen by RelatedBills, from rs-machine''s related_bills task';
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `bills_similar`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bills_similar` (
  `bill_id` mediumint(8) unsigned NOT NULL,
  `similar_id` mediumint(8) unsigned NOT NULL,
  `score` decimal(4,3) unsigned NOT NULL COMMENT 'How alike the summaries are, up to 1',
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`bill_id`,`similar_id`),
  KEY `similar_id` (`similar_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci COMMENT='Bills like each bill from past years, chosen by SimilarBills, from rs-machine''s similar_bills task';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bills_section_numbers`
--

DROP TABLE IF EXISTS `bills_section_numbers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bills_section_numbers` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `full_text_id` mediumint(9) NOT NULL,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `section_number` varchar(16) NOT NULL,
  `structure_token` varchar(32) DEFAULT NULL COMMENT 'The smallest unit of the Code (code_structure.token) the section is in, or would be in',
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `bill_id` (`bill_id`,`section_number`),
  KEY `full_text_id` (`full_text_id`),
  KEY `section_number` (`section_number`),
  KEY `structure_token` (`structure_token`)
) ENGINE=InnoDB AUTO_INCREMENT=170219 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bills_status`
--

DROP TABLE IF EXISTS `bills_status`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bills_status` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `session_id` tinyint(3) unsigned NOT NULL,
  `status` varchar(255) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `translation` varchar(120) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `date` datetime DEFAULT NULL,
  `lis_vote_id` varchar(10) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `chamber` enum('house','senate') DEFAULT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bills_status_unique` (`bill_id`,`session_id`,`status`,`date`),
  KEY `lis_vote_id` (`lis_vote_id`),
  KEY `session_id` (`session_id`),
  KEY `date` (`date`) USING BTREE,
  KEY `date_created` (`date_created`),
  KEY `latest_translation` (`bill_id`,`date`,`id`,`translation`)
) ENGINE=InnoDB AUTO_INCREMENT=128340368 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bills_status_narratives`
--

DROP TABLE IF EXISTS `bills_status_narratives`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bills_status_narratives` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `session_id` tinyint(3) unsigned NOT NULL,
  `text` mediumtext DEFAULT NULL,
  `current` enum('y','n') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'y',
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `bill_id` (`bill_id`),
  KEY `session_id` (`session_id`),
  KEY `bill_current` (`bill_id`,`current`)
) ENGINE=InnoDB AUTO_INCREMENT=2497 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bills_views`
--

DROP TABLE IF EXISTS `bills_views`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bills_views` (
  `id` int(8) unsigned NOT NULL AUTO_INCREMENT,
  `bill_id` mediumint(8) NOT NULL,
  `user_id` int(5) DEFAULT NULL,
  `ip` varchar(45) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `date` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `bill_id` (`bill_id`),
  KEY `user_id` (`user_id`),
  KEY `date` (`date`),
  KEY `ip` (`ip`)
) ENGINE=InnoDB AUTO_INCREMENT=22310444 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `blacklist`
--

DROP TABLE IF EXISTS `blacklist`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `blacklist` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `ip` varchar(45) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `user_id` int(5) unsigned DEFAULT NULL,
  `email` varchar(30) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `score` smallint(5) unsigned NOT NULL,
  `reason` text CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=73 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bluesky_posts`
--

DROP TABLE IF EXISTS `bluesky_posts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bluesky_posts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `kind` enum('day','bill') NOT NULL DEFAULT 'day' COMMENT 'About a whole day (DayPost), or one bill',
  `date` date NOT NULL COMMENT 'The legislative day it''s about; for a post about one bill, the day of the run',
  `run` datetime DEFAULT NULL COMMENT 'For a post about one bill, the run of bill_posts that chose it, or passed it over',
  `bill_id` mediumint(8) unsigned DEFAULT NULL COMMENT 'The bill it''s about, for a post about one bill',
  `bills_status_id` int(10) unsigned DEFAULT NULL COMMENT 'For a post about one bill, the action it''s about',
  `step` varchar(32) DEFAULT NULL COMMENT 'For a post about one bill, the step it''s about (a key of BillPosts::STEPS), so a bill''s step is posted once',
  `score` decimal(8,2) DEFAULT NULL COMMENT 'For a post about one bill, its score (BillPosts::score())',
  `why` varchar(64) DEFAULT NULL COMMENT 'For a candidate passed over (status skipped), why (from BillPosts::choose())',
  `candidate` mediumtext DEFAULT NULL COMMENT 'For a post about one bill, the candidate as BillPosts::choose() gave it, as JSON: its bill, action, and the score''s reasons',
  `text` text NOT NULL COMMENT 'The post''s text, as posted (or as it would have been)',
  `clause` varchar(255) DEFAULT NULL COMMENT 'For a post about one bill, what the bill would do, as the words after "a bill to" (see class.BillClause.php); NULL if none passed its checks',
  `clause_hash` char(32) DEFAULT NULL COMMENT 'BillClause::hash() of the catch line and summary the clause was written from, so the bill''s later posts reuse it until they change; NULL if none was written',
  `source` enum('model','template') NOT NULL COMMENT 'Written by a language model, or made from the day''s summary',
  `model` varchar(64) DEFAULT NULL COMMENT 'The model that was asked, if one was',
  `draft` text DEFAULT NULL COMMENT 'What the model wrote, if it failed its checks and so wasn''t posted',
  `problems` text DEFAULT NULL COMMENT 'Why the draft failed its checks',
  `status` enum('dry-run','posting','posted','failed','skipped') NOT NULL COMMENT 'dry-run: not posted, since BLUESKY_POST is dry-run; posting: being posted, or it stopped midway, and needs checking; skipped: a candidate for a bill post, passed over',
  `uri` varchar(255) DEFAULT NULL COMMENT 'The post''s AT Protocol URI, once posted',
  `cid` varchar(255) DEFAULT NULL COMMENT 'The post''s CID, once posted (a reply needs it)',
  `error` text DEFAULT NULL COMMENT 'Why posting failed',
  `date_posted` datetime DEFAULT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `date` (`date`,`kind`),
  KEY `bill_id` (`bill_id`),
  KEY `run` (`kind`,`run`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Posts to Bluesky (see class.DayPost.php and docs/bluesky.md)';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `calendars`
--

DROP TABLE IF EXISTS `calendars`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `calendars` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `session_id` tinyint(3) unsigned NOT NULL,
  `date` date NOT NULL,
  `chamber` enum('house','senate') NOT NULL,
  `calendar_number` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `category` varchar(120) DEFAULT NULL,
  `sequence` smallint(5) unsigned NOT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `date` (`date`,`chamber`,`calendar_number`),
  KEY `bill_id` (`bill_id`,`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `chamber_status`
--

DROP TABLE IF EXISTS `chamber_status`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `chamber_status` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `date` datetime NOT NULL,
  `chamber` enum('house','senate') NOT NULL,
  `session_id` tinyint(3) unsigned NOT NULL,
  `text` mediumtext NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=570601 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `code_references`
--

DROP TABLE IF EXISTS `code_references`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `code_references` (
  `section_number` varchar(16) NOT NULL,
  `cites` varchar(16) NOT NULL COMMENT 'A section that this one cites',
  PRIMARY KEY (`section_number`,`cites`),
  KEY `cites` (`cites`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin COMMENT='Sections of the Code of Virginia that cite others, from vacode.org';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `code_sections`
--

DROP TABLE IF EXISTS `code_sections`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `code_sections` (
  `section_number` varchar(16) NOT NULL,
  `catch_line` varchar(512) NOT NULL,
  `structure_token` varchar(32) DEFAULT NULL COMMENT 'The smallest unit that the section is in',
  `title_token` varchar(32) DEFAULT NULL,
  `chapter_token` varchar(32) DEFAULT NULL COMMENT 'Null for a section that is in no chapter',
  PRIMARY KEY (`section_number`),
  KEY `structure_token` (`structure_token`),
  KEY `title_token` (`title_token`),
  KEY `chapter_token` (`chapter_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin COMMENT='Sections of the Code of Virginia, from vacode.org';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `code_structure`
--

DROP TABLE IF EXISTS `code_structure`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `code_structure` (
  `token` varchar(32) NOT NULL COMMENT 'The unit''s path on vacode.org, such as 23.1/III/10',
  `parent_token` varchar(32) DEFAULT NULL COMMENT 'Null for a title',
  `label` varchar(16) NOT NULL COMMENT 'title, subtitle, part, subpart, chapter or article',
  `identifier` varchar(16) NOT NULL,
  `name` varchar(255) DEFAULT NULL,
  `depth` tinyint(3) unsigned NOT NULL COMMENT '1 for a title',
  `order_by` int(10) unsigned DEFAULT NULL COMMENT 'Its order among its parent''s units',
  PRIMARY KEY (`token`),
  KEY `parent_token` (`parent_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin COMMENT='Titles, chapters, articles, etc. of the Code of Virginia, from vacode.org';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `comments`
--

DROP TABLE IF EXISTS `comments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `comments` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(5) unsigned NOT NULL,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `name` varchar(60) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `email` varchar(60) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `url` varchar(60) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `ip` varchar(45) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `comment` text DEFAULT NULL,
  `type` enum('comment','pingback') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'comment',
  `status` enum('published','spam','awaiting moderation','deleted') CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `editors_pick` enum('y','n') NOT NULL DEFAULT 'n',
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `bill_id` (`bill_id`),
  KEY `editors_pick` (`editors_pick`),
  KEY `user_id` (`user_id`),
  KEY `status` (`status`),
  KEY `publishable` (`bill_id`,`status`)
) ENGINE=InnoDB AUTO_INCREMENT=16426 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `comments_subscriptions`
--

DROP TABLE IF EXISTS `comments_subscriptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `comments_subscriptions` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(5) unsigned NOT NULL,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `hash` char(8) NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `subscriber` (`user_id`,`bill_id`),
  UNIQUE KEY `hash` (`hash`)
) ENGINE=InnoDB AUTO_INCREMENT=1545 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `committees`
--

DROP TABLE IF EXISTS `committees`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `committees` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `lis_id` smallint(32) unsigned DEFAULT NULL,
  `parent_id` smallint(5) unsigned DEFAULT NULL,
  `name` varchar(120) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `shortname` varchar(32) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `chamber` enum('house','senate') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `meeting_time` varchar(255) DEFAULT NULL,
  `url` varchar(120) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `date_started` date DEFAULT NULL,
  `date_ended` date DEFAULT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `chamber` (`chamber`),
  KEY `shortname` (`shortname`),
  KEY `lis_id` (`lis_id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB AUTO_INCREMENT=193 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `committee_members`
--

DROP TABLE IF EXISTS `committee_members`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `committee_members` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `committee_id` smallint(5) unsigned NOT NULL,
  `representative_id` smallint(5) unsigned NOT NULL,
  `position` enum('chair','vice chair') CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `date_started` date NOT NULL,
  `date_ended` date DEFAULT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `assignments` (`committee_id`,`representative_id`)
) ENGINE=InnoDB AUTO_INCREMENT=7224 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dashboard_bills`
--

DROP TABLE IF EXISTS `dashboard_bills`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dashboard_bills` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(5) unsigned NOT NULL,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `portfolio_id` mediumint(8) unsigned NOT NULL,
  `notes` text DEFAULT NULL,
  `excluded` enum('y','n') NOT NULL DEFAULT 'n',
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `bill_portfolio` (`bill_id`,`portfolio_id`),
  KEY `user_id` (`user_id`,`bill_id`),
  KEY `portfoilo_id` (`portfolio_id`)
) ENGINE=InnoDB AUTO_INCREMENT=53969 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dashboard_portfolios`
--

DROP TABLE IF EXISTS `dashboard_portfolios`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dashboard_portfolios` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(5) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `hash` char(5) NOT NULL,
  `notes` text DEFAULT NULL,
  `notify` enum('daily','none') NOT NULL DEFAULT 'none',
  `public` enum('y','n') NOT NULL DEFAULT 'n',
  `watch_list_id` mediumint(8) unsigned DEFAULT NULL,
  `view_count` mediumint(8) unsigned NOT NULL DEFAULT 0,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `hash` (`hash`),
  KEY `user_id` (`user_id`),
  KEY `notify` (`notify`),
  KEY `watch_list_id` (`watch_list_id`),
  KEY `public` (`public`)
) ENGINE=InnoDB AUTO_INCREMENT=5162 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dashboard_user_data`
--

DROP TABLE IF EXISTS `dashboard_user_data`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dashboard_user_data` (
  `user_id` int(8) unsigned NOT NULL,
  `organization` varchar(128) DEFAULT NULL,
  `last_access` datetime NOT NULL,
  `unsub_hash` char(8) NOT NULL,
  `last_notified` datetime DEFAULT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`),
  KEY `organization_id` (`organization`),
  CONSTRAINT `parent_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE NO ACTION
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dashboard_watch_lists`
--

DROP TABLE IF EXISTS `dashboard_watch_lists`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dashboard_watch_lists` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(5) unsigned NOT NULL,
  `patron_id` smallint(6) DEFAULT NULL,
  `committee_id` smallint(5) unsigned DEFAULT NULL,
  `keywords` varchar(120) DEFAULT NULL COMMENT 'Words that a bill''s title, summary, or tags must have.',
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=34 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dashboard_watch_list_tags`
--

DROP TABLE IF EXISTS `dashboard_watch_list_tags`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dashboard_watch_list_tags` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `watch_list_id` mediumint(8) unsigned NOT NULL,
  `tag` varchar(30) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `watch_list_tag` (`watch_list_id`,`tag`),
  CONSTRAINT `watch_list_tags_watch_list` FOREIGN KEY (`watch_list_id`) REFERENCES `dashboard_watch_lists` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `daily_email`
--

DROP TABLE IF EXISTS `daily_email`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `daily_email` (
  `user_id` int(10) unsigned NOT NULL,
  `hash` char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `requested` datetime DEFAULT NULL,
  `sent` date DEFAULT NULL,
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `hash` (`hash`),
  CONSTRAINT `daily_email_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `day_briefs`
--

DROP TABLE IF EXISTS `day_briefs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `day_briefs` (
  `date` date NOT NULL,
  `text` text NOT NULL COMMENT 'The brief, as the model wrote it (plain text)',
  `model` varchar(64) NOT NULL,
  `input_hash` char(64) NOT NULL COMMENT 'A fingerprint of what the model was told, so that it''s asked again only if that changes',
  `status` enum('published','rejected') NOT NULL COMMENT 'Whether it passed its checks against the day''s record; a rejected one is never shown',
  `problems` text DEFAULT NULL COMMENT 'Why it was rejected',
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Each day''s brief, written by a language model (see class.DayBrief.php)';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `day_highlights`
--

DROP TABLE IF EXISTS `day_highlights`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `day_highlights` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `date` date NOT NULL,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `chamber` enum('house','senate') DEFAULT NULL COMMENT 'Where its most important action that day was',
  `score` float(7,2) NOT NULL,
  `position` tinyint(3) unsigned DEFAULT NULL COMMENT 'Its place among the day''s highlights, or NULL if it isn''t one',
  `hidden` enum('y','n') NOT NULL DEFAULT 'n' COMMENT 'Whether an admin has hidden it from the highlights',
  `reasons` text NOT NULL COMMENT 'JSON: each signal''s value and points, and what was done to the bill',
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `date_bill` (`date`,`bill_id`),
  KEY `bill_id` (`bill_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Each day''s bills, scored, and its highlights (see class.DayHighlights.php)';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `districts`
--

DROP TABLE IF EXISTS `districts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `districts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `chamber` enum('house','senate') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `number` tinyint(3) unsigned NOT NULL,
  `date_started` date NOT NULL,
  `date_ended` date DEFAULT NULL,
  `description` varchar(300) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `boundaries` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `notes` text CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `chamber` (`chamber`,`number`)
) ENGINE=InnoDB AUTO_INCREMENT=421 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dockets`
--

DROP TABLE IF EXISTS `dockets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dockets` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `date` date NOT NULL,
  `committee_id` smallint(5) unsigned NOT NULL,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `date` (`date`,`committee_id`,`bill_id`),
  KEY `bill_id` (`bill_id`,`date`)
) ENGINE=InnoDB AUTO_INCREMENT=2033325 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `email_log`
--

DROP TABLE IF EXISTS `email_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `email_log` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(8) unsigned NOT NULL,
  `bills` smallint(5) unsigned NOT NULL,
  `actions` smallint(5) unsigned NOT NULL,
  `success` enum('y','n') NOT NULL,
  `error` varchar(255) DEFAULT NULL,
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`,`date_created`),
  KEY `date_created` (`date_created`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `files`
--

DROP TABLE IF EXISTS `files`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `files` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `slug` char(4) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT 'Identifies the video in its URL (e.g., /video/k7qm/). Random; see Video::new_slug().',
  `chamber` enum('house','senate') CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci DEFAULT NULL,
  `committee_id` smallint(5) unsigned DEFAULT NULL,
  `author_name` varchar(60) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci DEFAULT NULL,
  `title` varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci DEFAULT NULL,
  `html` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci DEFAULT NULL,
  `path` varchar(512) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci DEFAULT NULL,
  `description` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL,
  `license` varchar(60) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL,
  `type` enum('video','audio') CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL,
  `length` time DEFAULT NULL,
  `fps` decimal(4,2) unsigned DEFAULT NULL,
  `capture_rate` tinyint(3) unsigned DEFAULT NULL,
  `capture_directory` varchar(200) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci DEFAULT NULL,
  `width` smallint(5) unsigned DEFAULT NULL COMMENT 'Video width',
  `height` smallint(5) unsigned DEFAULT NULL COMMENT 'Video height',
  `date` date NOT NULL,
  `sponsor` text DEFAULT NULL,
  `youtube_id` char(11) DEFAULT NULL,
  `srt` mediumtext CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci DEFAULT NULL,
  `webvtt` mediumtext DEFAULT NULL,
  `transcript` mediumtext CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci DEFAULT NULL,
  `caption_offset` decimal(7,2) DEFAULT NULL COMMENT 'Seconds subtracted from the caption times to line them up with the audio',
  `caption_alignment` enum('aligned','unaligned','not_needed','whisper') DEFAULT NULL COMMENT 'Whether the transcript was checked against the audio, and the result',
  `video_index_cache` mediumblob DEFAULT NULL,
  `raw_metadata` longtext DEFAULT NULL COMMENT 'If this record was scraped, the metadata that was extracted before being normalized, allowing a later re-analysis.',
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`),
  KEY `chamber` (`chamber`)
) ENGINE=InnoDB AUTO_INCREMENT=15715 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `fiscal_impact_statements`
--

DROP TABLE IF EXISTS `fiscal_impact_statements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `fiscal_impact_statements` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `lis_id` varchar(32) NOT NULL,
  `pdf_url` varchar(128) DEFAULT NULL,
  `summary` text DEFAULT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `bill_id_2` (`bill_id`,`lis_id`),
  KEY `bill_id` (`bill_id`) USING BTREE,
  KEY `date_modified` (`date_modified`)
) ENGINE=InnoDB AUTO_INCREMENT=2926859 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `gazetteer`
--

DROP TABLE IF EXISTS `gazetteer`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `gazetteer` (
  `id` mediumint(8) unsigned NOT NULL,
  `name` varchar(128) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL,
  `municipality` varchar(64) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci DEFAULT NULL,
  `latitude` float NOT NULL,
  `longitude` float NOT NULL,
  `coordinates` point NOT NULL,
  `elevation` tinyint(3) unsigned DEFAULT NULL,
  `boundaries` geometry DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `county` (`municipality`,`latitude`,`longitude`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `logs`
--

DROP TABLE IF EXISTS `logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `logs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `message` text NOT NULL,
  `level` tinyint(3) unsigned NOT NULL DEFAULT 3,
  `date` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `level` (`level`),
  KEY `date` (`date`)
) ENGINE=InnoDB AUTO_INCREMENT=179744 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `meetings`
--

DROP TABLE IF EXISTS `meetings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `meetings` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `committee_id` smallint(5) unsigned DEFAULT NULL,
  `date` date NOT NULL,
  `time` time DEFAULT NULL,
  `timedesc` varchar(120) DEFAULT NULL COMMENT 'A description in lieu of a time',
  `description` mediumtext NOT NULL,
  `location` varchar(120) NOT NULL,
  `session_id` tinyint(3) unsigned NOT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `session_id` (`session_id`),
  KEY `triumverate` (`date`,`time`,`committee_id`)
) ENGINE=InnoDB AUTO_INCREMENT=524010 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `minutes`
--

DROP TABLE IF EXISTS `minutes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `minutes` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `date` date NOT NULL COMMENT 'dat',
  `chamber` enum('house','senate') CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL,
  `text` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `date` (`date`,`chamber`)
) ENGINE=InnoDB AUTO_INCREMENT=1647 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `openai_usage`
--

DROP TABLE IF EXISTS `openai_usage`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `openai_usage` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `seconds` decimal(9,2) NOT NULL COMMENT 'Seconds of audio sent, which OpenAI bills for',
  `dollars` decimal(8,4) NOT NULL COMMENT 'Their cost at the price of the time',
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `date_created` (`date_created`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Used by rs-video-processor: each Whisper request sent to OpenAI, for its monthly budget (OpenAIBudget). Timestamps are UTC, written by PHP.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `polls`
--

DROP TABLE IF EXISTS `polls`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `polls` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `bill_id` mediumint(5) unsigned NOT NULL,
  `vote` enum('y','n') NOT NULL,
  `user_id` int(5) unsigned DEFAULT NULL,
  `ip` varchar(45) NOT NULL,
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bill_id_4` (`bill_id`,`ip`),
  UNIQUE KEY `one_vote` (`bill_id`,`user_id`),
  KEY `bill_id` (`bill_id`)
) ENGINE=InnoDB AUTO_INCREMENT=115064 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `people`
--

DROP TABLE IF EXISTS `people`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `people` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `shortname` varchar(32) NOT NULL,
  `name` varchar(64) NOT NULL,
  `name_formal` varchar(64) NOT NULL,
  `birthday` date DEFAULT NULL,
  `race` enum('american indian','asian','pacific islander','white','black','latino','other') DEFAULT NULL,
  `sex` enum('male','female') DEFAULT NULL,
  `bio` text DEFAULT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `bluesky` varchar(253) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT NULL COMMENT 'Bluesky handle, without the @ (e.g. jane.bsky.social)',
  `alternate_names` json DEFAULT NULL COMMENT 'Other names they go or went by, as a JSON list like [{"name": "Campbell, Ellen", "name_formal": "Ellen H. Campbell", "date_ended": "2023-04-12"}]; name_formal, date_started and date_ended are optional. See AlternateNames in rs-video-processor.',
  PRIMARY KEY (`id`),
  UNIQUE KEY `shortname` (`shortname`)
) ENGINE=InnoDB AUTO_INCREMENT=605 DEFAULT CHARSET=utf16 COLLATE=utf16_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `representatives`
--

DROP TABLE IF EXISTS `representatives`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `representatives` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `name_formal` varchar(32) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `name` varchar(32) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `name_formatted` varchar(64) NOT NULL COMMENT 'i.e. Del. Jon Doe (R-1)',
  `shortname` varchar(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `lis_shortname` varchar(30) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `chamber` enum('house','senate') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `district_id` smallint(5) unsigned NOT NULL,
  `date_started` date NOT NULL,
  `date_ended` date DEFAULT NULL,
  `party` enum('D','R','I') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'D',
  `bio` text CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `birthday` date DEFAULT NULL,
  `race` set('american indian','asian','pacific islander','white','black','latino','other') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'white',
  `sex` enum('male','female') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'male',
  `notes` text CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `phone_district` varchar(12) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `phone_richmond` varchar(12) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `address_district` varchar(80) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `address_richmond` varchar(80) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `email` varchar(64) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `url` varchar(64) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `rss_url` varchar(64) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `twitter` varchar(96) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `sbe_id` varchar(11) DEFAULT NULL,
  `lis_id` varchar(5) DEFAULT NULL,
  `place` varchar(60) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL COMMENT 'District office location',
  `contributions` mediumtext DEFAULT NULL COMMENT 'A Serialized Array',
  `partisanship` tinyint(3) unsigned DEFAULT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `shortname` (`shortname`),
  KEY `name` (`name_formal`),
  KEY `lis_shortname` (`lis_shortname`),
  KEY `lis_id` (`lis_id`),
  KEY `place` (`place`),
  KEY `partisanship` (`partisanship`)
) ENGINE=InnoDB AUTO_INCREMENT=562 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `representatives_votes`
--

DROP TABLE IF EXISTS `representatives_votes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `representatives_votes` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `representative_id` int(10) unsigned NOT NULL,
  `vote_id` mediumint(8) unsigned NOT NULL,
  `vote` enum('Y','N','X','A') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `rep_id` (`representative_id`,`vote_id`),
  KEY `representative_id` (`representative_id`),
  KEY `vote_id` (`vote_id`)
) ENGINE=InnoDB AUTO_INCREMENT=4720972 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `sessions`
--

DROP TABLE IF EXISTS `sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `sessions` (
  `id` tinyint(3) unsigned NOT NULL AUTO_INCREMENT,
  `lis_id` varchar(3) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `lis_api_id` tinyint(3) unsigned DEFAULT NULL,
  `year` int(10) unsigned NOT NULL,
  `suffix` varchar(30) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `date_started` date NOT NULL,
  `date_ended` date DEFAULT NULL,
  `crossover` date DEFAULT NULL,
  `notes` text CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `year` (`year`,`suffix`),
  KEY `lis_id` (`lis_id`)
) ENGINE=InnoDB AUTO_INCREMENT=33 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `tags`
--

DROP TABLE IF EXISTS `tags`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `tags` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(5) unsigned DEFAULT NULL,
  `bill_id` mediumint(8) unsigned NOT NULL,
  `tag` varchar(30) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `ip` varchar(45) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_pairing` (`bill_id`,`tag`),
  KEY `bill_id` (`bill_id`),
  KEY `tag` (`tag`)
) ENGINE=InnoDB AUTO_INCREMENT=155224 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `terms`
--

DROP TABLE IF EXISTS `terms`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `terms` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `person_id` smallint(5) unsigned NOT NULL,
  `name_formatted` varchar(64) NOT NULL,
  `lis_shortname` varchar(32) NOT NULL,
  `lis_id` smallint(5) unsigned NOT NULL,
  `chamber` enum('house','senate') NOT NULL,
  `party` enum('D','R','I') NOT NULL DEFAULT 'D',
  `district_id` int(11) NOT NULL,
  `date_started` date NOT NULL,
  `date_ended` date DEFAULT NULL,
  `sbe_id` varchar(11) DEFAULT NULL,
  `email` varchar(128) DEFAULT NULL,
  `url` varchar(255) DEFAULT NULL,
  `rss_url` varchar(64) DEFAULT NULL,
  `place` varchar(64) DEFAULT NULL COMMENT 'District office location',
  `partisanship` tinyint(3) unsigned NOT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL,
  `phone_district` varchar(12) DEFAULT NULL,
  `phone_richmond` varchar(12) DEFAULT NULL,
  `address_district` varchar(128) DEFAULT NULL,
  `address_richmond` varchar(128) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `person_id` (`person_id`),
  KEY `lis_id` (`lis_id`),
  KEY `partisanship` (`partisanship`),
  KEY `lis_shortname` (`lis_shortname`),
  KEY `place` (`place`)
) ENGINE=InnoDB AUTO_INCREMENT=572 DEFAULT CHARSET=utf16 COLLATE=utf16_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` int(5) unsigned NOT NULL AUTO_INCREMENT,
  `cookie_hash` char(32) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `name` varchar(60) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `password` varchar(255) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `email` varchar(60) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `url` varchar(60) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `zip` char(10) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `city` varchar(30) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `state` char(2) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `house_district_id` smallint(5) unsigned DEFAULT NULL,
  `senate_district_id` smallint(5) unsigned DEFAULT NULL,
  `representative_id` smallint(5) unsigned DEFAULT NULL COMMENT 'If this user is a legislator',
  `trusted` enum('y','n') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'n',
  `mailing_list` enum('y','n') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'n',
  `daily_news` enum('y','n') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'n',
  `confirmed` enum('y','n') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL DEFAULT 'n',
  `ip` varchar(39) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `notes` text CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `private_hash` char(8) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `latitude` float DEFAULT NULL,
  `longitude` float DEFAULT NULL,
  `coordinates` point DEFAULT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cookie_hash` (`cookie_hash`),
  KEY `email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=91765 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `video_clips`
--

DROP TABLE IF EXISTS `video_clips`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `video_clips` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `legislator_id` smallint(5) unsigned DEFAULT NULL,
  `bill_id` mediumint(8) unsigned DEFAULT NULL,
  `file_id` smallint(5) unsigned NOT NULL,
  `time_start` time NOT NULL,
  `time_end` time NOT NULL,
  `screenshot` varchar(128) NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `legislator_id` (`legislator_id`,`bill_id`,`file_id`),
  KEY `file_id` (`file_id`),
  CONSTRAINT `video_clips_ibfk_1` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE ON UPDATE NO ACTION,
  CONSTRAINT `video_clips_ibfk_2` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE ON UPDATE NO ACTION,
  CONSTRAINT `video_clips_ibfk_3` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE ON UPDATE NO ACTION,
  CONSTRAINT `video_clips_ibfk_4` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE ON UPDATE NO ACTION,
  CONSTRAINT `video_clips_ibfk_5` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE ON UPDATE NO ACTION
) ENGINE=InnoDB AUTO_INCREMENT=224470 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `video_index`
--

DROP TABLE IF EXISTS `video_index`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `video_index` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `file_id` smallint(5) unsigned NOT NULL,
  `time` time NOT NULL,
  `screenshot` varchar(30) NOT NULL,
  `raw_text` varchar(100) NOT NULL,
  `type` enum('bill','legislator') NOT NULL,
  `linked_id` int(10) unsigned DEFAULT NULL,
  `ignored` enum('y','n') NOT NULL DEFAULT 'n',
  `face_json` mediumtext DEFAULT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `Distinct` (`file_id`,`screenshot`,`type`),
  KEY `Player` (`type`,`linked_id`),
  KEY `subquery` (`file_id`,`linked_id`),
  KEY `ignore` (`ignored`),
  KEY `raw_text` (`raw_text`,`type`,`linked_id`),
  KEY `clips` (`file_id`,`type`,`time`,`linked_id`,`ignored`),
  KEY `date_modified` (`date_modified`),
  CONSTRAINT `video_index_ibfk_1` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE ON UPDATE NO ACTION,
  CONSTRAINT `video_index_ibfk_2` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE ON UPDATE NO ACTION
) ENGINE=InnoDB AUTO_INCREMENT=1255366 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `video_index_faces`
--

DROP TABLE IF EXISTS `video_index_faces`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `video_index_faces` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `video_index_id` int(10) unsigned NOT NULL,
  `legislator_id` smallint(5) unsigned NOT NULL,
  `confidence` decimal(2,0) unsigned NOT NULL,
  `width` decimal(2,0) NOT NULL,
  `height` decimal(2,0) NOT NULL,
  `center` varchar(11) NOT NULL,
  `mood` varchar(9) DEFAULT NULL,
  `mood_confidence` decimal(2,0) DEFAULT NULL,
  `smiling` enum('true','false') DEFAULT NULL,
  `smiling_confidence` decimal(2,0) DEFAULT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `video_index_id` (`video_index_id`,`legislator_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1165 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `video_jobs`
--

DROP TABLE IF EXISTS `video_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `video_jobs` (
  `file_id` smallint(5) unsigned NOT NULL,
  `stage` varchar(20) NOT NULL,
  `status` varchar(10) NOT NULL,
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `claimed_at` datetime DEFAULT NULL,
  `next_attempt_at` datetime DEFAULT NULL,
  `last_error` text DEFAULT NULL,
  `date_modified` datetime NOT NULL,
  PRIMARY KEY (`file_id`,`stage`),
  KEY `status` (`status`),
  CONSTRAINT `video_jobs_file` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Used by rs-video-processor: per-video, per-stage job state. Timestamps are UTC, written by PHP.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `video_sources`
--

DROP TABLE IF EXISTS `video_sources`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `video_sources` (
  `source` varchar(20) NOT NULL,
  `source_id` varchar(64) NOT NULL,
  `file_id` smallint(5) unsigned NOT NULL,
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`source`,`source_id`),
  KEY `file_id` (`file_id`),
  CONSTRAINT `video_sources_file` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Used by rs-video-processor: the upstream ID of each video, for exact import dedupe.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `video_transcript`
--

DROP TABLE IF EXISTS `video_transcript`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `video_transcript` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `file_id` smallint(5) unsigned NOT NULL,
  `text` tinytext NOT NULL,
  `time_start` time(2) NOT NULL,
  `time_end` time(2) NOT NULL,
  `new_speaker` enum('y','n') NOT NULL DEFAULT 'n',
  `legislator_id` smallint(5) unsigned DEFAULT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `file_id` (`file_id`,`time_start`,`time_end`),
  KEY `speaker` (`legislator_id`),
  KEY `date_modified` (`date_modified`)
) ENGINE=InnoDB AUTO_INCREMENT=701581 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `voice_turns`
--

DROP TABLE IF EXISTS `voice_turns`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `voice_turns` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `file_id` smallint(5) unsigned NOT NULL,
  `person_id` int(11) NOT NULL COMMENT 'people.id, or an official: -101 Lieutenant Governor, -102 Clerk of the Senate, -103 Chief Deputy Clerk',
  `start_seconds` int(10) unsigned NOT NULL,
  `end_seconds` int(10) unsigned NOT NULL,
  `similarity` decimal(4,3) NOT NULL COMMENT 'Mean similarity of the voice to the voiceprint over the turn',
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `file_id` (`file_id`,`start_seconds`),
  KEY `person_id` (`person_id`),
  KEY `date_created` (`date_created`),
  CONSTRAINT `voice_turns_file` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Used by rs-video-processor: who the voice says is speaking, from when to when. Voice-only turns are not shown.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `voiceprints`
--

DROP TABLE IF EXISTS `voiceprints`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `voiceprints` (
  `person_id` int(11) NOT NULL COMMENT 'people.id, or an official (negative; see voice_turns)',
  `vector` blob NOT NULL COMMENT '192 little-endian float32',
  `windows` int(10) unsigned NOT NULL,
  `videos` int(10) unsigned NOT NULL,
  `built_at` datetime NOT NULL,
  PRIMARY KEY (`person_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Used by rs-video-processor: each speaker''s voiceprint, rebuilt from chyron-named speech.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `votes`
--

DROP TABLE IF EXISTS `votes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `votes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `lis_id` varchar(12) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `bill_id` int(10) unsigned DEFAULT NULL,
  `chamber` enum('house','senate') CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `session_id` tinyint(3) unsigned NOT NULL,
  `committee_id` int(10) unsigned DEFAULT NULL,
  `outcome` enum('pass','fail') CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `tally` varchar(8) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `contested` float(3,2) unsigned DEFAULT NULL COMMENT 'How contested that vote was',
  `total` tinyint(3) unsigned DEFAULT NULL,
  `partisanship` float(5,4) unsigned DEFAULT NULL,
  `notes` text CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `date` date DEFAULT NULL,
  `date_modified` timestamp NOT NULL DEFAULT current_timestamp(),
  `date_created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `main` (`session_id`,`lis_id`),
  KEY `bill_id` (`bill_id`),
  KEY `session_id` (`session_id`),
  KEY `date` (`date`),
  KEY `contested` (`contested`),
  KEY `lis_id` (`lis_id`)
) ENGINE=InnoDB AUTO_INCREMENT=107981 DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_bin;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-02-15 12:03:41
