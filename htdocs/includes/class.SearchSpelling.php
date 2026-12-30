<?php

/**
 * Corrects the spelling of a search ("Did you mean..."), from the words that bills' titles, tags, and
 * legislators' names have: Manticore's spelling index (see deploy/manticore.conf and docs/search.md).
 *
 * A word is corrected only if hardly anything has it, and far more has a word that's nearly the
 * same, since bills have many rare words that aren't misspelled ("quahog").
 */
class SearchSpelling
{
    /** A word that more bills (or passages of video) than this have isn't misspelled. */
    private const int RARE = 5;

    /** How many times as many bills must have the correction as have the word. */
    private const int COMMONER = 20;

    /** Shorter words than this aren't corrected, since too many words are nearly the same. */
    private const int SHORTEST = 4;

    /** Nor are shorter ones than this, if anything at all has them ("swine" isn't "wine"). */
    private const int SHORTEST_FOUND = 7;

    /** From this length, one that nothing has may differ from its correction by two letters, not one. */
    private const int LONG = 8;

    /** Only this many of a search's words are looked up. */
    private const int MOST_WORDS = 8;

    /** Words that are Manticore's operators, if capitalized. */
    private const array OPERATORS = ['NEAR', 'NOTNEAR', 'MAYBE', 'SENTENCE', 'PARAGRAPH', 'ZONE', 'ZONESPAN', 'REGEX'];

    /**
     * A search with its misspelled words corrected, and all else (such as quotation marks) as it was.
     *
     * @return string|null Null if there's nothing to correct, or the search engine can't be reached
     */
    public static function correct(string $q): ?string
    {
        // The words, without those marked to be found exactly (=), or as fields (@) or with
        // wildcards (*), and those that are part of something with a number in it.
        if (!mb_check_encoding($q, 'UTF-8')) {
            return null;
        }
        preg_match_all('/(?<![\p{L}\p{N}=@!*])\p{L}{' . self::SHORTEST . ',}(?![\p{L}\p{N}*])/u', $q, $matches);
        $words = array_diff(array_unique($matches[0]), self::OPERATORS);
        $words = array_slice(array_unique(array_map(mb_strtolower(...), $words)), 0, self::MOST_WORDS);
        if ($words === []) {
            return null;
        }

        $search = SearchServer::connect();
        if ($search === null) {
            return null;
        }
        $corrections = [];
        try {
            $people = self::counts($search, $words, 'people');
            $bills = self::counts($search, $words, 'bills');
            $videos = self::counts($search, $words, 'videos');
            foreach ($words as $word) {
                $found = ($bills[$word] ?? 0) + ($videos[$word] ?? 0);
                if ($found > self::RARE || ($people[$word] ?? 0) > 0) {
                    continue;
                }
                $correction = self::correction($search, $word, $found);
                if ($correction !== null) {
                    $corrections[$word] = $correction;
                }
            }
        } catch (mysqli_sql_exception) {
            // Such as before the spelling index is first built.
            return null;
        } finally {
            $search->close();
        }
        if ($corrections === []) {
            return null;
        }

        return preg_replace_callback('/(?<![\p{L}\p{N}=@!*])\p{L}+(?![\p{L}\p{N}*])/u', static function (array $match) use ($corrections): string {
            $word = $match[0];
            $correction = $corrections[mb_strtolower($word)] ?? null;
            if ($correction === null || in_array($word, self::OPERATORS, true)) {
                return $word;
            }
            return mb_strtoupper(mb_substr($word, 0, 1)) === mb_substr($word, 0, 1) ? mb_ucfirst($correction) : $correction;
        }, $q);
    }

    /**
     * What a word that this many bills have was probably meant to be, or null.
     */
    private static function correction(mysqli $search, string $word, int $found): ?string
    {
        if ($found > 0 && mb_strlen($word) < self::SHORTEST_FOUND) {
            return null;
        }
        $edits = $found === 0 && mb_strlen($word) >= self::LONG ? 2 : 1;
        $result = $search->query("CALL SUGGEST('" . $search->real_escape_string($word) . "', 'spelling', "
            . '25 AS limit, 2 AS max_edits)');

        // The one with the fewest differences, and, of those, the commonest.
        $best = null;
        foreach ($result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [] as $suggestion) {
            $distance = self::distance($word, $suggestion['suggest']);
            $rank = [-$distance, (int) $suggestion['docs']];
            if ($distance > 0 && $distance <= $edits
                && !preg_match('/\d/', $suggestion['suggest'])
                && $suggestion['docs'] >= max(1, self::COMMONER * $found)
                && $rank > ($best['rank'] ?? [])) {
                $best = ['rank' => $rank, 'word' => $suggestion['suggest']];
            }
        }

        return $best['word'] ?? null;
    }

    /** How many letters differ between two words, counting two that are swapped as one. */
    private static function distance(string $a, string $b): int
    {
        for ($i = 0; $i < strlen($a) - 1; $i++) {
            if ($a[$i] !== $a[$i + 1] && substr($a, 0, $i) . $a[$i + 1] . $a[$i] . substr($a, $i + 2) === $b) {
                return 1;
            }
        }

        return levenshtein($a, $b);
    }

    /**
     * How many of an index's documents have each word, in any of its forms.
     *
     * @param list<string> $words
     *
     * @return array<string, int>
     */
    private static function counts(mysqli $search, array $words, string $index): array
    {
        $result = $search->query("CALL KEYWORDS('" . $search->real_escape_string(implode(' ', $words)) . "', '"
            . $index . "', 1 AS stats)");
        $counts = [];
        foreach ($result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [] as $row) {
            $word = $row['tokenized'];
            $counts[$word] = max($counts[$word] ?? 0, (int) $row['docs']);
        }

        return $counts;
    }
}
