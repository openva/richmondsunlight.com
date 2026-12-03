<?php

use PHPUnit\Framework\TestCase;

/**
 * Legislator::termJoin(), which finds the term a legislator was serving on a date, and the
 * queries that use it in place of the legacy representatives table (which holds only each
 * person's latest term). The fixtures have people who've served more than one term:
 *
 *  - mjjones: House 2024-01-10 to 2026-01-13, then Senate from 2026-01-14
 *  - ksrinivasan: House 2024-01-10 to 2025-01-07, then Senate from 2025-01-08
 *  - erguzman: House 2018 to 2024-01-10, then House again from 2026-01-14
 *  - lvfranklin: people.id 557, which is also erguzman's second term's terms.id
 */
class LegislatorTermTest extends TestCase
{
    private static bool $dbAvailable = false;

    public static function setUpBeforeClass(): void
    {
        $database = new Database();
        self::$dbAvailable = $database->connect_mysqli() !== false;
    }

    protected function setUp(): void
    {
        if (!self::$dbAvailable) {
            $this->markTestSkipped('Database not available');
        }
    }

    /**
     * Removes something from Memcached, so that it's fetched from the database.
     */
    private function uncache(string $key): void
    {
        if (MEMCACHED_SERVER != '') {
            $mc = new Memcached();
            $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
            $mc->delete($key);
        }
    }

    /**
     * The term that termJoin() finds for a legislator on a date.
     */
    private function term(string $shortname, string $date, ?string $chamber = null): array
    {
        $sql = 'SELECT terms.id, terms.person_id, terms.chamber, terms.date_started
                FROM people'
            . Legislator::termJoin('people.id', '"' . $date . '"', $chamber === null ? null : '"' . $chamber . '"') . '
                WHERE people.shortname = ?';
        $row = mysqli_fetch_assoc(mysqli_execute_query($GLOBALS['db'], $sql, [$shortname]));
        $this->assertIsArray($row, $shortname . ' is in the fixtures');
        return $row;
    }

    public function testFindsTheTermServedOnTheDate(): void
    {
        $this->assertSame('house', $this->term('mjjones', '2025-06-01')['chamber']);
        $this->assertSame('senate', $this->term('mjjones', '2026-02-01')['chamber']);
    }

    public function testFindsTheCurrentTermToday(): void
    {
        $this->assertSame('senate', $this->term('mjjones', date('Y-m-d'))['chamber']);
    }

    public function testPrefersAComingTermToAPastOne(): void
    {
        // Two days before her current term began, when she'd been out of office for two years.
        $this->assertSame('2026-01-14', $this->term('erguzman', '2026-01-12')['date_started']);
    }

    public function testPrefersTheGivenChamber(): void
    {
        // A day before his House term began, and a year before his Senate term.
        $this->assertSame('house', $this->term('ksrinivasan', '2024-01-09')['chamber']);
        // While still a delegate, but on a Senate bill, as a senator-elect.
        $this->assertSame('senate', $this->term('mjjones', '2025-12-01', 'senate')['chamber']);
        $this->assertSame('house', $this->term('mjjones', '2025-12-01')['chamber']);
    }

    public function testJoinsByPersonNotTermId(): void
    {
        $term = $this->term('lvfranklin', '2026-02-01');
        $person = (new Legislator())->getid('lvfranklin');
        $this->assertSame((int) $person, (int) $term['person_id']);
    }

    public function testInfoIsAboutTheCurrentTerm(): void
    {
        $legislator = new Legislator();
        $id = $legislator->getid('mjjones');
        $this->uncache('legislator-' . $id);
        $info = $legislator->info($id);
        $this->assertSame('senate', $info['chamber']);
        $this->assertSame('Sen.', $info['prefix']);
    }

    public function testABillsPatronIsShownAsOfTheBill(): void
    {
        foreach ([['2025', 'hb900', 'Del.'], ['2026', 'sb727', 'Sen.'], ['2026', 'hb7', 'Del.']] as [$year, $number, $prefix]) {
            $bill = new Bill2();
            $bill->id = $bill->getid($year, $number);
            $this->assertNotFalse($bill->id, $year . ' ' . $number . ' is in the fixtures');
            $this->uncache('bill-' . $bill->id);
            $info = $bill->info();
            $this->assertSame($prefix, $info['patron_prefix'], $year . ' ' . $number);
        }
    }
}
