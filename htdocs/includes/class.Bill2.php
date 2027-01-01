<?php

/**
 * Provides lookup, enrichment, and related-data utilities for General Assembly bills.
 *
 * The class is named "Bill2" because naming it "Bill" conflicts with other legacy code paths that
 * power legislator pages.
 */
class Bill2
{
    public $id;
    public $bill_id;
    public $javascript;
    public $term_pcres;
    public $text;
    public $changes;

    protected $text_hash;
    protected $related_bills;

    /**
     * @var PDO Database connection.
     */
    protected $db;

    /**
     * @var Memcached|null Cache connection.
     */
    protected $cache;

    /**
     * Constructor with optional dependency injection.
     *
     * For backward compatibility, if no arguments are provided, connections
     * are established lazily when needed.
     *
     * @param PDO|null       $db    Database connection.
     * @param Memcached|null $cache Cache connection.
     */
    public function __construct(?PDO $db = null, ?Memcached $cache = null)
    {
        $this->db = $db;
        $this->cache = $cache;
    }

    /**
     * Get the database connection, establishing one if needed.
     *
     * @return PDO
     */
    protected function getDb(): PDO
    {
        if ($this->db === null) {
            $database = new Database();
            $this->db = $database->connect();
        }
        return $this->db;
    }

    /**
     * Get the cache connection, establishing one if needed.
     *
     * @return Memcached|null Returns null if caching is disabled.
     */
    protected function getCache(): ?Memcached
    {
        if ($this->cache === null && MEMCACHED_SERVER != '') {
            $this->cache = new Memcached();
            $this->cache->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
        }
        return $this->cache;
    }

    /**
     * Resolve a bill's internal identifier for a given session year and bill number.
     *
     * @param int|string $year   Four-digit session year (e.g. 2024).
     * @param string     $number Bill number (e.g. HB1 or SB250).
     *
     * @return int|false Bill ID when found, or false if the inputs are invalid or no match exists.
     */
    public function getid($year, $number)
    {

        # Make sure we've got the information that we need.
        if (empty($number) || !is_string($number)) {
            return false;
        }
        if (empty($year)) {
            return false;
        }

        # Normalize inputs.
        $year = (int) $year;
        $number = trim($number);

        # Check that the data is clean.
        if ($year < 1900 || $year > 2100) {
            return false;
        }
        if (mb_strlen($number) > 7 || !preg_match('/^[a-zA-Z]{2}\d+$/i', $number)) {
            return false;
        }
        $number = mb_strtolower($number);

        /*
         * If this bill is from the present year, try to retrieve the bill ID from Memcached. The
         * key includes the year, because bill numbers repeat every session. (rs-machine's
         * cron/cache.php stores these too.)
         */
        if ($year == SESSION_YEAR) {
            $cache = $this->getCache();
            if ($cache !== null) {
                $result = $cache->get('bill-' . $year . '-' . $number);
                if ($cache->getResultCode() == Memcached::RES_SUCCESS) {
                    return $result;
                }
            }
        }

        /*
         * Query the DB.
         */
        $sql = 'SELECT bills.id
                FROM bills
                LEFT JOIN sessions ON bills.session_id = sessions.id
                WHERE bills.number = :number AND sessions.year = :year
                ORDER BY sessions.date_started DESC
                LIMIT 1';
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute(['number' => $number, 'year' => $year]);
        $bill = $stmt->fetch();

        if ($bill === false) {
            return false;
        }

        return $bill['id'];
    }

    /**
     * Retrieve a fully populated bill record for the current instance.
     *
     * @return array|false Associative array of bill data, or false when the bill is unavailable.
     */
    public function info()
    {
        if (!isset($this->id)) {
            return false;
        }

        $id = (int) $this->id;
        if ($id <= 0) {
            return false;
        }

        // Check cache first
        $cache = $this->getCache();
        if ($cache !== null) {
            $cached = $cache->get('bill-' . $id);
            if ($cache->getResultCode() == Memcached::RES_SUCCESS) {
                return unserialize($cached);
            }
        }

        // Fetch core bill data
        $bill = $this->fetchBasicInfo($id);
        if ($bill === false) {
            return false;
        }

        // Enrich with computed fields
        $this->enrichBillData($bill);

        // Fetch related data
        $this->fetchCopatrons($bill);
        $this->fetchTags($bill);
        $this->fetchStatusHistory($bill);
        $this->fetchTextVersions($bill);
        $this->fetchPlaces($bill);
        $this->fetchDuplicates($bill);

        // Fetch related bills
        $this->related($bill);
        $bill['related'] = $this->related_bills;

        // Fetch bills like it from past years
        $bill['similar'] = $this->similar($id);

        // Cache the result
        $this->cacheResult($id, $bill, $cache);

        return $bill;
    }

    /**
     * Everything that a bill's page needs to know about it: its info(), the narrative of its status,
     * news articles about it, and clips of video of it. The API's record of a bill (rs-api's
     * 1.1/bill.php) has all of this, and the bill's changes to the law.
     *
     * @param int|string $year   Four-digit session year (e.g. 2024).
     * @param string     $number Bill number (e.g. HB1 or SB250).
     *
     * @return array|null The bill, or null if there's no such bill.
     */
    public static function record($year, $number): ?array
    {
        $bill2 = new self();
        $bill2->id = $bill2->getid($year, $number);
        if ($bill2->id === false) {
            return null;
        }

        $bill = $bill2->info();
        if ($bill === false) {
            return null;
        }
        $bill['year'] = (string) $bill['year'];

        $narrative = $bill2->statusNarrative();
        if ($narrative !== false) {
            $bill['narrative'] = nl2p(htmlspecialchars($narrative, ENT_QUOTES, 'UTF-8'));
        }

        $news = $bill2->news();
        if ($news !== false) {
            $bill['news'] = $news;
        }

        $video = new Video();
        $video->bill_id = $bill['id'];
        $bill['video'] = $video->by_bill();

        return $bill;
    }

    /**
     * Retrieve the current status narrative text for a bill.
     *
     * @param int|string|null $bill_id Bill ID to query; defaults to the instance ID.
     *
     * @return string|false Narrative text when present, or false when missing/invalid.
     */
    public function statusNarrative($bill_id = null)
    {
        $id = $bill_id ?? $this->id ?? null;
        if ($id === null) {
            return false;
        }
        $id = (int) $id;
        if ($id <= 0) {
            return false;
        }

        $sql = 'SELECT text
                FROM bills_status_narratives
                WHERE bill_id = :bill_id AND current = "y"
                ORDER BY date_modified DESC
                LIMIT 1';
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute(['bill_id' => $id]);
        $row = $stmt->fetch();

        if ($row === false || $row['text'] === null) {
            return false;
        }

        return $row['text'];
    }

    /**
     * Fetch the core bill record from the database.
     *
     * @param int $id Bill ID.
     *
     * @return array|false Bill data array or false if not found.
     */
    private function fetchBasicInfo(int $id)
    {
        $sql = 'SELECT
                    bills.id,
                    bills.number,
                    bills.session_id,
                    bills.chamber,
                    bills.catch_line,
                    bills.chief_patron_id,
                    bills.summary,
                    bills.summary_hash,
                    bills.full_text,
                    bills.notes,
                    bills.status,
                    bills.date_introduced,
                    bills.outcome,
                    bills2.number AS incorporated_into,
                    bills.copatrons AS copatron_count,
                    people.name AS patron,
                    districts.number AS patron_district,
                    sessions.year,
                    sessions.lis_id AS session_lis_id,
                    terms.party AS patron_party,
                    terms.chamber AS patron_chamber,
                    people.shortname AS patron_shortname,
                    terms.place AS patron_place,
                    DATE_FORMAT(terms.date_started, "%Y") AS patron_started,
                    terms.name_formatted as patron_name_formatted,
                    terms.address_district AS patron_address,
                    committees.name AS committee,
                    committees.shortname AS committee_shortname,
                    committees.chamber AS committee_chamber,
                    (
                        SELECT translation
                        FROM bills_status
                        WHERE bill_id=bills.id AND translation IS NOT NULL
                        ORDER BY date DESC, id DESC
                        LIMIT 1
                    ) AS status_detail,
                    (
                        SELECT DATE_FORMAT(date, "%m/%d/%Y")
                        FROM bills_status
                        WHERE bill_id=bills.id AND translation IS NOT NULL
                        ORDER BY date DESC, id DESC
                        LIMIT 1
                    ) AS status_detail_date,
                    (
                        SELECT number
                        FROM bills_full_text
                        WHERE bill_id = bills.id
                        ORDER BY date_introduced DESC
                        LIMIT 1
                    ) AS version
                FROM bills
                LEFT JOIN sessions
                    ON sessions.id=bills.session_id
                LEFT JOIN people
                    ON people.id=bills.chief_patron_id'
                . Legislator::termJoin('bills.chief_patron_id', 'bills.date_introduced', 'bills.chamber') . '
                LEFT JOIN districts
                    ON terms.district_id=districts.id
                LEFT JOIN committees
                    ON bills.last_committee_id=committees.id
                LEFT JOIN bills AS bills2
                    ON bills.incorporated_into=bills2.id
                WHERE bills.id = :id';
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute(['id' => $id]);
        return $stmt->fetch();
    }

    /**
     * Add computed fields to the bill data.
     *
     * @param array &$bill Bill data array (modified in place).
     */
    private function enrichBillData(array &$bill): void
    {
        $bill['word_count'] = str_word_count($bill['full_text'] ?? '');
        $bill['patron_suffix'] = '(' . $bill['patron_party'] . '-' . $bill['patron_place'] . ')';

        if ($bill['patron_chamber'] == 'house') {
            $bill['patron_prefix'] = 'Del.';
        } elseif ($bill['patron_chamber'] == 'senate') {
            $bill['patron_prefix'] = 'Sen.';
        }

        $bill['url'] = 'https://www.richmondsunlight.com/bill/' . $bill['year'] . '/'
            . mb_strtolower($bill['number']) . '/';

        // Flag as bill or resolution
        $prefix = preg_replace('/[0-9]/', '', $bill['number']);
        $bill['type'] = in_array($prefix, ['sr', 'hr', 'hj', 'sj']) ? 'resolution' : 'bill';
    }

    /**
     * Fetch copatrons for a bill.
     *
     * @param array &$bill Bill data array (modified in place).
     */
    private function fetchCopatrons(array &$bill): void
    {
        if ($bill['copatron_count'] <= 0) {
            return;
        }

        $sql = 'SELECT
                    people.shortname,
                    terms.name_formatted,
                    terms.partisanship
                FROM bills_copatrons
                LEFT JOIN bills
                    ON bills_copatrons.bill_id=bills.id
                LEFT JOIN people
                    ON bills_copatrons.legislator_id=people.id'
                . Legislator::termJoin('bills_copatrons.legislator_id', 'bills.date_introduced') . '
                WHERE bills_copatrons.bill_id = :bill_id
                ORDER BY
                    terms.chamber ASC,
                    people.name COLLATE utf16_unicode_ci ASC';
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute(['bill_id' => $bill['id']]);

        while ($copatron = $stmt->fetch()) {
            $bill['copatron'][] = $copatron;
        }
    }

    /**
     * Fetch tags for a bill.
     *
     * @param array &$bill Bill data array (modified in place).
     */
    private function fetchTags(array &$bill): void
    {
        $sql = 'SELECT id, tag FROM tags WHERE bill_id = :bill_id';
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute(['bill_id' => $bill['id']]);
        $tags = $stmt->fetchAll();

        if (count($tags) > 0) {
            foreach ($tags as $tag) {
                $bill['tags'][$tag['id']] = $tag['tag'];
            }
        }
    }

    /**
     * Fetch status history for a bill.
     *
     * @param array &$bill Bill data array (modified in place).
     */
    private function fetchStatusHistory(array &$bill): void
    {
        $sql = 'SELECT
                    bills_status.status,
                    bills_status.translation,
                    DATE_FORMAT(bills_status.date, "%m/%d/%Y") AS date,
                    DATE_FORMAT(bills_status.date, "%Y-%m-%d") AS date_raw,
                    bills_status.lis_vote_id,
                    votes.total AS vote_count
                FROM bills_status
                LEFT JOIN votes
                    ON bills_status.lis_vote_id = votes.lis_id
                    AND bills_status.session_id=votes.session_id
                WHERE bills_status.bill_id = :bill_id
                ORDER BY
                    date_raw DESC,
                    bills_status.id DESC';
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute(['bill_id' => $bill['id']]);
        $status_history = $stmt->fetchAll();

        if (count($status_history) > 0) {
            $bill['status_history'] = $status_history;
        }
    }

    /**
     * Fetch text versions (PDFs) for a bill.
     *
     * @param array &$bill Bill data array (modified in place).
     */
    private function fetchTextVersions(array &$bill): void
    {
        $sql = 'SELECT
                    date_introduced AS date,
                    number,
                    pdf_url
                FROM bills_full_text
                WHERE bill_id = :bill_id
                ORDER BY date_introduced ASC';
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute(['bill_id' => $bill['id']]);
        $text_versions = $stmt->fetchAll();

        if (count($text_versions) > 0) {
            $bill['text'] = [];
            foreach ($text_versions as $version) {
                if (empty($version['pdf_url'])) {
                    unset($version['pdf_url']);
                }
                $bill['text'][] = $version;
            }
        }
    }

    /**
     * Fetch place names mentioned in a bill.
     *
     * @param array &$bill Bill data array (modified in place).
     */
    private function fetchPlaces(array &$bill): void
    {
        $sql = 'SELECT
                    placename AS name,
                    latitude,
                    longitude
                FROM bills_places
                WHERE bill_id = :bill_id';
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute(['bill_id' => $bill['id']]);
        $places = $stmt->fetchAll();

        if (count($places) > 0) {
            $bill['places'] = $places;
        }
    }

    /**
     * Fetch duplicate bills (bills with the same summary). One with the same number isn't a
     * duplicate: it's this bill, carried over from one session to the next. Likewise, a duplicate
     * that was carried over is listed once, as it is in this bill's session.
     *
     * @param array &$bill Bill data array (modified in place).
     */
    private function fetchDuplicates(array &$bill): void
    {
        $sql = 'SELECT
                    bills.number,
                    bills.chamber,
                    bills.catch_line,
                    bills.status,
                    people.name AS patron,
                    sessions.year,
                    bills.date_introduced
                FROM bills
                LEFT JOIN people
                    ON bills.chief_patron_id = people.id
                LEFT JOIN sessions
                    ON bills.session_id = sessions.id
                WHERE
                    bills.summary_hash = :summary_hash AND
                    bills.number != :number AND
                    (
                        bills.session_id = :session_id OR
                        NOT EXISTS (
                            SELECT 1
                            FROM bills AS same_bill
                            WHERE same_bill.session_id = :same_session_id
                                AND same_bill.summary_hash = bills.summary_hash
                                AND same_bill.number = bills.number
                        )
                    )
                ORDER BY
                    bills.date_introduced ASC,
                    bills.chamber DESC';
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute([
            'summary_hash' => $bill['summary_hash'],
            'number' => $bill['number'],
            'session_id' => $bill['session_id'],
            'same_session_id' => $bill['session_id']
        ]);
        $duplicates = $stmt->fetchAll();

        if (count($duplicates) > 0) {
            $bill['duplicates'] = $duplicates;
        }
    }

    /**
     * Cache the bill result in Memcached.
     *
     * @param int            $id    Bill ID.
     * @param array          $bill  Bill data array.
     * @param Memcached|null $cache Cache connection.
     */
    private function cacheResult(int $id, array $bill, ?Memcached $cache): void
    {
        if ($cache === null) {
            return;
        }

        // Cache this bill for an hour. rs-machine clears most bills that it changes, but not all, and a
        // record includes details of other bills, legislators, and committees, which change separately.
        $cache->set('bill-' . $id, serialize($bill), (60 * 60));

        // Cache the bill's ID by its year and number indefinitely, if it's from this year
        if ($bill['year'] == SESSION_YEAR) {
            $cache->set('bill-' . $bill['year'] . '-' . $bill['number'], $bill['id']);
        }
    }

    /**
     * Get the dictionary terms for a section of the Code from the Virginia Decoded API. This is on
     * the path of every bill page view, so it gives up quickly rather than hold the page up.
     *
     * @return string|false The raw JSON, or false on any failure.
     */
    protected function fetchTerms(string $url)
    {
        $curl = curl_init($url);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, self::TERMS_CONNECT_TIMEOUT);
        curl_setopt($curl, CURLOPT_TIMEOUT, self::TERMS_TIMEOUT);
        curl_setopt($curl, CURLOPT_USERAGENT, 'rs-bot');
        $response = curl_exec($curl);
        curl_close($curl);

        return empty($response) ? false : $response;
    }

    /**
     * Build PCRE patterns for defined terms referenced within the bill text.
     *
     * @return bool True when term patterns are available, false if they cannot be determined.
     */
    public function get_terms()
    {

        /*
         * We must have a bill ID.
         */
        if (!isset($this->id)) {
            return false;
        }

        $bill_id = (int) $this->id;
        if ($bill_id <= 0) {
            return false;
        }

        /*
         * Get an array of all sections of the Code of Virginia mentioned in this bill.
         */
        // Only sections in the current Code have definitions on vacode.org.
        $code_sections = array_values(array_filter(
            bill_sections($bill_id) ?: [],
            static fn(array $section): bool => $section['in_code']
        ));

        if (count($code_sections) > 0) {
            /*
             * We need to include the section number in Javascript, since our API request (on
             * hover over each term) relies on it.
             */
            $this->javascript = '<script>var section_number = "' . $code_sections[0]['section_number'] . '";</script>';

            /*
             * Check Memcached, which keeps a bill's patterns indefinitely. (The key's version is
             * that of the patterns.)
             */
            $cache = $this->getCache();
            if ($cache !== null) {
                $this->term_pcres = $cache->get('definitions-2-' . $bill_id);
                if ($cache->getResultCode() == Memcached::RES_SUCCESS) {
                    return true;
                }
            }

            /*
             * The terms aren't cached in Memcached, so get them from the Virginia Decoded API.
             */
            $url = 'https://vacode.org/api/dictionary/?key=' . VA_DECODED_KEY . '&section=';

            /*
             * Just use the first cited section of the code. It ain't fancy, but it kind of
             * works.
             */
            $url .= $code_sections[0]['section_number'];
            $response = $this->fetchTerms(urldecode($url));
            $decoded = $response === false ? null : json_decode($response, true);
            if (is_array($decoded)) {
                // The API adds its version to the end of the list.
                unset($decoded['api_version']);
            }

            // The terms: a list of words and phrases. (Anything else in a reply isn't a term.)
            $terms = array_values(array_filter(
                is_array($decoded) && array_is_list($decoded) ? $decoded : [],
                fn($term) => is_string($term) && trim($term) !== ''
            ));
            if (count($terms) == 0) {
                return false;
            }

            /*
             * Arrange our terms from longest to shortest. This is to ensure that the most specific
             * terms are defined (e.g. "person of interest") rather than the broadest terms (e.g.
             * "person").
             */
            usort($terms, sort_by_length(...));

            /*
             * One pattern of all the terms, for preg_replace_callback() and replace_terms(), which
             * insert the definitions. It's one, so that the text is marked in one pass: at each
             * place, the longest term there ("person of interest", not the "person" in it) is
             * marked, and nothing that's marked is marked again within. (A pattern for each term
             * would mark "person" inside "person of interest".)
             *
             * It matches a term (or its plural), not as part of a longer word (nor between letters,
             * for a term that begins or ends with punctuation, like "Fund (the Fund)"), and not
             * within a tag. A term with capitals is matched only with them ("Board"); one without,
             * in any case. Its characters are only its own: a term with a "/" or a "(" would
             * otherwise make the pattern, and with it the marking of the bill's whole summary,
             * fail.
             */
            $alternatives = [];
            foreach ($terms as $term) {
                $quoted = preg_quote($term, '/');
                $alternatives[] = preg_match('/[A-Z]/', $term) === 1 ? $quoted : '(?i:' . $quoted . ')';
            }
            $term_pcres = ['/(?<!\w)(?:' . implode('|', $alternatives) . ')(s?)(?!\w)(?![^<]*>)/u'];

            /*
             * Make the PCREs available externally.
             */
            $this->term_pcres = $term_pcres;

            /*
             * Save this list of definitions.
             */
            if ($cache !== null) {
                $cache->set('definitions-2-' . $bill_id, $this->term_pcres);
            }

            return true;
        }

        return false;
    } // end method get_Terms


    /**
     * Generate a structured list of textual changes for the bill text.
     *
     * @todo Handle bills that amend multiple sections.
     *
     * @return array|false Array describing each change, or false when no changes are detected.
     */
    public function list_changes()
    {

        /*
         * We must have bill text.
         */
        if (!isset($this->text) || !is_string($this->text) || empty($this->text)) {
            return false;
        }

        /*
         * Eliminate all HTML other than insertions and deletions.
         */
        $this->text = strip_tags($this->text, '<s><ins>');

        /*
         * Calculate a hash to use for caching.
         */
        $this->text_hash = md5($this->text);

        /*
         * See if we have this cached. (The key's version is that of this method's results.)
         */
        $cache = $this->getCache();
        $cache_key = 'bill-changes-2-' . $this->text_hash;
        if ($cache !== null) {
            $this->changes = $cache->get($cache_key);
            if ($cache->getResultCode() == Memcached::RES_SUCCESS) {
                return $this->changes;
            }
        }
        unset($this->changes);

        /*
         * Only a bill that amends existing law has changes to it: its title (which bills' text has
         * begun with until 2025) is "A BILL to amend and reenact…", and its enacting clause (with
         * which bills' text begins since) says that sections are "amended and reenacted."
         */
        if (
            !str_contains(mb_substr($this->text, 0, 500), 'A BILL to amend and reenact')
            && mb_stripos($this->text, 'amended and reenacted') === false
        ) {
            return false;
        }

        /*
         * The law begins after the enacting clause's "as follows:", with the first section it
         * amends ("§ 40.1-28.10. Minimum wages."). (Bills' text until 2025 had a space or a line
         * between the two; since, the paragraphs have nothing between them, the "§" is often
         * followed by a non-breaking space, and a section the bill adds begins with <ins>.)
         */
        if (preg_match('/:\s*(?:<ins>)?§(?:\s|&nbsp;)/u', $this->text, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }
        $this->text = substr($this->text, $match[0][1] + strpos($match[0][0], '§'));

        /*
         * Hack off the section's heading, the rest of its line.
         */
        $start = mb_strpos($this->text, "\n");
        if ($start !== false) {
            $this->text = mb_substr($this->text, ($start + 1));
        }

        /*
         * Rewrap the lines.
         */
        $this->text = str_replace("\n", ' ', $this->text);
        $this->text = str_replace('</p><p>', "</p>\n\n<p>", $this->text);

        /*
         * Each insertion and deletion, and where it is in the law as it stands (the text without
         * the insertions), whose 50 characters on either side are its context. (The context is
         * that law's, without markup, so that a change beside it isn't in it.)
         */
        $parts = preg_split('/(<ins>.*?<\/ins>|<s>.*?<\/s>)/su', $this->text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $law = '';
        $found = [];
        foreach ($parts === false ? [] : $parts as $part) {
            if (preg_match('/^<(ins|s)>(.*)<\/\1>$/su', $part, $change) === 1) {
                $found[] = [
                    'type' => $change[1] === 'ins' ? 'insert' : 'delete',
                    'text' => mb_convert_encoding($change[2], 'UTF-8', 'UTF-8'),
                    'position' => mb_strlen($law),
                ];
                if ($change[1] === 's') {
                    $law .= $change[2];
                }
            } else {
                $law .= $part;
            }
        }
        $law = mb_convert_encoding($law, 'UTF-8', 'UTF-8');

        $this->changes = [];
        foreach ($found as $change) {
            $start = $change['position'];
            $end = $start + ($change['type'] === 'delete' ? mb_strlen($change['text']) : 0);
            $preceded_by = mb_substr($law, max(0, $start - 50), min(50, $start));
            $followed_by = mb_substr($law, $end, 50);
            $tag = $change['type'] === 'insert' ? 'ins' : 's';

            $this->changes[] = [
                'type' => $change['type'],
                'text' => $change['text'],
                'preceded_by' => $preceded_by,
                'followed_by' => $followed_by,
                // The passage as it is, and as the bill would make it.
                'original' => $preceded_by . ($change['type'] === 'delete' ? $change['text'] : '') . $followed_by,
                'new' => $preceded_by . ($change['type'] === 'insert' ? $change['text'] : '') . $followed_by,
                'diff' => $preceded_by . '<' . $tag . '>' . $change['text'] . '</' . $tag . '>' . $followed_by,
                // Where it is in the law as it stands (which is only approximately where to apply
                // it, since the start of the law is found approximately).
                'position' => $start,
            ];
        }

        /*
         * If we failed to identify any changes.
         */
        if (count($this->changes) == 0) {
            $this->changes = false;
        }

        /*
         * Cache the results for three days.
         */
        if ($cache !== null) {
            $cache->set($cache_key, $this->changes, (60 * 60 * 24 * 3));
        }

        return $this->changes;
    }

    /**
     * The agencies that write impact statements, by the code that LIS uses for them, and what to
     * call each one's statements.
     */
    public const IMPACT_STATEMENT_AGENCIES = [
        '110' => ['Racial and Ethnic Impact Statement', null],
        '122' => ['Fiscal Impact Statement', 'Department of Planning and Budget'],
        // An agency that we haven't identified (it wrote 2026's SB55's, whose PDF is gone).
        '142' => ['Fiscal Impact Statement', null],
        '158' => ['Fiscal Impact Statement', 'Virginia Retirement System'],
        '160' => ['Fiscal Impact Statement', 'Virginia Criminal Sentencing Commission'],
        '161' => ['Fiscal Impact Statement', 'Department of Taxation'],
        // The Commission on Local Government's code in 2024; it now uses 195.
        '164' => ['Local Fiscal Impact Statement', 'Commission on Local Government'],
        '171' => ['Fiscal Impact Statement', 'State Corporation Commission'],
        '195' => ['Local Fiscal Impact Statement', 'Commission on Local Government'],
    ];

    /**
     * Retrieve the bill's current impact statements: the most recent one from each agency.
     *
     * @return array|false Array of impact statements, or false when none exist.
     */
    public function impact_statements()
    {
        if (!isset($this->id)) {
            return false;
        }

        $id = (int) $this->id;
        if ($id <= 0) {
            return false;
        }

        $sql = 'SELECT id, lis_id, pdf_url, summary
                FROM fiscal_impact_statements
                WHERE bill_id = :bill_id';
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute(['bill_id' => $id]);
        $impact_statements = self::latest_impact_statements($stmt->fetchAll());

        if (count($impact_statements) == 0) {
            return false;
        }

        return $impact_statements;
    }

    /**
     * Reduce a bill's impact statements to the most recent one from each agency.
     *
     * Agencies write a new statement for each version of a bill, and sometimes revise one, so a
     * bill can accumulate a dozen of them. Each statement's LIS ID names the agency (and the bill
     * version): "SB738S1F122" is agency 122's statement on substitute S1 of SB738, and, in data
     * from before 2025, "FS1122" is the same thing. Bills carried over from a prior session have
     * IDs that begin with that session's LIS ID, and sometimes the bill number, followed by the
     * older form (e.g., "241FS1122" or "241SB280FS1122"). LIS numbers its PDFs in the order that it
     * publishes them, so the statement with the highest-numbered PDF is the most recent. Older
     * statements have no PDF, and they're ordered by when we recorded them, but any statement
     * with a PDF is more recent than any without one. Statements whose IDs can't be read are
     * all kept.
     *
     * @param array $statements Rows with id, lis_id, pdf_url, and summary
     * @return array The most recent statement from each agency, with agency_code, version,
     *               agency (the agency's name, or null), and title added to each, ordered with
     *               the Department of Planning and Budget's first
     */
    public static function latest_impact_statements(array $statements): array
    {
        $latest = [];
        foreach ($statements as $statement) {
            $lis_id = strtoupper(trim((string) $statement['lis_id']));
            if (
                preg_match('/^(?:\d{3})?[A-Z]+\d+([A-Z][A-Z0-9]*)?F(\d{3})$/', $lis_id, $parts)
                || preg_match('/^(?:\d{3})?(?:[A-Z]+\d+)?F([A-Z][A-Z0-9]*)?(\d{3})$/', $lis_id, $parts)
            ) {
                $statement['version'] = $parts[1] ?? '';
                $statement['agency_code'] = $parts[2];
                $key = $parts[2];
            } else {
                $statement['version'] = null;
                $statement['agency_code'] = null;
                $key = 'unknown-' . count($latest);
            }

            $pdf_number = preg_match('/(\d+)\.pdf$/i', (string) $statement['pdf_url'], $number) ? (int) $number[1] : 0;
            $statement['rank'] = [$pdf_number, (int) ($statement['id'] ?? 0)];

            if (!isset($latest[$key]) || $statement['rank'] > $latest[$key]['rank']) {
                $latest[$key] = $statement;
            }
        }

        foreach ($latest as &$statement) {
            [$title, $agency] = self::IMPACT_STATEMENT_AGENCIES[$statement['agency_code']]
                ?? ['Fiscal Impact Statement', null];
            $statement['agency'] = $agency;
            $statement['title'] = $title . ($agency !== null ? ' (' . $agency . ')' : '');
            unset($statement['rank']);
        }
        unset($statement);

        uasort($latest, fn($a, $b) => [$a['agency_code'] !== '122', (string) $a['agency_code']]
            <=> [$b['agency_code'] !== '122', (string) $b['agency_code']]);

        return array_values($latest);
    }

    /**
     * The steps on the bill page's Progress box, and the translations that mean a bill passed or
     * failed each one.
     *
     * A bill the governor signs became law, though only bills that the governor amended and that
     * were reenrolled get an "Enacted" history entry (as do vetoes that are overridden): LIS
     * records a signature as "Approved by Governor-Chapter 634", translated as "signed by
     * governor".
     */
    private const array PROGRESS_STEPS = [
        'committee' => [['passed committee'], ['failed committee', 'failed subcommittee']],
        'house'     => [['passed house'], ['failed house']],
        'senate'    => [['passed senate'], ['failed senate']],
        'governor'  => [['signed by governor'], ['vetoed by governor']],
        'law'       => [['signed by governor', 'enacted'], ['vetoed by governor']],
    ];

    /**
     * How far a bill has gotten, from its status history, for the bill page's Progress box:
     * whether it passed committee, the House, and the Senate, was signed by the governor, and
     * became law.
     *
     * Each step is "passed", "failed", or null if neither has happened, decided by whichever came
     * last, with passing winning a tie. A bill can fail a step and then pass it: LIS records some
     * motions that fail as though they'd happened ("Continued to 2027 in Finance and
     * Appropriations", on the day that committee reported the bill), a bill continued from the
     * previous year can be reported, and a veto can be overridden. And a bill reported from one
     * committee and then left in another failed committee.
     *
     * A committee failure followed by the bill being back in committee doesn't count. LIS gives a
     * bill continued from the previous year that year's history too, so it has "Continued to 2027
     * in Rules" (failed committee) and then "Continued from last session" (in committee).
     *
     * @param array $status_history Rows (arrays or objects) with translation and date_raw
     *                              (Y-m-d), in any order
     * @return array<string, ?string> committee, house, senate, governor, and law
     */
    public static function progress(array $status_history): array
    {
        // The date each translation last appears.
        $latest = [];
        foreach ($status_history as $status) {
            $status = (array) $status;
            $translation = $status['translation'] ?? null;
            if ($translation !== null) {
                $latest[$translation] = max($latest[$translation] ?? '', (string) ($status['date_raw'] ?? ''));
            }
        }

        $progress = [];
        foreach (self::PROGRESS_STEPS as $step => [$passing, $failing]) {
            $passed = self::latestOf($latest, $passing);
            $failed = self::latestOf($latest, $failing);
            if ($step === 'committee' && $failed !== null && $failed < (string) self::latestOf($latest, ['in committee', 'in subcommittee'])) {
                $failed = null;
            }
            if ($failed !== null && ($passed === null || $failed > $passed)) {
                $progress[$step] = 'failed';
            } else {
                $progress[$step] = $passed !== null ? 'passed' : null;
            }
        }

        return $progress;
    }

    /**
     * The latest of the dates on which any of these translations appear, or null if none do.
     *
     * @param array<string, string> $latest Each translation's latest date (Y-m-d)
     * @param string[] $translations
     */
    private static function latestOf(array $latest, array $translations): ?string
    {
        return max(array_intersect_key($latest, array_flip($translations)) ?: [null]);
    }

    /**
     * Retrieve third-party news articles that mention this bill.
     *
     * @return array|false Array of news articles (each one's publication, title, url, date, and
     *                     the image and description that its card shows, either of which may be
     *                     null; see NewsCards), or false when none exist.
     */
    public function news()
    {
        if (!isset($this->id)) {
            return false;
        }

        $id = (int) $this->id;
        if ($id <= 0) {
            return false;
        }

        $sql = 'SELECT publication, title, url, date, image, description
                FROM bills_news
                WHERE bill_id = :bill_id
                ORDER BY date DESC';
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute(['bill_id' => $id]);
        $news = $stmt->fetchAll();

        if (count($news) == 0) {
            return false;
        }

        return $news;
    }

    /**
     * The bill's related bills: those that RelatedBills chose (rs-machine's related_bills task),
     * from bills_related, each with the reason it's related. A bill that has none there (from a
     * session they haven't been chosen for) falls back on the bills that share the most tags.
     *
     * @param array $bill Bill data array containing its id, session_id, tags, and summary_hash.
     *
     * @return array|false Related bills when found, or false if the input is incomplete.
     */
    public function related($bill)
    {
        if (!is_array($bill) || !isset($bill['id'], $bill['session_id'])) {
            return false;
        }

        /*
         * Only bills that score at least as high as the last one shown (which may be more than are
         * shown, if some tie) are joined to bills, whose rows are big, and slow to read from disk.
         */
        $stmt = $this->getDb()->prepare('SELECT
                bills.id,
                bills.number,
                bills.catch_line,
                DATE_FORMAT(bills.date_introduced, "%M %d, %Y") AS date_introduced,
                committees.name,
                sessions.year,
                (
                    SELECT translation
                    FROM bills_status
                    WHERE bill_id = bills.id AND translation IS NOT NULL
                    ORDER BY date DESC, id DESC
                    LIMIT 1
                ) AS status,
                bills_related.reason
            FROM bills_related
            JOIN bills
                ON bills.id = bills_related.related_id
            LEFT JOIN sessions
                ON bills.session_id = sessions.id
            LEFT JOIN committees
                ON bills.last_committee_id = committees.id
            WHERE bills_related.bill_id = :bill_id
                AND bills_related.score >= COALESCE((
                    SELECT last_shown.score
                    FROM bills_related AS last_shown
                    WHERE last_shown.bill_id = :last_shown_bill_id
                    ORDER BY last_shown.score DESC
                    LIMIT 1 OFFSET ' . (RelatedBills::SHOWN - 1) . '
                ), 0)
            ORDER BY bills_related.score DESC, bills.number
            LIMIT ' . RelatedBills::SHOWN);
        $stmt->execute(['bill_id' => $bill['id'], 'last_shown_bill_id' => $bill['id']]);
        $related = $stmt->fetchAll();

        if (count($related) > 0) {
            $this->related_bills = $related;
        } elseif (isset($bill['tags'], $bill['summary_hash']) && is_array($bill['tags']) && !empty($bill['tags'])) {
            $this->related_internal($bill);
        }

        return $this->related_bills;
    }

    /**
     * Bills like this one from past years, which didn't become law: those that SimilarBills chose
     * (rs-machine's similar_bills task), from bills_similar, latest first.
     *
     * @param int $id Bill ID.
     *
     * @return list<array<string, mixed>> Empty if there are none.
     */
    public function similar(int $id): array
    {
        $stmt = $this->getDb()->prepare('SELECT
                bills.id,
                bills.number,
                sessions.year,
                bills.chamber,
                bills.catch_line,
                bills.date_introduced,
                bills.status,
                bills.outcome,
                people.name AS patron,
                people.shortname AS patron_shortname
            FROM bills_similar
            JOIN bills
                ON bills.id = bills_similar.similar_id
            JOIN sessions
                ON sessions.id = bills.session_id
            LEFT JOIN people
                ON people.id = bills.chief_patron_id
            WHERE bills_similar.bill_id = :bill_id
            ORDER BY sessions.year DESC, bills.number');
        $stmt->execute(['bill_id' => $id]);

        return $stmt->fetchAll();
    }

    /**
     * Populate related bills via tag overlap within the internal database.
     *
     * @param array $bill Bill data array with tags and identifiers.
     *
     * @return bool True when the query executes, false otherwise.
     */
    private function related_internal($bill)
    {
        $db = $this->getDb();

        # Build placeholders for tags
        $tag_placeholders = [];
        $tag_params = [];
        $i = 0;
        foreach ($bill['tags'] as $tag) {
            $placeholder = ':tag' . $i;
            $placeholder2 = ':tag2_' . $i;
            $tag_placeholders[] = 'tags2.tag = ' . $placeholder2;
            $tag_placeholders_main[] = 'tags.tag = ' . $placeholder;
            $tag_params['tag' . $i] = $tag;
            $tag_params['tag2_' . $i] = $tag;
            $i++;
        }
        $tags_sql2 = implode(' OR ', $tag_placeholders);
        $tags_sql = implode(' OR ', $tag_placeholders_main);

        # Display a list of related bills, by finding the bills that share the most tags with this
        # one.
        $sql = 'SELECT DISTINCT
                    bills.id,
                    bills.number,
                    bills.catch_line,
                    DATE_FORMAT(bills.date_introduced, "%M %d, %Y") AS date_introduced,
                    committees.name,
                    sessions.year,
                    (
                        SELECT translation
                        FROM bills_status
                        WHERE bill_id=bills.id AND translation IS NOT NULL
                        ORDER BY date DESC, id DESC
                        LIMIT 1
                    ) AS status,
                    (
                        SELECT COUNT(*)
                        FROM bills AS bills2
                        LEFT JOIN tags AS tags2
                            ON bills2.id=tags2.bill_id
                        WHERE (' . $tags_sql2 . ')
                        AND bills2.id = bills.id
                    ) AS count
                FROM bills
                LEFT JOIN tags
                    ON bills.id=tags.bill_id
                LEFT JOIN sessions
                    ON bills.session_id=sessions.id
                LEFT JOIN committees
                    ON bills.last_committee_id = committees.id
                WHERE
                    (' . $tags_sql . ') AND
                    bills.id != :bill_id AND
                    bills.session_id = :session_id AND
                    bills.summary_hash != :summary_hash
                ORDER BY count DESC
                LIMIT 5';

        $stmt = $db->prepare($sql);

        # Merge tag params with other params
        $params = array_merge($tag_params, [
            'bill_id' => $bill['id'],
            'session_id' => $bill['session_id'],
            'summary_hash' => $bill['summary_hash']
        ]);

        $stmt->execute($params);
        $results = $stmt->fetchAll();

        if (count($results) > 0) {
            $this->related_bills = $results;
        }

        return true;
    }

    /**
     * How long to wait to connect to the Virginia Decoded API, in seconds. With no limit, curl
     * waits for minutes, and so does the request for the bill, which can't be answered until this is.
     */
    private const int TERMS_CONNECT_TIMEOUT = 2;

    /** The most seconds that the whole call to the Virginia Decoded API may take. */
    private const int TERMS_TIMEOUT = 5;
} // end class "Bill2"
