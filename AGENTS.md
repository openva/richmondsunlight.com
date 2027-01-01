# AGENTS.md

This file provides guidance to LLMs when working with code in this repository.

## Overview

Richmond Sunlight is a PHP-based website that tracks Virginia General Assembly legislation. The codebase has evolved over ~20 years and shows a mix of modern practices (Docker, CI/CD, SOA) alongside legacy patterns. The front-end (this repository) works with several companion systems: rs-api (API), rs-machine (scrapers/parsers), and rs-video-processor.

## Development Environment

### Local Development with Docker

Start the local environment:
```bash
./docker-run.sh
```

The site will be available at `http://localhost:8000`. The script will:
- Download the rs-api repository if not present
- Concatenate database dumps into a single file
- Build and start Docker containers (web, api, db, memcached)
- Wait for MariaDB to be available
- Run site setup scripts

Stop the environment:
```bash
./docker-stop.sh
```

### Running Tests

Run all tests (unit, integration, browser, security):
```bash
./docker-tests.sh
```

Run tests with full OWASP ZAP scan:
```bash
./docker-tests.sh --zap-full-scan
```

Skip browser tests:
```bash
./docker-tests.sh --no-browser-tests
```

Also run the local tests (`tests/local/`), which sweep every page and record in a larger, local-only sample of the database (see "Local tests" in README.md), loaded only by `./docker-run.sh --fresh --with-sample`:
```bash
./docker-tests.sh --local
```

`docker-tests.sh` reports the tests' coverage in `coverage/html/`, including the code that pages run when the tests request them (recorded by `deploy/tests/coverage/`; see "Test coverage" in README.md).

In Docker, PHP errors are logged to `logs/php-errors.log`, not to Apache's log.

Individual test scripts (run inside container):
```bash
# Inside the web container
/var/www/deploy/tests/run-all.sh       # PHPUnit (deploy/tests/phpunit/) and the page scan
/var/www/deploy/tests/page-scan.php    # Page scanning
/var/www/htdocs/includes/vendor/bin/phpunit --configuration /var/www/phpunit.xml --filter BillTest  # One test class
```

API tests (from the host):
```bash
./api/deploy/run_tests.sh
```

### Dependency Management

Install PHP dependencies:
```bash
composer install
```

Install JavaScript dependencies:
```bash
cd htdocs/js/vendor
npm run build
```

### Code Quality

PHP linting (runs in CI):
```bash
find htdocs -name '*.php' -print0 | xargs -0 -n1 -P8 php -l
```

Pre-commit hooks are configured in `.pre-commit-config.yaml` for shell linting, PHP linting, and PHP-CS-Fixer.

## Architecture

### Directory Structure

- **htdocs/** - Public web root containing the front-end application
  - **includes/** - PHP classes, functions, templates, and vendor dependencies
    - **class.*.php** - Class files (autoloaded)
    - **functions.inc.php** - Non-class utility functions
    - **settings.inc.php** - Configuration constants
    - **templates/** - HTML templates
    - **vendor/** - Composer dependencies
  - **css/** - Stylesheets
  - **js/** - JavaScript and client-side dependencies
  - **images/** - Static assets (legislator photos, district maps)
  - Page files (bill.php, legislator.php, etc.)
- **api/** - Separate API application: a copy of the rs-api repository, replaced each time docker-run.sh runs (from `../rs-api`, uncommitted changes included, or else from GitHub). Don't edit it here; edit rs-api
- **deploy/** - Deployment scripts, database schemas, tests
  - **mysql/** - Database schema and seed data
  - **browser-tests/** - Playwright browser tests
  - **tests/** - PHP unit and integration tests
- **.github/workflows/** - CI/CD pipeline configuration

### Core PHP Classes

Classes live in `htdocs/includes/class.*.php` and are autoloaded via SPL:

- **Bill2** - Bill lookup, enrichment, related data (named "Bill2" to avoid naming conflicts)
- **Legislator** - Member lookup and details
- **SearchSpelling** - Corrects misspelled searches ("Did you mean"; see docs/search.md)
- **SearchSuggestions** - What search boxes suggest as somebody types (/search/suggest/; see docs/search.md)
- **SimilarBills** - Chooses each bill's similar bills from past years, for rs-machine's nightly similar_bills task (see docs/similar-bills.md)
- **User** - User queries, personalization, bill recommendations, tagging
- **Database** - Database connection management (PDO and MySQLi)
- **Page** - Template rendering and page assembly
- **Committee** - Committee details and membership
- **Comments** - Aggregates comments from direct posts and Photosynthesis notes
- **Portfolio** - Portfolios (Photosynthesis): finding, saving, and filling them, and their API record
- **PortfolioView** - The HTML of the owner's portfolio pages (forms and bill lists)
- **PortfolioDigest** - The evening email about portfolios' bills (sent by rs-machine)
- **BlueskyAccounts** - Finding legislators' Bluesky accounts (`people.bluesky`): by name, for candidates a person reviews by hand, and on their own websites only, for rs-machine's legislators task (unattended)
- **DailyEmail** - The daily email of each day's page: signing up (double opt-in), confirming, unsubscribing, and the email (sent by rs-machine)
- **DayPost** - Each evening's Bluesky post about the day, written by a model and checked like the day's brief, or made from the day's summary (posted by rs-machine's day_post task; see docs/bluesky.md)
- **Video** - Legislative video interaction and metadata
- **Vote** - Vote tallies and detailed voting records
- **UnderAttackMode** - Turns on Cloudflare's Under Attack Mode while the server is overloaded or Apache's workers are all busy (run every minute by systemd; see docs/under-attack-mode.md)
- **Import** - Imports/normalizes data from external sources (LIS API)
- **Log** - Multi-backend logging (filesystem, Slack, stdout)
- **CommentSubscription** - Comment notification management

### Page Structure Pattern

Each public-facing PHP file follows this pattern:
```php
1. Include settings.inc.php and autoload
2. Initialize session
3. Connect to database
4. Localize/clean request variables
5. Fetch data (from API or database)
6. Build page content ($page_body, $page_sidebar)
7. Set metadata ($page_title, $html_head)
8. Use Page class to assemble and display
```

### Routing

Apache mod_rewrite (`.htaccess`) handles all routing, transforming clean URLs to PHP scripts:
- `/bill/2024/hb123/` → `bill.php?year=2024&bill=hb123`
- `/legislator/john-doe/` → `legislator.php?shortname=john-doe`

### Database Interaction

Database class provides both PDO and MySQLi connections. The pattern is:
```php
$database = new Database();
$database->connect_mysqli();
$sql = 'SELECT ...';
$result = mysqli_query($GLOBALS['db'], $sql);
```

All user input must be escaped with `mysqli_real_escape_string()`.

Database schemas are in `deploy/mysql/`:
- **structure.sql** - Table definitions
- **basic-contents.sql** - Core data (sessions, VA Code sections)
- **test-records.sql** - Test data for development
- **test-users.sql** - Test user accounts
- **\*-fixtures.sql** - Hand-made records for particular tests (video, fiscal impact statements)
- **local-test-records.sql** - The local-only sample, for `tests/local/` (not in Git; generated by `deploy/database_export.sh`; loaded only by `./docker-run.sh --with-sample`)

### API Integration

The front-end communicates with rs-api for most data. API endpoints (v1.1):
```
/1.1/bill/{year}/{number}.json
/1.1/bills/{year}.json
/1.1/legislator/{shortname}.json
/1.1/legislators.json
/1.1/vote/{lis_id}.json
/1.1/code-section/{section}.json
```

Pattern for calling the API:
```php
$json_url = API_URL . '1.1/bill/' . $year . '/' . $bill . '.json';
$json = get_content($json_url);  // CURL wrapper in functions.inc.php
$bill = json_decode($json);
```

Bill pages get the bill from `Bill2::record()` instead, without a request. The API must have
whatever the site has, so:
- A new public fact about a bill goes in `Bill2::record()`, not in a query in `bill.php`.
- Its fields are the API's: don't remove or rename one, or change its type, without meaning to change
  the API. `BillRecordTest` lists them; add new ones there.

### Caching Strategy

Memcached is used extensively:
- Bill IDs by number (24 hours)
- Legislator data (24 hours)
- User sessions (session duration)
- Templates (24 hours)
- User recommendations (30 minutes)

### Template System

Templates use placeholder replacement:
- Main template: `htdocs/includes/templates/new.inc.php`
- Placeholders: `%browser_title%`, `%page_body%`, `%page_sidebar%`, etc.
- Templates cached in Memcached for 24 hours

### Configuration

Settings are in `htdocs/includes/settings.inc.php` (git-ignored). Copy from `settings-default.inc.php` to create. Key constants:
- `SESSION_ID`, `SESSION_YEAR` - Current legislative session (with `SESSION_SUFFIX`, `SESSION_LIS_ID`,
  `SESSION_LIS_API_ID`, `SESSION_START` and `SESSION_END`). These needn't be changed by hand: the
  session-update workflow (`.github/workflows/session-update.yml`) proposes the change as a pull
  request each fall, once bills may be prefiled for the next regular session, and keeps the current
  session's up to date, such as its end once it adjourns. The rules are in
  `deploy/SessionSettings.php`. A session's ID is its row of `sessions`, which rs-machine adds from
  LIS's list of sessions and publishes as https://downloads.richmondsunlight.com/sessions.json,
  since the workflow can't reach the database. Special sessions are never switched to; rs-machine
  announces them in Slack. The workflow needs the secrets `LIS_KEY` and `GH_ACTIONS_TOKEN`
- `PDO_DSN` - Database connection string
- `API_URL` - rs-api endpoint
- `MEMCACHED_SERVER` - Cache server host/port
- `AWS_*` - AWS credentials for S3/SQS

For Docker, use `deploy/settings-docker.inc.php`.

## Deployment

### Branches

- **main** → staging.richmondsunlight.com (auto-deployed)
- **deploy** → www.richmondsunlight.com (auto-deployed)

### CI/CD Pipeline

GitHub Actions workflow (`.github/workflows/deploy.yml`):

1. **Lint and Build** - PHP syntax check, Composer install, npm build
2. **Integration Tests** - Docker environment, unit tests, browser tests (Playwright), accessibility checks (axe-core), OWASP ZAP security scan
3. **Deploy** - AWS CodeDeploy to staging (main) or production (deploy)

The pipeline runs on:
- Push to main or deploy
- Pull requests
- Daily at 4 AM UTC (scheduled redeploy)

`.github/workflows/session-update.yml` proposes changes to the session settings (see
"Configuration"), weekly.

### Test Levels

- **Unit tests** - PHPUnit tests in `deploy/tests/phpunit/`, and the API's (`api/deploy/run_tests.sh`)
- **Integration tests** - Page scanning for errors/warnings (`deploy/tests/page-scan.php`)
- **Local tests** - Sweeps of every page and record in the local-only sample (`tests/local/`, run with `./docker-tests.sh --local`)
- **Browser tests** - Playwright tests for user flows (`deploy/browser-tests/specs/*.spec.js`)
- **Accessibility tests** - axe-core checks each kind of page (and each tab of the pages that have them) against WCAG 2.2, levels A and AA, in `deploy/browser-tests/specs/accessibility.spec.js`, with the browser tests. Any violation fails the build, and the failure lists each rule broken and where. A new kind of page goes in its `PAGES`, or, if it's seen logged in (as a test user from `deploy/mysql/test-users.sql`), in its `LOGGED_IN_PAGES`. axe finds about a third of accessibility problems; keyboard use, focus, and screen readers still need checking by hand
- **Security tests** - OWASP ZAP baseline scan (full scan nightly, or in a manual run of the Deploy Process workflow with its full-scan option), run from the automation plans `deploy/tests/zap-baseline.yaml` and `deploy/tests/zap-full.yaml`, which limit how much of the site each scans and mark ZAP's known false positives. ZAP reaches the site as `http://web`, not `http://rs_web`: it won't follow links on a host whose name has an underscore. Any finding rated Low risk or higher fails the build, unless it's in `deploy/tests/zap-allowed-alerts.txt` (checked by `deploy/tests/check-zap-alerts.sh`)

## Important Patterns

### Naming Conventions

- Classes: PascalCase (e.g., `class.Bill2.php`)
- Methods: snake_case (e.g., `get_list()`)
- Database tables: snake_case
- URLs: kebab-case with trailing slashes

### Security Practices

- `mysqli_real_escape_string()` for all user input
- HTMLPurifier for comment sanitization
- Bills' catch lines (`bills.catch_line`) are plain text, so escape them
  (`htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES)`) wherever they go in HTML, and
  don't decode them. `Import::plain_catch_line()` makes them so. They were stored as HTML ("&amp;")
  from 2024 until December 2026, when rs-machine's `utilities/plain_catch_lines.php` converted them
- Session management via Memcached
- CSRF protection on forms
- Bot detection for analytics

### Data Flow

1. **External Sources** (LIS API) → **Import class** → **Database**
2. **Database** → **API endpoints** → **Front-end pages**
3. **User Input** → **Process scripts** → **Database** → **Page refresh**

### Portfolios (Photosynthesis)

Portfolios let anybody with an account track bills. The site calls them "Portfolios"; the code,
tables (`dashboard_*`), directory (`htdocs/photosynthesis/`), rs-machine task, and API endpoint
(`/1.1/photosynthesis/{hash}.json`) still say Photosynthesis. See `docs/portfolios.md`.

- A portfolio is ordinary (bills added by hand) or smart: filled with the session's bills that
  have every one of its tags (up to `Portfolio::MAX_TAGS`), its patron, its committee, and its
  keywords, each optional. rs-machine's `photosynthesis` task fills smart portfolios hourly. Keywords
  are searched for in Manticore (`SearchServer`), in bills' titles, summaries, and tags. If it can't
  be reached, a portfolio with keywords keeps the bills it has, and can't be edited.
- Pages are at `/portfolios/...` (old `/photosynthesis/...` addresses redirect); forms post to
  `/photosynthesis/process-actions.php`. Portfolios are identified by 5-character hashes.
- Notes on bills in public portfolios are shown among the bill's comments.
- Email: rs-machine's `portfolio_email` task sends `PortfolioDigest` each evening, through SES.
  `PORTFOLIO_EMAIL` is `off`, `dry-run`, `allowlist`, or `on`; Docker sends to Mailpit.

### Daily Email

- Each evening that the General Assembly did anything, rs-machine's `daily_email` task sends that
  day's page (its brief and highlights, as `DayFeed::description()` has them) to everybody who's
  signed up and confirmed, at 7:30, with the portfolio email. `DAILY_EMAIL` is `off`, `dry-run`,
  `allowlist`, or `on`.
- People sign up with the form in the day pages' sidebar (`DailyEmail::signup_form()`), which posts
  to `/day/email/` (`daily-email.php`). Somebody logged in to their account, with its address, is
  signed up at once. Anybody else gets a confirmation email, sent by the website, whose link
  (`/day/email/confirm/{hash}/`) works for a week; their address goes on its most recent
  account, or a new one without a password.
- `users.daily_news` (signed up) and `users.confirmed` (address confirmed) must both be `y` for the
  email to be sent. Signing up again after unsubscribing takes another confirmation, unless logged
  in. Each email's unsubscribe link (`/day/email/unsubscribe/{hash}/`) unsubscribes at once.
- `daily_email` has a row for each user who has signed up: the hash in their links (which never
  changes), when they last asked for a confirmation email (`requested`, emptied when they confirm
  or unsubscribe), and the day they were last sent (`sent`). It's deleted with the user.
- The form has no CSRF token (that would start a session, and keep Cloudflare from caching the day
  pages); it accepts only posts from this site, and is protected by a honeypot field, a limit of 5
  signups per IP address an hour (in Memcached), and one confirmation email per address every 10
  minutes. The columns come from `deploy/migrate-daily-email.sql`.

### Video System

Legislative videos from Archive.org:
- Video indexing links timestamps to bills/legislators
- Transcript storage and search
- Clip generation with unique hashes
- SQS queue for video processing jobs (rs-video-processor)

## Common Tasks

### Adding a New Page

1. Create PHP file in `htdocs/`
2. Follow the standard page structure pattern
3. Add routing rules to `htdocs/.htaccess`
4. Add to `deploy/tests/page-scan.php` for automated testing

### Modifying a Class

1. Edit `htdocs/includes/class.*.php`
2. Classes are autoloaded - no need to modify includes
3. Add tests to `deploy/tests/` if applicable
4. Test locally with `./docker-run.sh` and `./docker-tests.sh`

### Database Changes

1. Modify `deploy/mysql/structure.sql` for schema changes
2. Update seed data in `deploy/mysql/basic-contents.sql` if needed
3. Test with a freshly loaded database: `./docker-run.sh --fresh`
4. Document migration path for production database

### Updating Dependencies

PHP:
```bash
composer update
composer install
```

JavaScript:
```bash
cd htdocs/js/vendor
npm run build
```

### Working with the API

The API is a separate repository (openva/rs-api) but shares class files:
- API lives in `api/` directory, a copy of rs-api that docker-run.sh brings up to date
- API uses same database and classes as front-end
- Changes to `htdocs/includes/class.*.php` affect both front-end and API
- Test API changes with: `./api/deploy/run_tests.sh`
