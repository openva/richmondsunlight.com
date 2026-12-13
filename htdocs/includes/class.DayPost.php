<?php

/**
 * A day's post on Bluesky: a sentence or two about what the General Assembly did that day, which
 * links to the day's page (/day/YYYY-MM-DD/), for more. See docs/bluesky.md.
 *
 * A language model writes it from what a day's brief is written from (DayBrief::input()), under the
 * same rules, and it's checked the same way (DayBrief::check()), but it's shorter. If what the model
 * writes fails its checks twice, or the model can't be asked, the post is made from the day's
 * summary (Day::summary()) instead, which can't be wrong.
 *
 * rs-machine's day_post task writes it, each evening, and posts it. rs-machine copies this file
 * from this repo's deploy branch.
 */
class DayPost
{
    /** Where links go. */
    const BASE_URL = 'https://www.richmondsunlight.com';

    /** The longest post Bluesky allows, in characters (graphemes). */
    const BLUESKY_LENGTH = 300;

    /** What follows what the model writes, above the link to the day's page. */
    const MORE = 'More from the day:';

    /**
     * The longest that what the model writes may be. With MORE, and the blank line before it, the
     * post stays under BLUESKY_LENGTH.
     */
    const TEXT_LENGTH = 240;

    /** How the model's text is checked (see DayBrief::check()). */
    const LIMITS = [
        'length' => self::TEXT_LENGTH,
        'min_sentences' => 1,
        'max_sentences' => 2,
        'asked' => 'one or two',
    ];

    /**
     * The prompt.
     *
     * @param array $input From DayBrief::input()
     * @return string
     */
    public static function prompt(array $input): string
    {
        return 'Write a post for Bluesky, of one or two sentences, under ' . (self::TEXT_LENGTH - 20)
            . ' characters in all, about what the Virginia General Assembly did on ' . $input['date']
            . ', for a general reader. It will be followed by a link to a page about the whole day, so it should'
            . " tell only of what matters most. Use only the facts below. Do not add anything from outside knowledge:"
            . " no background, no context, and no predictions.\n\n"
            . "Rules:\n"
            . "- Tell of the one or two bills that matter most, and what happened to them.\n"
            . "- Readers won't know a bill by its number, so say what each one is about, in a few everyday words, from its title below, with its number after it in parentheses (e.g. \"a bill to share the plastic bag tax with towns (HB 341)\"). Don't copy the title, and don't say more about the bill than its title does. Write its number as it is below (e.g. \"HB 341\").\n"
            . "- Say what happened in plain words, as \"In plain words\" puts it, if it's given: a committee \"killed\" a bill, not \"laid it on the table\" or \"passed it by indefinitely.\" Don't use legislative jargon, such as \"reported,\" \"rereferred,\" \"engrossed,\" or \"tabled.\"\n"
            . "- Say who acted: the House, the Senate, or a House or Senate committee or subcommittee (e.g. \"A Senate committee approved…\"), not that a bill \"advanced.\" A committee that approved a bill with changes approved the bill, with changes; it didn't \"approve changes.\"\n"
            . "- If you give a vote's tally, write it exactly as it's given below (e.g. \"45–52\"). Don't give any other numbers, except ones that appear below.\n"
            . "- Don't say how long anything was discussed, or how many legislators spoke.\n"
            . "- Describe a vote as close or as along party lines only if the facts below say so.\n"
            . "- Write plainly and neutrally. Don't characterize bills or legislators, or speculate about motives.\n"
            . "- Write plain text, in the past tense: no hashtags, emoji, links, or formatting, and no dates, nor \"today.\"\n\n"
            . DayBrief::facts($input);
    }

    /**
     * Write a day's post: ask the model, and check what it writes, as for a brief; and if that
     * fails, make it from the day's summary.
     *
     * @param array $input From DayBrief::input()
     * @param callable|null $complete Asks the model (see DayBrief::write()), or null if it can't
     *                                be asked (as when OpenAI's spend limit has been reached)
     * @return array|null text (what goes above MORE), source ("model" or "template"), draft (what
     *                    the model wrote, if anything), and problems (with the draft); or null, if
     *                    there's nothing to say
     */
    public static function write(array $input, ?callable $complete): ?array
    {
        $draft = $complete !== null
            ? DayBrief::draft(self::prompt($input), $input, $complete, self::LIMITS)
            : ['text' => null, 'problems' => ['The model wasn’t asked.']];
        if ($draft['text'] !== null && count($draft['problems']) === 0) {
            return ['text' => $draft['text'], 'source' => 'model', 'draft' => $draft['text'], 'problems' => []];
        }

        $text = self::fallback($input);
        if ($text === null) {
            return null;
        }
        return ['text' => $text, 'source' => 'template', 'draft' => $draft['text'], 'problems' => $draft['problems']];
    }

    /**
     * A post made from the day's summary ("The House and the Senate met in floor sessions. 210
     * bills moved forward, and 45 were stopped."), as many of its sentences as fit; or null, if it
     * has none.
     *
     * @param array $input From DayBrief::input()
     * @return string|null
     */
    public static function fallback(array $input): ?string
    {
        $text = '';
        foreach ($input['summary'] as $sentence) {
            $longer = trim($text . ' ' . $sentence);
            if (DayBrief::length($longer) > self::TEXT_LENGTH) {
                break;
            }
            $text = $longer;
        }
        return $text !== '' ? $text : null;
    }

    /**
     * The whole of a post's text: what was written, and then MORE, above the link to the day.
     *
     * @param string $text From write()
     * @return string
     */
    public static function text(string $text): string
    {
        return $text . "\n\n" . self::MORE;
    }

    /**
     * The link to the day's page, as a card below the post: its address, title, and description,
     * as the day's page gives them to anyone else that shows a link to it.
     *
     * @param string $date YYYY-MM-DD
     * @return array uri, title, description
     */
    public static function card(string $date): array
    {
        $long_date = date('l, F j, Y', strtotime($date));
        return [
            'uri' => self::BASE_URL . Day::page_path($date),
            'title' => 'The General Assembly, ' . $long_date,
            'description' => 'What happened in the Virginia General Assembly on ' . $long_date
                . ', bill by bill and vote by vote, on Richmond Sunlight.',
        ];
    }

    /**
     * Links, in a post's text, from each bill it names to the bill's page, as Bluesky has them
     * (its facets): where each is in the text, in bytes, and where it goes.
     *
     * @param string $text The whole of the post's text
     * @param array $day From the API (Day::record_for_api()), which says where each bill is
     * @return array[] Each with start, end, and uri
     */
    public static function links(string $text, array $day): array
    {
        $links = [];
        foreach (DayBrief::bills_named($text) as $named) {
            $url = DayBrief::bill_url($named['text'], $day);
            if ($url !== null) {
                $links[] = ['start' => $named['start'], 'end' => $named['end'], 'uri' => $url];
            }
        }
        return $links;
    }
}
