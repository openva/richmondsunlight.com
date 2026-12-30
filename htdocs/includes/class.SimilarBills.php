<?php

/**
 * Similar bills from past years: for each bill in a session, the bills from earlier years that
 * proposed much the same thing and didn't become law, since legislators often reintroduce a bill
 * that failed. They're chosen ahead of time, by rs-machine's similar_bills task, and stored in
 * bills_similar, which Bill2::similar() reads (and so the API's bill endpoint, and the bill pages).
 * See docs/similar-bills.md.
 *
 * (RelatedBills is different: it finds different bills, on the same subject, in the same session.)
 *
 * Bills are compared by the words of their summaries, each weighted by how rare it is (TF-IDF, and
 * the cosine of the angle between the two). Where the summaries are only fairly alike, something
 * else has to agree, too: the patron, the title, or the sections of the Code that they'd amend.
 *
 * rs-machine copies this file from this repo's deploy branch, as it does class.RelatedBills.php.
 */
class SimilarBills
{
    /** Summaries this alike are enough by themselves. */
    public const float ALIKE = 0.8;

    /** Summaries this alike are enough if the patron, title, or sections agree. */
    public const float FAIRLY_ALIKE = 0.7;

    /** How alike titles, and sections amended, must be to agree. */
    private const float TITLES_AGREE = 0.7;
    private const float SECTIONS_AGREE = 0.5;

    /** Summaries shorter than this many characters say too little to compare. */
    public const int SHORTEST_SUMMARY = 110;

    /** Words that are in most summaries, or say nothing about what a bill would do. */
    private const string COMMON_WORDS = 'the a an of to and or in for that is be by on as with any such from shall '
        . 'this bill are it its if at not which provides requires has have who also other may under than their been '
        . 'was were no will would certain current law virginia code';

    /**
     * The similar bills of each of a session's bills: at most one from each earlier year, the most
     * alike.
     *
     * Bills are arrays of id, year, chamber, patron_id, title, summary, sections (a list of section
     * numbers), and, for past bills, eligible: whether it can be chosen. Those that can't still
     * count toward how rare a word is.
     *
     * @param list<array<string, mixed>> $bills The session's bills.
     * @param callable(): iterable<array<string, mixed>> $past Gives the earlier years' bills. It's
     *     called twice, so that they needn't all be in memory at once.
     *
     * @return array<int, list<array{similar_id: int, score: float}>> Bill ID => its similar bills,
     *     latest first.
     */
    public static function compute(array $bills, callable $past): array
    {
        // How many bills have each word, and amend each section.
        $total = 0;
        $words = [];
        $sections = [];
        $count = static function (array $bill) use (&$total, &$words, &$sections): void {
            $total++;
            foreach (self::words($bill['title']) + self::words($bill['summary']) as $word => $times) {
                $words[$word] = ($words[$word] ?? 0) + 1;
            }
            foreach (array_unique($bill['sections']) as $section) {
                $sections[$section] = ($sections[$section] ?? 0) + 1;
            }
        };
        foreach ($bills as $bill) {
            $count($bill);
        }
        foreach ($past() as $bill) {
            $count($bill);
        }
        $rarity = static fn(int $having): float => log($total / $having);
        $words = array_map($rarity, $words);
        $sections = array_map($rarity, $sections);

        // The session's bills, by each word of their summaries.
        $postings = [];
        foreach ($bills as $i => $bill) {
            if (self::comparable($bill)) {
                foreach (self::vector($bill['summary'], $words) as $word => $weight) {
                    $postings[$word][$i] = $weight;
                }
            }
        }

        // Bill ID => year => the best from that year.
        $best = [];
        foreach ($past() as $old) {
            if (!$old['eligible'] || !self::comparable($old)) {
                continue;
            }

            $scores = [];
            foreach (self::vector($old['summary'], $words) as $word => $weight) {
                foreach ($postings[$word] ?? [] as $i => $other_weight) {
                    $scores[$i] = ($scores[$i] ?? 0) + $weight * $other_weight;
                }
            }

            foreach ($scores as $i => $score) {
                $bill = $bills[$i];
                if ($score < self::FAIRLY_ALIKE || $old['year'] >= $bill['year']) {
                    continue;
                }
                $same_patron = $old['patron_id'] === $bill['patron_id'];
                if ($score < self::ALIKE && !$same_patron
                    && self::cosine(self::vector($old['title'], $words), self::vector($bill['title'], $words))
                        < self::TITLES_AGREE
                    && self::overlap($old['sections'], $bill['sections'], $sections) < self::SECTIONS_AGREE) {
                    continue;
                }

                // Where a year had several, as when one was filed in each chamber, the most alike,
                // then the same patron's, then the one from the same chamber.
                $score = min(1.0, round($score, 3));
                $rank = [$score, $same_patron, $old['chamber'] === $bill['chamber'], -$old['id']];
                if ($rank > ($best[$bill['id']][$old['year']]['rank'] ?? [])) {
                    $best[$bill['id']][$old['year']] = [
                        'rank' => $rank, 'similar_id' => $old['id'], 'score' => $score,
                    ];
                }
            }
        }

        return array_map(static function (array $years): array {
            krsort($years);
            return array_values(array_map(
                static fn(array $found): array => ['similar_id' => $found['similar_id'], 'score' => $found['score']],
                $years
            ));
        }, $best);
    }

    /**
     * Whether a bill says enough to be compared with others, and isn't a budget bill, all of which
     * are alike.
     */
    private static function comparable(array $bill): bool
    {
        return mb_strlen(trim(self::plain($bill['summary']))) >= self::SHORTEST_SUMMARY
            && stripos($bill['title'], 'budget bill') === false;
    }

    private static function plain(string $html): string
    {
        return html_entity_decode((string) preg_replace('/<[^>]+>/', ' ', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * The words of a title or summary (without plural endings), and its numbers, and how many times
     * each is in it.
     *
     * @return array<int|string, int>
     */
    private static function words(string $html): array
    {
        static $common = null;
        $common ??= array_flip(explode(' ', self::COMMON_WORDS));

        preg_match_all("/[a-z][a-z'-]+|\d[\d,.]*\d|\d/", mb_strtolower(self::plain($html)), $matches);
        $words = [];
        foreach ($matches[0] as $word) {
            if (isset($common[$word])) {
                continue;
            }
            if (strlen($word) > 6 && str_ends_with($word, 'ies')) {
                $word = substr($word, 0, -3) . 'y';
            } elseif (strlen($word) > 5 && str_ends_with($word, 'es')) {
                $word = substr($word, 0, -2);
            } elseif (strlen($word) > 4 && str_ends_with($word, 's')) {
                $word = substr($word, 0, -1);
            }
            $words[$word] = ($words[$word] ?? 0) + 1;
        }

        return $words;
    }

    /**
     * A title's or summary's words, weighted by how rare they are, as a vector of length 1.
     *
     * @param array<int|string, float> $rarity
     *
     * @return array<int|string, float>
     */
    private static function vector(string $html, array $rarity): array
    {
        $vector = [];
        $squares = 0;
        foreach (self::words($html) as $word => $times) {
            $weight = (1 + log($times)) * $rarity[$word];
            $vector[$word] = $weight;
            $squares += $weight ** 2;
        }
        $length = sqrt($squares);

        return $length > 0 ? array_map(static fn(float $weight): float => $weight / $length, $vector) : [];
    }

    /** How alike two vectors are, from 0 to 1. */
    private static function cosine(array $a, array $b): float
    {
        $sum = 0.0;
        foreach ($a as $word => $weight) {
            $sum += $weight * ($b[$word] ?? 0);
        }

        return $sum;
    }

    /**
     * How much of what two bills amend they both amend, from 0 to 1, with rarer sections counting
     * for more.
     *
     * @param list<string> $a
     * @param list<string> $b
     * @param array<int|string, float> $rarity
     */
    private static function overlap(array $a, array $b, array $rarity): float
    {
        $sum = static fn(array $sections): float
            => array_sum(array_map(static fn(string $section): float => $rarity[$section], $sections));
        $all = $sum(array_unique([...$a, ...$b]));

        return $all > 0 ? $sum(array_unique(array_intersect($a, $b))) / $all : 0.0;
    }

    /**
     * Choose the similar bills of each bill in a session, and store them in bills_similar, replacing
     * the session's.
     *
     * @return int How many bills have similar bills.
     */
    public static function save(int $session_id): int
    {
        $year = self::rows('SELECT year FROM sessions WHERE id = ?', [$session_id])[0]['year'] ?? null;
        if ($year === null) {
            throw new InvalidArgumentException('There is no session ' . $session_id . '.');
        }
        $past_sessions = array_column(
            self::rows('SELECT id FROM sessions WHERE year < ? ORDER BY id', [$year]),
            'id'
        );

        $similar = self::compute(self::load($session_id), static function () use ($past_sessions): Generator {
            foreach ($past_sessions as $past_session) {
                yield from self::load((int) $past_session);
            }
        });

        mysqli_begin_transaction($GLOBALS['db']);
        try {
            mysqli_execute_query($GLOBALS['db'], 'DELETE bills_similar FROM bills_similar
                JOIN bills ON bills.id = bills_similar.bill_id
                WHERE bills.session_id = ?', [$session_id]);

            $insert = mysqli_prepare($GLOBALS['db'], 'INSERT INTO bills_similar
                (bill_id, similar_id, score, date_created) VALUES (?, ?, ?, NOW())');
            foreach ($similar as $bill_id => $list) {
                foreach ($list as $found) {
                    $insert->bind_param('iid', $bill_id, $found['similar_id'], $found['score']);
                    $insert->execute();
                }
            }
            mysqli_commit($GLOBALS['db']);
        } catch (Throwable $e) {
            mysqli_rollback($GLOBALS['db']);
            throw $e;
        }

        return count($similar);
    }

    /**
     * A session's House and Senate bills (not its resolutions), as compute() takes them.
     *
     * A bill that became law can't be chosen, since a later bill like it isn't another try at it.
     * Neither can one that carried on into another session (from an even year to the next, or into a
     * special session the same year), where it has the same number and patron: it's the same bill,
     * which that session's record of it stands for.
     *
     * @return list<array<string, mixed>>
     */
    private static function load(int $session_id): array
    {
        $sections = [];
        foreach (self::rows('SELECT DISTINCT n.bill_id, n.section_number
                FROM bills_section_numbers n
                JOIN bills b ON b.id = n.bill_id
                WHERE b.session_id = ?', [$session_id]) as $row) {
            $sections[$row['bill_id']][] = $row['section_number'];
        }

        return array_map(
            static fn(array $row): array => [
                'id' => (int) $row['id'],
                'year' => (int) $row['year'],
                'chamber' => $row['chamber'],
                'patron_id' => (int) $row['chief_patron_id'],
                'title' => (string) $row['catch_line'],
                'summary' => (string) $row['summary'],
                'sections' => $sections[$row['id']] ?? [],
                'eligible' => $row['outcome'] !== 'passed' && !$row['carried_on'],
            ],
            self::rows('SELECT b.id, s.year, b.chamber, b.chief_patron_id, b.catch_line, b.summary, b.outcome,
                    EXISTS (
                        SELECT 1
                        FROM bills AS later
                        JOIN sessions AS later_session ON later_session.id = later.session_id
                        WHERE later.number = b.number
                            AND later.chief_patron_id = b.chief_patron_id
                            AND later_session.date_started > s.date_started
                            AND (later_session.year = s.year
                                OR (s.year % 2 = 0 AND later_session.year = s.year + 1))
                    ) AS carried_on
                FROM bills b
                JOIN sessions s ON s.id = b.session_id
                WHERE b.session_id = ? AND (b.number LIKE "hb%" OR b.number LIKE "sb%")', [$session_id])
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(string $sql, array $params): array
    {
        $result = mysqli_execute_query($GLOBALS['db'], $sql, $params);
        if ($result === false) {
            throw new RuntimeException('Could not read bills: ' . mysqli_error($GLOBALS['db']));
        }

        return $result->fetch_all(MYSQLI_ASSOC);
    }
}
