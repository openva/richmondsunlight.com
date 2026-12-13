<?php

/**
 * A day's brief: a few sentences about what the General Assembly did on a day, written by a
 * language model from the day's records alone (its summary, its highlights, and the news about
 * them), and checked against them before it's shown. See docs/minutes-replacement.md.
 *
 * rs-machine's cron/day_briefs.php writes them, the morning after each day, with write(), and
 * stores them in day_briefs. A brief that fails its checks is stored, but never shown; the day's
 * page shows its summary instead. The API serves the brief with the day (Day::record_for_api()).
 *
 * rs-machine and rs-api copy this file from this repo's deploy branch.
 */
class DayBrief
{
    /** The model, as for bills' narratives (rs-machine's cron/bills_status_narratives.php). */
    public const MODEL = 'gpt-6-luna';

    /** How many news stories the model is told about. */
    private const int NEWS = 5;

    /** The longest brief that's acceptable, in characters. */
    private const int MAX_LENGTH = 1200;

    /** How many sentences a brief may have. */
    private const int MIN_SENTENCES = 2;
    private const int MAX_SENTENCES = 5;

    /** Bill numbers, as people write them ("HB 341," "SJR 12"). */
    private const string BILL = '/\b(HB|SB|HJR?|SJR?|HR|SR)\s*(\d+)\b/i';

    /** Tallies ("45–52," "45-52," "45 to 52"). */
    private const string TALLY = '/\b(\d{1,3})\s*(?:–|—|-|to)\s*(\d{1,3})\b/u';

    /**
     * Highlights' reasons that the model isn't told: how long a bill was discussed, and by how
     * many legislators, which are measured from the video's chyrons, and aren't reliable enough
     * to publish.
     */
    private const string UNTOLD = '/minutes? of discussion|legislators spoke/i';

    /** Legislative jargon, which a brief must put in plain words. */
    private const string JARGON = '/\b(?:laid|laying|lay) (?:it )?on the table|\btabled\b|passed by indefinitely|passing by indefinitely|\brerefer|\bengross|\breported (?:out|from|with)|\breporting\b/i';

    /** How long something took, which a brief mustn't say. */
    private const string DURATION = '/\b(?:minutes?|hours?)\b/i';

    /**
     * Run a prepared query, and return all of its rows (none, if it fails, as it does before
     * day_briefs exists).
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
     * A bill's number, as people write it: "hb341" is "HB 341," and "hj12" is "HJ 12."
     */
    private static function number(string $number): string
    {
        return mb_strtoupper(preg_replace('/^([a-z]+)/', '$1 ', $number));
    }

    /**
     * A bill's number, reduced for comparison: "HB 341," "hb341," and "HJR 12" (as "hj12").
     */
    private static function key(string $prefix, string $digits): string
    {
        return substr(strtolower($prefix), 0, 2) . (int) $digits;
    }

    /**
     * What the model is told about a day: only what's in its record.
     *
     * @param array $day From Day::record_for_api()
     * @return array|null date, summary, highlights, and news; or null if the day has no
     *                    highlights (and so needs no brief)
     */
    public static function input(array $day): ?array
    {
        if (empty($day['highlights'])) {
            return null;
        }

        $highlights = [];
        foreach ($day['highlights'] as $highlight) {
            $vote = $highlight['action']['vote'] ?? null;
            $chamber = $highlight['chamber'] !== null ? ucfirst($highlight['chamber']) : null;
            $patron = $highlight['bill']['patron']['name'] ?? null;
            $highlights[] = [
                'bill' => self::number($highlight['bill']['number']),
                'title' => $highlight['bill']['catch_line'],
                // "Del. Wendell Walker," without "(R-Lynchburg)."
                'patron' => $patron !== null ? trim(preg_replace('/\s*\([^)]*\)\s*$/', '', $patron)) : null,
                'chamber' => $chamber,
                'action' => $highlight['action']['text'],
                'plainly' => self::plainly($highlight['action'], $chamber),
                'where' => $highlight['action']['where'] ?? null,
                'vote' => $vote === null ? null : ($vote['voice'] ? 'voice vote' : $vote['yes'] . '–' . $vote['no']),
                'reasons' => array_values(array_filter($highlight['reasons'],
                    fn($reason) => !preg_match(self::UNTOLD, $reason))),
            ];
        }

        // News about the highlights only: the model knows what happened to them that day, but not
        // to the day's other bills.
        $highlighted = array_column($highlights, 'bill');
        $news = [];
        foreach ($day['news'] ?? [] as $story) {
            $bills = array_values(array_intersect(
                array_map(fn($bill) => self::number($bill['number']), $story['bills']),
                $highlighted
            ));
            if (count($bills) > 0 && count($news) < self::NEWS) {
                $news[] = ['title' => $story['title'], 'publication' => $story['publication'], 'bills' => $bills];
            }
        }

        return [
            'date' => date('l, F j, Y', strtotime($day['date'])),
            'summary' => Day::summary($day),
            'highlights' => $highlights,
            'news' => $news,
        ];
    }

    /**
     * What was done to a bill, in plain words ("A subcommittee recommended killing it"), for an
     * action whose official wording ("Subcommittee recommends laying on the table") means little
     * to most people; or null, for any other.
     *
     * @param array $action A highlight's action: its text, type, and outcome
     * @param string|null $chamber
     * @return string|null
     */
    public static function plainly(array $action, ?string $chamber): ?string
    {
        $text = (string) $action['text'];
        $changed = preg_match('/substitute|amendment/i', $text) ? ' with changes' : '';
        $sent = preg_match('/\b(?:re)?refer(?:red|ring) to (?:the )?(?:Committee (?:on|for) )?(.+?)(?=\s*\(|\s+by\b|$)/i', $text, $m)
            ? ' and sending it to ' . $m[1] : '';
        $house = $chamber ?? 'chamber';

        switch ($action['type'] ?? null) {
            case 'subcommittee':
                $what = match ($action['outcome'] ?? null) {
                    'advanced' => 'approving it' . $changed . $sent,
                    'incorporated' => 'folding it into another bill',
                    'stopped' => preg_match('/continu/i', $text)
                        ? 'putting it off until next year, which ends it for this year'
                        : (preg_match('/strik/i', $text) ? 'dropping it' : 'killing it'),
                    default => null,
                };
                return $what === null ? null : 'A ' . $house . ' subcommittee recommended ' . $what . '.';
            case 'committee':
                $sent = $sent !== '' ? str_replace('sending', 'sent', $sent) : '';
                $what = match ($action['outcome'] ?? null) {
                    'advanced' => 'approved it' . $changed . $sent,
                    'stopped' => preg_match('/^Continued/i', $text)
                        ? 'put it off until next year, which ends it for this year'
                        : (preg_match('/^Stricken/i', $text) ? 'dropped it' : 'killed it'),
                    default => null,
                };
                return $what === null ? null : 'A ' . $house . ' committee ' . $what . '.';
            case 'passed':
                return 'The ' . $house . ' passed it.';
            case 'failed':
                return 'The ' . $house . ' defeated it.';
        }
        return null;
    }

    /**
     * A fingerprint of what the model is told, so that a brief is rewritten only if that changes.
     */
    public static function hash(array $input): string
    {
        return hash('sha256', json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * The prompt.
     *
     * @param array $input From input()
     * @return string
     */
    public static function prompt(array $input): string
    {
        return 'Write a brief account, of three to five sentences, of what the Virginia General Assembly did on '
            . $input['date'] . ', for a general reader. Use only the facts below. Do not add anything from'
            . " outside knowledge: no background, no context, and no predictions.\n\n"
            . "Rules:\n"
            . "- Lead with the most important events. Tell of two to four of the bills that matter most, rather than listing many.\n"
            . "- Readers won't know a bill by its number, so say what each one is about, in everyday words, from its title below, and who its patron is (e.g. \"Del. Jane Doe's bill to share the plastic bag tax with towns (HB 341)\"). Don't copy the title, and don't say more about the bill than its title does. Write its number as it is below (e.g. \"HB 341\").\n"
            . "- Say what happened in plain words, as \"In plain words\" puts it, if it's given: a committee \"killed\" a bill, not \"laid it on the table\" or \"passed it by indefinitely.\" Don't use legislative jargon, such as \"reported,\" \"rereferred,\" \"engrossed,\" or \"tabled.\"\n"
            . "- If you give a vote's tally, write it exactly as it's given below (e.g. \"45–52\"). Don't give any other numbers, except ones that appear below.\n"
            . "- Don't say how long anything was discussed, or how many legislators spoke.\n"
            . "- Describe a vote as close or as along party lines only if the facts below say so.\n"
            . "- Write plainly and neutrally. Don't characterize bills or legislators, or speculate about motives.\n"
            . "- Write one paragraph of plain text: no headings, lists, links, or formatting, and no dates.\n\n"
            . self::facts($input);
    }

    /**
     * The facts of a day, as the model is told them, after its instructions.
     *
     * @param array $input From input()
     * @return string
     */
    public static function facts(array $input): string
    {
        $lines = [];
        foreach ($input['highlights'] as $i => $h) {
            $lines[] = ($i + 1) . '. ' . $h['bill'] . ': ' . $h['title'] . "\n"
                . ($h['patron'] !== null ? '   Its patron: ' . $h['patron'] . "\n" : '')
                . '   What happened, ' . ($h['where'] !== null ? 'in the ' . $h['where'] : 'on the ' . ($h['chamber'] ?? 'chamber') . ' floor')
                . ', in the official wording: ' . $h['action'] . ($h['vote'] !== null ? ', ' . $h['vote'] : '') . "\n"
                . ($h['plainly'] !== null ? '   In plain words: ' . $h['plainly'] . "\n" : '')
                . (count($h['reasons']) > 0 ? '   Why it stands out: ' . implode('; ', $h['reasons']) . "\n" : '');
        }
        $news = [];
        foreach ($input['news'] as $story) {
            $news[] = '- "' . $story['title'] . '" (' . $story['publication'] . '), about ' . implode(', ', $story['bills']);
        }

        return 'The day in numbers: ' . implode(' ', $input['summary']) . "\n\n"
            . "The day's most notable bills, most notable first:\n" . implode('', $lines)
            . (count($news) > 0 ? "\nNews coverage:\n" . implode("\n", $news) . "\n" : '');
    }

    /**
     * How many sentences a text has. A period doesn't end one when it ends a title ("Del.,"
     * "Sen."), an initial ("Lashrecse D. Aird"), or an abbreviation with periods inside it
     * ("U.S.") that a lowercase word follows.
     */
    public static function sentences(string $text): int
    {
        $text = preg_replace(
            '/\b(?:Del|Sen|Gov|Lt|Atty|Gen|Rep|Rev|Dr|Mr|Mrs|Ms|Jr|Sr|St|No|Va)\.(?=\s)'
                . '|\b\p{Lu}\.(?=\s+\p{Lu})'
                . '|\b(?:\p{L}\.){2,}(?=\s+\p{Ll})/u',
            '',
            $text
        );
        return preg_match_all('/[.!?]["”’)]*(?=\s|$)/u', $text);
    }

    /**
     * How long a text is, in characters as people count them (graphemes, as Bluesky counts them:
     * an emoji with a modifier is one).
     */
    public static function length(string $text): int
    {
        $length = function_exists('grapheme_strlen') ? grapheme_strlen($text) : false;
        return is_int($length) ? $length : mb_strlen($text);
    }

    /**
     * What's wrong with a brief, if anything: anything that isn't in the day's record, and
     * anything that isn't a short paragraph of plain text.
     *
     * @param string $text The brief
     * @param array $input From input()
     * @param array $limits How long it may be: length (in characters), the fewest and most
     *                      sentences (min_sentences, max_sentences), and how many sentences the
     *                      model was asked for, in words (asked). By default, a brief's.
     * @return string[] The problems, to show the model (none, if it's fine)
     */
    public static function check(string $text, array $input, array $limits = []): array
    {
        $limits += [
            'length' => self::MAX_LENGTH,
            'min_sentences' => self::MIN_SENTENCES,
            'max_sentences' => self::MAX_SENTENCES,
            // The prompt asks for three, but two will do.
            'asked' => 'three to five',
        ];
        $problems = [];
        $text = trim($text);
        if ($text === '') {
            return ['It is empty.'];
        }
        if (self::length($text) > $limits['length']) {
            $problems[] = 'It is too long: it must be under ' . $limits['length'] . ' characters.';
        }
        $sentences = self::sentences($text);
        if ($sentences < $limits['min_sentences'] || $sentences > $limits['max_sentences']) {
            $problems[] = 'It has ' . $sentences . ' sentences; it must have ' . $limits['asked'] . '.';
        }
        if (preg_match('/https?:|www\.|[*#_`\[\]]|^\s*[-•]|\n\s*\n/mu', $text)) {
            $problems[] = 'It must be one paragraph of plain text, with no formatting, lists, or links.';
        }
        if (preg_match(self::JARGON, $text, $m)) {
            $problems[] = 'It says "' . $m[0] . '": it must say what happened in plain words instead.';
        }
        if (preg_match(self::DURATION, $text)) {
            $problems[] = 'It must not say how long anything took.';
        }

        // Every bill it names must be one of the day's.
        $bills = [];
        foreach ($input['highlights'] as $h) {
            preg_match(self::BILL, $h['bill'], $m);
            $bills[self::key($m[1], $m[2])] = true;
        }
        foreach ($input['news'] as $story) {
            foreach ($story['bills'] as $bill) {
                preg_match(self::BILL, $bill, $m);
                $bills[self::key($m[1], $m[2])] = true;
            }
        }
        preg_match_all(self::BILL, $text, $named, PREG_SET_ORDER);
        if (count($named) === 0) {
            $problems[] = 'It must name at least one bill, by number.';
        }
        foreach ($named as $m) {
            if (!isset($bills[self::key($m[1], $m[2])])) {
                $problems[] = $m[0] . ' is not one of the bills given.';
            }
        }
        $rest = preg_replace(self::BILL, ' ', $text);

        // Every tally must be one of the day's, as it was given.
        $source = json_encode($input, JSON_UNESCAPED_UNICODE);
        preg_match_all(self::TALLY, $source, $given, PREG_SET_ORDER);
        $tallies = array_flip(array_map(fn($m) => $m[1] . '–' . $m[2], $given));
        preg_match_all(self::TALLY, $rest, $used, PREG_SET_ORDER);
        foreach ($used as $m) {
            if (!isset($tallies[$m[1] . '–' . $m[2]])) {
                $problems[] = 'The tally ' . $m[0] . ' is not one given.';
            }
        }
        $rest = preg_replace(self::TALLY, ' ', $rest);

        // And every other number must be in the day's record.
        preg_match_all('/\d+/', $source, $numbers);
        $known = array_flip($numbers[0]);
        preg_match_all('/\d+/', $rest, $others);
        foreach (array_unique($others[0]) as $number) {
            if (!isset($known[$number])) {
                $problems[] = 'The number ' . $number . ' is not in the facts given.';
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * Write a day's brief: ask the model, check what it writes, and if that has problems, ask it
     * once more, telling it what they are.
     *
     * @param array $input From input()
     * @param callable $complete Asks the model: takes the messages, returns its text (or null)
     * @return array text (the last brief written, or null), and problems (none, if it passed)
     */
    public static function write(array $input, callable $complete): array
    {
        return self::draft(self::prompt($input), $input, $complete);
    }

    /**
     * Ask the model for something about a day (a brief, or a post: see DayPost), check what it
     * writes, and if that has problems, ask it once more, telling it what they are.
     *
     * @param string $prompt
     * @param array $input From input()
     * @param callable $complete Asks the model: takes the messages, returns its text (or null)
     * @param array $limits For check()
     * @return array text (the last written, or null), and problems (none, if it passed)
     */
    public static function draft(string $prompt, array $input, callable $complete, array $limits = []): array
    {
        $messages = [
            ['role' => 'system', 'content' => 'You write brief, accurate, neutral accounts of what the Virginia General Assembly did each day, from the facts you are given.'],
            ['role' => 'user', 'content' => $prompt],
        ];
        $text = null;
        $problems = ['Nothing was written.'];
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $text = $complete($messages);
            if ($text === null) {
                break;
            }
            $text = trim(preg_replace('/\s+/u', ' ', $text));
            $problems = self::check($text, $input, $limits);
            if (count($problems) === 0) {
                break;
            }
            $messages[] = ['role' => 'assistant', 'content' => $text];
            $messages[] = ['role' => 'user', 'content' => "That doesn't follow the rules:\n- "
                . implode("\n- ", $problems) . "\nPlease write it again, following the rules, and using only the facts given."];
        }

        return ['text' => $text, 'problems' => $text === null ? ['Nothing was written.'] : $problems];
    }

    /**
     * The fingerprint of the input that a day's stored brief was written from, if it has one.
     */
    public static function stored_hash(string $date): ?string
    {
        return self::rows('SELECT input_hash FROM day_briefs WHERE date = ?', 's', [$date])[0]['input_hash'] ?? null;
    }

    /**
     * Store a day's brief, replacing any that it had. One that has problems is stored, so that
     * it isn't asked for again until the day changes, but it's never shown.
     *
     * @param string $date
     * @param array $written From write()
     * @param string $hash From hash()
     * @return void
     */
    public static function save(string $date, array $written, string $hash): void
    {
        $stmt = mysqli_prepare($GLOBALS['db'], 'INSERT INTO day_briefs
                (date, text, model, input_hash, status, problems, date_created, date_modified)
            VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
            ON DUPLICATE KEY UPDATE text = VALUES(text), model = VALUES(model),
                input_hash = VALUES(input_hash), status = VALUES(status),
                problems = VALUES(problems), date_modified = NOW()');
        $model = self::MODEL;
        $status = count($written['problems']) === 0 ? 'published' : 'rejected';
        $problems = count($written['problems']) > 0 ? implode("\n", $written['problems']) : null;
        $text = (string) $written['text'];
        $stmt->bind_param('ssssss', $date, $text, $model, $hash, $status, $problems);
        $stmt->execute();
    }

    /**
     * A day's brief, for the API: its text, the model that wrote it, and when; or null if it has
     * none that passed its checks.
     *
     * @param string $date
     * @return array|null
     */
    public static function for_api(string $date): ?array
    {
        $row = self::rows('SELECT text, model, date_modified
            FROM day_briefs
            WHERE date = ? AND status = "published"', 's', [$date])[0] ?? null;
        if ($row === null) {
            return null;
        }

        return [
            'text' => $row['text'],
            'model' => $row['model'],
            'written' => date('c', strtotime($row['date_modified'])),
        ];
    }

    /**
     * Where the page is of a bill that a brief names ("HB 341"), if it's one of the day's
     * highlights or in its news; or null.
     *
     * @param string $named The bill, as the brief names it
     * @param array $day From the API
     * @return string|null
     */
    public static function bill_url(string $named, array $day): ?string
    {
        if (!preg_match(self::BILL, $named, $m)) {
            return null;
        }
        $key = self::key($m[1], $m[2]);
        foreach ($day['highlights'] ?? [] as $highlight) {
            if (strtolower($highlight['bill']['number']) === $key) {
                return $highlight['bill']['url'];
            }
        }
        foreach ($day['news'] ?? [] as $story) {
            foreach ($story['bills'] as $bill) {
                if (strtolower($bill['number']) === $key) {
                    return $bill['url'];
                }
            }
        }
        return null;
    }

    /**
     * Each bill that a text names ("HB 341"), with where it is in the text, in bytes, from its
     * start (as Bluesky's links, its facets, give it).
     *
     * @param string $text
     * @return array[] Each with text (as named), start, and end
     */
    public static function bills_named(string $text): array
    {
        preg_match_all(self::BILL, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        return array_map(fn($m) => [
            'text' => $m[0][0],
            'start' => $m[0][1],
            'end' => $m[0][1] + strlen($m[0][0]),
        ], $matches);
    }

    /**
     * A brief, as HTML, with each bill that it names linked to its page.
     *
     * @param string $text
     * @param array $day From the API, whose highlights and news say where each bill is
     * @return string
     */
    public static function html(string $text, array $day): string
    {
        return preg_replace_callback(self::BILL, function ($m) use ($day) {
            $url = self::bill_url($m[1] . $m[2], $day);
            return $url !== null
                ? '<a href="' . htmlspecialchars(parse_url($url, PHP_URL_PATH)) . '">' . $m[0] . '</a>'
                : $m[0];
        }, htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
    }
}
