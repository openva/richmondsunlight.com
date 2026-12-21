# CLAUDE.md

Supplements AGENTS.md with coding-level gotchas and conventions.

## Legislator Data Model

There are three overlapping tables for legislators. Use the right one:

| Table | Status | Use for |
|-------|--------|---------|
| `people` | Current | Canonical identity — `shortname`, `name`, `sex`, `race`, `bio`, `bluesky` (handle, without the @) |
| `terms` | Current | Per-term data (a "term" is one person's unbroken service in one chamber) — `chamber`, `party`, `district_id`, `name_formatted`, `lis_id`. FK to `people.id` via `terms.person_id` |
| `representatives` | **Legacy** | Older queries only. Do not use for new code. |

New code should JOIN `people` + `terms`. This repo no longer reads `representatives` (rs-api and
rs-machine still do; see `docs/outdated.md`, Phase 4). A row in `terms` covers one person's unbroken
service in one chamber, not each two- or four-year term of office: re-election doesn't add a row, but
changing chambers or returning after a gap does. So join the one they were serving at the time with
`Legislator::termJoin()`, e.g. `Legislator::termJoin('bills.chief_patron_id', 'bills.date_introduced', 'bills.chamber')`, or
`'CURDATE()'` for today, rather than joining on `terms.person_id` alone, which returns every term.
`people.name` has a binary collation, so sort by `people.name COLLATE utf16_unicode_ci`.
`termJoin()` runs a subquery for each row, so for a query over thousands of rows, count or group first and
join terms to the result (as `Legislator::count_by_party()` does).

Legislator IDs in video data are mixed:

- `video_index.linked_id` (where `type = 'legislator'`) and `video_clips.legislator_id` are **`people.id`** values, as rs-video-processor writes them. Get the name from the term the person was serving on the video's date (see `Video::legislator_join()`). Most `people.id` values equal the person's `terms.id`, but not for anybody elected since 2024, so joining these straight to `terms.id` shows the wrong person.
- `video_transcript.legislator_id` is a `terms.id` (written by `Video::identify_speakers()`).

## Test Data

GitHub Actions tests the site with a database loaded afresh, for every run, from the committed
`deploy/mysql/*.sql` files. The local database must be that same database, so:

- **Rebuild, don't patch.** After any file in `deploy/mysql/` changes (yours, or one you pulled),
  run `./docker-run.sh --fresh`. Don't `ALTER TABLE`, `INSERT`, or load a single fixture file into the
  local database to catch it up: that hides a fixture that fails to load, which then fails in CI. If
  `docker-run.sh` warns that the database wasn't loaded from what's in `deploy/mysql/` now (its
  `fixture_state` table records what was), rebuild it. A schema change goes in `structure.sql` and
  the rows in the fixtures (see `test-records.sql`'s positional INSERTs), then rebuild to check that
  it loads. A test that changes the database (comments, the test user's settings) leaves it changed
  until it's rebuilt.
- **Load the sample only for `tests/local/`.** `deploy/mysql/local-test-records.sql`, a few hundred
  production bills and a dozen videos, isn't in Git, and the deployment workflow's tests don't have it.
  Load it (`./docker-run.sh --fresh --with-sample`) only to run or write tests in `tests/local/`
  (`./docker-tests.sh --local`), or to look into something that only production data shows, and then
  rebuild without it (`./docker-run.sh --fresh`) before running or writing any other test. Don't
  infer from what the local database has that CI has it too.
- **Test with committed data.** Tests in `deploy/tests/`, `deploy/browser-tests/`, and the API's may
  depend only on records in the committed SQL files. When a test needs a record that isn't there,
  add it to a `*-fixtures.sql` file (or a new one, which `docker-run.sh` must also copy into
  `api/deploy/`), with IDs that nothing else uses, rather than relying on a bill or video that's only
  in the sample. Then rebuild without the sample and run the test, so it's known to pass in CI.
  A fixture that isn't committed is loaded locally but not in CI (`docker-run.sh` lists any), so
  when handing over a test, say which fixture files it needs committed with it.

## Bill Number Case Sensitivity

`bills.number` uses `utf8mb3_bin` collation — it is case-sensitive. Bills are stored lowercase (e.g., `hb41`, not `HB41`). Always call `strtolower()` on bill number input before using it in a SQL query.

## Admin Pages

Admin pages live in `htdocs/admin/` and follow a different pattern from public pages:

- **Do not use the `Page` class** — output raw HTML directly
- **No PHP session check needed** — access is controlled by HTTP Basic Auth via `.htaccess`
- Include `../../includes/settings.inc.php` and `../../includes/functions.inc.php`
- Connect to DB with `$database = new Database(); $database->connect_mysqli();`

## Class Naming

The bill class is named `Bill2` (not `Bill`) to avoid conflicts with legacy code. This is intentional — do not rename it.

## Playwright Login Pattern

Logging in during browser tests requires:
1. POST to `/account/login/` with credentials
2. Extract `PHPSESSID` from the `Set-Cookie` response header
3. Add it to the browser context with `secure: false` (the test environment is HTTP, not HTTPS)

Test user: `testuser@example.com` / see `deploy/mysql/test-users.sql` for credentials. User ID is 90001.

## SESSION_ID and SESSION_YEAR

The current legislative session is hardcoded in `deploy/settings-docker.inc.php`:
- `SESSION_ID = 31`
- `SESSION_YEAR = 2025`

## Video Pages and Slugs

Every video (`files` row) has a `slug`, four random characters from `bcdfghjkmnpqrstvwxz23456789`, never all digits, used in its URL: `/video/{slug}/{readable-suffix}/`. Only the slug identifies a video; `video.php` redirects any other suffix to the right one. Don't link to videos by `files.id`, or to their MP4s; use `Video::page_path($slug, $seconds)`. See `docs/video.md`.

- Video pages, the minutes page's player, `/video/`, and committee pages' video lists get their data from the API (`/1.1/video/{slug}.json`, `/1.1/videos.json`), not the database.
- That API's video logic is in this repo's `htdocs/includes/class.Video.php` (`record_for_api()`, `list_for_api()`): rs-api copies `htdocs/includes/` from this repo's `deploy` branch when it deploys. So a change there changes the API, and rs-api's endpoints can't use a method until it's on `deploy`.
- Locally, `deploy/mysql/zz-video-slugs.sql` gives each video a slug made from its ID (15141 is `b334`), so tests can name them; production slugs are random. New video fixtures need no slug of their own.

## Day Pages

`/day/YYYY-MM-DD/` shows everything the General Assembly did on a day; it replaced the minutes
pages (`/minutes/...` redirects to it) and the schedule (`/schedule/...` too). Like video pages, day
pages get their data from the API (`/1.1/day/{date}.json`, `/1.1/days.json`), whose logic is in this
repo's `htdocs/includes/class.Day.php`. See `docs/minutes-replacement.md`.

- A day yet to happen has a page if anything is scheduled for it, showing just that (the API marks
  it `upcoming`). `/day/next/` is the next such day; `/day/latest/` (`Day::latest()`) is still the
  most recent day that has happened.

- Bill actions are matched to committees by the name in LIS's text, not by `votes.committee_id`
  (unreliable), and to subcommittees by the day's dockets.
- `Day::classify()` decides what an action is. Add new LIS wording there (and to `DayTest.php`).
- A day's highlights are scored by `htdocs/includes/class.DayHighlights.php` (its `WEIGHTS`), ahead
  of time, by rs-machine's `cron/day_highlights.php`, into `day_highlights`. Locally,
  `php deploy/day-highlights.php 2026-01-26` scores a day; `docker-setup-site.sh` does the
  fixtures' day, which the tests expect. `/admin/day-highlights.php` shows the scores, and hides a
  highlight.
- A day's highlight reel (`htdocs/js/day-reel.js`) plays part of each highlight's clip, one after
  another: what `DayHighlights::reel_segments()` chooses, from the clip and when another
  legislator first appears in it (its `reply`). Clips start `CLIP_LEAD` (3) seconds before the
  bill's first chyron. A clip's start and `reply` are stored when a day is scored, so changing
  `CLIP_LEAD` means scoring past days again; the reel's lengths (`REEL_*`) take effect at once.
- A day's brief is written by a language model (rs-machine's `cron/day_briefs.php`), from what
  `DayBrief::input()` tells it, and shown only if `DayBrief::check()` finds every bill and number in
  it in the day's record.
- Each evening's Bluesky post about the day (`class.DayPost.php`) is written the same way, shorter,
  by rs-machine's `day_post` task, which posts it and records it in `bluesky_posts`. If the model's
  post fails its checks, it's made from `Day::summary()`. `BLUESKY_POST` is `off`, `dry-run`, or
  `on`. See `docs/bluesky.md`.
- Posts about single bills, during the day, are chosen by `class.BillPosts.php` (from what had
  arrived by each run, as of then), and posted by rs-machine's `bill_posts` task, which stores every
  candidate in `bluesky_posts`; `/admin/bluesky.php` shows them. Each post's link card has a picture
  (`class.BillPostImage.php`), which the website draws at `/bluesky/{id}.png` and rs-machine uploads. `php deploy/bill-posts.php 2026-01-14..2026-03-14`
  replays past days, but needs production's history, through a read-only connection.
  What each bill would do ("a bill to create paid family and medical leave") is its clause, written
  by a model when the bill is first about to be posted (`class.BillClause.php`), not ahead of time
  for every bill, and stored with the post (`bluesky_posts.clause`); posts tag the patron by
  `people.bluesky`.

## News Articles

Bill pages and day pages show news articles about bills (`bills_news`) as cards, by
`class.NewsCards.php`: the newest four with a picture and description, the rest as links.
rs-machine's `articles` task finds the articles in Virginia publications' feeds (`NewsFeeds`), and
its `ArticleCards` takes each one's picture and description from its page's Open Graph tags, or
else from its feed (Virginia Mercury's pages refuse programs, but its feed has them). The picture is
a 400×225 copy on downloads.richmondsunlight.com (`bills_news.image`), not the publication's.
Fixtures: `deploy/mysql/news-card-fixtures.sql`, for HB 41 (2025).

## Search

`/search/` (`htdocs/search.php`) queries Manticore directly, not through the API (an open search
endpoint would invite bots). Its indexes, `bills`, `bills_delta`, `people`, `committees`, `videos`,
and `videos_delta`, are in `deploy/manticore.conf`, rebuilt by `deploy/search-reindex.sh` on the
timers in `deploy/systemd/`. The video indexes' documents come from `deploy/video-documents.php`
(passages of transcripts, by `class.VideoPassages.php`), installed in `/usr/local/lib/rs-search/`.
`search.php` runs its queries in one batch, and searchd fails the whole batch if any index is
missing. A passage's `speaker` and a video's `speakers` are `people.id`s, mostly from the
`video_index` rows of type `legislator` (`VideoPassages::turns()`), since transcripts haven't named
speakers since 2018. Those rows are either a House floor session's speaker list (from the House's
JSON, a row as each speaker starts) or OCR of name plates (a row every few seconds while one is
shown); nothing records which, so `VideoPassages::is_speaker_list()` tells by their text. Neither says when
somebody stops speaking, so `VideoPassages::by_voice()` takes that from `voice_turns`, where
rs-video-processor recognized their voice, and otherwise it's a guess. Legislators' clips
(`Video::person_clips()`) use the same rule; keep the two alike. A row that names nobody we know ends a
turn only where the voice wasn't recognized: it's often a banner, or the speaker's own name misread.
The one difference: where a legislator presides over a committee meeting (`VideoPassages::presider()`: the
one voice heard throughout it, or, where that's unclear, the committee's recorded chair), their page shows only the clips in which they're
heard for 30 seconds and that aren't mostly motions and votes (`Procedure`, a list of phrases), and search still finds the rest. A voice turn with no row naming that
legislator must never be shown as them speaking: voices are only matched, not confirmed. The bills and videos indexes store words by their lemmas (`lemmatize_en_all`, so "geese"
finds "goose"), and as written, for `=geese`; the lemmatizer knows only real words, so a test of
it needs one (see `quibbleton` in the fixtures). The tests of bills and videos search for invented words in
`deploy/mysql/search-fixtures.sql`; those of legislators and committees use real ones, from
`deploy/mysql/basic-contents.sql`, which CI and local databases share. See `docs/search.md` and
`docs/manticore.md`.
