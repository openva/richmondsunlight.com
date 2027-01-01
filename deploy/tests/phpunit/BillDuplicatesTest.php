<?php

use PHPUnit\Framework\TestCase;

/**
 * The duplicates that Bill2::info() gives: bills with the same summary, but not the same bill in
 * another session. The bills are the test's own, in a transaction that's rolled back.
 */
class BillDuplicatesTest extends TestCase
{
    /** An ID that no real bill has. The other bills' IDs follow it. */
    private const int BILL = 16777150;

    private PDO $dbh;

    protected function setUp(): void
    {
        $database = new Database();
        $dbh = @$database->connect();
        if (!($dbh instanceof PDO)) {
            $this->markTestSkipped('Database not available');
        }
        $this->dbh = $dbh;
        $dbh->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->dbh) && $this->dbh->inTransaction()) {
            $this->dbh->rollBack();
        }
    }

    private function bill(int $id, string $number, int $session_id, string $date): void
    {
        $this->dbh->prepare('INSERT INTO bills SET id = ?, number = ?, session_id = ?, catch_line = "Zzquib",
            chief_patron_id = 0, summary_hash = ?, date_introduced = ?, date_created = NOW()')
            ->execute([$id, $number, $session_id, md5('zzquib duplicates'), $date]);
    }

    /** @return array<string, mixed> */
    private function info(int $id): array
    {
        // info() caches what it finds, so it's given a cache that keeps nothing.
        $bill = new class ($this->dbh) extends Bill2 {
            protected function getCache(): ?Memcached
            {
                return null;
            }
        };
        $bill->id = $id;

        return $bill->info();
    }

    public function testABillCarriedOverIsNotItsOwnDuplicate(): void
    {
        $this->bill(self::BILL, 'hb7700', SESSION_ID - 1, '2024-01-10');
        $this->bill(self::BILL + 1, 'hb7700', SESSION_ID, '2024-01-10');

        $this->assertArrayNotHasKey('duplicates', $this->info(self::BILL + 1));
        $this->assertArrayNotHasKey('duplicates', $this->info(self::BILL));
    }

    public function testABillWithAnotherNumberIsADuplicate(): void
    {
        $this->bill(self::BILL, 'hb7700', SESSION_ID - 1, '2024-01-10');
        $this->bill(self::BILL + 1, 'hb7700', SESSION_ID, '2024-01-10');
        $this->bill(self::BILL + 2, 'sb7700', SESSION_ID, '2025-01-08');

        $this->assertSame(['sb7700'], array_column($this->info(self::BILL + 1)['duplicates'], 'number'));
    }

    public function testADuplicateCarriedOverIsListedOnceFromTheSameSession(): void
    {
        $this->bill(self::BILL, 'hb7700', SESSION_ID - 1, '2024-01-10');
        $this->bill(self::BILL + 1, 'hb7700', SESSION_ID, '2024-01-10');
        $this->bill(self::BILL + 2, 'sb7700', SESSION_ID - 1, '2024-01-10');
        $this->bill(self::BILL + 3, 'sb7700', SESSION_ID, '2024-01-10');

        foreach ([self::BILL => SESSION_YEAR - 1, self::BILL + 1 => SESSION_YEAR] as $id => $year) {
            $duplicates = $this->info($id)['duplicates'];
            $this->assertSame(['sb7700'], array_column($duplicates, 'number'));
            $this->assertEquals([$year], array_column($duplicates, 'year'));
        }
    }

    public function testADuplicateOnlyInAnotherSessionIsStillListed(): void
    {
        $this->bill(self::BILL, 'sb7700', SESSION_ID - 1, '2024-01-10');
        $this->bill(self::BILL + 1, 'hb7700', SESSION_ID, '2025-01-08');

        $this->assertSame(['sb7700'], array_column($this->info(self::BILL + 1)['duplicates'], 'number'));
    }
}
