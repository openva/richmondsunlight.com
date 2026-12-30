<?php

use PHPUnit\Framework\TestCase;

/**
 * The video data that the API (Video::record_for_api(), for /1.1/video/{slug}.json) and legislators'
 * pages (Video::person_clips()) give, from a video that this test makes, and deletes afterward.
 *
 * Legislators are named by their people.id in video_index (as rs-video-processor writes it) and by
 * their terms.id in video_transcript. The two are the same for most legislators, but not for those
 * elected since 2024, so the video's speakers are two such delegates: Nicole Cole (people.id 554,
 * whose term is 546) and Kimberly Pope Adams (people.id 562), whose term's ID is 554. Joining
 * video_index to terms.id would name Pope Adams where Cole spoke.
 */
class VideoApiTest extends TestCase
{
    /** Higher than any video's ID (files.id is a smallint). */
    private const int FILE_ID = 65500;
    private const string SLUG = 'zzz9';

    /** Higher than any committee's ID. */
    private const int COMMITTEE = 65500;

    private const int COLE = 554;
    private const int COLE_TERM = 546;
    private const int POPE_ADAMS = 562;

    /** 2025's HB2049, and HB1561. */
    private const int BILL = 77600;
    private const int LAST_BILL = 76924;

    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
        $result = mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT COUNT(*) FROM terms WHERE (id = ? AND person_id = ?) OR (id = ? AND person_id = ?)',
            [self::COLE_TERM, self::COLE, self::COLE, self::POPE_ADAMS]
        );
        if ((int) mysqli_fetch_row($result)[0] !== 2) {
            $this->markTestSkipped('The legislators’ terms aren’t loaded (deploy/mysql/basic-contents.sql).');
        }

        $this->tearDown();
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO files SET id = ?, slug = ?, chamber = "house", title = "House Session",
                path = "https://video.richmondsunlight.com/house/floor/20260620.mp4",
                capture_directory = "/video/house/floor/20260620/", description = "",
                license = "public domain", type = "video", length = "01:00:00", date = "2026-06-20",
                date_created = NOW()',
            [self::FILE_ID, self::SLUG]
        );

        // HB2049 is taken up, Cole speaks, and then Pope Adams; and last, HB1561 is shown once.
        $chyrons = [
            ['00:00:50', 'bill', self::BILL, 'HB 2049'],
            ['00:01:00', 'legislator', self::COLE, 'Del. Nicole Cole'],
            ['00:01:05', 'legislator', self::COLE, 'Del. Nicole Cole'],
            ['00:03:00', 'legislator', self::POPE_ADAMS, 'Del. Kimberly Pope Adams'],
            ['00:03:05', 'legislator', self::POPE_ADAMS, 'Del. Kimberly Pope Adams'],
            ['00:04:00', 'bill', self::LAST_BILL, 'HB 1561'],
        ];
        foreach ($chyrons as $i => [$time, $type, $linked_id, $text]) {
            mysqli_execute_query(
                $GLOBALS['db'],
                'INSERT INTO video_index SET file_id = ?, time = ?, screenshot = ?, raw_text = ?, type = ?,
                    linked_id = ?, date_created = NOW()',
                [self::FILE_ID, $time, (string) (50 + $i), $text, $type, $linked_id]
            );
        }

        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO video_transcript SET file_id = ?, text = "Thank you, Mr. Speaker.",
                time_start = "00:01:01", time_end = "00:01:04", new_speaker = "y", legislator_id = ?,
                date_created = NOW()',
            [self::FILE_ID, self::COLE_TERM]
        );
    }

    protected function tearDown(): void
    {
        if (!isset($GLOBALS['db'])) {
            return;
        }
        foreach (['video_transcript', 'video_index', 'voice_turns'] as $table) {
            mysqli_execute_query($GLOBALS['db'], 'DELETE FROM ' . $table . ' WHERE file_id = ?', [self::FILE_ID]);
        }
        mysqli_execute_query($GLOBALS['db'], 'DELETE FROM files WHERE id = ?', [self::FILE_ID]);
        mysqli_execute_query(
            $GLOBALS['db'],
            'DELETE FROM committee_members WHERE committee_id = ?',
            [self::COMMITTEE]
        );
    }

    public function testTheVideosSpeakersAreWhoSpoke(): void
    {
        $video = Video::record_for_api(self::SLUG);

        $this->assertSame(['ntcole', 'kppopeadams'], array_column($video['speakers'], 'shortname'));
        $this->assertSame(['Cole, Nicole', 'Pope Adams, Kimberly'], array_column($video['speakers'], 'name'));
        $this->assertStringContainsString('Cole', $video['speakers'][0]['label']);
        $this->assertCount(1, $video['speakers'][0]['starts']);
    }

    /**
     * Each bill is a clip of its own, even one whose chyron is in only one frame, and even the last.
     */
    public function testTheVideosBillsAreTheOnesTakenUp(): void
    {
        $video = Video::record_for_api(self::SLUG);

        $this->assertSame(['hb2049', 'hb1561'], array_column($video['bills'], 'number'));
        $this->assertSame(2025, $video['bills'][0]['year']);
        $this->assertSame('https://www.richmondsunlight.com/bill/2025/hb2049/', $video['bills'][0]['url']);
        // Around the moment each is shown (padded, for one frame: MIN_FUZZ_FOR_SAME_TIME), not from
        // one to the other.
        $this->assertLessThan(100, $video['bills'][0]['end']);
        $this->assertGreaterThan(200, $video['bills'][1]['start']);
    }

    /**
     * The transcript's speakers are terms.ids.
     */
    public function testTheTranscriptNamesItsSpeaker(): void
    {
        $video = Video::record_for_api(self::SLUG);

        $this->assertCount(1, $video['transcript']);
        $this->assertEquals(61, $video['transcript'][0]['start']);
        $this->assertSame('ntcole', $video['transcript'][0]['speaker']['shortname']);
        $this->assertSame('Thank you, Mr. Speaker.', $video['transcript'][0]['lines'][0]['text']);
        $this->assertSame('https://api.richmondsunlight.com/1.1/video/' . self::SLUG . '.vtt', $video['captions']);
    }

    public function testTheVideoIsDescribed(): void
    {
        $video = Video::record_for_api(self::SLUG);

        $this->assertSame('available', $video['status']);
        $this->assertSame('floor', $video['meeting']['type']);
        $this->assertSame('https://www.richmondsunlight.com/video/' . self::SLUG . '/2026-06-20-house-floor/', $video['url']);
        $this->assertSame('https://video.richmondsunlight.com/house/floor/20260620.mp4', $video['media']['mp4']);
        $this->assertSame(3600, $video['length']);
        $this->assertSame([], $video['same_day']);
        $this->assertSame([], $video['pending']);
    }

    public function testThereIsNoSuchVideo(): void
    {
        $this->assertNull(Video::record_for_api('zzx9'));
        $this->assertNull(Video::record_for_api('not a slug'));
    }

    /**
     * Cole's clip runs from just before she's first identified until just before the next
     * speaker, and is about the bill whose chyron was shown beforehand.
     */
    public function testALegislatorsClips(): void
    {
        $clips = array_values(array_filter(
            Video::person_clips(self::COLE),
            fn($clip) => $clip['file_id'] === self::FILE_ID
        ));

        $this->assertCount(1, $clips);
        $this->assertSame(self::SLUG, $clips[0]['slug']);
        $this->assertSame(55, $clips[0]['start']);
        $this->assertSame(179, $clips[0]['end']);
        $this->assertSame('hb2049', $clips[0]['bill']['number']);
    }

    /**
     * Pope Adams's clips are hers, not those of the legislator whose people.id is her terms.id.
     */
    public function testAnotherLegislatorsClips(): void
    {
        $clips = array_values(array_filter(
            Video::person_clips(self::POPE_ADAMS),
            fn($clip) => $clip['file_id'] === self::FILE_ID
        ));

        $this->assertCount(1, $clips);
        $this->assertSame(175, $clips[0]['start']);
        // Nobody speaks after her, so three minutes after she's last identified.
        $this->assertSame(185 + 180, $clips[0]['end']);
    }

    /**
     * The video's speakers are the House's speaker list (each named "Del. ..."), with an entry
     * only as each starts, so a clip lasts until the next entry, however long that is: here, Cole's
     * second entry, seven minutes after Pope Adams's. Read from name plates, as in a Senate
     * session, the same rows would end her clip three minutes after she was last identified.
     */
    public function testAListedSpeakersClipLastsUntilTheNextEntry(): void
    {
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO video_index SET file_id = ?, time = "00:10:00", screenshot = "601",
                raw_text = "Del. Nicole Cole", type = "legislator", linked_id = ?, date_created = NOW()',
            [self::FILE_ID, self::COLE]
        );
        $end = function (): int {
            $clips = array_values(array_filter(
                Video::person_clips(self::POPE_ADAMS),
                fn($clip) => $clip['file_id'] === self::FILE_ID
            ));
            $this->assertCount(1, $clips);
            return $clips[0]['end'];
        };

        $this->assertSame(599, $end());

        mysqli_execute_query($GLOBALS['db'], 'UPDATE files SET chamber = "senate" WHERE id = ?', [self::FILE_ID]);
        $this->assertSame(185 + 180, $end());
    }

    /**
     * Where a legislator's voice was recognized too, a clip of them starts and ends with it, as
     * search's turns do, but still ends before the next speaker. The voice alone makes no clip.
     */
    public function testAClipsBoundsAreTheVoices(): void
    {
        $voice = [
            [self::COLE, 40, 130],
            [self::POPE_ADAMS, 180, 250],
            [self::COLE, 1000, 1100],
        ];
        $turns = [];
        foreach ($voice as [$person_id, $start, $end]) {
            mysqli_execute_query(
                $GLOBALS['db'],
                'INSERT INTO voice_turns SET file_id = ?, person_id = ?, start_seconds = ?, end_seconds = ?,
                    similarity = 0.7, date_created = NOW()',
                [self::FILE_ID, $person_id, $start, $end]
            );
            $turns[] = ['start' => $start, 'end' => $end, 'speaker' => $person_id];
        }
        $rows = [[60, self::COLE], [65, self::COLE], [180, self::POPE_ADAMS], [185, self::POPE_ADAMS]];

        foreach (['house' => [[40, 130], [175, 250]], 'senate' => [[40, 130], [175, 250]]] as $chamber => $expected) {
            mysqli_execute_query($GLOBALS['db'], 'UPDATE files SET chamber = ? WHERE id = ?', [$chamber, self::FILE_ID]);
            $clips = [];
            foreach ([self::COLE, self::POPE_ADAMS] as $person_id) {
                foreach (Video::person_clips($person_id) as $clip) {
                    if ($clip['file_id'] === self::FILE_ID) {
                        $clips[] = [$clip['start'], $clip['end']];
                        $this->assertSame($clip['end'] - $clip['start'], $clip['duration']);
                    }
                }
            }
            $this->assertSame($expected, $clips, $chamber);
        }
        $this->assertSame($expected, array_map(
            fn($turn) => [$turn['start'], $turn['end']],
            VideoPassages::turns($rows, false, $turns)
        ));
    }

    /**
     * On-screen text that names nobody we know ends a clip, unless the legislator is heard to go on.
     */
    public function testTextNamingNobodyWeKnowDoesNotCutOffTheVoice(): void
    {
        mysqli_execute_query($GLOBALS['db'], 'UPDATE files SET chamber = "senate" WHERE id = ?', [self::FILE_ID]);
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO video_index SET file_id = ?, time = "00:01:10", screenshot = "71",
                raw_text = "NICOLE C0LE an", type = "legislator", linked_id = NULL, date_created = NOW()',
            [self::FILE_ID]
        );
        $clips = fn(): array => array_values(array_map(
            fn($clip) => [$clip['start'], $clip['end']],
            array_filter(Video::person_clips(self::COLE), fn($clip) => $clip['file_id'] === self::FILE_ID)
        ));
        $this->assertSame([[55, 75]], $clips());

        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO voice_turns SET file_id = ?, person_id = ?, start_seconds = 60, end_seconds = 300,
                similarity = 0.7, date_created = NOW()',
            [self::FILE_ID, self::COLE]
        );
        // Up to when Pope Adams is named, at 3:00.
        $this->assertSame([[55, 179]], $clips());
    }

    /**
     * Name plates more than thirty seconds apart are separate clips, unless the legislator is
     * heard speaking throughout.
     */
    public function testNamePlatesWithinOneSpeechAreOneClip(): void
    {
        mysqli_execute_query($GLOBALS['db'], 'UPDATE files SET chamber = "senate" WHERE id = ?', [self::FILE_ID]);
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO video_index SET file_id = ?, time = "00:05:00", screenshot = "301",
                raw_text = "Del. Kimberly Pope Adams", type = "legislator", linked_id = ?, date_created = NOW()',
            [self::FILE_ID, self::POPE_ADAMS]
        );
        $clips = fn(): array => array_values(array_map(
            fn($clip) => [$clip['start'], $clip['end']],
            array_filter(Video::person_clips(self::POPE_ADAMS), fn($clip) => $clip['file_id'] === self::FILE_ID)
        ));
        $this->assertCount(2, $clips());

        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO voice_turns SET file_id = ?, person_id = ?, start_seconds = 180, end_seconds = 420,
                similarity = 0.7, date_created = NOW()',
            [self::FILE_ID, self::POPE_ADAMS]
        );
        $this->assertSame([[175, 420]], $clips());
    }

    /**
     * Whoever presides over a committee's meeting says a few words between everybody else's, so
     * only the clips in which they're heard for half a minute are theirs to show.
     */
    public function testAChairsShortRemarksAreNotClips(): void
    {
        $this->makeCommitteeMeeting();
        // Cole is heard throughout, but only once, at 1:00, for long.
        $this->hear(self::COLE, [[60, 100], [400, 410], [700, 710], [1000, 1010]]);
        $this->assertSame([[55, 100]], $this->spans(self::COLE));
        // Pope Adams isn't presiding, so a short clip is kept.
        $this->hear(self::POPE_ADAMS, [[180, 190]]);
        $this->assertSame([[175, 190]], $this->spans(self::POPE_ADAMS));

        // Nor does it apply to a floor session.
        mysqli_execute_query(
            $GLOBALS['db'],
            'UPDATE files SET title = "Senate Session", committee_id = NULL WHERE id = ?',
            [self::FILE_ID]
        );
        $this->assertCount(2, $this->spans(self::COLE));
    }

    /**
     * Without a record of voices, there's no telling how long a chair spoke, so all are kept.
     */
    public function testAChairsClipsAreAllKeptWithoutTheirVoice(): void
    {
        $this->makeCommitteeMeeting();
        $this->assertCount(2, $this->spans(self::COLE));
        $this->hear(self::POPE_ADAMS, [[180, 190]]);
        $this->assertCount(2, $this->spans(self::COLE));
    }

    /**
     * Where the voices don't show who presides, it's the committee's recorded chair, if they were
     * on it that day; where they show that somebody else does, it isn't.
     */
    public function testTheCommitteesChairPresidesUnlessSomebodyElseIsHeardTo(): void
    {
        $this->makeCommitteeMeeting();
        $this->hear(self::COLE, [[60, 100], [400, 410]]);
        $this->assertCount(2, $this->spans(self::COLE));

        $this->makeChair(self::COLE);
        $this->assertSame([[55, 100]], $this->spans(self::COLE));

        $end = fn(?string $date) => mysqli_execute_query(
            $GLOBALS['db'],
            'UPDATE committee_members SET date_ended = ? WHERE committee_id = ? AND representative_id = ?',
            [$date, self::COMMITTEE, self::COLE]
        );
        $end('2026-06-19');
        $this->assertCount(2, $this->spans(self::COLE));

        $end(null);
        $this->hear(self::POPE_ADAMS, [[180, 190], [480, 490], [780, 790], [1080, 1090]]);
        $this->assertCount(2, $this->spans(self::COLE));
    }

    /**
     * Nor are the clips in which whoever presides mostly takes motions and votes, by the transcript
     * of what they say. What others say meanwhile doesn't count.
     */
    public function testAChairsMotionsAndVotesAreNotClips(): void
    {
        $this->makeCommitteeMeeting();
        $this->hear(self::COLE, [[60, 100], [400, 440], [700, 710], [1000, 1010]]);
        $this->assertCount(2, $this->spans(self::COLE));

        $this->say('00:01:10', '00:01:20', 'There’s a motion and a second. All in favor, say aye.');
        $this->say('00:06:50', '00:07:00', 'I worry that this would cost localities more than they can afford.');
        $this->assertSame([[395, 440]], $this->spans(self::COLE));

        // Pope Adams isn't presiding, so it doesn't apply.
        $this->hear(self::POPE_ADAMS, [[180, 220]]);
        $this->say('00:03:10', '00:03:20', 'I move to report the bill.');
        $this->assertCount(1, $this->spans(self::POPE_ADAMS));

        // What's said after Cole stops, though still in the clip, isn't Cole's.
        mysqli_execute_query($GLOBALS['db'], 'DELETE FROM voice_turns WHERE file_id = ? AND start_seconds = 400', [self::FILE_ID]);
        $this->hear(self::COLE, [[400, 420], [430, 450]]);
        $this->say('00:07:01', '00:07:08', 'So moved. Second. I move that we adopt the substitute and then report the bill.');
        $this->assertSame([[395, 450]], $this->spans(self::COLE));
    }

    private function say(string $start, string $end, string $text): void
    {
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO video_transcript SET file_id = ?, text = ?, time_start = ?, time_end = ?,
                date_created = NOW()',
            [self::FILE_ID, $text, $start, $end]
        );
    }

    /** Make the video a committee's, with no transcript yet, in which Cole is also named at 6:40. */
    private function makeCommitteeMeeting(): void
    {
        mysqli_execute_query($GLOBALS['db'], 'DELETE FROM video_transcript WHERE file_id = ?', [self::FILE_ID]);
        mysqli_execute_query(
            $GLOBALS['db'],
            'UPDATE files SET chamber = "senate", title = "Senate Test Committee", committee_id = ? WHERE id = ?',
            [self::COMMITTEE, self::FILE_ID]
        );
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO video_index SET file_id = ?, time = "00:06:40", screenshot = "400",
                raw_text = "Del. Nicole Cole", type = "legislator", linked_id = ?, date_created = NOW()',
            [self::FILE_ID, self::COLE]
        );
    }

    private function makeChair(int $person_id): void
    {
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO committee_members SET committee_id = ?, representative_id = ?, position = "chair",
                date_started = "2026-01-14", date_created = NOW()',
            [self::COMMITTEE, $person_id]
        );
    }

    /** @param list<array{0: int, 1: int}> $turns When their voice is recognized, in seconds */
    private function hear(int $person_id, array $turns): void
    {
        foreach ($turns as [$start, $end]) {
            mysqli_execute_query(
                $GLOBALS['db'],
                'INSERT INTO voice_turns SET file_id = ?, person_id = ?, start_seconds = ?, end_seconds = ?,
                    similarity = 0.7, date_created = NOW()',
                [self::FILE_ID, $person_id, $start, $end]
            );
        }
    }

    /** @return list<array{0: int, 1: int}> When a legislator's clips of this video start and end */
    private function spans(int $person_id): array
    {
        return array_values(array_map(
            fn($clip) => [$clip['start'], $clip['end']],
            array_filter(Video::person_clips($person_id), fn($clip) => $clip['file_id'] === self::FILE_ID)
        ));
    }

    /**
     * A legislator's page gets their clips from Memcached, where they're kept as person_clips()
     * found them.
     */
    public function testALegislatorsClipsCanBeOfOnlySomeRecordings(): void
    {
        $this->assertSame([self::FILE_ID], array_column(Video::person_clips(self::COLE, [self::FILE_ID]), 'file_id'));
        $this->assertSame([], Video::person_clips(self::COLE, [self::FILE_ID - 1]));
        $this->assertSame([], Video::person_clips(self::COLE, []));
    }

    /** Cole speaks from 0:55 to 2:59, and Pope Adams from 2:55. */
    public function testABillsDefaultClipIsTheLongestOfItsPatronSpeaking(): void
    {
        $clip = fn(int $start, int $end, int $file_id = self::FILE_ID): array => [
            'file_id' => (string) $file_id, 'start' => $start, 'end' => $end, 'duration' => $end - $start,
        ];
        $clips = [$clip(0, 50), $clip(60, 95), $clip(90, 150), $clip(1000, 2000), $clip(60, 900, self::FILE_ID - 1)];

        $this->assertSame(2, Video::default_bill_clip($clips, self::COLE));

        // The first, if the patron doesn't speak in any, or there's no patron.
        $this->assertSame(0, Video::default_bill_clip($clips, self::POPE_ADAMS));
        $this->assertSame(0, Video::default_bill_clip($clips, 0));

        // The first of two as long as each other.
        $this->assertSame(1, Video::default_bill_clip([$clip(0, 50), $clip(60, 95), $clip(100, 135)], self::COLE));

        // Speaking for less than 30 seconds of it isn't enough.
        $this->assertSame(0, Video::default_bill_clip([$clip(400, 500), $clip(150, 400)], self::COLE));
        $this->assertSame(1, Video::default_bill_clip([$clip(400, 500), $clip(149, 400)], self::COLE));
    }

    public function testALegislatorsClipsAreCached(): void
    {
        if (MEMCACHED_SERVER == '') {
            $this->markTestSkipped('Memcached is not configured');
        }
        $mc = new Memcached();
        $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
        $key = 'person-clips-' . self::COLE;
        $mc->delete($key);

        try {
            $clips = Video::cached_person_clips(self::COLE);
            $this->assertSame(Video::person_clips(self::COLE), $clips);
            $this->assertNotSame([], $clips);
            $this->assertSame($clips, $mc->get($key));
            $this->assertSame($clips, Video::cached_person_clips(self::COLE));
        } finally {
            $mc->delete($key);
        }
    }
}
