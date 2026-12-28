--
-- Hand-maintained fixtures for search (/search/, deploy/browser-tests/specs/search.spec.js). Each
-- test searches for invented words that appear in no real bill, so that its results are the same
-- whatever else the database holds: these fixtures alone (as in CI), or a sample of production's
-- bills too (as locally).
--
-- zorblat      HB 9901 to 9905 (2025): ranking by the fields that match. HB 9901 has it in its
--              catch line, tags, summary and full text; HB 9902 in its tags, summary and full
--              text; HB 9903 in its tags and full text; HB 9904 and HB 9905 only in their full
--              text. HB 9905 has no summary, and so no excerpt.
-- frindle,     HB 9906 (2025): both words are in the bill, but its summary has only "snorkum",
-- snorkum      which its excerpt should show in bold.
-- vexil, plorn HB 9907 to 9909 (2025): HB 9907 has the phrase "vexil plorn", HB 9908 both words
--              apart, and HB 9909 only "vexil".
-- glimmerwick  HB 9910 in 2025, HB 9911 in 2024, and HB 9912 in 2026: the year filter.
-- plonkary     HB 9920 to 9942 (2025), 23 bills: three pages of results.
-- brumblefee   HB 9950 and 9951 (2025): fiscal impact summaries. HB 9950 has it only in the
--              summaries of two of its three statements (the third has none), which rank below
--              HB 9951's full text. The summaries are HTML, as rs-machine writes them: one's link's
--              URL has "quorblink", and each ends with a disclaimer about OpenAI (as rs-machine
--              words it now, and as it once did), none of which should be found. The words "wombat"
--              and "dinglewort" are in HB 9950's own summary, but "dinglewort" in its fiscal impact
--              summary too.
-- quibbleton   HB 9960 (2025), about "geese", which a search for "quibbleton goose" finds, since
--              words are indexed by their lemmas (deploy/manticore.conf), but "quibbleton =goose"
--              doesn't. ("goose" is a real word, since the lemmatizer knows only those; "quibbleton"
--              keeps any real bill about geese out of the results.)
-- skrellwort   HB 9961 to 9964 and SB 9965 (2025), and HB 9966 (2024): the filters, and their counts.
--                          outcome  patron      last committee                          tags
--              HB 9961     passed   Srinivasan  House Courts of Justice (5)             gun, firearms
--              HB 9962     failed   Srinivasan  House Courts of Justice (5)             gun
--              HB 9963     failed   Herring     House Education (6)                     tax
--              HB 9964     none     Herring     none                                    none
--              SB 9965     passed   Surovell    Senate Courts of Justice, ended (17)    tax, gun
--              HB 9966     passed   Srinivasan  House Courts of Justice (5)             tax
--              "gun" and "firearms" are both in the subject of guns, in which HB 9961 counts once.
--
-- Videos (files 9901 to 9905; their slugs come from zz-video-slugs.sql):
--
-- flibbertine  Video 9901 (a House floor session, 2025-02-10), in two passages by Charniele
--              Herring (terms.id 327), at 10:00 and 20:03, which search lists as one result, and
--              video 9902 (the Senate Courts of Justice Committee, 2026-01-20), at 5:40.
-- quillfeather Video 9901, at 10:20, 20 seconds into the passage that starts at 10:00, so that
--              search links to when it's said (less VideoSearch::LEAD), not to the passage's start.
-- gromwell     Video 9902, in rolling captions ("We now take up the", "We now take up the
--              gromwell", "the gromwell tariff", "tariff act of 2026."), so that the phrase
--              "gromwell tariff act" is found only once the repeats are removed.
-- wombat       Video 9903 (House, 2025-03-01), which has no transcript, but whose chyrons name
--              HB 9950 ("Wombat crossings; signage.") at 1:00 and Charniele Herring at 2:00.
-- gribbleton,  Video 9904 (a House floor session, 2026-01-21), whose transcript names no speakers,
-- vorpalish    so they're known only from its speaker list (VideoSearchIndexTest), as the House
--              publishes it and rs-video-processor stores it, a video_index row for when each
--              speaker starts: Nicole Cole (people.id 554, terms.id 546) at 1:00, Kimberly Pope Adams
--              (people.id 562, terms.id 554) at 2:00, and Charniele Herring at 8:00. Cole says
--              "gribbleton" at 0:58 (just before her entry) and 1:10; Pope Adams says "gribbleton"
--              and "vorpalish" at 1:57, and "vorpalish" again at 6:00, four minutes into her turn,
--              which lasts until Herring's starts; and "vorpalish" is said once more at 12:00, three
--              minutes after Herring's entry, the list's last, by nobody known. Since 554 is Cole's
--              people.id but Pope Adams's terms.id, taking one for the other credits the wrong one.
-- snickersnee  Video 9905 (a Senate floor session, 2026-01-22), whose transcript names no
--              speakers either, and whose speakers are known from OCR of name plates, a row each
--              time one is read: Scott Surovell's at 0:30, 0:45, and 1:00, and Creigh Deeds's at
--              6:00. Surovell says it at 0:40, and Deeds at 6:05; and it's said at 5:00, after
--              Surovell's name plate has been gone for three minutes, by nobody known. Surovell's
--              voice is recognized then (voice_turns), but a voice alone names nobody.
-- frumious     Video 9905, at 7:30, within three minutes of Deeds's name plate, but after his voice
--              stops, at 7:00, so by nobody known.
--
-- Each video's chyrons (video_index) give search a picture of the moment it links to: the
-- screenshot indexed nearest to it. Video 9901's (naming Charniele Herring) are at 9:58 and 20:01,
-- and 9902's (naming HB 9907) at 4:58 and 5:39.
--
-- Sessions: 30 is 2024, 31 is 2025, 32 is 2026. The patron is Kannan Srinivasan (people.id 523).
--

INSERT IGNORE INTO `bills`
    (`id`, `number`, `session_id`, `chamber`, `catch_line`, `summary`, `full_text`, `chief_patron_id`,
     `current_chamber`, `status`, `date_introduced`, `date_created`)
VALUES
(995101,'hb9901',31,'house','Zorblat operators; licensing.',
    'Requires each zorblat operator to be licensed by the Department of Agriculture and Consumer Services.',
    'Be it enacted by the General Assembly of Virginia: That no person shall operate a zorblat without a license.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00'),
(995102,'hb9902',31,'house','Kettle inspections; frequency.',
    'Provides that kettle inspectors may inspect any kettle used to heat a zorblat.',
    'Be it enacted by the General Assembly of Virginia: That kettles used with a zorblat shall be inspected annually.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00'),
(995103,'hb9903',31,'house','Lamp posts; localities.',
    'Allows localities to regulate the height of lamp posts.',
    'Be it enacted by the General Assembly of Virginia: That no lamp post shall be taller than a zorblat.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00'),
(995104,'hb9904',31,'house','Fence heights; residential districts.',
    'Limits the height of fences in residential districts.',
    'Be it enacted by the General Assembly of Virginia: That fences shall not exceed the height of a zorblat.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00'),
(995105,'hb9905',31,'house','Garden sheds; setbacks.',
    NULL,
    'Be it enacted by the General Assembly of Virginia: That no garden shed shall house a zorblat.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00'),
(995106,'hb9906',31,'house','Frindle registry; established.',
    'Establishes a registry of snorkum dealers, to be kept by the Secretary of the Commonwealth.',
    'Be it enacted by the General Assembly of Virginia: That the frindle registry shall list each snorkum dealer.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00'),
(995107,'hb9907',31,'house','Vexil plorn; standards.',
    'Sets standards for vexil plorn sold in the Commonwealth.',
    'Be it enacted by the General Assembly of Virginia: That vexil plorn shall meet the standards set by the Board.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00'),
(995108,'hb9908',31,'house','Vexil storage; trade.',
    'Concerns the storage of vexil and the trade in plorn.',
    'Be it enacted by the General Assembly of Virginia: That vexil shall be stored apart from any plorn.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00'),
(995109,'hb9909',31,'house','Vexil permits; fees.',
    'Requires a permit to sell vexil, and sets its fee.',
    'Be it enacted by the General Assembly of Virginia: That each seller of vexil shall hold a permit.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00'),
(995110,'hb9910',31,'house','Glimmerwick study; 2025.',
    'Directs a study of glimmerwick.',
    'Be it enacted by the General Assembly of Virginia: That glimmerwick shall be studied.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00'),
(995111,'hb9911',30,'house','Glimmerwick study; 2024.',
    'Directs a study of glimmerwick.',
    'Be it enacted by the General Assembly of Virginia: That glimmerwick shall be studied.',
    523,'house','introduced','2024-01-10','2024-01-10 00:00:00'),
(995112,'hb9912',32,'house','Glimmerwick study; 2026.',
    'Directs a study of glimmerwick.',
    'Be it enacted by the General Assembly of Virginia: That glimmerwick shall be studied.',
    523,'house','introduced','2026-01-14','2026-01-14 00:00:00');

-- HB 9920 to 9942: 23 bills about plonkary districts.
INSERT IGNORE INTO `bills`
    (`id`, `number`, `session_id`, `chamber`, `catch_line`, `summary`, `full_text`, `chief_patron_id`,
     `current_chamber`, `status`, `date_introduced`, `date_created`)
WITH RECURSIVE seq (n) AS (SELECT 0 UNION ALL SELECT n + 1 FROM seq WHERE n < 22)
SELECT 995120 + n, CONCAT('hb', 9920 + n), 31, 'house',
    CONCAT('Plonkary district ', n + 1, '; established.'),
    CONCAT('Establishes plonkary district ', n + 1, '.'),
    CONCAT('Be it enacted by the General Assembly of Virginia: That plonkary district ', n + 1,
        ' is established.'),
    523, 'house', 'introduced', '2025-01-08', '2025-01-08 00:00:00'
FROM seq;

-- HB 9960: a word's other forms.
INSERT IGNORE INTO `bills`
    (`id`, `number`, `session_id`, `chamber`, `catch_line`, `summary`, `full_text`, `chief_patron_id`,
     `current_chamber`, `status`, `date_introduced`, `date_created`)
VALUES
(995160,'hb9960',31,'house','Quibbleton farms; hunting season.',
    'Sets a season for hunting geese on quibbleton farms.',
    'Be it enacted by the General Assembly of Virginia: That geese may be hunted on quibbleton farms in November.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00');

-- HB 9961 to 9966: the filters.
INSERT IGNORE INTO `bills`
    (`id`, `number`, `session_id`, `chamber`, `catch_line`, `summary`, `full_text`, `chief_patron_id`,
     `last_committee_id`, `current_chamber`, `status`, `outcome`, `date_introduced`, `date_created`)
VALUES
(995161,'hb9961',31,'house','Skrellwort sales; background checks.','Requires a check for each sale of skrellwort.',
    'Be it enacted by the General Assembly of Virginia: That skrellwort shall be sold only after a check.',
    523,5,'house','approved','passed','2025-01-08','2025-01-08 00:00:00'),
(995162,'hb9962',31,'house','Skrellwort storage; penalty.','Sets a penalty for the careless storage of skrellwort.',
    'Be it enacted by the General Assembly of Virginia: That skrellwort shall be stored with care.',
    523,5,'house','failed','failed','2025-01-08','2025-01-08 00:00:00'),
(995163,'hb9963',31,'house','Skrellwort tax; established.','Establishes a tax on skrellwort.',
    'Be it enacted by the General Assembly of Virginia: That skrellwort shall be taxed.',
    327,6,'house','failed','failed','2025-01-08','2025-01-08 00:00:00'),
(995164,'hb9964',31,'house','Skrellwort Day; designated.','Designates a day for skrellwort.',
    'Be it enacted by the General Assembly of Virginia: That the first of May is Skrellwort Day.',
    327,NULL,'house','introduced',NULL,'2025-01-08','2025-01-08 00:00:00'),
(995165,'sb9965',31,'senate','Skrellwort dealers; tax credit.','Gives a tax credit to skrellwort dealers.',
    'Be it enacted by the General Assembly of Virginia: That each skrellwort dealer may claim a credit.',
    342,17,'senate','approved','passed','2025-01-08','2025-01-08 00:00:00'),
(995166,'hb9966',30,'house','Skrellwort permits; fees.','Sets a fee for skrellwort permits.',
    'Be it enacted by the General Assembly of Virginia: That a skrellwort permit shall have a fee.',
    523,5,'house','approved','passed','2024-01-10','2024-01-10 00:00:00');

INSERT IGNORE INTO `tags` (`bill_id`, `tag`, `date_created`)
VALUES
(995161,'gun','2025-01-08 00:00:00'),
(995161,'firearms','2025-01-08 00:00:00'),
(995162,'gun','2025-01-08 00:00:00'),
(995163,'tax','2025-01-08 00:00:00'),
(995165,'tax','2025-01-08 00:00:00'),
(995165,'gun','2025-01-08 00:00:00'),
(995166,'tax','2024-01-10 00:00:00'),
(995101,'zorblat','2025-01-08 00:00:00'),
(995102,'zorblat','2025-01-08 00:00:00'),
(995103,'zorblat','2025-01-08 00:00:00');

-- HB 9950 and 9951: fiscal impact summaries.
INSERT IGNORE INTO `bills`
    (`id`, `number`, `session_id`, `chamber`, `catch_line`, `summary`, `full_text`, `chief_patron_id`,
     `current_chamber`, `status`, `date_introduced`, `date_created`)
VALUES
(995150,'hb9950',31,'house','Wombat crossings; signage.',
    'Requires signs at each wombat crossing, paid for from the dinglewort account.',
    'Be it enacted by the General Assembly of Virginia: That each wombat crossing shall be marked.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00'),
(995151,'hb9951',31,'house','Fund for roadside signs; established.',
    'Establishes a fund for roadside signs.',
    'Be it enacted by the General Assembly of Virginia: That the brumblefee fund is established.',
    523,'house','introduced','2025-01-08','2025-01-08 00:00:00');

INSERT IGNORE INTO `fiscal_impact_statements` (`id`, `bill_id`, `lis_id`, `pdf_url`, `summary`, `date_created`)
VALUES
(995150,995150,'HB9950F122','https://lis.blob.core.windows.net/files/quorblink.PDF',
    '<p>According to the <a href="https://lis.blob.core.windows.net/files/quorblink.PDF">fiscal impact statement</a>, the signs would cost the brumblefee fund $40,000 a year, from the dinglewort account&rsquo;s balance.</p>\n        <p class="openai">Fiscal impact statement automatically summarized by OpenAI.</p>',
    '2025-02-01 00:00:00'),
(995151,995150,'HB9950F160','https://lis.blob.core.windows.net/files/1000001.PDF',NULL,
    '2025-02-01 00:00:00'),
(995152,995150,'HB9950H1F122','https://lis.blob.core.windows.net/files/1000002.PDF',
    '<p>The brumblefee fund could pay for the signs.</p><p>Summary generated automatically by OpenAI.</p>',
    '2025-02-15 00:00:00');

-- Videos 9901 to 9905.
INSERT IGNORE INTO `files`
    (`id`, `chamber`, `committee_id`, `title`, `path`, `description`, `license`, `type`, `length`,
     `date`, `date_created`, `capture_directory`)
VALUES
(9901,'house',NULL,'House Session','https://archive.org/download/search-fixture-9901/9901.mp4','',
    'public domain','video','01:00:00','2025-02-10','2025-02-10 00:00:00','/house/floor/20250210-9901/'),
(9902,'senate',168,'Senate Courts of Justice','https://archive.org/download/search-fixture-9902/9902.mp4','',
    'public domain','video','01:00:00','2026-01-20','2026-01-20 00:00:00',
    '/senate/committee/courts/20260120-9902/'),
(9903,'house',NULL,'House Agriculture Subcommittee','https://archive.org/download/search-fixture-9903/9903.mp4','',
    'public domain','video','01:00:00','2025-03-01','2025-03-01 00:00:00',
    '/house/committee/agriculture/20250301-9903/'),
(9904,'house',NULL,'House Session','https://archive.org/download/search-fixture-9904/9904.mp4','',
    'public domain','video','01:00:00','2026-01-21','2026-01-21 00:00:00','/house/floor/20260121-9904/'),
(9905,'senate',NULL,'Senate Session','https://archive.org/download/search-fixture-9905/9905.mp4','',
    'public domain','video','01:00:00','2026-01-22','2026-01-22 00:00:00','/senate/floor/20260122-9905/');

INSERT IGNORE INTO `video_transcript`
    (`id`, `file_id`, `text`, `time_start`, `time_end`, `new_speaker`, `legislator_id`, `date_created`)
VALUES
(990001,9901,'Thank you, Madam Speaker.','00:10:00.00','00:10:02.00','y',327,'2025-02-10 00:00:00'),
(990002,9901,'The flibbertine program has served','00:10:02.00','00:10:05.00','n',327,'2025-02-10 00:00:00'),
(990003,9901,'our schools well.','00:10:05.00','00:10:07.00','n',327,'2025-02-10 00:00:00'),
(990006,9901,'The quillfeather fund is next.','00:10:20.00','00:10:23.00','n',327,'2025-02-10 00:00:00'),
(990004,9901,'The gentlewoman from Alexandria.','00:20:00.00','00:20:03.00','y',NULL,'2025-02-10 00:00:00'),
(990005,9901,'I rise again on the flibbertine program.','00:20:03.00','00:20:06.00','y',327,'2025-02-10 00:00:00'),
(990011,9902,'We now take up the','00:05:00.00','00:05:01.00','n',NULL,'2026-01-20 00:00:00'),
(990012,9902,'We now take up the gromwell','00:05:01.00','00:05:02.00','n',NULL,'2026-01-20 00:00:00'),
(990013,9902,'the gromwell tariff','00:05:02.00','00:05:03.00','n',NULL,'2026-01-20 00:00:00'),
(990014,9902,'tariff act of 2026.','00:05:03.00','00:05:05.00','n',NULL,'2026-01-20 00:00:00'),
(990015,9902,'&gt;&gt; The flibbertine question is next.','00:05:40.00','00:05:43.00','n',NULL,'2026-01-20 00:00:00'),
(990021,9904,'Mr. Speaker, I rise on the gribbleton bill.','00:00:58.00','00:01:02.00','y',NULL,'2026-01-21 00:00:00'),
(990022,9904,'The gribbleton bill helps farmers.','00:01:10.00','00:01:13.00','n',NULL,'2026-01-21 00:00:00'),
(990023,9904,'I oppose the gribbleton bill and its vorpalish amendment.','00:01:57.00','00:02:01.00','y',NULL,'2026-01-21 00:00:00'),
(990024,9904,'The vorpalish amendment would ruin it.','00:06:00.00','00:06:03.00','y',NULL,'2026-01-21 00:00:00'),
(990025,9904,'The vorpalish amendment is withdrawn.','00:12:00.00','00:12:03.00','y',NULL,'2026-01-21 00:00:00'),
(990031,9905,'The snickersnee report is ready.','00:00:40.00','00:00:43.00','y',NULL,'2026-01-22 00:00:00'),
(990032,9905,'We will return to the snickersnee report.','00:05:00.00','00:05:03.00','y',NULL,'2026-01-22 00:00:00'),
(990033,9905,'I rise on the snickersnee report.','00:06:05.00','00:06:08.00','y',NULL,'2026-01-22 00:00:00'),
(990034,9905,'The frumious motion fails.','00:07:30.00','00:07:33.00','y',NULL,'2026-01-22 00:00:00');

INSERT IGNORE INTO `video_index`
    (`id`, `file_id`, `time`, `screenshot`, `raw_text`, `type`, `linked_id`, `ignored`, `date_created`)
VALUES
(990001,9903,'00:01:00','00000060','HB 9950','bill',995150,'n','2025-03-01 00:00:00'),
(990002,9903,'00:02:00','00000120','Del. Herring','legislator',327,'n','2025-03-01 00:00:00'),
(990003,9901,'00:09:58','00000598','Del. Herring','legislator',327,'n','2025-02-10 00:00:00'),
(990004,9901,'00:20:01','00001201','Del. Herring','legislator',327,'n','2025-02-10 00:00:00'),
(990005,9902,'00:04:58','00000298','HB 9907','bill',995107,'n','2026-01-20 00:00:00'),
(990006,9902,'00:05:39','00000339','HB 9907','bill',995107,'n','2026-01-20 00:00:00'),
(990007,9904,'00:01:00','00000061','Del. Nicole T. Cole','legislator',554,'n','2026-01-21 00:00:00'),
(990009,9904,'00:02:00','00000121','Del. Kimberly A. Pope Adams','legislator',562,'n','2026-01-21 00:00:00'),
(990010,9904,'00:08:00','00000481','Del. Charniele L. Herring','legislator',327,'n','2026-01-21 00:00:00'),
(990011,9905,'00:00:30','00000030','SCOTT A. SUROVELL','legislator',342,'n','2026-01-22 00:00:00'),
(990012,9905,'00:00:45','00000045','SCOTT A. SUROVELL','legislator',342,'n','2026-01-22 00:00:00'),
(990013,9905,'00:01:00','00000060','SCOTT A. SUROVELL a','legislator',342,'n','2026-01-22 00:00:00'),
(990014,9905,'00:06:00','00000360','R. CREIGH DEEDS','legislator',269,'n','2026-01-22 00:00:00');

INSERT IGNORE INTO `voice_turns`
    (`id`, `file_id`, `person_id`, `start_seconds`, `end_seconds`, `similarity`, `date_created`)
VALUES
(990001,9905,342,290,310,0.700,'2026-01-22 00:00:00'),
(990002,9905,269,360,420,0.700,'2026-01-22 00:00:00');
