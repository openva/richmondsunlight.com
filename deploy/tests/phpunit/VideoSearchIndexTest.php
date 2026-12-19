<?php

use PHPUnit\Framework\TestCase;

/**
 * The video search index's speakers (deploy/manticore.conf, deploy/video-documents.php), queried
 * from searchd, by SphinxQL, as docker-setup-site.sh builds it from the fixtures: video 9904's
 * passages, whose speakers are known only from the House's speaker list, video 9905's, only from
 * OCR of name plates, and video 9901's, from its transcript (see deploy/mysql/search-fixtures.sql).
 * Both indexes are searched, as search.php does, since a fixture's video may be in either.
 * Speakers are people.ids: Nicole Cole is 554, Kimberly Pope Adams is 562, Charniele Herring is
 * 327, Scott Surovell is 342, and Creigh Deeds is 269.
 */
class VideoSearchIndexTest extends TestCase
{
    private const int COLE = 554;
    private const int POPE_ADAMS = 562;
    private const int HERRING = 327;
    private const int SUROVELL = 342;
    private const int DEEDS = 269;

    private static mysqli $manticore;

    public static function setUpBeforeClass(): void
    {
        self::$manticore = new mysqli('127.0.0.1', '', '', '', 9306);
    }

    /**
     * A query's rows, or, with FACET, each of its result sets' rows.
     *
     * @return list<array<string, string>>|list<list<array<string, string>>>
     */
    private static function query(string $sql, bool $sets = false): array
    {
        self::$manticore->multi_query($sql);
        $results = [];
        do {
            $result = self::$manticore->store_result();
            $results[] = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
        } while (self::$manticore->more_results() && self::$manticore->next_result());
        return $sets ? $results : $results[0];
    }

    /** A list of values, as integers. */
    private static function ints(array $rows, string $column): array
    {
        return array_map(intval(...), array_column($rows, $column));
    }

    public function testEveryTimeALegislatorSaysAWord(): void
    {
        // Cole says it in one passage, from just before her entry in the list; Pope Adams in another.
        $rows = self::query("SELECT file_id, start, speaker FROM videos, videos_delta
            WHERE MATCH('gribbleton') ORDER BY start ASC");
        $this->assertSame([58, 117], self::ints($rows, 'start'));
        $this->assertSame([self::COLE, self::POPE_ADAMS], self::ints($rows, 'speaker'));

        $rows = self::query("SELECT start FROM videos, videos_delta
            WHERE MATCH('vorpalish') AND speaker = " . self::POPE_ADAMS . ' ORDER BY start ASC');
        // The second time is four minutes into her turn, which lasts until the next entry.
        $this->assertSame([117, 360], self::ints($rows, 'start'));

        $rows = self::query("SELECT start FROM videos, videos_delta
            WHERE MATCH('vorpalish') AND speaker = " . self::COLE);
        $this->assertSame([], $rows);
    }

    public function testAWordIsFacetedByWhoSaidIt(): void
    {
        // "vorpalish" is said twice by Pope Adams, and, three minutes after the list's last
        // entry, by nobody known (0).
        [, $facet] = self::query("SELECT id FROM videos, videos_delta
            WHERE MATCH('vorpalish') FACET speaker ORDER BY speaker ASC", true);
        $this->assertSame([0, self::POPE_ADAMS], self::ints($facet, 'speaker'));
        $this->assertSame([1, 2], self::ints($facet, 'count(*)'));
    }

    public function testNamePlatesTurnsEndThreeMinutesAfterTheyreLastSeen(): void
    {
        // In video 9905, Surovell's name plate is last read at 1:00, so what's said at 5:00 is
        // nobody's, though Deeds's isn't read until 6:00.
        $rows = self::query("SELECT start, speaker FROM videos, videos_delta
            WHERE MATCH('snickersnee') ORDER BY start ASC");
        $this->assertSame([40, 300, 365], self::ints($rows, 'start'));
        $this->assertSame([self::SUROVELL, 0, self::DEEDS], self::ints($rows, 'speaker'));
    }

    public function testATurnEndsWhenTheVoiceDoes(): void
    {
        // In video 9905, what's said at 7:30 is within three minutes of Deeds's name plate, but his
        // voice stops at 7:00. (Surovell's is heard at 5:00, when the test above has nobody speaking:
        // a voice alone names nobody.)
        $rows = self::query("SELECT start, speaker FROM videos, videos_delta WHERE MATCH('frumious')");
        $this->assertSame([450], self::ints($rows, 'start'));
        $this->assertSame([0], self::ints($rows, 'speaker'));
    }

    public function testEverythingALegislatorSaid(): void
    {
        // With no words to match, every passage of theirs. Video 9901's transcript names Herring
        // as speaking, in all but the passage that introduces her, though her chyron is shown 1
        // second after it begins: a transcript that names speakers is taken at its word.
        $rows = self::query('SELECT start FROM videos, videos_delta
            WHERE speaker = ' . self::HERRING . ' AND file_id = 9901 ORDER BY start ASC');
        $this->assertSame([600, 1203], self::ints($rows, 'start'));

        $rows = self::query('SELECT start FROM videos, videos_delta
            WHERE speaker = ' . self::COLE . ' AND file_id = 9904 ORDER BY start ASC');
        $this->assertSame([58], self::ints($rows, 'start'));
    }

    public function testEveryVideoALegislatorSpeaksIn(): void
    {
        // Video 9903 has no transcript, but its chyrons name Herring, as 9904's speaker list does.
        // (Other fixtures' videos name these legislators too, so only the search fixtures' are
        // looked at, here and above.)
        $rows = self::query('SELECT file_id FROM videos, videos_delta
            WHERE kind = 1 AND speakers = ' . self::HERRING . ' AND file_id BETWEEN 9901 AND 9905
            ORDER BY file_id ASC');
        $this->assertSame([9901, 9903, 9904], self::ints($rows, 'file_id'));

        $rows = self::query('SELECT file_id FROM videos, videos_delta
            WHERE kind = 1 AND speakers = ' . self::POPE_ADAMS . ' AND file_id BETWEEN 9901 AND 9905');
        $this->assertSame([9904], self::ints($rows, 'file_id'));
    }
}
