<?php

use PHPUnit\Framework\TestCase;

class VideoIntegrationTest extends TestCase
{
    private static bool $dbAvailable = false;

    public static function setUpBeforeClass(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            return;
        }
        self::$dbAvailable = true;
    }

    protected function setUp(): void
    {
        if (!self::$dbAvailable) {
            $this->markTestSkipped('Database not available');
        }
    }

    // --- Data availability ---

    public function testVideoIndexTableHasData(): void
    {
        $result = mysqli_query($GLOBALS['db'], 'SELECT COUNT(*) as count FROM video_index');
        $row = mysqli_fetch_assoc($result);
        $this->assertGreaterThan(0, (int) $row['count'], 'video_index table should contain data');
    }

    public function testVideoFilesWithCaptureDirectoryExist(): void
    {
        $result = mysqli_query($GLOBALS['db'], 'SELECT COUNT(*) as count FROM files WHERE type="video" AND capture_directory IS NOT NULL');
        $row = mysqli_fetch_assoc($result);
        if ((int) $row['count'] === 0) {
            $this->markTestSkipped('No video files with capture_directory in test database');
        }
        $this->assertGreaterThan(0, (int) $row['count'], 'files table should contain videos with capture_directory');
    }

    // --- index_clips() ---

    public function testIndexClipsSetsClipsProperty(): void
    {
        $videoData = $this->fetchVideoWithIndexData();
        if ($videoData === null) {
            $this->markTestSkipped('No videos with video_index data found');
        }

        $video = new Video();
        $video->id = $videoData['id'];
        $video->clip_type = 'bills';
        $video->fuzz = 5;

        if ($video->index_clips() !== true) {
            $this->markTestSkipped("index_clips returned false for video {$videoData['id']}");
        }

        $this->assertIsObject($video->clips);
        $this->assertGreaterThan(0, count((array) $video->clips));
    }

    public function testIndexClipsClipHasRequiredProperties(): void
    {
        $videoData = $this->fetchVideoWithIndexData();
        if ($videoData === null) {
            $this->markTestSkipped('No videos with video_index data found');
        }

        $video = new Video();
        $video->id = $videoData['id'];
        $video->clip_type = 'bills';
        $video->fuzz = 5;

        if ($video->index_clips() !== true) {
            $this->markTestSkipped("index_clips returned false");
        }

        $clips = (array) $video->clips;
        $firstClip = reset($clips);
        $this->assertTrue(isset($firstClip->screenshot), 'Clip should have screenshot property');
        $this->assertTrue(isset($firstClip->start), 'Clip should have start time');
        $this->assertTrue(isset($firstClip->end), 'Clip should have end time');
        $this->assertTrue(isset($firstClip->duration), 'Clip should have duration');
    }

    public function testIndexClipsScreenshotUrlUsesHttps(): void
    {
        $videoData = $this->fetchVideoWithIndexData();
        if ($videoData === null) {
            $this->markTestSkipped('No videos with video_index data found');
        }

        $video = new Video();
        $video->id = $videoData['id'];
        $video->clip_type = 'bills';
        $video->fuzz = 5;

        if ($video->index_clips() !== true) {
            $this->markTestSkipped("index_clips returned false");
        }

        $clips = (array) $video->clips;
        $firstClip = reset($clips);
        if (!isset($firstClip->screenshot)) {
            $this->markTestSkipped('No screenshot on first clip');
        }

        $this->assertStringStartsWith('https://', $firstClip->screenshot);
    }

    public function testIndexClipsScreenshotUrlExcludesScreenshotsDirectory(): void
    {
        $videoData = $this->fetchVideoWithIndexData();
        if ($videoData === null) {
            $this->markTestSkipped('No videos with video_index data found');
        }

        $video = new Video();
        $video->id = $videoData['id'];
        $video->clip_type = 'bills';
        $video->fuzz = 5;

        if ($video->index_clips() !== true) {
            $this->markTestSkipped("index_clips returned false");
        }

        $clips = (array) $video->clips;
        $firstClip = reset($clips);
        if (!isset($firstClip->screenshot)) {
            $this->markTestSkipped('No screenshot on first clip');
        }

        $this->assertStringNotContainsString('/screenshots/', $firstClip->screenshot);
    }

    // --- by_bill() ---

    public function testByBillReturnsClipsArray(): void
    {
        $billData = $this->fetchBillWithVideoData();
        if ($billData === null) {
            $this->markTestSkipped('No bills with video_index data found');
        }

        $video = new Video();
        $video->bill_id = $billData['bill_id'];
        $clips = $video->by_bill();

        $this->assertIsArray($clips);
        $this->assertGreaterThan(0, count($clips));
    }

    public function testByBillClipHasRequiredFields(): void
    {
        $billData = $this->fetchBillWithVideoData();
        if ($billData === null) {
            $this->markTestSkipped('No bills with video_index data found');
        }

        $video = new Video();
        $video->bill_id = $billData['bill_id'];
        $clips = $video->by_bill();

        if ($clips === false || !is_array($clips) || count($clips) === 0) {
            $this->markTestSkipped('by_bill returned no clips');
        }

        $firstClip = $clips[0];
        $this->assertArrayHasKey('screenshot', $firstClip);
        $this->assertArrayHasKey('start', $firstClip);
        $this->assertArrayHasKey('end', $firstClip);
        $this->assertArrayHasKey('chamber', $firstClip);
        $this->assertArrayHasKey('date', $firstClip);
    }

    public function testByBillScreenshotUrlStartsWithExpectedDomain(): void
    {
        $billData = $this->fetchBillWithVideoData();
        if ($billData === null) {
            $this->markTestSkipped('No bills with video_index data found');
        }

        $video = new Video();
        $video->bill_id = $billData['bill_id'];
        $clips = $video->by_bill();

        if ($clips === false || !is_array($clips) || count($clips) === 0) {
            $this->markTestSkipped('by_bill returned no clips');
        }

        $this->assertStringStartsWith('https://video.richmondsunlight.com/', $clips[0]['screenshot']);
    }

    public function testByBillScreenshotUrlExcludesScreenshotsDirectory(): void
    {
        $billData = $this->fetchBillWithVideoData();
        if ($billData === null) {
            $this->markTestSkipped('No bills with video_index data found');
        }

        $video = new Video();
        $video->bill_id = $billData['bill_id'];
        $clips = $video->by_bill();

        if ($clips === false || !is_array($clips) || count($clips) === 0) {
            $this->markTestSkipped('by_bill returned no clips');
        }

        $this->assertStringNotContainsString('/screenshots/', $clips[0]['screenshot']);
    }

    public function testByBillScreenshotFilenameHasEightCharacterPadding(): void
    {
        $billData = $this->fetchBillWithVideoData();
        if ($billData === null) {
            $this->markTestSkipped('No bills with video_index data found');
        }

        $video = new Video();
        $video->bill_id = $billData['bill_id'];
        $clips = $video->by_bill();

        if ($clips === false || !is_array($clips) || count($clips) === 0) {
            $this->markTestSkipped('by_bill returned no clips');
        }

        $filename = basename($clips[0]['screenshot']);
        $this->assertMatchesRegularExpression('/^\d{8}\.jpg$/', $filename, 'Screenshot filename should be 8 digits padded');
    }

    /**
     * video_clips is the only record of some older video's bills, so by_bill() uses it for
     * recordings with no chyrons for the bill, and only there.
     */
    public function testByBillAddsStoredClipsForVideoWithoutChyrons(): void
    {
        $db = $GLOBALS['db'];
        $bill = mysqli_fetch_row(mysqli_query($db, 'SELECT id FROM bills
            WHERE id NOT IN (SELECT linked_id FROM video_index WHERE type = "bill" AND linked_id IS NOT NULL)
            AND id NOT IN (SELECT bill_id FROM video_clips WHERE bill_id IS NOT NULL) LIMIT 1'));
        $files = mysqli_fetch_all(mysqli_query($db, 'SELECT id FROM files ORDER BY date LIMIT 2'));
        if ($bill === null || count($files) < 2) {
            $this->markTestSkipped('Needs a bill without video and two files');
        }
        [$billId, $archivedFile, $indexedFile] = [(int) $bill[0], (int) $files[0][0], (int) $files[1][0]];

        mysqli_begin_transaction($db);
        try {
            // The newer video has a chyron for the bill, so its stored clips are not used.
            mysqli_query($db, "INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
                VALUES ($indexedFile, '00:10:00', '600', 'HB1', 'bill', $billId, 'n', NOW())");
            mysqli_query($db, "INSERT INTO video_clips (legislator_id, bill_id, file_id, time_start, time_end, screenshot, date_created) VALUES
                (NULL, $billId, $archivedFile, '00:01:40', '00:02:10', '//video.richmondsunlight.com/senate/floor/20090210/00000100.jpg', NOW()),
                (NULL, $billId, $indexedFile, '00:20:00', '00:21:00', 'x', NOW()),
                (269, $billId, $archivedFile, '00:05:00', '00:06:00', 'x', NOW())");

            $video = new Video();
            $video->bill_id = $billId;
            $clips = $video->by_bill();
        } finally {
            mysqli_rollback($db);
        }

        $this->assertIsArray($clips);
        $this->assertSame([$archivedFile, $indexedFile], array_map(fn($clip) => (int) $clip['file_id'], $clips));
        $this->assertSame(90, $clips[0]['start']);
        $this->assertSame(140, $clips[0]['end']);
        $this->assertSame('https://video.richmondsunlight.com/senate/floor/20090210/00000100.jpg', $clips[0]['screenshot']);
    }

    /**
     * Ignored chyrons are left out of a bill's clips. A video whose only chyrons for the bill are
     * ignored counts as having none, so its stored clips are used.
     */
    public function testByBillLeavesOutIgnoredChyrons(): void
    {
        $db = $GLOBALS['db'];
        $bill = mysqli_fetch_row(mysqli_query($db, 'SELECT id FROM bills
            WHERE id NOT IN (SELECT linked_id FROM video_index WHERE type = "bill" AND linked_id IS NOT NULL)
            AND id NOT IN (SELECT bill_id FROM video_clips WHERE bill_id IS NOT NULL) LIMIT 1'));
        $files = mysqli_fetch_all(mysqli_query($db, 'SELECT id FROM files ORDER BY date LIMIT 2'));
        if ($bill === null || count($files) < 2) {
            $this->markTestSkipped('Needs a bill without video and two files');
        }
        [$billId, $archivedFile, $indexedFile] = [(int) $bill[0], (int) $files[0][0], (int) $files[1][0]];

        mysqli_begin_transaction($db);
        try {
            // The newer video's chyrons: two in use, and an ignored one 20 seconds after them.
            mysqli_query($db, "INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created) VALUES
                ($indexedFile, '00:10:00', '600', 'HB1', 'bill', $billId, 'n', NOW()),
                ($indexedFile, '00:10:20', '620', 'HB1', 'bill', $billId, 'n', NOW()),
                ($indexedFile, '00:10:40', '640', 'HB1', 'bill', $billId, 'y', NOW())");
            // The older video has only an ignored chyron for the bill, and a stored clip.
            mysqli_query($db, "INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
                VALUES ($archivedFile, '00:30:00', '1800', 'HB1', 'bill', $billId, 'y', NOW())");
            mysqli_query($db, "INSERT INTO video_clips (legislator_id, bill_id, file_id, time_start, time_end, screenshot, date_created)
                VALUES (NULL, $billId, $archivedFile, '00:01:40', '00:02:10', '', NOW())");

            $video = new Video();
            $video->bill_id = $billId;
            $clips = $video->by_bill();
        } finally {
            mysqli_rollback($db);
        }

        $this->assertIsArray($clips);
        $this->assertSame([$archivedFile, $indexedFile], array_map(fn($clip) => (int) $clip['file_id'], $clips));
        $this->assertSame(90, $clips[0]['start']);
        $this->assertSame(590, $clips[1]['start']);
        $this->assertSame(630, $clips[1]['end']);
    }

    // --- identify_speakers() ---

    /**
     * Every line of each segment whose speaker is identified is saved, including the last segment's.
     */
    public function testIdentifySpeakersSavesEverySegment(): void
    {
        $db = $GLOBALS['db'];
        $fileId = 65001;

        mysqli_begin_transaction($db);
        try {
            mysqli_query($db, "INSERT INTO video_transcript (file_id, text, time_start, time_end, new_speaker, date_created) VALUES
                ($fileId, 'The clerk will call the roll.', '00:00:01', '00:00:03', 'y', NOW()),
                ($fileId, 'Good morning.', '00:00:04', '00:00:05', 'y', NOW()),
                ($fileId, 'Without objection,', '00:00:06', '00:00:07', 'y', NOW()),
                ($fileId, 'so ordered.', '00:00:08', '00:00:09', 'n', NOW())");

            $video = new Video();
            $video->file_id = $fileId;
            $identified = $video->identify_speakers();
            $lines = mysqli_fetch_all(mysqli_query($db, "SELECT legislator_id FROM video_transcript
                WHERE file_id = $fileId ORDER BY time_start"));
        } finally {
            mysqli_rollback($db);
        }

        $this->assertTrue($identified);
        $this->assertSame(
            [HOUSE_SPEAKER_ID, null, HOUSE_SPEAKER_ID, HOUSE_SPEAKER_ID],
            array_map(fn($line) => $line[0] === null ? null : (string) $line[0], $lines)
        );
    }

    /**
     * Two legislators with the same surname are told apart by how they're introduced, and how one is
     * introduced doesn't affect who the next is taken to be.
     */
    public function testIdentifySpeakersUsesEachIntroductionsTitle(): void
    {
        $db = $GLOBALS['db'];
        $fileId = 65001;

        mysqli_begin_transaction($db);
        try {
            mysqli_query($db, "INSERT INTO files (id, chamber, description, license, type, date, date_created)
                VALUES ($fileId, 'house', '', '', 'video', '2025-01-08', NOW())");
            $terms = [];
            foreach (['male', 'female'] as $sex) {
                mysqli_query($db, "INSERT INTO people (shortname, name, name_formal, sex, date_created)
                    VALUES ('zz-quibbly-$sex', 'Quibbly, $sex', '$sex Quibbly', '$sex', NOW())");
                $personId = mysqli_insert_id($db);
                mysqli_query($db, "INSERT INTO terms (person_id, name_formatted, lis_shortname, lis_id, chamber,
                        district_id, date_started, partisanship, date_created, date_modified)
                    VALUES ($personId, 'quibbly', 'quibbly', 0, 'house', 0, '2024-01-10', 50, NOW(), NOW())");
                $terms[$sex] = (string) mysqli_insert_id($db);
            }
            mysqli_query($db, "INSERT INTO video_transcript (file_id, text, time_start, time_end, new_speaker, date_created) VALUES
                ($fileId, 'The gentleman from Fairfax, Mr. Quibbly.', '00:00:01', '00:00:02', 'y', NOW()),
                ($fileId, 'Good morning.', '00:00:03', '00:00:04', 'y', NOW()),
                ($fileId, 'The gentlewoman from Norfolk, Ms. Quibbly.', '00:00:05', '00:00:06', 'y', NOW()),
                ($fileId, 'Good afternoon.', '00:00:07', '00:00:08', 'y', NOW()),
                ($fileId, 'The senator from Norfolk, Senator Quibbly.', '00:00:09', '00:00:10', 'y', NOW()),
                ($fileId, 'Good evening.', '00:00:11', '00:00:12', 'y', NOW())");

            $video = new Video();
            $video->file_id = $fileId;
            $video->identify_speakers();
            $speakers = array_column(mysqli_fetch_all(mysqli_query($db, "SELECT text, legislator_id FROM video_transcript
                WHERE file_id = $fileId ORDER BY time_start")), 1, 0);
        } finally {
            mysqli_rollback($db);
        }

        $this->assertSame($terms['male'], (string) $speakers['Good morning.']);
        $this->assertSame($terms['female'], (string) $speakers['Good afternoon.']);
        // "Senator" could be either of them.
        $this->assertNull($speakers['Good evening.']);
    }

    // --- submit() ---

    /**
     * The IDs are numbers, whatever was submitted: they're not in quotation marks in the SQL.
     */
    public function testSubmitTreatsIdsAsNumbers(): void
    {
        $db = $GLOBALS['db'];
        $submitted = [
            'chamber' => 'house',
            'title' => 'Submitted',
            'description' => 'Submitted',
            'date' => '1999-01-01',
            'length' => '00:00:01',
        ];
        $titled = fn() => (int) mysqli_fetch_row(mysqli_query($db, 'SELECT COUNT(*) FROM files WHERE title = "Submitted"'))[0];

        mysqli_begin_transaction($db);
        try {
            $video = new Video();
            $video->video = $submitted + ['id' => '0 OR 1=1'];
            $video->submit();
            $updated = $titled();

            $video = new Video();
            $video->video = $submitted + ['committee_id' => '1, author_name=0x696e6a6563746564'];
            $saved = $video->submit();
            $file = mysqli_fetch_assoc(mysqli_query($db, 'SELECT committee_id, author_name FROM files
                WHERE id = ' . (int) $video->id));
        } finally {
            mysqli_rollback($db);
        }

        $this->assertSame(0, $updated);
        $this->assertTrue($saved);
        $this->assertSame(1, (int) $file['committee_id']);
        $this->assertNull($file['author_name']);
    }

    // --- Private helpers ---

    private function fetchVideoWithIndexData(): ?array
    {
        $sql = 'SELECT files.id, files.chamber, files.date, COUNT(video_index.id) as index_count
                FROM files
                LEFT JOIN video_index ON files.id = video_index.file_id
                WHERE files.type="video"
                GROUP BY files.id
                HAVING index_count > 5
                ORDER BY index_count DESC
                LIMIT 1';
        $result = mysqli_query($GLOBALS['db'], $sql);
        if (!$result || mysqli_num_rows($result) === 0) {
            return null;
        }
        return mysqli_fetch_assoc($result);
    }

    private function fetchBillWithVideoData(): ?array
    {
        $sql = 'SELECT video_index.linked_id as bill_id, COUNT(*) as clip_count
                FROM video_index
                WHERE video_index.type="bill" AND video_index.linked_id IS NOT NULL
                GROUP BY video_index.linked_id
                HAVING clip_count >= 3
                LIMIT 1';
        $result = mysqli_query($GLOBALS['db'], $sql);
        if (!$result || mysqli_num_rows($result) === 0) {
            return null;
        }
        return mysqli_fetch_assoc($result);
    }

}
