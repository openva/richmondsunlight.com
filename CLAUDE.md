# CLAUDE.md

@AGENTS.md

Rules for writing code here that aren't obvious from the code. Feature background is in `docs/`.

## Legislators

| Table | Use for |
|-------|---------|
| `people` | Identity: `shortname`, `name`, `sex`, `race`, `bio`, `bluesky` (handle, without the @) |
| `terms` | One person's unbroken service in one chamber: `chamber`, `party`, `district_id`, `name_formatted`, `lis_id`. `terms.person_id` → `people.id` |
| `representatives` | **Legacy.** This repo no longer reads it; don't start. |

- Re-election doesn't add a `terms` row; changing chambers or returning after a gap does. So join the
  term served at the time with `Legislator::termJoin()`, e.g.
  `Legislator::termJoin('bills.chief_patron_id', 'bills.date_introduced', 'bills.chamber')` (or
  `'CURDATE()'`), never on `terms.person_id` alone. It runs a subquery per row: over thousands of
  rows, group first and join terms to the result (as `Legislator::count_by_party()` does).
- `people.name` has a binary collation: sort by `people.name COLLATE utf16_unicode_ci`.
- In video data, `video_index.linked_id` (type `legislator`) and `video_clips.legislator_id` are
  `people.id`s (join with `Video::legislator_join()`); `video_transcript.legislator_id` is a
  `terms.id`. The two usually match, but not for anybody elected since 2024.

## Test data

CI loads a fresh database from the committed `deploy/mysql/*.sql` for every run; keep the local one
identical.

- **Rebuild, don't patch.** After any change in `deploy/mysql/` (yours or pulled), run
  `./docker-run.sh --fresh`. Never `ALTER`, `INSERT`, or load one fixture file by hand: that hides a
  fixture that fails to load in CI. Rebuild, too, if `docker-run.sh` warns the database is stale.
  Schema changes go in `structure.sql`, and the fixtures' positional INSERTs (`test-records.sql`)
  need the new column too.
- **Tests use only committed data.** Tests in `deploy/tests/`, `deploy/browser-tests/` and the API's
  may depend only on committed SQL. Add a missing record to a `*-fixtures.sql` file (a new one must
  also be copied into `api/deploy/` by `docker-run.sh`), with unused IDs, then rebuild and run the
  test. When handing over a test, name the fixture files it needs committed.
- **The sample is only for `tests/local/`.** `./docker-run.sh --fresh --with-sample` loads
  `local-test-records.sql` (not in Git, not in CI). Rebuild without it before running or writing any
  other test, and don't assume CI has what it has.
- Tests that write (comments, the test user's settings) leave the database changed until rebuilt.
- Local settings: `deploy/settings-docker.inc.php` fixes `SESSION_ID` 31, `SESSION_YEAR` 2025.

## Gotchas

- `bills.number` is case-sensitive (`utf8mb3_bin`) and stored lowercase: `strtolower()` bill numbers
  before querying.
- The bill class is `Bill2`, deliberately. Don't rename it.
- Admin pages (`htdocs/admin/`) don't check sessions (Basic Auth guards them): include
  `$_SERVER['DOCUMENT_ROOT'] . '/includes/settings.inc.php'` and `functions.inc.php`, connect with
  `(new Database())->connect_mysqli()`, and render with `Page` (`site_section` `'admin'`), with
  any styles of their own in `html_head`, like `admin/video/pipeline.php`. `Page` never lets them
  be cached.
- Browser-test login: POST to `/account/login/`, take `PHPSESSID` from `Set-Cookie`, add it to the
  context with `secure: false`. Test users are in `deploy/mysql/test-users.sql` (90001 is
  `testuser@example.com`).

## Shared with rs-api

rs-api copies `htdocs/includes/` from this repo's `deploy` branch, so `class.Video.php` and
`class.Day.php` (`record_for_api()`, `list_for_api()`) are the API's logic too: a change there changes
the API, and rs-api can't use a new method until it's on `deploy`. Video pages and day pages get
their data from that API, not the database.

## Videos

A video is identified only by its four-character `files.slug`: link with
`Video::page_path($slug, $seconds)`, never by `files.id` or to the MP4. Locally,
`zz-video-slugs.sql` makes slugs from IDs (15141 is `b334`). See `docs/video.md`.

## Day pages

See `docs/minutes-replacement.md`. While working here:

- New LIS action wording goes in `Day::classify()`, with a case in `DayTest.php`.
- `php deploy/day-highlights.php 2026-01-26` scores a day locally; the tests expect the fixtures' day
  scored. Changing `DayHighlights::CLIP_LEAD` means scoring past days again.
- Model-written text (day briefs, Bluesky posts, bill clauses) is shown only if its checks pass
  (`DayBrief::check()` and the like); keep those checks when changing it. See `docs/bluesky.md`.

## Search

`htdocs/search.php` queries Manticore directly, not through the API, in one batch that fails if any
index is missing. See `docs/search.md`.

- Who spoke when (`VideoPassages`) and legislators' clips (`Video::person_clips()`) follow the same
  rules; keep them alike. A voice match alone never shows a legislator as speaking.
- The lemmatizer knows only real words: tests of it need one (see `quibbleton`). Other bill and
  video search tests use invented words from `search-fixtures.sql`.
