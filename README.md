# Richmond Sunlight

![GitHub Build](https://github.com/openva/richmondsunlight.com/actions/workflows/deploy.yml/badge.svg)

This is the front-end of the website.  See also: [rs-machine](https://github.com/openva/rs-machine), the collection of scrapers and parsers that provide the site's third-party data, [rs-api](https://github.com/openva/rs-api), the API that powers (some of) the website, and [rs-video-processor](https://github.com/openva/rs-video-processor), the on-demand legislative-video-processing system.

## History

Richmond Sunlight started in 2005 as [a little RSS-based bill tracker](http://waldo.jaquith.org/bills/), updating every few hours. In 2006 it was built out as Richmond Sunlight, launching publicly in January of 2007. It's remained a hobby site ever since. The code base hasn’t been overhauled in all that time, and it shows — the site’s tech stack shows the growth rings of being developed over the course of many years. But it continues to function, and has been modernized in some ways, e.g. by adding a CI/CD pipeline, moving to SOA, etc.

## Branches

* [`main`](https://github.com/openva/richmondsunlight.com/tree/main): The [staging site](https://staging.richmondsunlight.com/).
* [`deploy`](https://github.com/openva/richmondsunlight.com/tree/deploy): The [production site](https://www.richmondsunlight.com/).

## Local development

The site can be run locally, in Docker:

1. [Install Docker](https://www.docker.com/products/docker-desktop).
1. Clone this repository. Make sure you’re using [the branch that you want](#branches).
1. Run `./docker-run.sh`.
1. In your browser, open `http://localhost:8000`.

Tests can be run with `./docker-tests.sh`.

### Test coverage

`./docker-tests.sh` also measures how much of the site's PHP the tests run. To see which lines they miss, open `coverage/html/index.html`. The report combines what PHPUnit runs with what the site's pages run when the tests request them (in the page scan and the browser tests). SonarQube Cloud gets the same report, as `coverage/clover.xml`.

A covered line is one that ran, which doesn't mean that a test checked what it did. The report leaves out `htdocs/admin/`, and can't see what the API's container runs. To measure only PHPUnit's coverage, run `docker compose exec web /var/www/deploy/tests/run-all.sh`, which writes it to `clover.xml`.

### Test accounts

The local database has these accounts, from `deploy/mysql/test-users.sql`. Each one's password is `password123`. Log in at `http://localhost:8000/account/login/`.

| Email | What it's for |
|-------|---------------|
| `testuser@example.com` | Portfolios. It's an organization's account, with a private portfolio, "Test Portfolio," and a public one. Both have HB2049. |
| `trusted@example.com` | A trusted user, who can delete bills' tags. |
| `legislator@example.com` | A legislator's account (linked to legislator 269), with public portfolios that rs-api's tests use. |
| `tester@example.com` | Logging in. |

If an account stops working (after the database is rebuilt, say, or a test changes it), load the accounts again: `docker compose exec -T db mysql -u ricsun -ppassword richmondsunlight < deploy/mysql/test-users.sql`.

### Local tests

There are additional tests, in `tests/local/`, that run against a larger sample of the database than is stored in GitHub. They load every bill, legislator, committee, and minutes page in the sample, failing on any page that doesn't load or that raises a PHP warning, and check every legislator's video clips, every video's captions, and every bill's fiscal impact statements. _This test data is not publicly available, and is provided only to trusted contributors._

1. Get the sample, `deploy/mysql/local-test-records.sql` (which is ignored by Git): `aws s3 cp s3://deploy.richmondsunlight.com/test-data/local-test-records.sql.gz - | gunzip > deploy/mysql/local-test-records.sql`. It's a few hundred bills from the two most recent sessions, chosen to cover every type and status of bill, plus a dozen videos. rs-machine exports it from the production database with `deploy/database_export.sh` (nightly during the session, and weekly otherwise).
1. [Rebuild the database](#rebuilding-the-database) with the sample: `./docker-run.sh --fresh --with-sample`. (Without `--with-sample`, the sample isn't loaded, so that the database is the one GitHub Actions tests the site with.)
1. Run `./docker-tests.sh --local`, or just the local tests, with `docker compose exec web /var/www/htdocs/includes/vendor/bin/phpunit --configuration /var/www/phpunit.xml --testsuite local`.

The "Production Data Tests" GitHub Actions workflow runs these on the same schedule, against the latest sample, and reports failures to Slack. They don't block deployment, because what they find is mostly problems in the data.

Without the sample, the local tests are skipped, except for those in `LocalDataTest`, which fail to say that it's missing. In Docker, PHP logs errors to `logs/php-errors.log`, rather than to Apache's log, which is how the tests find them.

When you are done, run `./docker-stop.sh` (or quit Docker).

### Rebuilding the database

The database is initialized from SQL dumps when the MariaDB container is first created. If any SQL files under `deploy/mysql/` change, those changes won't take effect until you delete the database and load it again:

```sh
./docker-run.sh --fresh
```

That deletes the `db_data` volume and rebuilds the database's image, which holds a copy of the SQL files, so that MariaDB loads them again. Add `--with-sample` to load the [local-only sample](#local-tests) too.

The database records what it was loaded from (in its `fixture_state` table), and `docker-run.sh` warns when that isn't what's in `deploy/mysql/` now: when the files have changed, when a file failed to load, or when the sample was loaded and isn't wanted (or the reverse). Rebuild it then, rather than changing the database by hand, which leaves it unlike GitHub Actions' (which is loaded afresh for every run).

## Architecture
```mermaid
flowchart LR
  subgraph AWS
    CD[CodeDeploy]
    MACH["Machine (rs-machine)"]
    RDS[(RDS)]
    SQS[(SQS)]
    VP[Video Processor]
    S3[(Video S3)]
    FE["Front-End (this site)"]
    API["API (rs-api)"]
    CF[CloudFront]
  end

  Users["Users/Browsers"]

  CD --> MACH
  CD --> FE
  CD --> API
  CD --> VP

  MACH -->|reads/writes| RDS
  MACH -->|enqueue videos| SQS
  MACH -->|upload clips| S3

  SQS --> VP
  VP -->|transcoded video| S3

  FE <-->|cached| CF
  CF <-->|serves| Users

  FE <-->|app data| RDS
  FE <-->|calls| API
  API <-->|data| RDS
```

