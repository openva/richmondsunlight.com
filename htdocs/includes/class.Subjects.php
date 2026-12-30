<?php

/**
 * Subjects of bills (/bills/subject/{slug}/): guns, housing, taxes, and so on, each made of the
 * tags that mean it. Tags are free-form, from visitors and, since 2024, from a language model
 * (rs-machine's cron/tags.php), so one subject gathers its synonyms ("gun," "firearm," "handgun").
 * See docs/seo.md.
 */
class Subjects
{
    /**
     * Each subject, by its URL's slug: its name, and the tags that mean it. They're chosen mostly
     * from the tags that people have used, which are the more reliable: the model's tags (those
     * with no user, from 127.0.0.1) are one to six of its own words for each bill. People's
     * abbreviations are included where they're unambiguous ("sbe," the State Board of Elections;
     * "sol," the Standards of Learning). Ambiguous tags, like "drugs" and "regulation," aren't.
     */
    public const SUBJECTS = [
        'abortion' => ['name' => 'Abortion and Reproductive Rights', 'tags' => ['abortion',
            'reproductive rights', 'reproductive health', 'contraception', 'birth control']],
        'agriculture' => ['name' => 'Agriculture', 'tags' => ['agriculture', 'farming']],
        'alcohol' => ['name' => 'Alcohol', 'tags' => ['alcohol', 'abc']],
        'animals' => ['name' => 'Animals and Hunting', 'tags' => ['animal', 'animals', 'dogs', 'hunting', 'pet', 'dog', 'cat', 'fishing', 'dgif']],
        'children' => ['name' => 'Children and Families', 'tags' => ['children', 'child', 'child care',
            'foster care', 'juvenile', 'family', 'adoption', 'parent', 'child abuse', 'marriage', 'divorce']],
        'civil-rights' => ['name' => 'Civil Rights and Discrimination', 'tags' => ['civil rights',
            'discrimination', 'lgbtq', 'gay', 'lgbt', 'women', 'womens rights']],
        'colleges' => ['name' => 'Colleges and Universities', 'tags' => ['college', 'university',
            'higher education', 'community college', 'tuition', 'schev']],
        'constitutional-amendments' => ['name' => 'Constitutional Amendments', 'tags' => [
            'constitutional amendment']],
        'consumer-protection' => ['name' => 'Consumer Protection', 'tags' => ['consumer protection']],
        'courts' => ['name' => 'Courts and Judges', 'tags' => ['court', 'courts', 'judge', 'judges',
            'civil procedure', 'supreme court', 'circuit court']],
        'crime' => ['name' => 'Crime and Criminal Justice', 'tags' => ['crime', 'criminal justice', 'felony',
            'misdemeanor', 'sentencing', 'prison', 'parole', 'probation', 'death penalty', 'justice', 'felon', 'sex offender', 'assault', 'murder', 'rape', 'jail', 'dui', 'juvenile justice', 'domestic violence']],
        'data-centers' => ['name' => 'Data Centers', 'tags' => ['data center', 'data centers']],
        'disability' => ['name' => 'Disability', 'tags' => ['disability', 'disabilities']],
        'education' => ['name' => 'Education and Schools', 'tags' => ['education', 'school', 'schools',
            'public schools', 'school board', 'board of education', 'teacher', 'teachers', 'student',
            'students', 'sol']],
        'elections' => ['name' => 'Elections and Voting', 'tags' => ['election', 'elections', 'voting',
            'absentee voting', 'voter registration', 'redistricting', 'campaign finance', 'ballot', 'sbe', 'voting elections', 'voting rights', 'vote', 'campaign']],
        'energy' => ['name' => 'Energy and Utilities', 'tags' => ['energy', 'electricity', 'utility',
            'utilities', 'solar', 'renewable energy', 'scc', 'coal', 'fuel']],
        'environment' => ['name' => 'The Environment', 'tags' => ['environment', 'pollution', 'water',
            'conservation', 'climate', 'climate change', 'wildlife', 'deq', 'dcr', 'stormwater', 'water quality', 'sewage', 'waste']],
        'emergency-services' => ['name' => 'Fire and Emergency Services', 'tags' => ['fire', 'ems']],
        'gambling' => ['name' => 'Gambling', 'tags' => ['gambling', 'casino', 'gaming', 'sports betting',
            'skill games']],
        'guns' => ['name' => 'Guns', 'tags' => ['gun', 'guns', 'firearm', 'firearms', 'handgun', 'weapon',
            'weapons', 'gun safety', 'gun control', 'assault weapon', 'assault weapons']],
        'health-care' => ['name' => 'Health Care', 'tags' => ['health', 'healthcare', 'health care',
            'health insurance', 'medicaid', 'medicine', 'doctor', 'hospital', 'prescription', 'pharmacy', 'medical', 'nursing home']],
        'housing' => ['name' => 'Housing and Land Use', 'tags' => ['housing', 'affordable housing', 'landlord', 'tenant',
            'tenants', 'eviction', 'rent', 'real estate', 'hoa', 'zoning', 'land use']],
        'immigration' => ['name' => 'Immigration', 'tags' => ['immigration', 'immigrant', 'immigrants']],
        'insurance' => ['name' => 'Insurance', 'tags' => ['insurance']],
        'jobs' => ['name' => 'Jobs and Wages', 'tags' => ['employment', 'employee', 'employees', 'labor',
            'wages', 'minimum wage', 'workers', 'unemployment', 'employer', 'workers compensation']],
        'local-government' => ['name' => 'Local Government', 'tags' => ['local government', 'locality',
            'localities', 'local', 'local governance', 'dillon rule', 'dillon', 'home rule', 'permission',
            'county', 'counties', 'city', 'cities', 'town', 'municipality', 'municipalities', 'municipal',
            'charter', 'charter amendment', 'city charter', 'annexation', 'city council', 'town council',
            'mayor', 'ordinance', 'ordinances', 'local ordinance', 'unfunded mandate', 'local taxes']],
        'marijuana' => ['name' => 'Marijuana', 'tags' => ['marijuana', 'cannabis']],
        'mental-health' => ['name' => 'Mental Health and Addiction', 'tags' => ['mental health',
            'behavioral health', 'substance abuse', 'addiction', 'opioids', 'fentanyl', 'involuntary commitment']],
        'open-government' => ['name' => 'Open Government and Ethics', 'tags' => ['foia',
            'freedom of information', 'transparency', 'ethics', 'sunlight']],
        'police' => ['name' => 'Police', 'tags' => ['police', 'law enforcement', 'sheriff', 'state police']],
        'retirement' => ['name' => 'Seniors and Retirement', 'tags' => ['retirement', 'vrs', 'elderly',
            'seniors']],
        'social-services' => ['name' => 'Social Services and Poverty', 'tags' => ['social services', 'dss',
            'tanf', 'welfare', 'poverty']],
        'taxes' => ['name' => 'Taxes', 'tags' => ['tax', 'taxes', 'taxation', 'income tax', 'sales tax',
            'property tax', 'tax credit', 'tax cut', 'gas tax']],
        'technology' => ['name' => 'Technology and Privacy', 'tags' => ['technology', 'internet', 'privacy',
            'data privacy', 'artificial intelligence', 'ai', 'social media', 'cybersecurity', 'broadband']],
        'transportation' => ['name' => 'Transportation', 'tags' => ['transportation', 'highway', 'roads',
            'vehicle', 'vehicles', 'motor vehicle', 'driving', 'dmv', 'traffic', 'tolls', 'vdot', 'ctb', 'drivers license', 'license plate', 'bicycle']],
        'veterans' => ['name' => 'Veterans and the Military', 'tags' => ['veteran', 'veterans', 'military']],
    ];

    /** How long counts() is kept in Memcached, in seconds: an hour. */
    private const int COUNTS_TTL = 60 * 60;

    private static ?PDO $db = null;

    /**
     * The database connection, opened the first time a query needs it.
     */
    private static function db(): PDO
    {
        return self::$db ??= $GLOBALS['dbh'] ?? new Database()->connect();
    }

    /**
     * A subject's name and tags, or null if there's no such subject.
     *
     * @return array{name: string, tags: array<int, string>}|null
     */
    public static function get(string $slug): ?array
    {
        return self::SUBJECTS[$slug] ?? null;
    }

    /**
     * The subjects that a bill's tags put it in, as slugs, in alphabetical order of their names.
     *
     * @param iterable<string> $tags
     * @return array<int, string>
     */
    public static function for_tags(iterable $tags): array
    {
        $tags = array_map(fn ($tag) => mb_strtolower(trim((string) $tag)), is_array($tags) ? $tags : iterator_to_array($tags));
        $subjects = [];
        foreach (self::SUBJECTS as $slug => $subject) {
            if (array_intersect($subject['tags'], $tags) !== []) {
                $subjects[$slug] = $subject['name'];
            }
        }
        asort($subjects);
        return array_keys($subjects);
    }

    /**
     * Where a bill stands: "passed," "failed," or "pending."
     */
    public static function standing(?string $outcome): string
    {
        return in_array($outcome, ['passed', 'failed'], true) ? $outcome : 'pending';
    }

    /**
     * A subject's bills from a year's sessions, each once, in order of their numbers.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function bills(string $slug, int $year): array
    {
        $subject = self::get($slug);
        if ($subject === null) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($subject['tags']), '?'));
        $sql = 'SELECT bills.id, bills.number, bills.chamber, bills.catch_line, bills.status,
                    bills.outcome, COALESCE(terms.name_formatted, people.name_formal) AS patron,
                    people.name AS patron_sort, people.shortname AS patron_shortname
                FROM bills
                INNER JOIN sessions
                    ON bills.session_id = sessions.id
                LEFT JOIN people
                    ON bills.chief_patron_id = people.id'
            . Legislator::termJoin('bills.chief_patron_id', 'bills.date_introduced', 'bills.chamber') . '
                WHERE sessions.year = ?
                    AND EXISTS (
                        SELECT 1 FROM tags
                        WHERE tags.bill_id = bills.id AND tags.tag IN (' . $placeholders . ')
                    )
                ORDER BY SUBSTRING(bills.number FROM 1 FOR 2) ASC,
                    CAST(SUBSTRING(bills.number FROM 3) AS UNSIGNED) ASC,
                    sessions.suffix IS NOT NULL';
        $stmt = self::db()->prepare($sql);
        $stmt->execute(array_merge([$year], $subject['tags']));

        // A year's special sessions number their bills from 1 again, but share the regular
        // session's URLs (/bill/2021/hb1/), so a number is listed once.
        $bills = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $bill) {
            $bills[$bill['number']] ??= $bill;
        }
        return array_values($bills);
    }

    /**
     * How many bills each subject has, in each year, as [slug => [year => count]].
     *
     * Counting them means reading every subject's tags in every session, which takes a second or
     * more, so they're kept in Memcached, and can be an hour behind the bills and their tags.
     *
     * @return array<string, array<int, int>>
     */
    public static function counts(): array
    {
        $mc = null;
        if (MEMCACHED_SERVER != '' && class_exists('Memcached')) {
            $mc = new Memcached();
            $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);

            $counts = $mc->get(self::counts_key());
            if ($mc->getResultCode() == Memcached::RES_SUCCESS && is_array($counts)) {
                return $counts;
            }
        }

        $counts = self::count_bills();
        $mc?->set(self::counts_key(), $counts, self::COUNTS_TTL);

        return $counts;
    }

    /**
     * Where Memcached keeps counts(). The key changes with the session and with SUBJECTS, so that a
     * new session, or an edited subject, is counted at once.
     */
    private static function counts_key(): string
    {
        return 'subject-counts-' . SESSION_YEAR . '-' . md5(serialize(self::SUBJECTS));
    }

    /**
     * counts(), from the database.
     *
     * @return array<string, array<int, int>>
     */
    private static function count_bills(): array
    {
        $tags = [];
        foreach (self::SUBJECTS as $slug => $subject) {
            foreach ($subject['tags'] as $tag) {
                $tags[$tag][] = $slug;
            }
        }
        $placeholders = implode(',', array_fill(0, count($tags), '?'));
        $sql = 'SELECT DISTINCT tags.tag, sessions.year, bills.number
                FROM tags
                INNER JOIN bills
                    ON tags.bill_id = bills.id
                INNER JOIN sessions
                    ON bills.session_id = sessions.id
                WHERE tags.tag IN (' . $placeholders . ')
                    AND sessions.year <= ?';
        $stmt = self::db()->prepare($sql);
        // Not years after this session's, whose bills (prefiled, say) have no pages yet.
        $stmt->execute(array_merge(array_keys($tags), [(int) SESSION_YEAR]));

        // A bill is counted once in a subject, however many of its tags mean it.
        $seen = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach ($tags[mb_strtolower($row['tag'])] ?? [] as $slug) {
                $seen[$slug][(int) $row['year']][$row['number']] = true;
            }
        }
        $counts = [];
        foreach (array_keys(self::SUBJECTS) as $slug) {
            $counts[$slug] = array_map(count(...), $seen[$slug] ?? []);
            krsort($counts[$slug]);
        }
        return $counts;
    }
}
