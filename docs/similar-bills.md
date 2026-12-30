# Similar bills from past years

Legislators often reintroduce a bill that failed, with a new number each time. A bill's page lists,
under "Similar Bills from Past Years," the earlier bills that proposed much the same thing and
didn't become law, with what became of each. The API's bill endpoint has them as `similar`.

(Related bills are something else: different bills on the same subject, in the same session. See
`RelatedBills`.)

## How they're chosen

rs-machine's `similar_bills` task runs nightly, for the current session, and writes `bills_similar`.
The rules are in `SimilarBills` (`htdocs/includes/class.SimilarBills.php`):

- Summaries are compared word by word, with rarer words counting for more, for a score from 0 to 1.
- 0.8 or more is a match. From 0.7, it's a match only if the patron is the same, or the titles or the
  Code sections that they'd amend are much alike.
- At most one bill from each year is kept: the most alike.
- Left out: resolutions, budget bills, bills with very short summaries, bills that became law, and
  bills that carried on into another session (which that session's record of them stands for).

It reads every House and Senate bill since 2006, and takes about 10 seconds and 100 MB. It doesn't use
Manticore, whose ranking doesn't give a score that means the same thing from one bill to the next.

## How accurate it is

In December 2026, a trial matched 2026's 2,366 bills. Of 62 random matches scoring 0.7 or more, 61 were
the same proposal, judging by their summaries. About 25% of bills have at least one. Below 0.7, half
were wrong or doubtful.

What goes wrong is mostly a bill that would do the opposite of another, since both use the same
words. So the heading says "similar," not "earlier versions."

## Past sessions

Only the current session's are chosen each night. To choose a past session's (once is enough):

```bash
php cron/run.php --session=31 similar_bills
```

## Deploying it

1. Run `deploy/migrate-bills-similar.sql` on the database first: without the table, every bill page
   fails.
2. Deploy this repository, then rs-api and rs-machine, which copy `htdocs/includes/` from the
   `deploy` branch.
