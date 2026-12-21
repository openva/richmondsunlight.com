<?php

/**
 * Turns a video's transcript lines (video_transcript) into passages, for search (see
 * docs/search.md, Phase 3): a passage is about 30 seconds of one speaker's speech.
 *
 * A line is a few words, and many transcripts are rolling captions, in which each fragment is
 * stored two or three times, growing at its end, sliding off at its start, or both:
 *
 *     >> This is the Senate of Virginia,
 *     >> This is the Senate of Virginia,
 *     >> This is the Senate of Virginia, Richmond, Virginia.
 *
 * So a video's lines are joined into one stream of words, each line adding only the words that
 * don't repeat the stream's end, and the stream is then divided into passages: at each change of
 * speaker (a line marked new_speaker, a different legislator, or the captions' ">>"), and after
 * about 30 seconds, at the end of a sentence if one comes soon.
 */
class VideoPassages
{
    /** A passage ends at the first sentence's end after this many seconds... */
    public const SECONDS = 30;

    /** ...or, if no sentence ends, after this many. */
    public const MAX_SECONDS = 60;

    /** How far back in the stream a line's words are compared, for repeats. */
    private const int LOOKBACK = 60;

    /** The captions' mark of a new speaker. */
    private const string TURN = '>>';

    /*
     * Who's speaking (see turns()). A legislator's turn starts TURN_LEAD seconds before they're
     * named. Named by an on-screen name plate, it ends as Video::person_clips() has it, so that
     * search and legislators' pages agree: a second before somebody else is named, but no sooner
     * than TURN_MIN seconds after their name was last seen, nor later than TURN_MAX (or
     * TURN_MAX_ALONE, if nobody else is named in the video); and their name's sightings more than
     * TURN_GAP seconds apart are separate turns. Named in a House speaker list, it ends a second
     * before the next person in the list starts, however long that is (or TURN_MAX after it
     * started, for the last).
     *
     * Where rs-video-processor has also recognized their voice (voice_turns), that says when they
     * start and stop instead: see by_voice().
     */
    public const int TURN_LEAD = 5;
    public const int TURN_GAP = 30;
    public const int TURN_MIN = 10;
    public const int TURN_MAX = 180;
    public const int TURN_MAX_ALONE = 60;

    /** The most that a voice can move a turn's start ahead of when the legislator is named. */
    public const int VOICE_LEAD = 30;

    /*
     * Who presides over a meeting (see presider()): whoever is heard in at least PRESIDES_SHARE of
     * its stretches of PRESIDES_STRETCH seconds, and in PRESIDES_LEAD more of them (as a share)
     * than anybody else is. Meetings of fewer than PRESIDES_LEAST stretches are too short to tell.
     */
    private const int PRESIDES_STRETCH = 300;
    private const int PRESIDES_LEAST = 3;
    private const float PRESIDES_SHARE = 0.75;
    private const float PRESIDES_LEAD = 0.25;

    /**
     * How a House floor session's speaker list names each speaker, as rs-video-processor's
     * MetadataIndexer stores it ("Del. Destiny LeVere Bolling"): on one line, unlike the House's
     * old name plates, which named a delegate ("Del. ...") on one line and their district on the
     * next, as OCR reads them.
     */
    private const string LISTED_NAME = '/^Del\. [^\n]+$/';

    /** @var array<int, array{word: string, key: string, line: int, time: float, speaker: ?int, turn: bool}> */
    private array $stream = [];

    /** The last legislator named as speaking. */
    private ?int $speaker = null;

    /**
     * The passages of a video's lines.
     *
     * @param iterable<array{id: int, start: float, new_speaker: bool, speaker: ?int, text: string}> $lines
     *     In order of time (then id). start is in seconds; speaker is a people.id, or null.
     *
     * @return list<array{id: int, start: float, end: float, speaker: ?int, text: string}>
     *     id is that of the passage's first line, so it's stable as long as the lines are. end is
     *     when the next passage starts (or the last line's start).
     */
    public static function build(iterable $lines): array
    {
        $passages = new self();
        foreach ($lines as $line) {
            $passages->add($line);
        }
        return $passages->passages();
    }

    /**
     * Whether a video's rows naming legislators (video_index's, of type "legislator") are a
     * speaker list, which the House publishes for each floor session (and rs-video-processor
     * stores as those rows), with a row for when each speaker starts. Otherwise they're from OCR
     * of the name plates shown on screen, a row every few seconds while one is up. Nothing records
     * which, so it's told from the rows' text: a list's every row is a LISTED_NAME.
     *
     * @param list<string> $texts The rows' raw_text
     */
    public static function is_speaker_list(string $chamber, ?int $committee_id, array $texts): bool
    {
        if (!self::may_have_speaker_list($chamber, $committee_id) || $texts === []) {
            return false;
        }
        return array_all($texts, self::is_listed_name(...));
    }

    /** Whether a video may have a speaker list: whether it's a House floor session. */
    public static function may_have_speaker_list(string $chamber, ?int $committee_id): bool
    {
        return $chamber === 'house' && $committee_id === null;
    }

    /** Whether a row's raw_text is as a speaker list names a speaker (see is_speaker_list()). */
    public static function is_listed_name(string $text): bool
    {
        return preg_match(self::LISTED_NAME, $text) === 1;
    }

    /**
     * When each legislator speaks in a video, from the rows that name them, as they begin to
     * speak (video_index's, of type "legislator"). A row that names nobody we know (a null ID)
     * still ends others' turns.
     *
     * @param list<array{0: int, 1: ?int}> $rows Each row's time (in seconds) and people.id, in
     *     order of time
     * @param bool $list Whether the rows are a speaker list (see is_speaker_list()), rather than
     *     sightings of name plates
     * @param list<array{start: int, end: int, speaker: int}> $voice When each person's voice was
     *     recognized (voice_turns), in order of start. It only bounds the turns of people whom the
     *     rows name: a voice alone isn't a turn.
     *
     * @return list<array{start: int, end: int, speaker: int}> In order of start. Turns can overlap
     *     (one starts TURN_LEAD seconds before the last one ends); see speaker_at().
     */
    public static function turns(array $rows, bool $list = false, array $voice = []): array
    {
        $rows = array_values($rows);
        $voices = [];
        foreach ($voice as $heard) {
            $voices[$heard['speaker']][] = $heard;
        }

        $turns = [];
        foreach ($list ? self::listed_turns($rows) : self::sighted_turns($rows) as $turn) {
            $turns[] = self::by_voice($turn, $voices[$turn['speaker']] ?? []);
        }
        $turns = array_map(
            fn($turn) => ['start' => $turn['start'], 'end' => $turn['end'], 'speaker' => $turn['speaker']],
            self::join_heard($turns)
        );
        usort($turns, fn($a, $b) => $a['start'] <=> $b['start']);
        return $turns;
    }

    /**
     * A turn, starting and ending when the legislator's voice does, if it was recognized during the
     * turn, after they were named. Then it starts up to VOICE_LEAD seconds before they were named,
     * if they were already speaking, and ends when they stop for more than TURN_GAP seconds, even
     * while their name plate is still up, or long after it was. But it never outlasts its limit,
     * when somebody else is named: somebody we know. Text that names nobody we know ends a turn
     * without the voice, but not one with it, since it's often no speaker's name: a banner, or OCR's
     * garbling of this legislator's own name. (In December 2026, of the 11 committee clips of members
     * who weren't in the chair that were checked by ear, ignoring it took those ending within 10
     * seconds of the speech's end from 8 to 10.)
     *
     * Video::person_clips() uses this too, so that search and legislators' pages agree.
     *
     * @param array{start: int, end: int, first: int, last: int, limit: ?int} $turn When the turn
     *     starts and ends without the voice; when they were first and last named (or, in a speaker
     *     list, when their entry starts and ends); and the latest that the voice can end it, if
     *     there's a limit
     * @param list<array{start: int, end: int}> $voice When their voice was recognized, in order
     *
     * @return array{start: int, end: int, first: int, last: int, limit: ?int, heard: bool} The turn,
     *     with any other elements it had, and whether their voice was recognized in it
     */
    public static function by_voice(array $turn, array $voice): array
    {
        $start = null;
        $end = null;
        foreach ($voice as $heard) {
            if ($heard['end'] <= $turn['first']) {
                continue;
            }
            # They have to be heard by the turn's end without the voice, but, once they are, they can
            # go on past it.
            $latest = $end === null
                ? $turn['end'] - 1
                : min(max($end, $turn['last']) + self::TURN_GAP, $turn['limit'] ?? PHP_INT_MAX);
            if ($heard['start'] > $latest) {
                break;
            }
            $start ??= $heard['start'];
            $end = max($end ?? 0, $heard['end']);
        }
        if ($end === null) {
            return ['heard' => false] + $turn;
        }
        return [
            'start' => min($turn['start'], max(0, $start, $turn['first'] - self::VOICE_LEAD)),
            'end'   => min($end, $turn['limit'] ?? $end),
            'heard' => true,
        ] + $turn;
    }

    /**
     * Turns, with each legislator's that overlap joined into one, if their voice was recognized in
     * both: name plates far enough apart to be separate turns, shown during one speech.
     *
     * @template T of array{start: int, end: int, speaker: int, heard: bool}
     * @param list<T> $turns In order, for each legislator, of when they were named
     *
     * @return list<T>
     */
    public static function join_heard(array $turns): array
    {
        $joined = [];
        $latest = [];
        foreach ($turns as $turn) {
            $index = $latest[$turn['speaker']] ?? null;
            if ($index !== null && $turn['heard'] && $joined[$index]['heard']
                && $turn['start'] <= $joined[$index]['end']) {
                $joined[$index]['end'] = max($joined[$index]['end'], $turn['end']);
                continue;
            }
            $latest[$turn['speaker']] = count($joined);
            $joined[] = $turn;
        }
        return $joined;
    }

    /**
     * Who presides over a meeting, by the voices recognized in it, or null if that isn't clear.
     * Whoever it is says something every few minutes from start to finish, to call on people and to
     * take motions and votes, and nobody else does. (In December 2026, this named somebody in 15 of
     * 18 committee meetings, and in 13 of those it was who a listener had said it was.)
     *
     * @param list<array{start: int, end: int, speaker: int}> $voice When each person's voice was
     *     recognized (voice_turns), in any order. Officials (negative IDs) are left out.
     */
    public static function presider(array $voice): ?int
    {
        $voice = array_filter($voice, fn($heard) => $heard['speaker'] > 0);
        if ($voice === []) {
            return null;
        }
        $start = min(array_column($voice, 'start'));
        $count = (int) ceil((max(array_column($voice, 'end')) - $start) / self::PRESIDES_STRETCH);
        if ($count < self::PRESIDES_LEAST) {
            return null;
        }

        $stretches = [];
        foreach ($voice as $heard) {
            $last = intdiv($heard['end'] - 1 - $start, self::PRESIDES_STRETCH);
            for ($i = intdiv($heard['start'] - $start, self::PRESIDES_STRETCH); $i <= $last; $i++) {
                $stretches[$heard['speaker']][$i] = true;
            }
        }
        $shares = array_map(fn($heard_in) => count($heard_in) / $count, $stretches);
        arsort($shares);
        [$most, $next] = [...array_values($shares), 0];
        return $most >= self::PRESIDES_SHARE && $most - $next >= self::PRESIDES_LEAD
            ? array_key_first($shares)
            : null;
    }

    /**
     * How many seconds of a clip somebody's voice is recognized in.
     *
     * @param list<array{start: int, end: int}> $voice When their voice was recognized
     */
    public static function spoken(array $voice, int $start, int $end): int
    {
        return array_sum(array_map(
            fn($heard) => max(0, min($heard['end'], $end) - max($heard['start'], $start)),
            $voice
        ));
    }

    /**
     * Turns from a speaker list: each from its row to the next row at a later time.
     *
     * @param list<array{0: int, 1: ?int}> $rows
     *
     * @return list<array{start: int, end: int, first: int, last: int, limit: ?int, speaker: int}>
     *     See by_voice()
     */
    private static function listed_turns(array $rows): array
    {
        $turns = [];
        foreach ($rows as $i => [$time, $speaker]) {
            if ($speaker === null) {
                continue;
            }
            $limit = null;
            for ($next = $i + 1; $next < count($rows); $next++) {
                if ($rows[$next][0] > $time) {
                    $limit = $rows[$next][0] - 1;
                    break;
                }
            }
            $end = $limit ?? $time + self::TURN_MAX;
            $turns[] = [
                'start'   => max(0, $time - self::TURN_LEAD),
                'end'     => $end,
                'first'   => $time,
                'last'    => $end,
                'limit'   => $limit,
                'speaker' => (int) $speaker,
            ];
        }
        return $turns;
    }

    /**
     * Turns from sightings of name plates, by Video::person_clips()'s rule.
     *
     * @param list<array{0: int, 1: ?int}> $rows
     *
     * @return list<array{start: int, end: int, first: int, last: int, limit: ?int, speaker: int}>
     *     See by_voice()
     */
    private static function sighted_turns(array $rows): array
    {
        # Whom the rows name: people.ids, and null for anybody unknown.
        $named = [];
        foreach ($rows as [, $id]) {
            $named[$id === null ? 'null' : (int) $id] = true;
        }

        $turns = [];
        foreach (self::runs($rows) as [$first, $last, $index, $speaker]) {
            $end = $last + (count($named) > 1 ? self::TURN_MAX : self::TURN_MAX_ALONE);
            $next = self::turn_limit($rows, $index, $speaker);
            $turns[] = [
                'start'   => max(0, $first - self::TURN_LEAD),
                'end'     => min($end, $next ?? $end),
                'first'   => $first,
                'last'    => $last,
                'limit'   => self::turn_limit($rows, $index, $speaker, true),
                'speaker' => $speaker,
            ];
        }
        return $turns;
    }

    /**
     * Each legislator's runs of sightings, those no more than TURN_GAP seconds apart.
     *
     * @param list<array{0: int, 1: ?int}> $rows
     *
     * @return list<array{0: int, 1: int, 2: int, 3: int}> Each run's first and last times, the last
     *     one's index in $rows, and the legislator's people.id
     */
    private static function runs(array $rows): array
    {
        $runs = [];
        $open = [];
        foreach ($rows as $i => [$time, $speaker]) {
            if ($speaker === null) {
                continue;
            }
            $speaker = (int) $speaker;
            $run = $open[$speaker] ?? null;
            if ($run !== null && $time - $runs[$run][1] <= self::TURN_GAP) {
                $runs[$run][1] = $time;
                $runs[$run][2] = $i;
            } else {
                $open[$speaker] = count($runs);
                $runs[] = [$time, $time, $i, $speaker];
            }
        }
        return $runs;
    }

    /**
     * The latest that a sighted turn can end: a second before the next row that names somebody else
     * (or nobody we know, unless $known), but at least TURN_MIN seconds after the turn's last
     * sighting. Null if there's no such row.
     *
     * @param list<array{0: int, 1: ?int}> $rows
     * @param int $index The turn's last sighting's index in $rows
     * @param bool $known Whether only rows naming somebody we know count, as they do for a turn
     *     whose voice was recognized (see by_voice())
     */
    private static function turn_limit(array $rows, int $index, int $speaker, bool $known = false): ?int
    {
        $last = $rows[$index][0];
        for ($i = $index + 1; $i < count($rows); $i++) {
            [$time, $id] = $rows[$i];
            if ($time > $last && ($id === null ? !$known : (int) $id !== $speaker)) {
                return max($time - 1, $last + self::TURN_MIN);
            }
        }
        return null;
    }

    /**
     * Who's speaking at a moment, by turns(): the legislator whose turn started last, of those
     * whose turns include it, or null.
     *
     * @param list<array{start: int, end: int, speaker: int}> $turns
     */
    public static function speaker_at(array $turns, float $time): ?int
    {
        $speaker = null;
        foreach ($turns as $turn) {
            if ($turn['start'] > $time) {
                break;
            }
            if ($turn['end'] >= $time) {
                $speaker = $turn['speaker'];
            }
        }
        return $speaker;
    }

    /**
     * A caption line's words, without HTML entities (">>" is stored as "&gt;&gt;"), or non-speech,
     * like "[music]" or "[ Applause ]".
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\[[^\]]*\]/u', ' ', $text);
        $text = preg_replace('/>>+/u', ' ' . self::TURN . ' ', $text);
        return preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
    }

    /**
     * A word as it's compared for repeats: without case or punctuation, since a growing caption
     * may punctuate a word differently ("Virginia" and then "Virginia,").
     */
    private static function key(string $word): string
    {
        if ($word === self::TURN) {
            return $word;
        }
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $word));
    }

    /**
     * Add a line's words to the stream, less those at its start that repeat the stream's end.
     *
     * @param array{id: int, start: float, new_speaker: bool, speaker: ?int, text: string} $line
     */
    public function add(array $line): void
    {
        $words = self::words($line['text']);
        if (count($words) == 0) {
            return;
        }
        $keys = array_map(self::key(...), $words);

        # A new speaker: marked as such, or a different legislator from the last one named.
        $speaker = isset($line['speaker']) ? (int) $line['speaker'] : null;
        $turn = !empty($line['new_speaker'])
            || ($speaker !== null && $this->speaker !== null && $speaker !== $this->speaker);
        if ($speaker !== null) {
            $this->speaker = $speaker;
        }

        $skip = $this->overlap($keys);
        for ($i = $skip; $i < count($words); $i++) {
            $this->stream[] = [
                'word'    => $words[$i],
                'key'     => $keys[$i],
                'line'    => (int) $line['id'],
                'time'    => (float) $line['start'],
                'speaker' => $speaker,
                'turn'    => $turn && $i == $skip,
            ];
        }
    }

    /**
     * How many of these words, at their start, repeat the stream's end: the most that do. Even one
     * word is taken as a repeat: in production's transcripts, a line that starts with the word the
     * last one ended with is nearly always the captions' doing ("And today is" and then "is one of
     * those"), in aligned transcripts as well as rolling ones, while a word that's really said twice
     * ("the the") is nearly always within a line.
     *
     * @param list<string> $keys
     */
    private function overlap(array $keys): int
    {
        $tail = array_column(array_slice($this->stream, -self::LOOKBACK), 'key');
        $longest = min(count($tail), count($keys));
        for ($n = $longest; $n >= 1; $n--) {
            if (array_slice($tail, -$n) === array_slice($keys, 0, $n)) {
                return $n;
            }
        }

        # A line wholly repeated, but not at the stream's very end, as when a caption slides
        # back ("[music] Heat. Heat." and then "Heat. Heat.", once "[music]" is gone, is a repeat
        # at the end; this is for its words followed by a word that has since been dropped).
        if (count($keys) >= 2) {
            $string = ' ' . implode(' ', $tail) . ' ';
            if (str_contains($string, ' ' . implode(' ', $keys) . ' ')) {
                return count($keys);
            }
        }
        return 0;
    }

    /**
     * The stream, divided into passages.
     *
     * @return list<array{id: int, start: float, end: float, speaker: ?int, text: string}>
     */
    public function passages(): array
    {
        $passages = [];
        $current = null;
        $previous = '';
        foreach ($this->stream as $token) {
            $turn = $token['turn'] || $token['word'] === self::TURN;
            if ($current !== null) {
                $elapsed = $token['time'] - $current['start'];
                $sentence_ended = preg_match('/[.?!]["\')\]]*$/u', $previous) === 1;
                if (
                    ($turn && count($current['words']) > 0)
                    || ($elapsed >= self::SECONDS && $sentence_ended)
                    || $elapsed >= self::MAX_SECONDS
                ) {
                    $passages[] = $current;
                    $current = null;
                }
            }
            if ($token['word'] === self::TURN) {
                $previous = '';
                continue;
            }
            $current ??= [
                'id'      => $token['line'],
                'start'   => $token['time'],
                'speaker' => $token['speaker'],
                'words'   => [],
            ];
            # The passage's speaker is the first legislator named in it.
            $current['speaker'] ??= $token['speaker'];
            $current['words'][] = $token['word'];
            $previous = $token['word'];
        }
        if ($current !== null && count($current['words']) > 0) {
            $passages[] = $current;
        }

        # Each ends when the next starts.
        $result = [];
        foreach ($passages as $i => $passage) {
            $result[] = [
                'id'      => $passage['id'],
                'start'   => $passage['start'],
                'end'     => isset($passages[$i + 1]) ? $passages[$i + 1]['start'] : $passage['start'],
                'speaker' => $passage['speaker'],
                'text'    => implode(' ', $passage['words']),
            ];
        }
        return $result;
    }
}
