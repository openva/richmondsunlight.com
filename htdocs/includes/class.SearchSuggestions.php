<?php

/**
 * What's suggested as somebody types in a search box (/search/suggest/, for js/search-suggest.js):
 * bills, by number; legislators, committees, and subjects, each a link to its page; and tags, each
 * a search for it. See docs/search.md.
 *
 * All but bills and subjects are from Manticore's suggestions index (deploy/manticore.conf), which
 * has their names and addresses, so the database isn't needed for them.
 */
class SearchSuggestions
{
    /** The most of each kind that are suggested, by its number in the index, with its name. */
    private const array KINDS = [
        1 => ['Legislator', 3],
        2 => ['Committee', 2],
        3 => ['Search', 5],
    ];

    private const int MOST_BILLS = 5;
    private const int MOST_SUBJECTS = 2;

    /** Longer searches than this aren't names of anything. */
    private const int LONGEST = 60;

    /**
     * Suggestions for what's been typed so far, each with its kind and label, and the address of
     * its page, unless it's a search.
     *
     * @return list<array{kind: string, label: string, url?: string}>
     */
    public static function find(string $typed): array
    {
        if (!mb_check_encoding($typed, 'UTF-8') || mb_strlen($typed) > self::LONGEST) {
            return [];
        }
        $typed = mb_strtolower(trim($typed));
        if (preg_match('/^([hs][bjr])\s*([0-9]{1,4})$/D', $typed, $bill)) {
            return self::bills($bill[1] . $bill[2]);
        }

        // Every legislator is a delegate or a senator, so that says nothing about which is meant.
        $typed = preg_replace('/^(?:sen|senator|del|delegate)\b\.?\s+/', '', $typed);
        preg_match_all('/[\p{L}\p{N}]+/u', $typed, $matches);
        $words = $matches[0];

        // The last word is probably unfinished, but one letter is too little to go by.
        if ($words !== [] && mb_strlen(end($words)) < 2) {
            array_pop($words);
        }
        if ($words === []) {
            return [];
        }

        $indexed = self::indexed($words);

        return [
            ...$indexed[1] ?? [],
            ...$indexed[2] ?? [],
            ...self::subjects($words),
            ...$indexed[3] ?? [],
        ];
    }

    /**
     * This session's bills whose numbers begin with this, the shortest numbers first.
     *
     * @return list<array{kind: string, label: string, url: string}>
     */
    private static function bills(string $number): array
    {
        $db = new Database()->connect_mysqli();
        if ($db === false) {
            return [];
        }
        $result = mysqli_execute_query($GLOBALS['db'], 'SELECT number, catch_line
            FROM bills
            WHERE session_id = ? AND number LIKE ?
            ORDER BY LENGTH(number), number
            LIMIT ' . self::MOST_BILLS, [SESSION_ID, $number . '%']);

        return array_map(static fn(array $bill): array => [
            'kind' => 'Bill',
            'label' => mb_strtoupper((string) $bill['number']) . ': ' . $bill['catch_line'],
            'url' => '/bill/' . SESSION_YEAR . '/' . $bill['number'] . '/',
        ], $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : []);
    }

    /**
     * The subjects whose names have all of the words (or words that begin with them).
     *
     * @param list<string> $words
     *
     * @return list<array{kind: string, label: string, url: string}>
     */
    private static function subjects(array $words): array
    {
        $found = [];
        foreach (Subjects::SUBJECTS as $slug => $subject) {
            foreach ($words as $word) {
                if (!preg_match('/(?<![\p{L}\p{N}])' . $word . '/iu', (string) $subject['name'])) {
                    continue 2;
                }
            }
            $found[] = ['kind' => 'Subject', 'label' => $subject['name'], 'url' => '/bills/subject/' . $slug . '/'];
        }

        return array_slice($found, 0, self::MOST_SUBJECTS);
    }

    /**
     * What the index has whose names have all of the words, the last of which may be unfinished:
     * those whose names start as typed, then the most popular (a legislator serving now, or a tag
     * that many bills have).
     *
     * @param list<string> $words
     *
     * @return array<int, list<array{kind: string, label: string, url?: string}>> By KINDS's keys.
     */
    private static function indexed(array $words): array
    {
        $search = SearchServer::connect();
        if ($search === null) {
            return [];
        }

        $start = '"^' . implode(' ', $words) . '*"';
        $all = implode(' ', $words) . '*';
        $found = [];
        try {
            foreach (self::KINDS as $id => [$kind, $most]) {
                $rows = [];
                foreach ([$start, $all] as $query) {
                    $result = $search->query("SELECT id, label, url FROM suggestions
                        WHERE MATCH('" . $search->real_escape_string($query) . "') AND kind = " . $id . '
                        ORDER BY popularity DESC, label ASC LIMIT ' . $most);
                    $rows += array_column($result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [], null, 'id');
                }
                foreach (array_slice($rows, 0, $most) as $row) {
                    $found[$id][] = ['kind' => $kind, 'label' => $row['label']]
                        + ($row['url'] !== '' ? ['url' => $row['url']] : []);
                }
            }
        } catch (mysqli_sql_exception) {
            // Such as before the index is first built.
            return [];
        } finally {
            $search->close();
        }

        return $found;
    }
}
