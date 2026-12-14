<?php

/**
 * Posts to Bluesky about bills, during the day, as they move: which of the actions that arrived
 * since the last run are worth a post, and what the post says. See docs/bluesky.md.
 *
 * rs-machine runs a task at fixed times (RUN_TIMES) on days in a session. Each run looks at the
 * actions that arrived since the last one (candidates()), scores each, and posts the best, if it
 * clears the bar and the day has room (choose()). The post's text comes from a template (text()),
 * never a model, so it can't say anything that isn't in the record.
 *
 * An action's score is three things, multiplied, so that a big step on an obscure bill and a small
 * step on a famous one both rank low:
 *
 * - The step: what the action did to the bill (STEPS). Final passage counts for more than a
 *   committee's report.
 * - The bill's standing before the run: portfolios, news, interest on this site to date, and how
 *   much of it was recent (STANDING). Only what was known at the time counts, so that a past
 *   session can be replayed as it would have been posted.
 * - The vote: how close it was, and whether it was closer than the parties' seats (VOTE), which
 *   means that some of the majority voted with the minority.
 *
 * Everything the score is made of is kept (reasons), so that the weights can be tuned against
 * what was passed over. deploy/bill-posts.php replays days, to show what would have been posted.
 *
 * rs-machine copies this file from this repo's deploy branch, as it does class.DayHighlights.php.
 */
class BillPosts
{
    /**
     * What each step is worth. A step is what an action did to a bill (see step()). "Second"
     * means in the chamber that the bill didn't start in, after it passed its own.
     */
    public const STEPS = [
        'signed' => 10,                 // The governor signed it
        'vetoed' => 10,
        'veto_override' => 10,
        'veto_sustained' => 8,
        'passed_second' => 10,          // Passed its second chamber
        'conference_agreed' => 8,       // A chamber agreed to a conference report
        'failed' => 8,                  // Defeated on the floor
        'committee_stopped_second' => 8,
        'governor_amended' => 6,        // The governor proposed amendments
        'passed_first' => 6,            // Passed the chamber it started in
        'governor_recommendation' => 4, // A chamber acted on the governor's amendments
        'committee_stopped' => 4,
        'subcommittee_stopped_second' => 4,
        'concurred' => 3,               // Its chamber agreed to the other's amendments
        'committee_advanced_second' => 3,
        'committee_advanced' => 2,
        'subcommittee_stopped' => 2,
        'subcommittee_advanced' => 1,
    ];

    /**
     * A bill's standing: points for what's known about it before the run. Counts are worth the
     * weight times log2(1 + the count), so that the tenth portfolio counts for less than the first.
     * "interest" is hotness's formula (see rs-machine's cron/cleanup.php), for everything to date,
     * and "recent" is the same for the past RECENT_DAYS.
     */
    public const STANDING = [
        'base' => 0.25,             // Every bill, so that a big step on an unknown bill counts some
        'portfolios' => 1.0,
        'news' => 1.5,
        'interest' => 0.35,
        'recent' => 0.5,
        'comments' => 0.5,          // If it has any
        'always' => 5.0,            // The budget, and bills like it (ALWAYS)
    ];

    /** Bills that always matter, by their catch lines. */
    private const array ALWAYS = ['/^Budget Bill\.?$/i'];

    /**
     * What a vote adds to the score's multiplier: closeness (1 for a tie, 0 for a unanimous vote)
     * cubed, times close; and crosses, if more voted with the losing side on the floor than the
     * minority party has seats. A unanimous roll call (no one voting no) is rarely news, so its
     * multiplier is unanimous instead.
     */
    public const VOTE = [
        'close' => 0.5,
        'crosses' => 0.75,
        'unanimous' => 0.75,
    ];

    /** The score an action needs to be posted. */
    public const BAR = 25;

    /**
     * The score a run's second action needs, if the day has room. It's fixed, not a multiple of
     * BAR: tied to BAR, raising the bar made runs post one action where they'd posted two, and the
     * day's later runs then filled it, so that strong actions were passed over for a full day,
     * which isn't carried over (see carried()).
     */
    public const SECOND_BAR = 40;

    /** At most this many posts a day. */
    public const MAX_PER_DAY = 3;

    /** When the task runs, on days in a session. */
    public const RUN_TIMES = ['10:30', '14:00', '17:30'];

    /** Actions older than this many days, when they arrive, aren't news any more. */
    public const MAX_AGE_DAYS = 3;

    /** Interest on the site in this many days before a run is "recent." */
    private const int RECENT_DAYS = 3;

    /** The longest post Bluesky allows, in characters (graphemes). */
    public const BLUESKY_LENGTH = 300;

    /**
     * Run a prepared query, and return all of its rows (none, if it fails).
     *
     * @param string $sql
     * @param string $types
     * @param array $params
     * @return array
     */
    private static function rows(string $sql, string $types = '', array $params = []): array
    {
        try {
            $stmt = mysqli_prepare($GLOBALS['db'], $sql);
            if ($stmt === false) {
                return [];
            }
            if ($types !== '') {
                $stmt->bind_param($types, ...$params);
            }
            if (!$stmt->execute()) {
                return [];
            }
            return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        } catch (mysqli_sql_exception) {
            return [];
        }
    }

    /**
     * A list of integers, for an IN () clause.
     */
    private static function id_list(array $ids): string
    {
        return implode(',', array_map(intval(...), $ids)) ?: '0';
    }

    /**
     * What an action did to a bill, as a step (a key of STEPS), or null if it's not worth a post.
     *
     * @param array $what From Day::classify()
     * @param string|null $chamber Where the action was ("house" or "senate")
     * @param string $bill_chamber Where the bill started
     * @return string|null
     */
    public static function step(array $what, ?string $chamber, string $bill_chamber): ?string
    {
        $text = $what['text'];
        // Resolutions of one chamber (HR, SR) have only that chamber. Joint resolutions and bills
        // have two.
        $second = $chamber !== null && $chamber !== $bill_chamber;
        $suffix = $second ? '_second' : '';

        switch ($what['type']) {
            case 'passed':
                return $second ? 'passed_second' : 'passed_first';
            case 'failed':
                return 'failed';
            case 'committee':
                // A bill withdrawn by its patron, or taken off a docket, wasn't stopped by anyone.
                if (preg_match('/^Stricken (?:at (?:the )?request of (?:the )?Patron|from docket)/i', $text)) {
                    return null;
                }
                return match ($what['outcome']) {
                    'stopped' => 'committee_stopped' . $suffix,
                    'advanced' => 'committee_advanced' . $suffix,
                    default => null,
                };
            case 'subcommittee':
                return match ($what['outcome']) {
                    'stopped' => 'subcommittee_stopped' . $suffix,
                    'advanced' => 'subcommittee_advanced',
                    default => null,
                };
            case 'governor':
                return self::governor_step($text);
            case 'conference':
                return preg_match('/conference report (?:agreed|adopted)/i', $text) ? 'conference_agreed' : null;
            case 'amendments':
                // The chamber it started in agreeing to the other's amendments, which is when it
                // has passed both. (Not a committee's amendments.)
                return preg_match('/^(?:House|Senate) amendments? agreed to by (?:House|Senate)/i', $text) ? 'concurred' : null;
        }

        return null;
    }

    /**
     * What the governor did to a bill, or what a chamber did with what the governor did, as a
     * step, or null.
     *
     * @param string $text The action's text, from Day::classify()
     * @return string|null
     */
    private static function governor_step(string $text): ?string
    {
        $steps = [
            'signed' => '/^Approved by Governor/i',
            'vetoed' => '/^Vetoed by Governor/i',
            'veto_override' => '/veto.*\b(?:overrid|overrul)|\b(?:overrid|overrul).*veto|notwithstanding the objections/i',
            'veto_sustained' => '/veto.*sustained/i',
            'governor_amended' => '/^Governor\'s recommendation received by/i',
            'governor_recommendation' => '/(?:concurred|rejected).*Governor\'s recommendation|Governor\'s recommendation (?:adopted|rejected)/i',
        ];
        foreach ($steps as $step => $pattern) {
            if (preg_match($pattern, $text)) {
                return $step;
            }
        }

        return null;
    }

    /**
     * When an action arrived. That's when it was stored, unless it was stored again long after (as
     * when a bill's history is reloaded), in which case it's taken to have arrived as most do: a
     * timed action, a little after its time, and one without a time, the next morning.
     *
     * @param string $date bills_status.date
     * @param string $date_created bills_status.date_created
     * @return string Y-m-d H:i:s
     */
    public static function arrival(string $date, string $date_created): string
    {
        $day = substr($date, 0, 10);
        if (strtotime($date_created) < strtotime($day . ' +2 days')) {
            return $date_created;
        }
        if (substr($date, 11, 8) !== '00:00:00') {
            return date('Y-m-d H:i:s', strtotime($date . ' +20 minutes'));
        }

        return date('Y-m-d', strtotime($day . ' +1 day')) . ' 10:00:00';
    }

    /**
     * Points for a bill's standing.
     *
     * @param array $standing portfolios, news, comments, interest, recent, and always
     * @return float
     */
    public static function standing_points(array $standing): float
    {
        $log = fn(string $part) => self::STANDING[$part] * log(1 + max(0, (float) ($standing[$part] ?? 0)), 2);

        return self::STANDING['base']
            + $log('portfolios') + $log('news') + $log('interest') + $log('recent')
            + (!empty($standing['comments']) ? self::STANDING['comments'] : 0)
            + (!empty($standing['always']) ? self::STANDING['always'] : 0);
    }

    /**
     * How close a vote was, from 0 (unanimous) to 1 (a tie), or 0 for a voice vote.
     *
     * @param array|null $vote From Day::classify()
     * @return float
     */
    public static function closeness(?array $vote): float
    {
        return DayHighlights::closeness($vote);
    }

    /**
     * Whether more voted with the losing side of a floor vote than the minority party has seats,
     * so that some of the majority must have voted with the minority (or the minority won).
     *
     * @param array|null $vote From Day::classify()
     * @param int|null $minority_seats The seats that the parties not in the majority hold
     * @return bool
     */
    public static function crosses(?array $vote, ?int $minority_seats): bool
    {
        if ($vote === null || $vote['voice'] || $minority_seats === null) {
            return false;
        }

        return min($vote['yes'], $vote['no']) > $minority_seats;
    }

    /**
     * The vote's multiplier.
     *
     * @param array|null $vote From Day::classify()
     * @param bool $crosses From crosses()
     * @return float
     */
    public static function vote_factor(?array $vote, bool $crosses): float
    {
        if ($vote !== null && !$vote['voice'] && $vote['yes'] > 0 && $vote['no'] === 0) {
            return self::VOTE['unanimous'];
        }

        return 1 + self::VOTE['close'] * self::closeness($vote) ** 3 + ($crosses ? self::VOTE['crosses'] : 0);
    }

    /**
     * An action's score.
     *
     * @param string $step
     * @param array $standing For standing_points()
     * @param array|null $vote
     * @param bool $crosses
     * @return array score, and reasons (each part's value)
     */
    public static function score(string $step, array $standing, ?array $vote, bool $crosses): array
    {
        $step_points = (float) self::STEPS[$step];
        $standing_points = self::standing_points($standing);
        $vote_factor = self::vote_factor($vote, $crosses);

        return [
            'score' => round($step_points * $standing_points * $vote_factor, 2),
            'reasons' => [
                'step' => $step,
                'step_points' => $step_points,
                'standing' => $standing,
                'standing_points' => round($standing_points, 2),
                'closeness' => round(self::closeness($vote), 3),
                'crosses' => $crosses,
                'vote_factor' => round($vote_factor, 2),
            ],
        ];
    }

    /**
     * How many seats each chamber's minority (every member not in the majority party) held on a
     * date.
     *
     * @param string $date
     * @return array By chamber
     */
    private static function minority_seats(string $date): array
    {
        $seats = [];
        foreach (self::rows('SELECT chamber, party, COUNT(*) AS seats
                FROM terms
                WHERE date_started <= ? AND (date_ended IS NULL OR date_ended >= ?)
                GROUP BY chamber, party', 'ss', [$date, $date]) as $row) {
            $seats[$row['chamber']][$row['party']] = (int) $row['seats'];
        }

        $minority = [];
        foreach ($seats as $chamber => $parties) {
            $minority[$chamber] = array_sum($parties) - max($parties);
        }

        return $minority;
    }

    /**
     * Each bill's standing, from what was known before a time.
     *
     * @param array $bill_ids
     * @param string $as_of Y-m-d H:i:s
     * @return array By bill ID: portfolios, news, comments, interest, and recent
     */
    public static function standing(array $bill_ids, string $as_of): array
    {
        $standing = [];
        foreach ($bill_ids as $id) {
            $standing[$id] = ['portfolios' => 0, 'news' => 0, 'comments' => 0, 'interest' => 0, 'recent' => 0];
        }
        if (count($bill_ids) === 0) {
            return $standing;
        }
        $ids = self::id_list($bill_ids);
        $recent = date('Y-m-d H:i:s', strtotime($as_of . ' -' . self::RECENT_DAYS . ' days'));

        // Hotness's parts: each one's table, what's counted (in all, and recently), its date
        // column, any other condition, and its weight.
        $parts = [
            'comments' => ['comments', 'COUNT(*)', 'SUM(date_created >= ?)', 'date_created', 'status = "published"', 5],
            'viewers' => ['bills_views', 'COUNT(DISTINCT ip)', 'COUNT(DISTINCT IF(date >= ?, ip, NULL))', 'date', '1', 1 / 3],
            'portfolios' => ['dashboard_bills', 'COUNT(*)', 'SUM(date_created >= ?)', 'date_created', '1', 10],
            'poll_votes' => ['polls', 'COUNT(*)', 'SUM(date_created >= ?)', 'date_created', '1', 2],
            'subscriptions' => ['comments_subscriptions', 'COUNT(*)', 'SUM(date_created >= ?)', 'date_created', '1', 2],
        ];
        foreach ($parts as $part => [$table, $total, $recently, $column, $condition, $weight]) {
            foreach (self::rows('SELECT bill_id, ' . $total . ' AS total, ' . $recently . ' AS recent
                    FROM ' . $table . '
                    WHERE bill_id IN (' . $ids . ') AND ' . $column . ' < ? AND ' . $condition . '
                    GROUP BY bill_id', 'ss', [$recent, $as_of]) as $row) {
                $id = (int) $row['bill_id'];
                if (!isset($standing[$id])) {
                    continue;
                }
                $standing[$id]['interest'] += (int) $row['total'] * $weight;
                $standing[$id]['recent'] += (int) $row['recent'] * $weight;
                if ($part === 'portfolios' || $part === 'comments') {
                    $standing[$id][$part] = (int) $row['total'];
                }
            }
        }
        foreach (self::rows('SELECT bill_id, COUNT(DISTINCT url) AS stories
                FROM bills_news
                WHERE bill_id IN (' . $ids . ') AND date < DATE(?)
                GROUP BY bill_id', 's', [$as_of]) as $row) {
            $standing[(int) $row['bill_id']]['news'] = (int) $row['stories'];
        }
        foreach ($standing as &$parts) {
            $parts['interest'] = round($parts['interest'], 1);
            $parts['recent'] = round($parts['recent'], 1);
        }
        unset($parts);

        return $standing;
    }

    /**
     * Whether a bill always matters, by its catch line.
     */
    public static function always_matters(string $catch_line): bool
    {
        return array_any(self::ALWAYS, fn($pattern) => preg_match($pattern, trim($catch_line)));
    }

    /**
     * The actions that arrived in a run's window, scored: for each bill, its best. Actions that
     * aren't worth a post, those older than MAX_AGE_DAYS when they arrived, and ceremonial
     * resolutions are left out.
     *
     * @param string $since When the last run was (Y-m-d H:i:s): actions that arrived after it
     * @param string $until When this run is: actions that arrived by then
     * @return array Best first: each one's bill (id, number, year, catch_line, chamber, url),
     *               action (status_id, text, type, outcome, committee, chamber, date, arrived,
     *               vote), score, and reasons
     */
    public static function candidates(string $since, string $until): array
    {
        $rows = self::rows('SELECT bills_status.id, bills_status.status, bills_status.date,
                    bills_status.date_created, bills_status.chamber, bills.id AS bill_id, bills.number,
                    bills.chamber AS bill_chamber, bills.catch_line, sessions.year,
                    people.bluesky AS patron_bluesky
                FROM bills_status
                JOIN bills
                    ON bills.id = bills_status.bill_id
                JOIN sessions
                    ON sessions.id = bills.session_id
                LEFT JOIN people
                    ON people.id = bills.chief_patron_id
                WHERE bills_status.date >= DATE(?) - INTERVAL ' . self::MAX_AGE_DAYS . ' DAY
                    AND bills_status.date < ?
                ORDER BY bills_status.date, bills_status.id', 'ss', [$since, $until]);

        $minority = self::minority_seats(substr($until, 0, 10));
        $oldest = date('Y-m-d', strtotime(substr($until, 0, 10) . ' -' . self::MAX_AGE_DAYS . ' days'));

        // LIS often records an action twice, once with its tally and once without, and not always
        // at once. An action is new only when its first copy arrives, and each copy gets the
        // tally, once any copy with it has arrived.
        $first = [];
        $tallies = [];
        foreach ($rows as &$row) {
            $row['arrived'] = self::arrival((string) $row['date'], (string) $row['date_created']);
            $row['what'] = Day::classify((string) $row['status']);
            $key = $row['bill_id'] . '|' . $row['what']['text'];
            $first[$key] = min($first[$key] ?? $row['arrived'], $row['arrived']);
            if ($row['what']['vote'] !== null && $row['arrived'] <= $until) {
                $tallies[$key] = $row['what']['vote'];
            }
        }
        unset($row);

        // Each bill's actions in the window, and what each one did.
        $actions = [];
        foreach ($rows as $row) {
            $arrived = $row['arrived'];
            $key = $row['bill_id'] . '|' . $row['what']['text'];
            if ($first[$key] <= $since || $arrived > $until || substr((string) $row['date'], 0, 10) < $oldest) {
                continue;
            }
            $bill = [
                'id' => (int) $row['bill_id'],
                'number' => $row['number'],
                'year' => (int) $row['year'],
                'catch_line' => (string) $row['catch_line'],
                'chamber' => $row['bill_chamber'],
                'url' => 'https://www.richmondsunlight.com/bill/' . $row['year'] . '/' . $row['number'] . '/',
                'patron_bluesky' => self::handle($row['patron_bluesky'] ?? null),
                'clause' => null,
            ];
            if (DayHighlights::is_ceremonial($bill)) {
                continue;
            }
            $what = $row['what'];
            $what['vote'] ??= $tallies[$key] ?? null;
            $chamber = $row['chamber'];
            if (empty($chamber)) {
                $chamber = preg_match('/\b(House|Senate)\b/', $row['status'], $matches)
                    ? mb_strtolower($matches[1])
                    : $row['bill_chamber'];
            }
            $step = self::step($what, $chamber, (string) $row['bill_chamber']);
            if ($step === null) {
                continue;
            }
            $actions[$bill['id']][] = [
                'bill' => $bill,
                'step' => $step,
                'action' => [
                    'status_id' => (int) $row['id'],
                    'text' => $what['text'],
                    'type' => $what['type'],
                    'outcome' => $what['outcome'],
                    'committee' => $what['committee'],
                    'chamber' => $chamber,
                    'date' => $row['date'],
                    'arrived' => $arrived,
                    'vote' => $what['vote'],
                ],
            ];
        }
        if (count($actions) === 0) {
            return [];
        }

        // What each bill would do, in a few words, if an earlier post about it has said (before
        // standing(), whose queries succeed even where bluesky_posts hasn't the clause columns, as
        // when replaying against a database without them).
        $clauses = BillClause::for_bills(array_keys($actions));
        foreach ($actions as $bill_id => &$list) {
            foreach ($list as &$item) {
                $item['bill']['clause'] = $clauses[$bill_id] ?? null;
            }
            unset($item);
        }
        unset($list);

        $standing = self::standing(array_keys($actions), $since);

        $candidates = [];
        foreach ($actions as $bill_id => $list) {
            $best = null;
            foreach ($list as $item) {
                $parts = $standing[$bill_id];
                // A bill that always matters doesn't for what committees do to it: the budget
                // that isn't the vehicle is left in committee every year.
                $parts['always'] = self::always_matters($item['bill']['catch_line'])
                    && !in_array($item['action']['type'], ['committee', 'subcommittee'], true);
                $floor = in_array($item['action']['type'], ['passed', 'failed', 'conference', 'amendments', 'governor'], true);
                $crosses = $floor && self::crosses($item['action']['vote'], $minority[$item['action']['chamber']] ?? null);
                $scored = self::score($item['step'], $parts, $item['action']['vote'], $crosses);
                $candidate = $item + $scored;
                // Of equals, the later, which is what stood at the end.
                if ($best === null || $candidate['score'] >= $best['score']) {
                    $best = $candidate;
                }
            }
            $candidates[] = $best;
        }
        usort($candidates, fn($a, $b) => $b['score'] <=> $a['score']);

        return $candidates;
    }

    /**
     * The stages of a bill's way to becoming law, as its post's picture shows them (see
     * BillPostImage): its first chamber's committee and floor, its second chamber's, and the
     * governor (whom resolutions don't go to). Each step (a key of STEPS) is a stage and what
     * became of it there.
     */
    private const array STAGE_OF_STEP = [
        'subcommittee_stopped' => [0, 'stopped'],
        'committee_advanced' => [0, 'done'],
        'committee_stopped' => [0, 'stopped'],
        'passed_first' => [1, 'done'],
        'subcommittee_stopped_second' => [2, 'stopped'],
        'committee_advanced_second' => [2, 'done'],
        'committee_stopped_second' => [2, 'stopped'],
        'passed_second' => [3, 'done'],
        'concurred' => [3, 'done'],
        'conference_agreed' => [3, 'done'],
        'governor_amended' => [4, 'amended'],
        'governor_recommendation' => [4, 'amended'],
        'signed' => [4, 'done'],
        'veto_override' => [4, 'done'],
        'vetoed' => [4, 'stopped'],
        'veto_sustained' => [4, 'stopped'],
    ];

    /**
     * What a post's picture shows beyond its text: the patron, how each party voted, the bill's
     * summary, and how far the bill has come. Stored with the post (in its candidate), so that the
     * picture shows the bill as it was when it was posted.
     *
     * @param array $candidate
     * @return array patron (name, shortname, party; or null), parties (by party, "D" or "R", then
     *               vote, "Y" or "N": the number of votes; or null, if it wasn't a roll call),
     *               floor_votes (if it wasn't, each chamber's latest vote on the bill on its floor:
     *               chamber, passed, vote, and parties),
     *               summary (plain text), and stages (each with label and state: done, stopped,
     *               amended, or null, if it hasn't got there; and current, for this action's)
     */
    public static function details(array $candidate): array
    {
        $bill = $candidate['bill'];
        $action = $candidate['action'];

        $patron = self::rows('SELECT terms.name_formatted AS name, people.shortname, terms.party,
                    bills.summary
                FROM bills
                LEFT JOIN people
                    ON people.id = bills.chief_patron_id'
            . Legislator::termJoin('bills.chief_patron_id', 'bills.date_introduced', 'bills.chamber') . '
                WHERE bills.id = ?', 'i', [$bill['id']])[0] ?? null;

        // The bill's actions so far, for its stages, and for this one's roll call, which may be on
        // another copy of it (see candidates()).
        $history = self::rows('SELECT bills_status.status, bills_status.date, bills_status.chamber,
                    votes.id AS vote_id
                FROM bills_status
                LEFT JOIN votes
                    ON votes.lis_id = bills_status.lis_vote_id
                    AND votes.session_id = bills_status.session_id
                WHERE bills_status.bill_id = ? AND bills_status.date <= ?
                ORDER BY bills_status.date, bills_status.id', 'is', [$bill['id'], $action['date']]);

        $first = ucfirst((string) $bill['chamber']);
        $second = $first === 'House' ? 'Senate' : 'House';
        $stages = [
            ['label' => $first . ' committee', 'state' => null],
            ['label' => $first . ' vote', 'state' => null],
            ['label' => $second . ' committee', 'state' => null],
            ['label' => $second . ' vote', 'state' => null],
        ];
        if (!preg_match('/^[hs][jr]/', (string) $bill['number'])) {
            $stages[] = ['label' => 'Governor', 'state' => null];
        }
        $vote_id = null;
        $floor = [];
        foreach ($history as $row) {
            $what = Day::classify((string) $row['status']);
            $chamber = $row['chamber'] ?: (preg_match('/\b(House|Senate)\b/', (string) $row['status'], $m)
                ? mb_strtolower($m[1]) : $bill['chamber']);
            $step = self::step($what, $chamber, (string) $bill['chamber']);
            if ($what['text'] === $action['text'] && substr((string) $row['date'], 0, 10) === substr((string) $action['date'], 0, 10)) {
                $vote_id = $row['vote_id'] !== null ? (int) $row['vote_id'] : $vote_id;
            }
            // Each chamber's latest vote on the bill on its floor, with its roll call.
            if (in_array($step, ['passed_first', 'passed_second', 'failed'], true) && $row['vote_id'] !== null
                && $what['vote'] !== null && empty($what['vote']['voice'])) {
                $floor[$chamber] = ['chamber' => $chamber, 'passed' => $step !== 'failed', 'vote' => $what['vote'],
                    'vote_id' => (int) $row['vote_id']];
            }
            if ($step === 'failed') {
                $stage = [$chamber === $bill['chamber'] ? 1 : 3, 'stopped'];
            } else {
                $stage = self::STAGE_OF_STEP[$step] ?? null;
            }
            if ($stage !== null && isset($stages[$stage[0]])) {
                $stages[$stage[0]]['state'] = $stage[1];
                // A stage reached means those before it were passed, whether or not LIS said so.
                for ($i = 0; $i < $stage[0]; $i++) {
                    $stages[$i]['state'] = 'done';
                }
            }
        }
        $current = $candidate['step'] === 'failed'
            ? ($action['chamber'] === $bill['chamber'] ? 1 : 3)
            : (self::STAGE_OF_STEP[$candidate['step']][0] ?? null);
        foreach ($stages as $i => &$stage) {
            $stage['current'] = $i === $current;
        }
        unset($stage);

        // How each party voted on this action, if it was a roll call; and if it wasn't (as for
        // the governor's), on the bill on each chamber's floor.
        $party_votes = DayHighlights::party_votes(array_values(array_filter(array_merge(
            [$vote_id],
            array_column($floor, 'vote_id')
        ))));
        $parties = $vote_id !== null ? ($party_votes[$vote_id] ?? null) : null;
        $floor_votes = [];
        if (empty($action['vote']) || !empty($action['vote']['voice'])) {
            foreach ([$bill['chamber'], $bill['chamber'] === 'house' ? 'senate' : 'house'] as $chamber) {
                if (isset($floor[$chamber])) {
                    $floor_votes[] = [
                        'chamber' => $chamber,
                        'passed' => $floor[$chamber]['passed'],
                        'vote' => $floor[$chamber]['vote'],
                        'parties' => $party_votes[$floor[$chamber]['vote_id']] ?? null,
                    ];
                }
            }
        }

        return [
            'patron' => $patron !== null && $patron['name'] !== null ? [
                'name' => $patron['name'],
                'shortname' => $patron['shortname'],
                'party' => $patron['party'],
            ] : null,
            'parties' => $parties,
            'floor_votes' => $floor_votes,
            // Without its title, which LIS puts first, in bold, and which the catch line shortens.
            'summary' => BillClause::input(['number' => $bill['number'], 'catch_line' => $bill['catch_line'],
                'summary' => preg_replace('#^\s*<(b|strong)>.*?</\1>#is', '', (string) ($patron['summary'] ?? ''))])['summary'],
            'stages' => $stages,
        ];
    }

    /**
     * The chosen posts, each with its bill's clause (see BillClause), written now if no earlier post
     * has one, and what its picture shows (details()): what a run does after choose() and before
     * text(). A bill whose clause can't be
     * written is described by its catch line. What's to be stored with each post (bluesky_posts'
     * clause, clause_hash, and, if it failed its checks, draft and problems) is its clause, from
     * BillClause::ensure().
     *
     * @param array $chosen From choose()
     * @param callable $complete Asks the model (see BillClause::write())
     * @return array
     */
    public static function describe(array $chosen, callable $complete): array
    {
        $clauses = BillClause::ensure(array_map(fn($c) => $c['bill']['id'], $chosen), $complete);
        foreach ($chosen as &$candidate) {
            $candidate['clause'] = $clauses[$candidate['bill']['id']] ?? null;
            $candidate['bill']['clause'] = $candidate['clause']['clause'] ?? null;
            $candidate['details'] = self::details($candidate);
        }
        unset($candidate);

        return $chosen;
    }

    /**
     * Which of a run's candidates to post: the best, if it clears BAR, and a second, if it clears
     * SECOND_BAR, as long as the day has room (MAX_PER_DAY). A bill is posted at most once
     * a day, and once for each step.
     *
     * @param array $candidates From candidates(), with any carried() from the last run, in any
     *                          order (of a bill's, the best counts)
     * @param array $posted Earlier posts: each one's id, bill_id, step, and date (the day it was
     *                      posted, Y-m-d)
     * @param string $today The run's date
     * @return array The candidates, each with decision ("post" or "skip") and why (for a skip)
     */
    public static function choose(array $candidates, array $posted, string $today): array
    {
        usort($candidates, fn($a, $b) => $b['score'] <=> $a['score']);
        $seen = [];
        $candidates = array_values(array_filter($candidates, function ($candidate) use (&$seen) {
            $new = !isset($seen[$candidate['bill']['id']]);
            $seen[$candidate['bill']['id']] = true;
            return $new;
        }));

        $today_count = count(array_filter($posted, fn($post) => $post['date'] === $today));
        $posting = 0;
        foreach ($candidates as &$candidate) {
            $bill_id = $candidate['bill']['id'];
            $earlier = array_values(array_filter($posted, fn($post) => $post['bill_id'] === $bill_id));
            $candidate['decision'] = 'skip';
            $candidate['why'] = null;

            if ($candidate['score'] < self::BAR) {
                $candidate['why'] = 'below the bar';
            } elseif (count(array_filter($earlier, fn($post) => $post['date'] === $today)) > 0) {
                $candidate['why'] = 'bill already posted today';
            } elseif (count(array_filter($earlier, fn($post) => $post['step'] === $candidate['step'])) > 0) {
                $candidate['why'] = 'step already posted';
            } elseif ($today_count >= self::MAX_PER_DAY) {
                $candidate['why'] = 'the day is full';
            } elseif ($posting >= 2 || ($posting === 1 && $candidate['score'] < self::SECOND_BAR)) {
                $candidate['why'] = 'the run has posted';
            } else {
                $candidate['decision'] = 'post';
                $posting++;
                $today_count++;
            }
        }
        unset($candidate);

        return $candidates;
    }

    /**
     * The candidates that a run passed over only because it had posted as many as a run may, to
     * be considered again by the next run, as long as they're no older than MAX_AGE_DAYS, so that
     * a busy afternoon's third-best action can still be posted that evening, or the next morning.
     * (Not those passed over because the day was full: carried to the next day, they pile up, and
     * crowd out its own news with stale posts.)
     *
     * @param array $chosen From choose()
     * @param string $now When the run was (Y-m-d H:i:s)
     * @return array
     */
    public static function carried(array $chosen, string $now): array
    {
        $oldest = date('Y-m-d', strtotime(substr($now, 0, 10) . ' -' . self::MAX_AGE_DAYS . ' days'));

        return array_values(array_map(
            fn($candidate) => array_diff_key($candidate, ['decision' => 0, 'why' => 0]),
            array_filter($chosen, fn($candidate) => $candidate['why'] === 'the run has posted'
                && substr((string) $candidate['action']['date'], 0, 10) >= $oldest)
        ));
    }

    /**
     * The run that's due at a time, if one is: the RUN_TIMES time that it's no more than 15 minutes
     * after. (rs-machine's task is scheduled at the hours and half hours around them, and does
     * nothing at the others.)
     *
     * @param string $now Y-m-d H:i:s
     * @return string|null The run, Y-m-d H:i:00
     */
    public static function run_time(string $now): ?string
    {
        $at = strtotime($now);
        foreach (self::RUN_TIMES as $time) {
            $run = strtotime(substr($now, 0, 10) . ' ' . $time . ':00');
            if ($at >= $run && $at < $run + 15 * 60) {
                return date('Y-m-d H:i:s', $run);
            }
        }

        return null;
    }

    /**
     * Since when a run looks for actions that have arrived: the last run that stored any candidates
     * (a run that found none stores none, but then nothing had arrived since the one before), or,
     * if there's none in the last MAX_AGE_DAYS (as at the start of a session), the run before this
     * one, as it's scheduled.
     *
     * @param string|null $last_run The latest run in bluesky_posts, Y-m-d H:i:s
     * @param string $run This run, Y-m-d H:i:s
     * @return string Y-m-d H:i:s
     */
    public static function since(?string $last_run, string $run): string
    {
        $oldest = date('Y-m-d H:i:s', strtotime($run . ' -' . self::MAX_AGE_DAYS . ' days'));
        if ($last_run !== null && $last_run >= $oldest && $last_run < $run) {
            return $last_run;
        }
        $earlier = array_values(array_filter(
            array_merge(
                array_map(fn($time) => date('Y-m-d', strtotime($run . ' -1 day')) . ' ' . $time . ':00', self::RUN_TIMES),
                array_map(fn($time) => substr($run, 0, 10) . ' ' . $time . ':00', self::RUN_TIMES)
            ),
            fn($time) => $time < $run
        ));

        return end($earlier);
    }

    /**
     * The link in a post's text, from the bill's number to its page, as Bluesky has it (a facet):
     * where it is in the text, in bytes, and where it goes.
     *
     * @param string $text From text()
     * @param array $candidate
     * @return array[] Each with start, end, and uri
     */
    public static function links(string $text, array $candidate): array
    {
        $number = self::number($candidate['bill']['number']);
        $start = strpos($text, $number);
        if ($start === false) {
            return [];
        }

        return [['start' => $start, 'end' => $start + strlen($number), 'uri' => $candidate['bill']['url']]];
    }

    /**
     * Where a post's picture is (see BillPostImage and bluesky-image.php), for rs-machine to
     * upload with it.
     *
     * @param int $id The post's bluesky_posts.id
     */
    public static function image_url(int $id): string
    {
        return DayPost::BASE_URL . '/bluesky/' . $id . '.png';
    }

    /**
     * The link below a post, to the bill's page, as Bluesky shows it (a card).
     *
     * @param array $candidate
     * @return array uri, title, and description
     */
    public static function card(array $candidate): array
    {
        $bill = $candidate['bill'];
        $clause = trim((string) ($bill['clause'] ?? ''));
        $noun = BillClause::noun($bill['number'], $bill['catch_line']);

        return [
            'uri' => $bill['url'],
            'title' => self::number($bill['number']) . ': ' . $bill['catch_line'],
            'description' => ($clause !== '' ? 'A ' . $noun . ' to ' . $clause . '. ' : '')
                . 'Its text, history, and votes, on Richmond Sunlight.',
        ];
    }

    /**
     * A bill's number as people write it: "SB 2".
     */
    public static function number(string $number): string
    {
        return mb_strtoupper(preg_replace('/^([a-z]+)/i', '$1 ', $number));
    }

    /**
     * What a bill is about, from its catch line, up to its first semicolon: "Paid family & med.
     * leave insurance program." A constitutional amendment's catch line says what it's about after
     * the semicolon: "Constitutional amendment (second reference); fundamental right to
     * reproductive freedom" is "Constitutional amendment: fundamental right to reproductive
     * freedom."
     */
    public static function about(string $catch_line): string
    {
        $catch_line = preg_replace('/(\S)\(/', '$1 (', $catch_line);
        $parts = array_map(trim(...), explode(';', $catch_line));
        $about = $parts[0];
        if (preg_match('/^Constitutional amendment\b/i', $about) && ($parts[1] ?? '') !== '') {
            $about = 'Constitutional amendment: ' . $parts[1];
        }

        return rtrim($about, '. ');
    }

    /**
     * Who took an action: "The House," "The Senate Finance and Appropriations Committee," "A House
     * subcommittee," "The governor."
     *
     * @param array $candidate From candidates()
     * @return string
     */
    public static function who(array $candidate): string
    {
        $action = $candidate['action'];
        $chamber = ucfirst((string) $action['chamber']);
        if (in_array($candidate['step'], ['signed', 'vetoed', 'governor_amended'], true)) {
            return 'The governor';
        }

        return match ($action['type']) {
            // LIS sometimes names a committee "Committee Public Safety."
            'committee' => 'The ' . $chamber . ' '
                . preg_replace(['/^Committee\s+(?:on\s+|for\s+)?/i', '/\s+Committee$/i'], '', (string) $action['committee']) . ' Committee',
            'subcommittee' => 'A ' . $chamber . ' subcommittee',
            default => 'The ' . $chamber,
        };
    }

    /**
     * What was done, in a few words: "The Senate passed SB 2," "The governor proposed changes to
     * HB 1441," for the top of a post's picture.
     */
    public static function headline(array $candidate): string
    {
        return self::who($candidate) . ' ' . self::verb($candidate) . ' ' . self::number($candidate['bill']['number']);
    }

    /**
     * What was done, as a verb phrase that the bill's number follows: "passed," "stopped,"
     * "agreed to a compromise version of."
     */
    private static function verb(array $candidate): string
    {
        $other = $candidate['action']['chamber'] === 'house' ? 'Senate' : 'House';

        return match ($candidate['step']) {
            'passed_first', 'passed_second' => 'passed',
            'failed' => 'defeated',
            'committee_stopped', 'committee_stopped_second',
            'subcommittee_stopped', 'subcommittee_stopped_second' => 'stopped',
            'committee_advanced', 'committee_advanced_second', 'subcommittee_advanced' => 'approved',
            'conference_agreed' => 'agreed to a compromise version of',
            'concurred' => 'agreed to the ' . $other . '’s changes to',
            'signed' => 'signed',
            'vetoed' => 'vetoed',
            'governor_amended' => 'proposed changes to',
            'governor_recommendation' => preg_match('/reject/i', $candidate['action']['text'])
                ? 'rejected the governor’s changes to' : 'agreed to the governor’s changes to',
            'veto_override' => 'overrode the governor’s veto of',
            'veto_sustained' => 'upheld the governor’s veto of',
            default => 'acted on',
        };
    }

    /**
     * When an action was, for a post on a date: nothing, if it was that day; "Yesterday," or "On
     * Friday," if it was before.
     */
    private static function when(string $action_date, string $today): string
    {
        $day = substr($action_date, 0, 10);
        if ($day >= $today) {
            return '';
        }
        if ($day === date('Y-m-d', strtotime($today . ' -1 day'))) {
            return 'Yesterday, ';
        }

        return 'On ' . date('l', strtotime($day)) . ', ';
    }

    /**
     * A Bluesky handle, as people.bluesky has it ("name.bsky.social", without the @), if it looks
     * like one; or null.
     */
    public static function handle(?string $handle): ?string
    {
        $handle = ltrim(trim((string) $handle), '@');
        return preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/i', $handle) ? $handle : null;
    }

    /**
     * A post's text: "The Senate passed SB 2, @name.bsky.social’s bill to create paid family and
     * medical leave, 21–19." The bill's patron is named by their Bluesky handle, if they have one
     * (and so tagged, by mentions()), and what the bill would do is its clause (see BillClause).
     * A bill without a clause is described by its catch line instead, shortened, if need be, to fit:
     * "The Senate passed SB 2 (Paid family & med. leave insurance program), 21–19."
     *
     * @param array $candidate From candidates()
     * @param string $today The day it's posted
     * @return string
     */
    public static function text(array $candidate, string $today): string
    {
        $when = self::when((string) $candidate['action']['date'], $today);
        $who = self::who($candidate);
        if ($when !== '') {
            $who = lcfirst($who);
        }
        $vote = $candidate['action']['vote'];
        $tally = $vote !== null && !$vote['voice'] ? ', ' . $vote['yes'] . '–' . $vote['no'] : '';
        $bill = $candidate['bill'];
        $number = self::number($bill['number']);
        $handle = self::handle($bill['patron_bluesky'] ?? null);
        $start = $when . $who . ' ' . self::verb($candidate) . ' ';

        $clause = trim((string) ($bill['clause'] ?? ''));
        if ($clause !== '') {
            $noun = BillClause::noun($bill['number'], $bill['catch_line']);
            $owner = $handle !== null ? '@' . $handle . '’s ' : (preg_match('/^[aeiou]/i', $noun) ? 'an ' : 'a ');
            $text = $start . $number . ', ' . $owner . $noun . ' to ' . $clause . $tally . '.';
            if (DayBrief::length($text) <= self::BLUESKY_LENGTH) {
                return $text;
            }
        }

        $about = self::about($bill['catch_line']);
        $make = fn(string $about) => $start . ($handle !== null ? '@' . $handle . '’s ' : '')
            . $number . ($about !== '' ? ' (' . $about . ')' : '') . $tally . '.';
        $text = $make($about);
        while (DayBrief::length($text) > self::BLUESKY_LENGTH && $about !== '') {
            $about = preg_replace('/\s*\S+$/u', '', rtrim($about, '…'));
            $text = $make($about !== '' ? $about . '…' : '');
        }

        return $text;
    }

    /**
     * Where a post names its bill's patron by their Bluesky handle, so that the post can tag them
     * (a mention facet, which needs the account's DID: rs-machine looks it up from the handle,
     * with com.atproto.identity.resolveHandle, when it posts).
     *
     * @param string $text From text()
     * @param array $candidate From candidates()
     * @return array[] Each with start and end (in bytes, as Bluesky counts them) and handle
     */
    public static function mentions(string $text, array $candidate): array
    {
        $handle = self::handle($candidate['bill']['patron_bluesky'] ?? null);
        if ($handle === null) {
            return [];
        }
        $start = strpos($text, '@' . $handle);
        if ($start === false) {
            return [];
        }

        return [['start' => $start, 'end' => $start + strlen('@' . $handle), 'handle' => $handle]];
    }
}
