<?php

/**
 * Handles lookup and detail retrieval for members of the General Assembly.
 */
class Legislator
{
    public $id;
    public $shortname;

    /**
     * SQL that joins `terms` to the term a person was serving on a date, for a query that has
     * the person's people.id and the date as columns (or expressions). It's a LEFT JOIN, so a
     * person with no terms at all leaves the term's columns NULL.
     *
     * The term is, in order of preference:
     *  1. In the given chamber, if one is given. A bill's chief patron, and the people voting on
     *     it in a chamber, are members of that chamber, which sorts out somebody who moved from
     *     the House to the Senate around the date.
     *  2. The one they were serving on that date.
     *  3. Failing that, the soonest one to start after it: a member-elect prefiles bills before
     *     their term begins.
     *  4. Failing that, their most recent one before it.
     *
     * The terms table doesn't record everybody's earlier terms (often a senator's years in the
     * House), so 3 and 4 also stand in for those, as the term nearest the date.
     *
     * @param string      $person  The column holding the people.id, e.g. "bills.chief_patron_id."
     * @param string      $date    The column or expression with the date, e.g. "CURDATE()."
     * @param string|null $chamber A column with the chamber ("house" or "senate") they must have
     *                             been serving in, if known, e.g. "bills.chamber."
     * @param string      $alias   The name to give the joined terms table.
     */
    public static function termJoin(string $person, string $date, ?string $chamber = null, string $alias = 'terms'): string
    {
        $t = $alias . '_on_date';
        return '
                LEFT JOIN terms AS ' . $alias . '
                    ON ' . $alias . '.id = (
                        SELECT ' . $t . '.id
                        FROM terms AS ' . $t . '
                        WHERE ' . $t . '.person_id = ' . $person . '
                        ORDER BY'
            . ($chamber === null ? '' : '
                            (' . $t . '.chamber = ' . $chamber . ') DESC,') . '
                            (' . $t . '.date_started <= ' . $date . '
                                AND (' . $t . '.date_ended IS NULL OR ' . $t . '.date_ended >= ' . $date . ')) DESC,
                            (' . $t . '.date_started > ' . $date . ') DESC,
                            ABS(DATEDIFF(' . $t . '.date_started, ' . $date . ')) ASC
                        LIMIT 1)';
    }

    /**
     * How a legislator's website is named on their page: by its host, without "www." A former
     * legislator's website is a copy in the Wayback Machine from before their term ended (see
     * rs-machine's RsMachine\FormerWebsites), so it's named for the original site, and given the
     * year it was archived.
     *
     * @return array{name: string, archived: ?int}
     */
    public static function websiteDisplay(?string $url): array
    {
        $url = trim((string) $url);
        $archived = null;
        if (preg_match('#^https://web\.archive\.org/web/(\d{4})\d{10}/(.+)$#', $url, $archive)) {
            $archived = (int) $archive[1];
            $url = $archive[2];
        }

        return [
            'name' => str_replace('www.', '', (string) parse_url($url, PHP_URL_HOST)),
            'archived' => $archived,
        ];
    }

    /**
     * List legislators constrained by a subset (e.g. current membership).
     *
     * @param string $subset Either `current` for active members or any other value for all.
     *
     * @return array|false Array of legislators keyed by columns, or false when none are found.
     */
    public function get_list($subset)
    {

        $database = new Database();
        $database->connect_mysqli();

        $sql = 'SELECT
                    people.id,
                    terms.lis_id,
                    people.shortname,
                    people.name,
                    terms.name_formatted,
                    terms.chamber
                FROM people
                INNER JOIN terms
                    ON people.id = terms.person_id';
        if ($subset == 'current') {
            $sql .= ' WHERE terms.date_ended IS NULL OR terms.date_ended >= now()';
        }
        $sql .= ' ORDER BY people.name ASC';

        $result = mysqli_query($GLOBALS['db'], $sql);

        if (mysqli_num_rows($result) == 0) {
            return false;
        }

        $legislators = [];
        while ($legislator = mysqli_fetch_assoc($result)) {
            $legislator['url'] = '/legislator/' . $legislator['shortname'];
            $legislators[] = $legislator;
        }

        return $legislators;
    } // end method "get_list"

    /**
     * Translate a legislator shortname into the internal representative ID.
     *
     * @param string $shortname Legislator shortname slug (e.g. john-doe).
     *
     * @return int|false Representative ID on success, or false when it cannot be resolved.
     */
    public function getid($shortname)
    {

        if (!isset($shortname) || empty($shortname)) {
            return false;
        }

        $database = new Database();
        $database->connect_mysqli();

        $sql = 'SELECT id
				FROM people
				WHERE shortname="' . mysqli_real_escape_string($GLOBALS['db'], $shortname) . '"';
        $result = mysqli_query($GLOBALS['db'], $sql);
        if (mysqli_num_rows($result) == 0) {
            return false;
        }
        $legislator = mysqli_fetch_array($result);
        return $legislator['id'];
    } // end method "getid"

    /**
     * Retrieve detailed information about a legislator, with caching support.
     *
     * @param int|string $id Representative identifier.
     *
     * @return array|false Associative legislator data, or false if the ID is invalid or missing.
     */
    public function info($id)
    {

        if (!isset($id)) {
            return false;
        }

        /*
         * Connect to Memcached.
         */
        if (MEMCACHED_SERVER != '') {
            $mc = new Memcached();
            $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);

            /*
            * If this legislator is cached in Memcached, retrieve it from there.
            */
            $result = $mc->get('legislator-' . $id);
            if ($result !== false) {
                return unserialize($result);
            }
        }

        $database = new Database();
        $database->connect_mysqli();

        /*
         * RETRIEVE THE LEGISLATOR'S INFO FROM THE DATABASE
         */
        $sql = 'SELECT
                    people.id,
                    people.name,
                    people.shortname,
				    terms.name_formatted,
                    terms.chamber,
                    districts.number AS district,
                    districts.id AS district_id,
                    districts.description AS district_description,
                    districts.boundaries AS district_boundaries,
                    terms.partisanship,
                    DATE_FORMAT(terms.date_started, "%M %Y") AS date_started,
                    DATE_FORMAT(terms.date_ended, "%M %Y") AS date_ended,
                    DATE_FORMAT(terms.date_started, "%Y") AS year_started,
                    DATE_FORMAT(terms.date_ended, "%Y") AS year_ended,
                    terms.party,
                    people.bio,
                    people.bluesky,
                    terms.rss_url,
                        (DATE_FORMAT(now(), "%Y") - DATE_FORMAT(people.birthday, "%Y") -
                        (DATE_FORMAT(now(), "00-%m-%d") < DATE_FORMAT(people.birthday, "00-%m-%d")))
                        AS age,
                    terms.address_district,
                    terms.address_richmond,
                    terms.phone_district,
                    terms.phone_richmond,
                    people.race,
                    people.sex,
                    terms.email,
                    terms.url AS website,
                    terms.place,
                    terms.lis_id,
                    terms.sbe_id
				FROM people' . self::termJoin('people.id', 'CURDATE()') . '
				LEFT JOIN districts
					ON terms.district_id = districts.id
				WHERE people.id=' . mysqli_real_escape_string($GLOBALS['db'], $id);
        $result = mysqli_query($GLOBALS['db'], $sql);
        if (mysqli_num_rows($result) == 0) {
            return false;
        }
        $legislator = mysqli_fetch_assoc($result);

        # Clean it up.
        $legislator = array_map(fn($v) => $v === null ? null : stripslashes($v), $legislator);

        # Convert some data.
        $legislator['suffix'] = '(' . $legislator['party'] . '-' . $legislator['place'] . ')';
        $legislator['name'] = pivot($legislator['name']);
        $legislator['address_district'] = preg_replace('/^(.*),(.*),(.*)$/D', '\\1<br />\\2, \\3', $legislator['address_district'] ?? '');
        if ($legislator['chamber'] == 'house') {
            $legislator['prefix'] = 'Del.';
        } elseif ($legislator['chamber'] == 'senate') {
            $legislator['prefix'] = 'Sen.';
        }

        # Set the pronoun to use for this legislator.
        if ($legislator['sex'] == 'male') {
            $legislator['pronoun'] = 'he';
            $legislator['possessive'] = 'his';
        } elseif ($legislator['sex'] == 'female') {
            $legislator['pronoun'] = 'she';
            $legislator['possessive'] = 'her';
        } else {
            $legislator['pronoun'] = 'they';
            $legislator['possessive'] = 'their';
        }

        # Set the full name of the legislator's party.
        if ($legislator['party'] == 'R') {
            $legislator['party_name'] = 'Republican';
        } elseif ($legislator['party'] == 'D') {
            $legislator['party_name'] = 'Democratic';
        } else {
            $legislator['party_name'] = 'Independent';
        }

        # Prepend the right prefix to the LIS ID
        if ($legislator['chamber'] == 'senate') {
            $legislator['lis_id'] = 'S' . $legislator['lis_id'];
        } elseif ($legislator['chamber'] == 'house') {
            $legislator['lis_id'] = 'H' . $legislator['lis_id'];
        }

        # Create a visually friendly version of the legislator's website URL.
        [
            'name' => $legislator['website_name'],
            'archived' => $legislator['website_archived'],
        ] = self::websiteDisplay($legislator['website'] ?? null);

        # Then get the legislator's committee membership: committees, not subcommittees, which
        # committee_members also holds.
        $sql = 'SELECT
                    committees.shortname,
                    committees.name,
                    committee_members.position
				FROM committees
				LEFT JOIN committee_members
					ON committees.id = committee_members.committee_id
				WHERE
                    committees.parent_id IS NULL AND
                    committees.date_ended IS NULL AND
                    committee_members.representative_id = ' . $legislator['id'] . ' AND
                    (committee_members.date_ended IS NULL
                    OR
                    committee_members.date_ended > now())';
        $result = mysqli_query($GLOBALS['db'], $sql);
        if (mysqli_num_rows($result) > 0) {
            while ($committee = mysqli_fetch_assoc($result)) {
                # Clean it up.
                $committee = array_map(fn($v) => $v === null ? null : stripslashes($v), $committee);

                if (empty($committee['position'])) {
                    $committee['position'] = 'member';
                }

                # Append the committee membership data to the legislator array.
                $legislator['committees'][] = $committee;
            }
        }

        /*
         * Cache this legislator in Memcached.
         */
        if (MEMCACHED_SERVER != '') {
            $mc->set('legislator-' . $id, serialize($legislator), (60 * 60 * 24));
        }

        return $legislator;
    } // end method "info"

    /**
     * How long to cache a legislator's statistics, in seconds. A current legislator's change as
     * bills are introduced, tagged, and copatroned. A former legislator's hardly ever do.
     */
    public const STATISTICS_CACHE_CURRENT = 60 * 60;
    public const STATISTICS_CACHE_FORMER = 60 * 60 * 24 * 7;

    /**
     * Retrieve the statistics shown on a legislator's page, with caching support: how many of
     * their bills passed, the parties of the legislators they copatron bills with, and the
     * topics of their bills.
     *
     * @param int  $id           The legislator's people.id.
     * @param int  $batting_year The year for which to count how many bills passed.
     * @param bool $current      Whether they're serving now, which determines how long to cache.
     *
     * @return array{batting: array{passed: int, total: int}, copatroned: array<string, int>,
     *     copatrons: array<string, int>, pool: array<string, int>, tags: array<string, int>}
     *     The copatron counts are keyed by party. "copatroned" is the parties of the patrons of
     *     the bills they copatroned, "copatrons" the parties of the copatrons of their bills, and
     *     "pool" the parties of everybody who copatroned the bills they copatroned. Tags are
     *     keyed by tag, with the number of their bills with that tag, most first.
     */
    public static function statistics(int $id, int $batting_year, bool $current): array
    {
        $key = 'legislator-statistics-' . $id . '-' . $batting_year;

        if (MEMCACHED_SERVER != '') {
            $mc = new Memcached();
            $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);

            $statistics = $mc->get($key);
            if ($mc->getResultCode() == Memcached::RES_SUCCESS && is_array($statistics)) {
                return $statistics;
            }
        }

        $database = new Database();
        $database->connect_mysqli();

        $statistics = [];

        # How many of their bills (not resolutions) passed.
        $sql = 'SELECT
                    COUNT(*) AS passed,
                    (
                        SELECT COUNT(*)
                        FROM bills
                        LEFT JOIN sessions
                            ON bills.session_id = sessions.id
                        WHERE sessions.year = ' . $batting_year . '
                        AND chief_patron_id = ' . $id . '
                        AND (bills.number LIKE "hb%" OR bills.number LIKE "sb%")
                    ) AS total
                FROM bills
                LEFT JOIN sessions
                    ON bills.session_id = sessions.id
                WHERE sessions.year = ' . $batting_year . '
                AND chief_patron_id = ' . $id . '
                AND (bills.outcome = "passed")
                AND (bills.number LIKE "hb%" OR bills.number LIKE "sb%")';
        $batting = mysqli_fetch_assoc(mysqli_query($GLOBALS['db'], $sql));
        $statistics['batting'] = [
            'passed' => (int) ($batting['passed'] ?? 0),
            'total' => (int) ($batting['total'] ?? 0),
        ];

        # The parties of the patrons of the bills that they copatroned.
        $statistics['copatroned'] = self::party_counts(self::count_by_party(
            'bills.chief_patron_id',
            'FROM bills_copatrons
                LEFT JOIN bills
                    ON bills_copatrons.bill_id = bills.id
                WHERE bills_copatrons.legislator_id = ' . $id,
            true
        ));

        # The parties of the copatrons of their bills.
        $statistics['copatrons'] = self::party_counts(self::count_by_party(
            'bills_copatrons.legislator_id',
            'FROM bills_copatrons
                LEFT JOIN bills
                    ON bills_copatrons.bill_id = bills.id
                WHERE bills.chief_patron_id = ' . $id
        ));

        # The parties of everybody who copatroned the bills that they copatroned.
        $statistics['pool'] = self::party_counts(self::count_by_party(
            'bills_copatrons.legislator_id',
            'FROM bills_copatrons
                LEFT JOIN bills
                    ON bills_copatrons.bill_id = bills.id
                WHERE bills_copatrons.bill_id IN
                    (SELECT bill_id FROM bills_copatrons WHERE legislator_id = ' . $id . ')'
        ));

        # The topics of their bills.
        $sql = 'SELECT COUNT(*) AS count, tags.tag
                FROM tags
                LEFT JOIN bills
                    ON tags.bill_id = bills.id
                WHERE bills.chief_patron_id = ' . $id . '
                GROUP BY tags.tag
                ORDER BY count DESC';
        $result = mysqli_query($GLOBALS['db'], $sql);
        $statistics['tags'] = [];
        while ($tag = mysqli_fetch_assoc($result)) {
            $statistics['tags'][stripslashes((string) $tag['tag'])] = (int) $tag['count'];
        }

        if (isset($mc)) {
            $mc->set($key, $statistics, $current ? self::STATISTICS_CACHE_CURRENT : self::STATISTICS_CACHE_FORMER);
        }

        return $statistics;
    } // end method "statistics"

    /**
     * A query that counts rows about bills by the party of a legislator on each (a bill's patron,
     * or a copatron), with the columns "party" and "number."
     *
     * Rather than finding a term for each row, which takes a long time for thousands of rows, it
     * counts the rows by legislator and session first, and then finds each legislator's term as of
     * the start of each session. (A legislator doesn't change chambers during a session, and
     * members-elect, who prefile bills, have taken office by then.)
     *
     * @param string $person  The column with the legislator's people.id.
     * @param string $from    The query's FROM and WHERE clauses, which must include bills.
     * @param bool   $patron  Whether the legislator is the bills' chief patron, and so a member of
     *                        the bills' chamber.
     */
    private static function count_by_party(string $person, string $from, bool $patron = false): string
    {
        return 'SELECT terms.party, SUM(counted.number) AS number
                FROM (
                    SELECT ' . $person . ' AS person_id, bills.session_id,
                        ' . ($patron ? 'bills.chamber' : 'NULL') . ' AS chamber, COUNT(*) AS number
                    ' . $from . '
                    GROUP BY person_id, bills.session_id, chamber
                ) AS counted
                LEFT JOIN sessions
                    ON sessions.id = counted.session_id'
            . self::termJoin('counted.person_id', 'sessions.date_started', $patron ? 'counted.chamber' : null) . '
                GROUP BY terms.party';
    }

    /**
     * Run a query that counts something by party.
     *
     * @param string $sql A query returning the columns "party" and "number."
     *
     * @return array<string, int> The counts, keyed by party.
     */
    private static function party_counts(string $sql): array
    {
        $counts = [];
        $result = mysqli_query($GLOBALS['db'], $sql);
        while ($row = mysqli_fetch_assoc($result)) {
            $counts[(string) $row['party']] = (int) $row['number'];
        }

        return $counts;
    }
}
