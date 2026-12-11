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
    private const LOOKBACK = 60;

    /** The captions' mark of a new speaker. */
    private const TURN = '>>';

    /** @var array<int, array{word: string, key: string, line: int, time: float, speaker: ?int, turn: bool}> */
    private array $stream = array();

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
        $keys = array_map(array(self::class, 'key'), $words);

        # A new speaker: marked as such, or a different legislator from the last one named.
        $speaker = isset($line['speaker']) ? (int) $line['speaker'] : null;
        $turn = !empty($line['new_speaker'])
            || ($speaker !== null && $this->speaker !== null && $speaker !== $this->speaker);
        if ($speaker !== null) {
            $this->speaker = $speaker;
        }

        $skip = $this->overlap($keys);
        for ($i = $skip; $i < count($words); $i++) {
            $this->stream[] = array(
                'word'    => $words[$i],
                'key'     => $keys[$i],
                'line'    => (int) $line['id'],
                'time'    => (float) $line['start'],
                'speaker' => $speaker,
                'turn'    => $turn && $i == $skip,
            );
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
            if (strpos($string, ' ' . implode(' ', $keys) . ' ') !== false) {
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
        $passages = array();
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
            if ($current === null) {
                $current = array(
                    'id'      => $token['line'],
                    'start'   => $token['time'],
                    'speaker' => $token['speaker'],
                    'words'   => array(),
                );
            }
            # The passage's speaker is the first legislator named in it.
            if ($current['speaker'] === null) {
                $current['speaker'] = $token['speaker'];
            }
            $current['words'][] = $token['word'];
            $previous = $token['word'];
        }
        if ($current !== null && count($current['words']) > 0) {
            $passages[] = $current;
        }

        # Each ends when the next starts.
        $result = array();
        foreach ($passages as $i => $passage) {
            $result[] = array(
                'id'      => $passage['id'],
                'start'   => $passage['start'],
                'end'     => isset($passages[$i + 1]) ? $passages[$i + 1]['start'] : $passage['start'],
                'speaker' => $passage['speaker'],
                'text'    => implode(' ', $passage['words']),
            );
        }
        return $result;
    }
}
