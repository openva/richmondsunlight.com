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
        $lines = array();
        foreach ($captions as $i => $caption) {
            $lines[] = array(
                'id'          => 1000 + $i,
                'start'       => $caption[0],
                'text'        => $caption[1],
                'new_speaker' => $caption[2] ?? false,
                'speaker'     => $caption[3] ?? null,
            );
        }
        return $lines;
    }

    private static function texts(array $captions): array
    {
        return array_column(VideoPassages::build(self::lines($captions)), 'text');
    }

    public function testKeepsOnlyTheLastVersionOfAGrowingCaption(): void
    {
        $this->assertSame(array('This is the Senate of Virginia, Richmond, Virginia.'), self::texts(array(
            array(97.0, '&gt;&gt; This is the Senate of Virginia,'),
            array(99.0, '&gt;&gt; This is the Senate of Virginia,'),
            array(99.0, '&gt;&gt; This is the Senate of Virginia, Richmond, Virginia.'),
        )));
    }

    public function testDropsWordsRepeatedWhenACaptionSlides(): void
    {
        // "[music]" is dropped, and the second and third lines repeat the first's words.
        $this->assertSame(array('Heat. Heat. N.'), self::texts(array(
            array(10.0, '[music] Heat. Heat. N.'),
            array(13.0, 'Heat. Heat. N.'),
            array(13.0, 'Heat. Heat. N. [music]'),
        )));
    }

    public function testJoinsCaptionsThatSlideAndGrow(): void
    {
        // Each line drops the start of the last and adds to its end.
        $this->assertSame(array('The clerk will call the roll. Ayes 36, noes 3. The bill passes.'), self::texts(array(
            array(0.0, 'The clerk will call'),
            array(1.0, 'The clerk will call the roll.'),
            array(2.0, 'call the roll. Ayes 36,'),
            array(3.0, 'Ayes 36, noes 3.'),
            array(4.0, 'noes 3. The bill passes.'),
        )));
    }

    public function testKeepsCaptionsThatDontRepeat(): void
    {
        $this->assertSame(array('Thank you, Mr. Speaker. I have an introduction of the guests in the gallery.'), self::texts(array(
            array(0.0, 'Thank you, Mr.'),
            array(1.0, 'Speaker. I have an'),
            array(2.0, 'introduction of the'),
            array(3.0, 'guests in the gallery.'),
        )));
    }

    public function testDropsAWordRepeatedAtALinesStart(): void
    {
        // As production's aligned captions do ("And today is" and then "is one of those"). A word
        // said twice within a line is kept.
        $this->assertSame(array('And today is one of those days, the the best.'), self::texts(array(
            array(0.0, 'And today is'),
            array(1.0, 'is one of those'),
            array(2.0, 'days, the the best.'),
        )));
    }

    public function testStartsAPassageAtANewSpeaker(): void
    {
        $passages = VideoPassages::build(self::lines(array(
            array(0.0, 'The gentleman from Hanover.'),
            array(2.0, '&gt;&gt; Thank you, Mr. Speaker.'),
            array(4.0, 'I move the bill.'),
            array(6.0, 'Any discussion?', true),
            array(8.0, 'Senator Deeds.', false, 269),
            array(9.0, 'I rise in support.', false, 342),
        )));

        $this->assertSame(array(
            'The gentleman from Hanover.',
            'Thank you, Mr. Speaker. I move the bill.',
            'Any discussion? Senator Deeds.',
            'I rise in support.',
        ), array_column($passages, 'text'));
        $this->assertSame(array(1000, 1001, 1003, 1005), array_column($passages, 'id'));
        $this->assertSame(array(0.0, 2.0, 6.0, 9.0), array_column($passages, 'start'));
        $this->assertSame(array(2.0, 6.0, 9.0, 9.0), array_column($passages, 'end'));
        // A passage's speaker is the first legislator named in it.
        $this->assertSame(array(null, null, 269, 342), array_column($passages, 'speaker'));
    }

    public function testDividesALongTurnAtASentenceAfterThirtySeconds(): void
    {
        $captions = array();
        for ($second = 0; $second < 50; $second += 5) {
            $captions[] = array((float) $second, 'word' . $second . ($second == 35 ? ' ends.' : ' goes on'));
        }

        // The first sentence to end after 30 seconds ends at 35 seconds.
        $passages = VideoPassages::build(self::lines($captions));
        $this->assertCount(2, $passages);
        $this->assertStringEndsWith('word35 ends.', $passages[0]['text']);
        $this->assertSame(40.0, $passages[1]['start']);
    }

    public function testDividesALongTurnWithNoSentenceAfterAMinute(): void
    {
        $captions = array();
        for ($second = 0; $second < 90; $second += 5) {
            $captions[] = array((float) $second, 'word' . $second . ' goes on');
        }

        $passages = VideoPassages::build(self::lines($captions));
        $this->assertSame(array(0.0, 60.0), array_column($passages, 'start'));
    }

    public function testDecodesEntitiesAndDropsNonSpeech(): void
    {
        $this->assertSame(array('member&#039;s', 'bill'), VideoPassages::words('[ Applause ] member&amp;#039;s bill'));
        $this->assertSame(array('It\'s', 'the', 'bill'), VideoPassages::words('It&#039;s the [music] bill'));
        $this->assertSame(array(), VideoPassages::words('[music]'));
    }
}
