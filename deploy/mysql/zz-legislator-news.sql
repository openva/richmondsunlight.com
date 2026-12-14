--
-- Creigh Deeds's page (/legislator/rcdeeds/) shows posts from his website, in its News tab, which
-- it has only if his website's feed can be read when the page is loaded. Rather than depend on his
-- website, here his feed is legislator-news.xml, which the site reads from where this repository is
-- in its container. This file is named so that it's loaded after basic-contents.sql, which has his
-- website's real feed.
--

UPDATE `terms` SET `rss_url` = '/var/www/deploy/mysql/legislator-news.xml' WHERE `id` = 269;
