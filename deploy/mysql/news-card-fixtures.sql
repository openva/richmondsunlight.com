-- News articles about HB 41 (2025), for the tests of the cards that bill pages show for them
-- (news-cards.spec.js; see NewsCards). The four most recent are cards: two with pictures (a local
-- one, since production's are on downloads.richmondsunlight.com), one with a description but no
-- picture, and one with neither (its picture isn't one that's shown, being neither HTTPS nor this
-- site's). The fifth is listed below them. Titles have an entity, as feeds' do, markup, which is
-- removed, and an ampersand.

INSERT IGNORE INTO `bills_news` (`id`, `bill_id`, `url`, `title`, `publication`, `date`, `date_created`, `image`, `description`) VALUES
(996001,76483,'https://example.com/news/hb41-passes-house','House passes Delegate&#8217;s bill on <em>fees</em> & charges','News Card Fixture Gazette','2025-02-10','2025-02-10 08:00:00','/images/poster.png','The House voted 60–38 for the bill, which now goes to the Senate. Its patron said it would save families money.'),
(996002,76483,'https://example.com/news/hb41-committee','Committee advances HB 41','News Card Fixture Gazette','2025-02-03','2025-02-03 08:00:00','/images/poster.png',NULL),
(996003,76483,'https://example.com/news/hb41-explainer','What HB 41 would do','News Card Fixture Ledger','2025-01-27','2025-01-27 08:00:00',NULL,'An explainer on the bill, and on who supports it.'),
(996004,76483,'https://example.com/news/hb41-filed','Delegate files HB 41','News Card Fixture Ledger','2025-01-20','2025-01-20 08:00:00','javascript:alert(1)',NULL),
(996005,76483,'https://example.com/news/hb41-preview','Bills to watch this session','News Card Fixture Gazette','2025-01-06','2025-01-06 08:00:00',NULL,'An older article, listed below the cards.');
