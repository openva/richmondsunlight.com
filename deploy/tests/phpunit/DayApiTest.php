<?php

use PHPUnit\Framework\TestCase;

/**
 * The list of days (Day::list_for_api(), for /day/ and /1.1/days.json), what's coming up on the
 * most recent day's page (Day::coming_up()), and days yet to happen (what's scheduled for them),
 * from a day and a schedule that this test makes, and deletes afterward: Saturday, June 13, 2026,
 * on which nothing else happened, and days to come.
 */
class DayApiTest extends TestCase
{
    private const DATE = '2026-06-13';

    /** House Finance, and 2025's HB2049. */
    private const COMMITTEE = 7;
    private const BILL = 77600;

    /** What the test made, by table: each row's ID. */
    private array $made = [];

    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
        $result = mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT (SELECT COUNT(*) FROM committees WHERE id = ? AND shortname = "finance" AND chamber = "house")
                + (SELECT COUNT(*) FROM bills WHERE id = ?)',
            [self::COMMITTEE, self::BILL]
        );
        if ((int) mysqli_fetch_row($result)[0] !== 2) {
            $this->markTestSkipped('House Finance and HB2049 aren’t loaded.');
        }
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->made) as [$table, $id]) {
            mysqli_execute_query($GLOBALS['db'], 'DELETE FROM ' . $table . ' WHERE id = ?', [$id]);
        }
    }

    /** Insert a row, to be deleted afterward. */
    private function make(string $table, array $row): int
    {
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO ' . $table . ' SET ' . implode(', ', array_map(fn($column) => $column . ' = ?', array_keys($row))),
            array_values($row)
        );
        $id = isset($row['id']) ? (int) $row['id'] : (int) mysqli_insert_id($GLOBALS['db']);
        $this->made[] = [$table, $id];
        return $id;
    }

    private function meeting(string $date, ?int $committee_id, string $description, ?string $time): void
    {
        $this->make('meetings', ['date' => $date, 'time' => $time, 'committee_id' => $committee_id,
            'description' => $description, 'location' => 'General Assembly Building', 'session_id' => 32,
            'date_created' => date('Y-m-d H:i:s')]);
    }

    /** The day: a floor session's video and a committee's, the Senate's minutes, a meeting, and two decisions on a bill. */
    private function day(): void
    {
        foreach ([[65501, 'zzx8', null, 'House Session'], [65502, 'zzw8', self::COMMITTEE, 'House Finance']] as [$id, $slug, $committee_id, $title]) {
            $this->make('files', ['id' => $id, 'slug' => $slug, 'chamber' => 'house', 'committee_id' => $committee_id,
                'title' => $title, 'path' => 'https://video.richmondsunlight.com/house/' . $slug . '.mp4',
                'description' => '', 'license' => 'public domain', 'type' => 'video', 'date' => self::DATE,
                'date_created' => date('Y-m-d H:i:s')]);
        }
        $this->make('minutes', ['date' => self::DATE, 'chamber' => 'senate', 'text' => 'The Senate met.']);
        $this->meeting(self::DATE, self::COMMITTEE, 'House Finance', '09:00:00');
        // Caucuses aren't meetings of the legislature.
        $this->meeting(self::DATE, null, 'House Democratic Caucus', '08:00:00');
        foreach ([['Reported from Finance (12-Y 9-N)', '10:00:00'], ['Read third time and passed House (60-Y 38-N)', '14:00:00']] as [$status, $time]) {
            $this->make('bills_status', ['bill_id' => self::BILL, 'session_id' => 31, 'status' => $status,
                'chamber' => 'house', 'date' => self::DATE . ' ' . $time, 'date_created' => date('Y-m-d H:i:s')]);
        }
    }

    /**
     * Each day is listed with the chambers that met on the floor (from a floor session's video,
     * minutes, or a floor vote), and how many videos, meetings, and decisions on bills it had.
     */
    public function testADayIsListedWithWhatHappened(): void
    {
        $this->day();

        $days = array_column(Day::list_for_api(2026), null, 'date');

        $this->assertSame([
            'date' => self::DATE,
            'url' => Day::url(self::DATE),
            'upcoming' => false,
            'floor' => ['house', 'senate'],
            'videos' => 2,
            'meetings' => 1,
            'actions' => 2,
        ], $days[self::DATE]);
    }

    public function testDaysAreInOrder(): void
    {
        $this->day();

        $dates = array_column(Day::list_for_api(2026), 'date');

        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates);
        $this->assertSame(count($dates), count(array_unique($dates)));
        $this->assertContains(self::DATE, $dates);
    }

    public function testAYearWithNothingScheduledHasNoDays(): void
    {
        $this->assertSame([], Day::list_for_api(2098));
    }

    /** A meeting with a bill on its docket, on a day yet to happen, and when the House convenes. */
    private function schedule(string $date): void
    {
        $this->meeting($date, null, 'House Convenes', '12:00:00');
        $this->meeting($date, self::COMMITTEE, 'House Finance', '09:30:00');
        $this->meeting($date, null, 'Senate Republican Caucus', '11:00:00');
        $this->make('dockets', ['date' => $date, 'committee_id' => self::COMMITTEE, 'bill_id' => self::BILL,
            'date_created' => date('Y-m-d H:i:s')]);
    }

    /** A day yet to happen is listed, and marked as upcoming. */
    public function testADayYetToHappenIsListed(): void
    {
        $date = date('Y-m-d', strtotime('+3 days'));
        $this->schedule($date);

        $days = array_column(Day::list_for_api((int) substr($date, 0, 4)), null, 'date');

        $this->assertTrue($days[$date]['upcoming']);
        $this->assertGreaterThanOrEqual(1, $days[$date]['meetings']);
        $this->assertSame(0, $days[$date]['actions']);
    }

    /**
     * A day yet to happen has what's scheduled for it: the House's floor session (which hasn't
     * met), and the committee's meeting and its docket, but no caucus.
     */
    public function testADayYetToHappenIsWhatsScheduled(): void
    {
        $date = date('Y-m-d', strtotime('+3 days'));
        $this->schedule($date);

        $day = Day::record_for_api($date);

        $this->assertNotNull($day);
        $this->assertTrue($day['upcoming']);
        $this->assertTrue($day['in_session']);
        $house = array_values(array_filter($day['chambers'], fn($c) => $c['chamber'] === 'house'));
        $this->assertCount(1, $house);
        $this->assertFalse($house[0]['floor']);
        $this->assertTrue($house[0]['scheduled']);
        $this->assertSame('12:00', $house[0]['time']);
        $finance = array_values(array_filter($day['meetings'], fn($meeting) => ($meeting['committee']['shortname'] ?? null) === 'finance'));
        $this->assertCount(1, $finance);
        $this->assertSame('09:30', $finance[0]['time']);
        $this->assertSame(['hb2049'], array_column($finance[0]['docket'], 'number'));
        $this->assertSame([], array_filter($day['meetings'], fn($meeting) => str_contains((string) $meeting['label'], 'Caucus')));
        $this->assertSame([], $day['highlights']);
        $this->assertNull($day['coming_up']);
        $this->assertStringContainsString('scheduled to meet', implode(' ', Day::summary($day)));
    }

    /**
     * The most recent day is never one yet to happen, but the next day with anything scheduled
     * is, and a day's "next" reaches it.
     */
    public function testTheMostRecentAndTheNextDay(): void
    {
        $date = date('Y-m-d', strtotime('+3 days'));
        $this->schedule($date);

        $latest = Day::latest();
        $this->assertNotNull($latest);
        $this->assertLessThanOrEqual(date('Y-m-d'), $latest);

        $upcoming = Day::upcoming();
        $this->assertNotNull($upcoming);
        $this->assertGreaterThanOrEqual(date('Y-m-d'), $upcoming);
        $this->assertLessThanOrEqual($date, $upcoming);

        $this->assertNotNull(Day::adjacent($latest, true));
        $this->assertNull(Day::adjacent($latest, true, true));
    }

    /**
     * The next day with anything scheduled: when each chamber convenes, and the meetings.
     */
    public function testWhatsComingUp(): void
    {
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $this->schedule($tomorrow);

        $coming_up = (new ReflectionMethod(Day::class, 'coming_up'))->invoke(null);

        $this->assertSame($tomorrow, $coming_up['date']);
        $this->assertSame(Day::url($tomorrow), $coming_up['url']);
        $this->assertSame($coming_up['url'], $coming_up['schedule_url']);
        $this->assertSame('12:00', $coming_up['floor']['house']);
        $finance = array_values(array_filter($coming_up['meetings'], fn($meeting) => ($meeting['committee']['shortname'] ?? null) === 'finance'));
        $this->assertCount(1, $finance);
        $this->assertSame('09:30', $finance[0]['time']);
        $this->assertSame([], array_filter($coming_up['meetings'], fn($meeting) => str_contains((string) $meeting['label'], 'Caucus')));
    }
}
