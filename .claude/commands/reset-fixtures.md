Reload the Docker database from the committed SQL files in `deploy/mysql/`, so it's the database that GitHub Actions tests with. Run this after those files change, after a test has changed the database, or when `docker-run.sh` warns that the database wasn't loaded from what's there now. (Don't re-apply single fixture files instead: see "Test Data" in CLAUDE.md.)

```bash
./docker-run.sh --fresh
```

To load the local-only sample too, for `tests/local/`, add `--with-sample`.
