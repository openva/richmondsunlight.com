<?php

use PHPUnit\Framework\TestCase;

/**
 * The list of days (Day::list_for_api(), for /day/ and /1.1/days.json), and what's coming up on the
 * most recent day's page (Day::coming_up()), from a day and a schedule that this test makes, and
 * deletes afterward: Saturday, June 13, 2026, on which nothing else happened, and tomorrow.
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

    public function testAYearYetToComeHasNoDays(): void
    {
        $this->assertSame([], Day::list_for_api((int) date('Y') + 1));
    }

    /**
     * The next day with anything scheduled: when each chamber convenes, and the meetings.
     */
    public function testWhatsComingUp(): void
    {
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $this->meeting($tomorrow, null, 'House Convenes', '12:00:00');
        $this->meeting($tomorrow, self::COMMITTEE, 'House Finance', '09:30:00');
        $this->meeting($tomorrow, null, 'Senate Republican Caucus', '11:00:00');

        $coming_up = (new ReflectionMethod(Day::class, 'coming_up'))->invoke(null);

        $this->assertSame($tomorrow, $coming_up['date']);
        $this->assertSame('https://www.richmondsunlight.com/schedule/' . str_replace('-', '/', $tomorrow) . '/', $coming_up['schedule_url']);
        $this->assertSame('12:00', $coming_up['floor']['house']);
        $finance = array_values(array_filter($coming_up['meetings'], fn($meeting) => ($meeting['committee']['shortname'] ?? null) === 'finance'));
        $this->assertCount(1, $finance);
        $this->assertSame('09:30', $finance[0]['time']);
        $this->assertSame([], array_filter($coming_up['meetings'], fn($meeting) => str_contains((string) $meeting['label'], 'Caucus')));
    }
}
