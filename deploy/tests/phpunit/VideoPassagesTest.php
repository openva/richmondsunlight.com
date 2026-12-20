<?php

use PHPUnit\Framework\TestCase;

/**
 * VideoPassages's joining of transcript lines into passages, for search. The captions here are
 * from production's transcripts (video 15820's, a Senate floor session, and 18637's, a House one).
 */
class VideoPassagesTest extends TestCase
{
    /**
     * Lines from captions, each [start, text], or [start, text, new_speaker, speaker].
     */
    private static function lines(array $captions): array
    {
        $lines = [];
        foreach ($captions as $i => $caption) {
            $lines[] = [
                'id'          => 1000 + $i,
                'start'       => $caption[0],
                'text'        => $caption[1],
                'new_speaker' => $caption[2] ?? false,
                'speaker'     => $caption[3] ?? null,
            ];
        }
        return $lines;
    }

    private static function texts(array $captions): array
    {
        return array_column(VideoPassages::build(self::lines($captions)), 'text');
    }

    public function testKeepsOnlyTheLastVersionOfAGrowingCaption(): void
    {
        $this->assertSame(['This is the Senate of Virginia, Richmond, Virginia.'], self::texts([
            [97.0, '&gt;&gt; This is the Senate of Virginia,'],
            [99.0, '&gt;&gt; This is the Senate of Virginia,'],
            [99.0, '&gt;&gt; This is the Senate of Virginia, Richmond, Virginia.'],
        ]));
    }

    public function testDropsWordsRepeatedWhenACaptionSlides(): void
    {
        // "[music]" is dropped, and the second and third lines repeat the first's words.
        $this->assertSame(['Heat. Heat. N.'], self::texts([
            [10.0, '[music] Heat. Heat. N.'],
            [13.0, 'Heat. Heat. N.'],
            [13.0, 'Heat. Heat. N. [music]'],
        ]));
    }

    public function testJoinsCaptionsThatSlideAndGrow(): void
    {
        // Each line drops the start of the last and adds to its end.
        $this->assertSame(['The clerk will call the roll. Ayes 36, noes 3. The bill passes.'], self::texts([
            [0.0, 'The clerk will call'],
            [1.0, 'The clerk will call the roll.'],
            [2.0, 'call the roll. Ayes 36,'],
            [3.0, 'Ayes 36, noes 3.'],
            [4.0, 'noes 3. The bill passes.'],
        ]));
    }

    public function testKeepsCaptionsThatDontRepeat(): void
    {
        $this->assertSame(['Thank you, Mr. Speaker. I have an introduction of the guests in the gallery.'], self::texts([
            [0.0, 'Thank you, Mr.'],
            [1.0, 'Speaker. I have an'],
            [2.0, 'introduction of the'],
            [3.0, 'guests in the gallery.'],
        ]));
    }

    public function testDropsAWordRepeatedAtALinesStart(): void
    {
        // As production's aligned captions do ("And today is" and then "is one of those"). A word
        // said twice within a line is kept.
        $this->assertSame(['And today is one of those days, the the best.'], self::texts([
            [0.0, 'And today is'],
            [1.0, 'is one of those'],
            [2.0, 'days, the the best.'],
        ]));
    }

    public function testStartsAPassageAtANewSpeaker(): void
    {
        $passages = VideoPassages::build(self::lines([
            [0.0, 'The gentleman from Hanover.'],
            [2.0, '&gt;&gt; Thank you, Mr. Speaker.'],
            [4.0, 'I move the bill.'],
            [6.0, 'Any discussion?', true],
            [8.0, 'Senator Deeds.', false, 269],
            [9.0, 'I rise in support.', false, 342],
        ]));

        $this->assertSame([
            'The gentleman from Hanover.',
            'Thank you, Mr. Speaker. I move the bill.',
            'Any discussion? Senator Deeds.',
            'I rise in support.',
        ], array_column($passages, 'text'));
        $this->assertSame([1000, 1001, 1003, 1005], array_column($passages, 'id'));
        $this->assertSame([0.0, 2.0, 6.0, 9.0], array_column($passages, 'start'));
        $this->assertSame([2.0, 6.0, 9.0, 9.0], array_column($passages, 'end'));
        // A passage's speaker is the first legislator named in it.
        $this->assertSame([null, null, 269, 342], array_column($passages, 'speaker'));
    }

    public function testDividesALongTurnAtASentenceAfterThirtySeconds(): void
    {
        $captions = [];
        for ($second = 0; $second < 50; $second += 5) {
            $captions[] = [(float) $second, 'word' . $second . ($second == 35 ? ' ends.' : ' goes on')];
        }

        // The first sentence to end after 30 seconds ends at 35 seconds.
        $passages = VideoPassages::build(self::lines($captions));
        $this->assertCount(2, $passages);
        $this->assertStringEndsWith('word35 ends.', $passages[0]['text']);
        $this->assertSame(40.0, $passages[1]['start']);
    }

    public function testDividesALongTurnWithNoSentenceAfterAMinute(): void
    {
        $captions = [];
        for ($second = 0; $second < 90; $second += 5) {
            $captions[] = [(float) $second, 'word' . $second . ' goes on'];
        }

        $passages = VideoPassages::build(self::lines($captions));
        $this->assertSame([0.0, 60.0], array_column($passages, 'start'));
    }

    public function testDecodesEntitiesAndDropsNonSpeech(): void
    {
        $this->assertSame(['member&#039;s', 'bill'], VideoPassages::words('[ Applause ] member&amp;#039;s bill'));
        $this->assertSame(['It\'s', 'the', 'bill'], VideoPassages::words('It&#039;s the [music] bill'));
        $this->assertSame([], VideoPassages::words('[music]'));
    }

    public function testTurnsRunFromJustBeforeAChyronToJustBeforeTheNextSpeakers(): void
    {
        // 554's chyrons at 1:00 and 1:20 are one turn; then 562's, and nobody known's.
        $turns = VideoPassages::turns([[60, 554], [80, 554], [120, 562], [400, null]]);

        $this->assertSame([
            ['start' => 55, 'end' => 119, 'speaker' => 554],
            ['start' => 115, 'end' => 300, 'speaker' => 562],
        ], $turns);
    }

    public function testATurnLastsAtLeastTenSecondsAndAtMostThreeMinutes(): void
    {
        $turns = VideoPassages::turns([[10, 1], [12, 2], [500, 1]]);

        // 1's first turn lasts ten seconds past their chyron, though 2's comes two seconds after;
        // 1's second ends three minutes after their chyron, since nobody follows.
        $this->assertSame([5, 7, 495], array_column($turns, 'start'));
        $this->assertSame([20, 192, 680], array_column($turns, 'end'));
    }

    public function testChyronsMoreThanThirtySecondsApartAreSeparateTurns(): void
    {
        // Chyrons up to 30 seconds apart are one turn. With nobody else named, each turn ends a
        // minute after its last chyron, even if that's after the next one starts.
        $turns = VideoPassages::turns([[0, 7], [30, 7], [61, 7]]);

        $this->assertSame([[0, 90], [56, 121]], array_map(
            fn($turn) => [$turn['start'], $turn['end']],
            $turns
        ));
    }

    public function testTheSpeakerAtAMomentIsWhoseTurnStartedLast(): void
    {
        $turns = VideoPassages::turns([[60, 554], [120, 562]]);

        $this->assertNull(VideoPassages::speaker_at($turns, 54.0));
        $this->assertSame(554, VideoPassages::speaker_at($turns, 55.0));
        $this->assertSame(554, VideoPassages::speaker_at($turns, 114.0));
        // Both turns include 1:56, but 562's started later.
        $this->assertSame(562, VideoPassages::speaker_at($turns, 116.0));
        $this->assertSame(562, VideoPassages::speaker_at($turns, 300.0));
        $this->assertNull(VideoPassages::speaker_at($turns, 301.0));
        $this->assertNull(VideoPassages::speaker_at([], 10.0));
    }

    public function testAListedTurnLastsUntilTheNextEntryHoweverLong(): void
    {
        // 554 is listed twice, then 562; nobody known (null) ends 562's turn; 7 is last.
        $turns = VideoPassages::turns([[60, 554], [80, 554], [120, 562], [900, null], [1000, 7]], true);

        $this->assertSame([
            ['start' => 55, 'end' => 79, 'speaker' => 554],
            ['start' => 75, 'end' => 119, 'speaker' => 554],
            ['start' => 115, 'end' => 899, 'speaker' => 562],
            ['start' => 995, 'end' => 1180, 'speaker' => 7],
        ], $turns);
    }

    /** A voice turn (voice_turns), as turns() takes them. */
    private static function voice(int $speaker, int $start, int $end): array
    {
        return ['start' => $start, 'end' => $end, 'speaker' => $speaker];
    }

    /** Turns' starts and ends. */
    private static function spans(array $turns): array
    {
        return array_map(fn($turn) => [$turn['start'], $turn['end']], $turns);
    }

    public function testATurnEndsWhenTheVoiceDoes(): void
    {
        // Sooner than three minutes after the chyron, or later, or even while it's still up.
        $this->assertSame([[55, 90]], self::spans(VideoPassages::turns([[60, 1], [70, 1]], false, [self::voice(1, 60, 90)])));
        $this->assertSame([[55, 900]], self::spans(VideoPassages::turns([[60, 1]], false, [self::voice(1, 60, 900)])));
        $this->assertSame([[55, 90]], self::spans(VideoPassages::turns([[60, 1], [85, 1], [110, 1]], false, [self::voice(1, 60, 90)])));
    }

    public function testATurnStartsWithTheVoiceButAtMostThirtySecondsBeforeTheChyron(): void
    {
        $this->assertSame([[80, 150]], self::spans(VideoPassages::turns([[100, 1]], false, [self::voice(1, 80, 150)])));
        $this->assertSame([[70, 150]], self::spans(VideoPassages::turns([[100, 1]], false, [self::voice(1, 20, 150)])));
        // Never later than without it.
        $this->assertSame([[95, 150]], self::spans(VideoPassages::turns([[100, 1]], false, [self::voice(1, 110, 150)])));
    }

    public function testATurnStillEndsWhenSomebodyElseIsNamed(): void
    {
        $turns = VideoPassages::turns([[60, 1], [120, 2]], false, [self::voice(1, 60, 300)]);
        $this->assertSame([55, 119], self::spans($turns)[0]);
    }

    public function testTextNamingNobodyWeKnowDoesNotCutOffTheVoice(): void
    {
        // Often it's OCR's garbling of their own name, or a banner.
        $rows = [[60, 1], [64, null], [75, null]];
        $this->assertSame([[55, 158]], self::spans(VideoPassages::turns($rows, false, [self::voice(1, 60, 158)])));
        // Somebody we know still does, after it.
        $turns = VideoPassages::turns([...$rows, [120, 2]], false, [self::voice(1, 60, 158)]);
        $this->assertSame([55, 119], self::spans($turns)[0]);
        // Without the voice, it still ends the turn.
        $this->assertSame([[55, 70]], self::spans(VideoPassages::turns($rows)));
        // So does a speaker list's entry, which is a real person even if we don't know who.
        $turns = VideoPassages::turns([[60, 1], [100, null]], true, [self::voice(1, 60, 158)]);
        $this->assertSame([[55, 99]], self::spans($turns));
    }

    public function testTheVoiceNamesNobody(): void
    {
        // Somebody else's voice, and this legislator's at another time, change nothing.
        $rows = [[60, 1], [400, 2]];
        $voice = [self::voice(2, 60, 90), self::voice(3, 60, 90), self::voice(1, 300, 350), self::voice(-101, 60, 90)];
        $this->assertSame(VideoPassages::turns($rows), VideoPassages::turns($rows, false, $voice));
        $this->assertSame([], VideoPassages::turns([], false, $voice));
    }

    public function testAVoiceThatStoppedBeforeTheChyronIsNotItsTurn(): void
    {
        // It would end the clip before they're named.
        $this->assertSame([[95, 160]], self::spans(VideoPassages::turns([[100, 1]], false, [self::voice(1, 60, 98)])));
    }

    public function testATurnGoesOnThroughAShortSilenceButNotALongOne(): void
    {
        $near = [self::voice(1, 60, 90), self::voice(1, 120, 150)];
        $this->assertSame([[55, 150]], self::spans(VideoPassages::turns([[60, 1]], false, $near)));
        $far = [self::voice(1, 60, 80), self::voice(1, 111, 150)];
        $this->assertSame([[55, 80]], self::spans(VideoPassages::turns([[60, 1]], false, $far)));
    }

    public function testChyronsWithinOneSpeechAreOneTurn(): void
    {
        $turns = VideoPassages::turns([[60, 1], [200, 1]], false, [self::voice(1, 60, 400)]);
        $this->assertSame([[55, 400]], self::spans($turns));

        // Another's turn doesn't keep them from being joined.
        $turns = VideoPassages::turns([[60, 1], [100, 2], [110, 1]], false, [self::voice(1, 60, 400)]);
        $this->assertSame([[55, 400, 1], [95, 110, 2]], array_map(array_values(...), $turns));
    }

    public function testAListedTurnEndsWithTheLastOfTheirVoice(): void
    {
        // They have the floor until the next entry, so a long silence doesn't end it.
        $voice = [self::voice(1, 60, 80), self::voice(1, 200, 300), self::voice(1, 500, 600)];
        $turns = VideoPassages::turns([[60, 1], [400, 2]], true, $voice);
        $this->assertSame([[55, 300], [395, 580]], self::spans($turns));

        $turns = VideoPassages::turns([[60, 1], [250, 2]], true, $voice);
        $this->assertSame([55, 249], self::spans($turns)[0]);
    }

    public function testTellsAHouseSpeakerListFromNamePlates(): void
    {
        $listed = ['Del. Destiny LeVere Bolling', 'Del. Jason S. Ballard'];
        $this->assertTrue(VideoPassages::is_speaker_list('house', null, $listed));

        // Only a House floor session has a list.
        $this->assertFalse(VideoPassages::is_speaker_list('senate', null, $listed));
        $this->assertFalse(VideoPassages::is_speaker_list('house', 12, $listed));
        $this->assertFalse(VideoPassages::is_speaker_list('house', null, []));

        // The House's old name plates, as OCR reads them, have the district on a second line.
        $this->assertFalse(VideoPassages::is_speaker_list('house', null, ["Del. Ward Armstrong\n10th District"]));
        // And anything else read from the screen.
        $this->assertFalse(VideoPassages::is_speaker_list('house', null, [...$listed, 'Public Testimony']));
    }

    public function testWhoeverIsHeardThroughoutAMeetingPresides(): void
    {
        // One short remark in each five minutes of half an hour, and one long speech.
        $chair = array_map(fn($i) => self::voice(1, $i * 300 + 10, $i * 300 + 20), range(0, 5));
        $speech = self::voice(2, 400, 1100);
        $this->assertSame(1, VideoPassages::presider([...$chair, $speech]));
        $this->assertSame(1, VideoPassages::presider([$speech, ...array_reverse($chair)]));

        // Officials, like the clerk who calls every roll, don't count.
        $clerk = array_map(fn($i) => self::voice(-102, $i * 300 + 30, $i * 300 + 40), range(0, 5));
        $this->assertSame(1, VideoPassages::presider([...$chair, ...$clerk]));
    }

    public function testNobodyPresidesWhenItIsNotClear(): void
    {
        $throughout = fn(int $person, int $count) => array_map(
            fn($i) => self::voice($person, $i * 300 + $person * 10, $i * 300 + $person * 10 + 10),
            range(0, $count - 1)
        );
        $this->assertNull(VideoPassages::presider([]));
        // Two people heard throughout.
        $this->assertNull(VideoPassages::presider([...$throughout(1, 6), ...$throughout(2, 5)]));
        // Nobody heard in enough of it.
        $this->assertNull(VideoPassages::presider([...$throughout(1, 4), self::voice(2, 1700, 1710)]));
        // Too short a meeting to tell.
        $this->assertNull(VideoPassages::presider($throughout(1, 2)));
    }

    public function testCountsOnlyTheVoiceWithinAClip(): void
    {
        $voice = [self::voice(1, 0, 15), self::voice(1, 40, 50), self::voice(1, 95, 200)];
        $this->assertSame(20, VideoPassages::spoken($voice, 10, 100));
        $this->assertSame(0, VideoPassages::spoken($voice, 55, 90));
    }
}
