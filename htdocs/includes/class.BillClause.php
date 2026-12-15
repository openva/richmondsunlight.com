<?php

/**
 * What a bill would do, in a few plain words, for posts about it on Bluesky (see BillPosts and
 * docs/bluesky.md): the words that follow "a bill to," as in "The Senate passed SB 2, a bill to
 * create paid family and medical leave, 21–19." LIS's catch lines ("Paid family & med. leave
 * insurance program; definitions, notice") are written for an index, not for reading.
 *
 * A language model writes each bill's clause once, from its catch line and summary alone, and it's
 * checked (check()) before it's stored: it must be short, plain, and one phrase, and may use no
 * number that isn't in the bill's summary, and no bill number. One that fails gets one retry, and a
 * bill whose clause fails twice has none, so its posts use the catch line. A clause is written
 * again when the bill's catch line or summary changes (as when a substitute is adopted).
 *
 * A clause is written when its bill is about to be posted (ensure(), by BillPosts::describe()),
 * not ahead of time for every bill, and stored with the post, in bluesky_posts, so that the bill's
 * later posts use it too. rs-machine copies this file from this repo's deploy branch.
 */
class BillClause
{
    /** The model, as for days' briefs and posts. */
    public const MODEL = DayBrief::MODEL;

    /** The longest a clause may be, in characters. */
    public const MAX_LENGTH = 120;

    /** How much of a bill's summary the model is given, in characters. */
    private const int SUMMARY_LENGTH = 2000;

    /** Bill numbers, as people write them ("HB 341," "SJR 12"). */
    private const string BILL = '/\b(?:HB|SB|HJR?|SJR?|HR|SR)\s*\d+\b/i';

    /** Legislative and statutory jargon, which a clause must put in plain words. */
    private const string JARGON = '/§|\bCode of Virginia\b|\bsubdivision\b|\bsubsection\b|\bchapter \d|\bengross|\brerefer|\bpassed by indefinitely|\btabled?\b|\bmutatis mutandis\b|\bhereof\b|\bheretofore\b/i';

    /**
     * Clauses to use instead of the stored ones (for replaying a session against a database that
     * hasn't any), by bill ID; or null, to use the stored ones.
     */
    private static ?array $preset = null;

    /**
     * Run a prepared query, and return all of its rows (none, if it fails, as it does before
     * bluesky_posts has its clause columns).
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
     * What a bill is, in the words that come before "to" and its clause: a "bill," a
     * "constitutional amendment," or a "resolution."
     *
     * @param string $number ("hb1", "hj1")
     * @param string $catch_line
     * @return string
     */
    public static function noun(string $number, string $catch_line): string
    {
        if (preg_match('/^[hs]j/i', $number) && preg_match('/^\s*Constitutional amendment\b/i', $catch_line)) {
            return 'constitutional amendment';
        }

        return preg_match('/^[hs][jr]/i', $number) ? 'resolution' : 'bill';
    }

    /**
     * What the model is told about a bill.
     *
     * @param array $bill With number, catch_line, and summary (LIS's HTML)
     * @return array number, noun, catch_line, and summary, as plain text
     */
    public static function input(array $bill): array
    {
        $plain = fn(?string $html) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(
            strip_tags(str_replace(['<br>', '<br />', '</p>'], ' ', (string) $html)),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        )));
        $summary = $plain($bill['summary'] ?? '');
        if (mb_strlen($summary) > self::SUMMARY_LENGTH) {
            $summary = preg_replace('/\s+\S*$/u', '', mb_substr($summary, 0, self::SUMMARY_LENGTH)) . '…';
        }

        return [
            'number' => mb_strtoupper(preg_replace('/^([a-z]+)/i', '$1 ', (string) $bill['number'])),
            'noun' => self::noun((string) $bill['number'], (string) $bill['catch_line']),
            'catch_line' => $plain($bill['catch_line']),
            'summary' => $summary,
        ];
    }

    /**
     * The fingerprint of what a clause is written from, so that it's written again when that
     * changes. (Not a cryptographic hash, which this needn't be: 32 hex characters, like the md5 it
     * replaced.)
     */
    public static function hash(array $input): string
    {
        return hash('xxh128', $input['catch_line'] . "\n" . $input['summary']);
    }

    /**
     * The prompt.
     *
     * @param array $input From input()
     * @return string
     */
    public static function prompt(array $input): string
    {
        return 'A post on Bluesky will say what the Virginia General Assembly did with a ' . $input['noun']
            . ', like this: "The Senate passed ' . $input['number'] . ', a ' . $input['noun'] . " to …\". Write the words"
            . ' that follow "to": a short phrase, under ' . (self::MAX_LENGTH - 20) . ' characters, that tells a'
            . " general reader what the " . $input['noun'] . " would do. Use only its title and summary below. Don't add anything"
            . " from outside knowledge.\n\n"
            . "Rules:\n"
            . "- Begin with a verb, in plain everyday words (e.g. \"create paid family and medical leave,\" \"ban the sale of assault weapons,\" \"let counties and cities hold referendums on school sales taxes\").\n"
            . "- Say what matters most about it. Leave out definitions, reports, effective dates, and other details.\n"
            . "- Say what it would do, neutrally. Don't say whether it's good or bad, or characterize it or anyone else.\n"
            . "- No legislative or legal jargon, no Code section numbers, and no abbreviations that a general reader wouldn't know.\n"
            . "- Use no numbers that aren't in the summary, and no bill numbers.\n"
            . "- Write only the phrase, in plain text: no \"to\" before it, no period after it, and no quotation marks.\n\n"
            . 'Title: ' . $input['catch_line'] . "\n"
            . 'Summary: ' . ($input['summary'] !== '' ? $input['summary'] : '(none)');
    }

    /**
     * A clause as the model wrote it, tidied: without surrounding quotation marks, a "to" before
     * it, or a period after it, and with curly apostrophes.
     */
    public static function normalize(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        $text = trim($text, " \"'“”‘’");
        $text = preg_replace('/^(?:a (?:bill|resolution|constitutional amendment) )?to\s+/i', '', $text);
        // Apostrophes as the rest of the post has them ("state’s").
        $text = preg_replace("/(\\p{L})'(\\p{L})/u", '$1’$2', $text);
        return rtrim($text, ' .');
    }

    /**
     * What's wrong with a clause, if anything.
     *
     * @param string $clause From normalize()
     * @param array $input From input()
     * @return string[] The problems, to show the model (none, if it's fine)
     */
    public static function check(string $clause, array $input): array
    {
        if ($clause === '') {
            return ['It is empty.'];
        }
        $problems = [];
        if (DayBrief::length($clause) > self::MAX_LENGTH) {
            $problems[] = 'It is too long: it must be under ' . self::MAX_LENGTH . ' characters.';
        }
        if (!preg_match('/^\p{Ll}/u', $clause)) {
            $problems[] = 'It must begin with a verb, in lowercase.';
        }
        if (preg_match('/[.!?;:](?:\s|$)|\n/u', $clause)) {
            $problems[] = 'It must be one short phrase, not sentences.';
        }
        if (preg_match('/https?:|www\.|[*#_`\[\]"“”]/u', $clause)) {
            $problems[] = 'It must be plain text, with no formatting, links, or quotation marks.';
        }
        if (preg_match(self::JARGON, $clause, $m)) {
            $problems[] = 'It says "' . $m[0] . '": it must use plain words instead.';
        }
        if (preg_match(self::BILL, $clause, $m)) {
            $problems[] = 'It names ' . $m[0] . ': it must name no bills.';
        }
        preg_match_all('/\d+/', $input['catch_line'] . ' ' . $input['summary'], $numbers);
        $known = array_flip($numbers[0]);
        preg_match_all('/\d+/', $clause, $used);
        foreach (array_unique($used[0]) as $number) {
            if (!isset($known[$number])) {
                $problems[] = 'The number ' . $number . ' is not in the summary.';
            }
        }

        return $problems;
    }

    /**
     * Write a bill's clause: ask the model, check what it writes, and if that has problems, ask it
     * once more, telling it what they are.
     *
     * @param array $input From input()
     * @param callable $complete Asks the model: takes the messages, returns its text (or null)
     * @return array clause (or null, if none passed its checks), draft (the last written), and
     *               problems (with the draft; none, if it passed)
     */
    public static function write(array $input, callable $complete): array
    {
        $messages = [
            ['role' => 'system', 'content' => 'You describe bills in the Virginia General Assembly in a few plain, accurate, neutral words, from their official summaries.'],
            ['role' => 'user', 'content' => self::prompt($input)],
        ];
        $draft = null;
        $problems = ['Nothing was written.'];
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $text = $complete($messages);
            if ($text === null) {
                break;
            }
            $draft = self::normalize($text);
            $problems = self::check($draft, $input);
            if (count($problems) === 0) {
                break;
            }
            $messages[] = ['role' => 'assistant', 'content' => $text];
            $messages[] = ['role' => 'user', 'content' => "That doesn't follow the rules:\n- "
                . implode("\n- ", $problems) . "\nPlease write it again, following the rules."];
        }

        return [
            'clause' => $draft !== null && count($problems) === 0 ? $draft : null,
            'draft' => $draft,
            'problems' => $problems,
        ];
    }

    /**
     * The clauses that bills' posts have had, from the latest post about each one that has a
     * clause_hash (that is, whose clause was written, whether or not it passed its checks), with
     * the bills' catch lines and summaries, to tell whether they've changed since.
     *
     * @param array $bill_ids
     * @return array By bill ID: input (from input()), and the post's clause and clause_hash (null,
     *               if no post has one)
     */
    private static function stored(array $bill_ids): array
    {
        $ids = implode(',', array_map(intval(...), $bill_ids));
        $stored = [];
        foreach (self::rows('SELECT id, number, catch_line, summary FROM bills WHERE id IN (' . $ids . ')') as $row) {
            $stored[(int) $row['id']] = ['input' => self::input($row), 'clause' => null, 'clause_hash' => null];
        }
        foreach (self::rows('SELECT bill_id, clause, clause_hash
                FROM bluesky_posts
                WHERE kind = "bill" AND bill_id IN (' . $ids . ') AND clause_hash IS NOT NULL
                ORDER BY id DESC') as $row) {
            $id = (int) $row['bill_id'];
            if (isset($stored[$id]) && $stored[$id]['clause_hash'] === null) {
                $stored[$id]['clause'] = $row['clause'];
                $stored[$id]['clause_hash'] = $row['clause_hash'];
            }
        }

        return $stored;
    }

    /**
     * The clauses of bills that are about to be posted: each one's from an earlier post about it,
     * if it has had one since its catch line and summary last changed, or else written now. A
     * clause is written only when its bill is to be posted (a hundred or so a session), not for
     * every bill, and it's stored with the post (in bluesky_posts' clause and clause_hash), which
     * rs-machine records.
     *
     * A bill whose clause fails its checks has none (and its post uses its catch line), and it isn't
     * asked for again until the bill changes. One that the model can't be asked about has none
     * either, and no clause_hash, so it's asked for the next time the bill is posted.
     *
     * @param array $bill_ids
     * @param callable $complete Asks the model (see write())
     * @return array By bill ID: clause (or null), clause_hash (null if the model couldn't be
     *               asked), written (whether it was written now, rather than reused), draft (what
     *               the model wrote, if it failed its checks), and problems
     */
    public static function ensure(array $bill_ids, callable $complete): array
    {
        if (count($bill_ids) === 0) {
            return [];
        }
        if (self::$preset !== null) {
            $preset = self::for_bills($bill_ids);
            $clauses = [];
            foreach ($bill_ids as $id) {
                $clauses[$id] = ['clause' => $preset[$id] ?? null, 'clause_hash' => null, 'written' => false,
                    'draft' => null, 'problems' => []];
            }
            return $clauses;
        }
        $clauses = [];
        foreach (self::stored($bill_ids) as $id => $bill) {
            $hash = self::hash($bill['input']);
            if ($bill['clause_hash'] === $hash) {
                $clauses[$id] = ['clause' => $bill['clause'], 'clause_hash' => $hash, 'written' => false,
                    'draft' => null, 'problems' => []];
                continue;
            }
            $written = self::write($bill['input'], $complete);
            $clauses[$id] = [
                'clause' => $written['clause'],
                'clause_hash' => $written['draft'] !== null ? $hash : null,
                'written' => true,
                'draft' => $written['clause'] === null ? $written['draft'] : null,
                'problems' => $written['clause'] === null ? $written['problems'] : [],
            ];
        }

        return $clauses;
    }

    /**
     * Each bill's clause, for those that have one, from its latest post, if the bill hasn't changed
     * since.
     *
     * @param array $bill_ids
     * @return array By bill ID
     */
    public static function for_bills(array $bill_ids): array
    {
        if (self::$preset !== null) {
            return array_intersect_key(self::$preset, array_flip($bill_ids));
        }
        if (count($bill_ids) === 0) {
            return [];
        }
        $clauses = [];
        foreach (self::stored($bill_ids) as $id => $bill) {
            if ($bill['clause'] !== null && $bill['clause_hash'] === self::hash($bill['input'])) {
                $clauses[$id] = $bill['clause'];
            }
        }

        return $clauses;
    }

    /**
     * Use these clauses instead of the stored ones (as when replaying a session against a database
     * without them), or the stored ones again (null).
     *
     * @param array|null $clauses By bill ID
     * @return void
     */
    public static function preset(?array $clauses): void
    {
        self::$preset = $clauses;
    }
}
