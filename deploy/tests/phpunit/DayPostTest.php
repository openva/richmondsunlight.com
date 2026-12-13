<?php

use PHPUnit\Framework\TestCase;

/**
 * Days' posts on Bluesky: what the model is told, how what it writes is checked, what's posted
 * when it fails, and the post's link and the links in its text. No model is asked: write() is
 * given a stand-in. The day is January 26, 2026, from deploy/mysql/day-page-fixtures.sql.
 */
class DayPostTest extends TestCase
{
    private const string DATE = '2026-01-26';

    private const string GOOD = 'The House defeated a bill to share the plastic bag tax with towns (HB 341), 45–52.';

    private static ?array $day = null;

    protected function setUp(): void
    {
        $database = new Database();
        $database->connect_mysqli();
        if (self::$day === null) {
            DayHighlights::save(self::DATE);
            self::$day = Day::record_for_api(self::DATE);
        }
    }

    private static function input(): array
    {
        return DayBrief::input(self::$day);
    }

    public function testTellsTheModelTheDaysRecordAndAsksForLittle(): void
    {
        $prompt = DayPost::prompt(self::input());
        $this->assertStringContainsString('one or two sentences, under 220 characters', $prompt);
        $this->assertStringContainsString('Monday, January 26, 2026', $prompt);
        $this->assertStringContainsString('HB 341: Plastic bag tax; distribution to towns.', $prompt);
        $this->assertStringContainsString('In plain words: The House defeated it.', $prompt);
        $this->assertStringContainsString('Use only the facts below', $prompt);
    }

    public function testPostsWhatTheModelWritesIfItPasses(): void
    {
        $written = DayPost::write(self::input(), fn() => self::GOOD);
        $this->assertSame(['text' => self::GOOD, 'source' => 'model', 'draft' => self::GOOD, 'problems' => []], $written);
    }

    public function testHoldsTheModelToAPostsLength(): void
    {
        $check = fn(string $text) => DayBrief::check($text, self::input(), DayPost::LIMITS);

        $this->assertSame([], $check(self::GOOD));
        $this->assertContains('It has 3 sentences; it must have one or two.',
            $check('The House defeated HB 341, 45–52. It was close. That was all.'));
        $this->assertContains('It is too long: it must be under 240 characters.',
            $check('The House defeated HB 341, 45–52, ' . str_repeat('and that was that, ', 12) . 'finally.'));
        $this->assertContains('HB 9999 is not one of the bills given.', $check('The House passed HB 9999.'));
        // Characters are counted as people see them: each of these flags is one, not eight bytes
        // (or, without PHP's intl extension, two code points, which errs on the safe side).
        $this->assertSame(function_exists('grapheme_strlen') ? 10 : 20, DayBrief::length(str_repeat('🇺🇸', 10)));
    }

    public function testFallsBackOnTheDaysSummary(): void
    {
        $input = self::input();
        $summary = implode(' ', $input['summary']);
        $this->assertNotSame('', $summary);

        // Twice wrong.
        $asked = 0;
        $written = DayPost::write($input, function () use (&$asked) {
            $asked++;
            return 'The House passed HB 9999.';
        });
        $this->assertSame(2, $asked);
        $this->assertSame('template', $written['source']);
        $this->assertSame($summary, $written['text']);
        $this->assertSame('The House passed HB 9999.', $written['draft']);
        $this->assertContains('HB 9999 is not one of the bills given.', $written['problems']);

        // No answer, or no model.
        $this->assertSame('template', DayPost::write($input, fn() => null)['source']);
        $this->assertSame($summary, DayPost::write($input, null)['text']);

        // As much of the summary as fits.
        $long = array_merge($input, ['summary' => [str_repeat('a', 200) . '.', str_repeat('b', 100) . '.']]);
        $this->assertSame(str_repeat('a', 200) . '.', DayPost::fallback($long));

        // Nothing to say.
        $this->assertNull(DayPost::write(array_merge($input, ['summary' => []]), null));
    }

    public function testFitsOnBluesky(): void
    {
        $text = DayPost::text(str_repeat('x', DayPost::TEXT_LENGTH));
        $this->assertStringEndsWith("\n\nMore from the day:", $text);
        $this->assertLessThanOrEqual(DayPost::BLUESKY_LENGTH, DayBrief::length($text));
    }

    public function testLinksToTheDayAndItsBills(): void
    {
        $card = DayPost::card(self::DATE);
        $this->assertSame('https://www.richmondsunlight.com/day/2026-01-26/', $card['uri']);
        $this->assertSame('The General Assembly, Monday, January 26, 2026', $card['title']);

        // Where each bill is, in bytes, not characters: each curly quote is three bytes.
        $text = DayPost::text('A ‘big’ day: the House defeated HB 341, and not HB 9999.');
        $links = DayPost::links($text, self::$day);
        $this->assertCount(1, $links);
        $this->assertSame('HB 341', substr($text, $links[0]['start'], $links[0]['end'] - $links[0]['start']));
        $this->assertSame('https://www.richmondsunlight.com/bill/2026/hb341/', $links[0]['uri']);
    }
}
