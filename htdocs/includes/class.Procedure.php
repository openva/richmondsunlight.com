<?php

/**
 * Tells procedure (taking motions and votes, calling on people) from substance, in what's said in a
 * meeting, by the phrases that procedure is made of.
 *
 * It's for whoever presides, most of whose talk is procedure (see Video::person_clips()). Of 43
 * clips of chairs that were judged by a person in December 2026, after these phrases and
 * MIN_SUBSTANCE were settled, it hid 27 of the 38 that weren't worth keeping, and kept 4 of the 5
 * that were. Welcomes, thanks, and scheduling get past it, since everybody words them differently.
 * Before changing the phrases, check them against clips that they weren't chosen from.
 */
class Procedure
{
    /** The least share of what's said in a clip that must be something other than procedure. */
    public const float MIN_SUBSTANCE = 2 / 3;

    /**
     * A sentence with any of these in it is procedure. They include speech recognition's usual
     * mistakes: "eyes 15, knows two" is a vote, and "open the role" starts one.
     */
    private const array PHRASES = [
        // Motions
        '\bmotion\b',
        '\bsecond(ed|s)?\b(?! (year|time|bill|part))',
        'move (to |that |the |we )?(report|adopt|pass|the (committee )?sub|lay|substitute|it)',
        '\breport(ed)? (the |house |senate )?bill|recommends? report|reported',
        'in the substitute|adopt(ing|ed)? (the|a) (committee )?sub|committee substitute',
        // Votes
        'all (those )?in favor',
        '(those )?opposed|anybody oppose|any oppos',
        'signify|say (i|aye)\b',
        '(open|close|call) the role?l?\b|electronic voting|the clerk (will|please)|clerk please',
        '\b(ayes?|eyes|i\'s) (\d+|\w+teen|\w+)\W+(no|nos|noes|knows)\b|\bno zero|abst[ae]n',
        // Asking who wants to speak
        '(speak|anyone|anybody|people|those|folks|testimony).{0,40}'
            . '(in favor|in support|for or against|against|opposition|online|to speak|wish)',
        '(are there|any|is there|have|had) (any |other |a |further )?(questions?|comments?|discussion)',
        // Calling on people, and calling up bills
        'next (bill|up|speaker|we have)',
        'thank you( very much)?,? (senator|delegate|sir|ma\'?am|madam|mr|very much)',
        'senator \w+[.,?]?$|you\'re recognized|go ahead',
        'your bill|go by (for|temp)|pass(ed)? by|take up',
        '^(house|senate) bill \w+',
        // A word or two
        '^(okay|all right|thank you|yes|no|i|aye|excellent|second|next|uh|um)[\w ,\']{0,12}[.?]?$',
    ];

    /**
     * The share of some text's words that are in sentences other than procedure, from 0 to 1, or
     * null if it has no words.
     */
    public static function substance(string $text): ?float
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = str_replace('’', "'", $text);
        // Sounds, like "[clears throat]"
        $text = preg_replace('/\[[^\]]*\]/u', '', $text);

        $words = $substance = 0;
        $procedure = '~' . implode('|', self::PHRASES) . '~iu';
        foreach (preg_split('/>>|(?<=[.?!])\s+/u', $text) as $sentence) {
            $sentence = trim($sentence);
            $count = count(preg_split('/\s+/u', $sentence, -1, PREG_SPLIT_NO_EMPTY));
            $words += $count;
            $substance += preg_match($procedure, $sentence) === 1 ? 0 : $count;
        }
        return $words === 0 ? null : $substance / $words;
    }

    /**
     * What somebody says in a clip: the transcript's words from while their voice is heard. A
     * line's words are taken to be spread evenly over its time.
     *
     * @param iterable<array{start: float, end: float, text: string}> $lines The transcript's
     * @param list<array{start: int, end: int}> $voice When their voice is recognized (voice_turns)
     * @param int $start When the clip starts and ends, in seconds
     */
    public static function heard(iterable $lines, array $voice, int $start, int $end): string
    {
        $heard = [];
        foreach ($lines as $line) {
            $words = preg_split('/\s+/u', $line['text'], -1, PREG_SPLIT_NO_EMPTY);
            $length = max($line['end'] - $line['start'], 1);
            foreach ($words as $i => $word) {
                $time = $line['start'] + $length * $i / count($words);
                if ($time >= $start && $time <= $end
                    && array_any($voice, fn($turn) => $turn['start'] <= $time && $time < $turn['end'])) {
                    $heard[] = $word;
                }
            }
        }
        return implode(' ', $heard);
    }
}
