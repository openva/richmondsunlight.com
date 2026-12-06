<?php

/**
 * Related bills: for each bill in a session, the other bills that change the same parts of the
 * Code of Virginia, or share its tags, scored, each with the strongest reason it's related. They
 * are chosen ahead of time, by rs-machine's related_bills task, and stored in bills_related, which
 * Bill2::related() reads (and so the API's bill endpoint, and the bill pages). See
 * docs/code-references.md, Phase 5.
 *
 * A pair's score is the sum, over everything the two share, of its weight times
 * log(N / how many of the session's bills have it), where N is how many have anything at all: a
 * section that two bills amend counts for more than a title they're both in, and a section that
 * few bills amend counts for more than one that many do (such as § 46.2-100, motor vehicle
 * definitions).
 *
 * Bills are also related, though less, when one amends a section that cites a section the other
 * amends (code_references). See docs/code-references.md, Phase 6.
 *
 * rs-machine copies this file from this repo's deploy branch, as it does class.DayHighlights.php.
 */
class RelatedBills
{
    /**
     * The weight of each thing two bills can share. A section's unit is the smallest one it's in
     * (usually an article), and counts at that weight unless it's a chapter, subtitle, or title,
     * which count as such.
     */
    public const WEIGHTS = [
        'section' => 4,
        // A general section: one that defines terms, or that many others cite (WIDELY_CITED),
        // such as § 58.1-3 (the secrecy of tax information). Bills on unrelated subjects amend
        // them, to define their terms, or to fit in with them, and they place a bill in no
        // particular article or chapter.
        'general' => 1,
        // One bill amends a section that cites a section the other amends.
        'reference' => 0.5,
        'unit' => 2,
        'chapter' => 1,
        'subtitle' => 0.5,
        'title' => 0.25,
        'tag' => 2,
    ];

    /** A section that this many others cite, or more, is general (see WEIGHTS). About 0.5% are. */
    public const WIDELY_CITED = 20;

    /** How many related bills are stored for each bill. */
    public const STORED = 10;

    /** How many are shown on a bill's page. */
    public const SHOWN = 5;

    /** How many items a reason names, at most ("Shares tags: a, b, c"). */
    private const NAMED = 3;

    /**
     * The related bills of each bill in a session.
     *
     * @param array<int, array{number: string, summary_hash: ?string}> $bills Bill ID => the bill.
     * @param list<array{0: int, 1: string, 2: ?string, 3?: ?string}> $sections Bill ID, section
     *     number, the token of the unit it's in (bills_section_numbers.structure_token), and its
     *     catch line, if it's in the Code, and how many sections cite it.
     * @param list<array{0: int, 1: string}> $tags Bill ID and tag.
     * @param array<string, array{parent_token: ?string, label: string, name: ?string}> $units
     *     code_structure, by token.
     * @param list<array{0: string, 1: string}> $references Sections that cite other sections
     *     (code_references), at least among those the session's bills amend.
     *
     * @return array<int, list<array{related_id: int, score: float, reason: string}>> Bill ID => its
     *     related bills, best first, at most STORED.
     */
    public static function compute(array $bills, array $sections, array $tags, array $units,
        array $references = []): array
    {
        // What each bill has: feature key => [kind, weight, what to call it in a reason].
        $features = [];
        $general = [];
        foreach ($sections as $section) {
            [$bill_id, $number, $token] = $section;
            if (!isset($bills[$bill_id])) {
                continue;
            }
            // A general section says nothing about what part of the Code a bill is about, so it
            // counts only as itself, and for less, and not as the article or chapter it's in.
            if (self::isGeneral($section[3] ?? null, $section[4] ?? 0)) {
                $general[$number] = true;
                self::add($features[$bill_id], 's:' . $number, 'section', self::WEIGHTS['general'], $number);
                continue;
            }
            self::add($features[$bill_id], 's:' . $number, 'section', self::WEIGHTS['section'], $number);

            $first = true;
            for ($t = $token; $t !== null && isset($units[$t]); $t = $units[$t]['parent_token']) {
                $label = $units[$t]['label'];
                $kind = in_array($label, ['chapter', 'subtitle', 'title'], true) ? $label : ($first ? 'unit' : null);
                $first = false;
                if ($kind !== null) {
                    self::add($features[$bill_id], 'u:' . $t, $kind, self::WEIGHTS[$kind],
                        self::unitName($units[$t], $t));
                }
            }
        }
        foreach ($tags as [$bill_id, $tag]) {
            if (isset($bills[$bill_id]) && trim($tag) !== '') {
                $tag = mb_strtolower(trim($tag));
                self::add($features[$bill_id], 't:' . $tag, 'tag', self::WEIGHTS['tag'], $tag);
            }
        }

        // Which bills have each feature, and how much it's worth.
        $postings = [];
        foreach ($features as $bill_id => $list) {
            foreach (array_keys($list) as $key) {
                $postings[$key][] = $bill_id;
            }
        }
        $n = count($features);
        $idf = [];
        foreach ($postings as $key => $ids) {
            $idf[$key] = log($n / count($ids));
        }

        $cited = self::crossReferences($features, $references, $general, $idf);

        $related = [];
        foreach ($features as $bill_id => $list) {
            $hash = $bills[$bill_id]['summary_hash'] ?? null;

            // Other bill => kind => [points, [name => points]].
            $shared = [];
            foreach ($cited[$bill_id] ?? [] as $other => [$points, $name]) {
                $shared[$other]['reference'] = [$points, [$name => $points]];
            }
            foreach ($list as $key => [$kind, $weight, $name]) {
                $points = $weight * $idf[$key];
                if ($points <= 0) {
                    continue;
                }
                foreach ($postings[$key] as $other) {
                    if ($other === $bill_id) {
                        continue;
                    }
                    $shared[$other][$kind][0] = ($shared[$other][$kind][0] ?? 0) + $points;
                    $shared[$other][$kind][1][$name] = $points;
                }
            }

            $scored = [];
            foreach ($shared as $other => $kinds) {
                // Companions (the same bill, filed in each chamber) aren't related bills.
                if ($hash !== null && $hash !== '' && ($bills[$other]['summary_hash'] ?? null) === $hash) {
                    continue;
                }
                // Being in the same title only breaks ties.
                if (array_keys($kinds) === ['title']) {
                    continue;
                }
                $scored[] = [
                    'related_id' => $other,
                    'score' => round(array_sum(array_column($kinds, 0)), 2),
                    'reason' => self::reason($kinds),
                    'number' => $bills[$other]['number'],
                ];
            }

            usort($scored, static fn(array $a, array $b): int
                => [$b['score'], $a['number']] <=> [$a['score'], $b['number']]);
            $related[$bill_id] = array_map(
                static fn(array $r): array => array_diff_key($r, ['number' => true]),
                array_slice($scored, 0, self::STORED)
            );
        }

        return array_filter($related);
    }

    /**
     * Pairs of bills of which one amends a section that cites a section the other amends: each
     * pair's points, for the one such citation that counts for the most, and what to call it.
     * Citations of a general section don't count, since so many sections cite them. Each counts
     * by the commoner of its two sections, as the sections themselves would.
     *
     * @param array<int, array<string, array>> $features
     * @param list<array{0: string, 1: string}> $references
     * @param array<string, true> $general
     * @param array<string, float> $idf
     *
     * @return array<int, array<int, array{0: float, 1: string}>> Bill => other bill => [points, name].
     */
    private static function crossReferences(array $features, array $references, array $general, array $idf): array
    {
        $amending = [];
        foreach ($features as $bill_id => $list) {
            foreach (array_keys($list) as $key) {
                if (str_starts_with($key, 's:')) {
                    $amending[substr($key, 2)][] = $bill_id;
                }
            }
        }

        $pairs = [];
        foreach ($references as [$citing, $cited]) {
            if ($citing === $cited || isset($general[$cited]) || !isset($amending[$citing], $amending[$cited])) {
                continue;
            }
            $points = self::WEIGHTS['reference'] * min($idf['s:' . $citing], $idf['s:' . $cited]);
            if ($points <= 0) {
                continue;
            }
            $name = '§ ' . $citing . ' cites § ' . $cited;
            foreach ($amending[$citing] as $a) {
                foreach ($amending[$cited] as $b) {
                    if ($a === $b) {
                        continue;
                    }
                    foreach ([[$a, $b], [$b, $a]] as [$x, $y]) {
                        if (($pairs[$x][$y][0] ?? 0) < $points) {
                            $pairs[$x][$y] = [$points, $name];
                        }
                    }
                }
            }
        }

        return $pairs;
    }

    /**
     * The strongest reason that two bills are related: what they share that counts for the most.
     *
     * @param array<string, array{0: float, 1: array<string, float>}> $kinds
     */
    public static function reason(array $kinds): string
    {
        uasort($kinds, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        $kind = array_key_first($kinds);
        $names = $kinds[$kind][1];
        arsort($names);
        $names = array_map('strval', array_keys($names));

        switch ($kind) {
            case 'section':
                sort($names, SORT_NATURAL);
                return count($names) === 1
                    ? 'Also amends § ' . $names[0]
                    : 'Also amends §§ ' . self::listOf($names);
            case 'reference':
                return 'Cross-reference: ' . $names[0];
            case 'tag':
                return 'Shares ' . (count($names) === 1 ? 'a tag' : 'tags') . ': '
                    . self::listOf(array_slice($names, 0, self::NAMED), false);
            default:
                // The unit that counts for the most, which names its own label.
                return 'Same ' . $names[0];
        }
    }

    /**
     * Whether a section, by its catch line, defines terms ("Definitions", "Definitions; ...", or
     * "(Effective July 1, 2026) Definitions").
     */
    public static function isDefinitions(?string $catch_line): bool
    {
        return $catch_line !== null && preg_match('/^\s*(?:\([^)]*\)\s*)*Definitions?\b/i', $catch_line) === 1;
    }

    /** Whether a section is general (see WEIGHTS): it defines terms, or many others cite it. */
    public static function isGeneral(?string $catch_line, int $cited_by): bool
    {
        return self::isDefinitions($catch_line) || $cited_by >= self::WIDELY_CITED;
    }

    /** "chapter: Motor Vehicle Registration", for a reason. */
    private static function unitName(array $unit, string $token): string
    {
        $name = trim((string) ($unit['name'] ?? ''));

        return $unit['label'] . ': ' . ($name !== '' ? $name : $token);
    }

    /** "a, b, and c", or, with more than NAMED, "a, b, c, and 2 more". */
    private static function listOf(array $names, bool $all = true): string
    {
        if (!$all || count($names) <= self::NAMED) {
            if (count($names) <= 2) {
                return implode(' and ', $names);
            }
            $last = array_pop($names);
            return implode(', ', $names) . ', and ' . $last;
        }

        return implode(', ', array_slice($names, 0, self::NAMED)) . ', and ' . (count($names) - self::NAMED) . ' more';
    }

    /** Record that a bill has a feature, keeping the highest weight if it has it more than once. */
    private static function add(?array &$features, string $key, string $kind, float $weight, string $name): void
    {
        if (!isset($features[$key]) || $features[$key][1] < $weight) {
            $features[$key] = [$kind, $weight, $name];
        }
    }

    /**
     * Choose the related bills of each bill in a session, and store them in bills_related,
     * replacing the session's.
     *
     * @return int How many bills have related bills.
     */
    public static function save(int $session_id): int
    {
        $related = self::compute(...self::load($session_id));

        mysqli_begin_transaction($GLOBALS['db']);
        try {
            $delete = mysqli_prepare($GLOBALS['db'], 'DELETE bills_related FROM bills_related
                JOIN bills ON bills.id = bills_related.bill_id
                WHERE bills.session_id = ?');
            $delete->bind_param('i', $session_id);
            $delete->execute();

            $insert = mysqli_prepare($GLOBALS['db'], 'INSERT INTO bills_related
                (bill_id, related_id, score, reason, date_created) VALUES (?, ?, ?, ?, NOW())');
            foreach ($related as $bill_id => $list) {
                foreach ($list as $r) {
                    $insert->bind_param('iids', $bill_id, $r['related_id'], $r['score'], $r['reason']);
                    $insert->execute();
                }
            }
            mysqli_commit($GLOBALS['db']);
        } catch (Throwable $e) {
            mysqli_rollback($GLOBALS['db']);
            throw $e;
        }

        return count($related);
    }

    /**
     * A session's bills, their sections and tags, and the Code's structure, as compute() takes
     * them. A section that hasn't been placed yet (see rs-machine's CodePlacement) is in its own
     * unit, if it's in the Code.
     *
     * @return array{0: array, 1: array, 2: array, 3: array, 4: array}
     */
    public static function load(int $session_id): array
    {
        $bills = [];
        foreach (self::rows('SELECT id, number, summary_hash FROM bills WHERE session_id = ?', [$session_id]) as $row) {
            $bills[(int) $row['id']] = ['number' => $row['number'], 'summary_hash' => $row['summary_hash']];
        }

        $sections = array_map(
            static fn(array $row): array => [(int) $row['bill_id'], $row['section_number'], $row['token'],
                $row['catch_line'], (int) $row['cited_by']],
            self::rows('SELECT n.bill_id, n.section_number,
                    COALESCE(n.structure_token, c.structure_token) AS token, c.catch_line,
                    (SELECT COUNT(*) FROM code_references r WHERE r.cites = n.section_number) AS cited_by
                FROM bills_section_numbers n
                JOIN bills b ON b.id = n.bill_id
                LEFT JOIN code_sections c ON c.section_number = n.section_number
                WHERE b.session_id = ?', [$session_id])
        );

        // Citations between sections that the session's bills amend.
        $references = array_map(
            static fn(array $row): array => [$row['section_number'], $row['cites']],
            self::rows('SELECT DISTINCT r.section_number, r.cites
                FROM code_references r
                JOIN bills_section_numbers citing ON citing.section_number = r.section_number
                JOIN bills a ON a.id = citing.bill_id AND a.session_id = ?
                JOIN bills_section_numbers cited ON cited.section_number = r.cites
                JOIN bills b ON b.id = cited.bill_id AND b.session_id = ?', [$session_id, $session_id])
        );

        $tags = array_map(
            static fn(array $row): array => [(int) $row['bill_id'], $row['tag']],
            self::rows('SELECT t.bill_id, t.tag FROM tags t JOIN bills b ON b.id = t.bill_id
                WHERE b.session_id = ?', [$session_id])
        );

        $units = [];
        foreach (self::rows('SELECT token, parent_token, label, name FROM code_structure') as $row) {
            $units[$row['token']] = $row;
        }

        return [$bills, $sections, $tags, $units, $references];
    }

    private static function rows(string $sql, array $params = []): array
    {
        $result = mysqli_execute_query($GLOBALS['db'], $sql, $params);

        return $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
    }
}
