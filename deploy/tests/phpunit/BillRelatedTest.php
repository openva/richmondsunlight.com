<?php

use PHPUnit\Framework\TestCase;

/**
 * Bill2::related(), which reads the bills that RelatedBills chose, and the latest status that it and
 * Bill2::info() give. The bills are the test's own, in a transaction that's rolled back.
 */
class BillRelatedTest extends TestCase
{
    /** An ID that no real bill has. The related bills' IDs follow it. */
    private const int BILL = 16777110;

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
        $this->bill(self::BILL, 'hb7700');
    }

    protected function tearDown(): void
    {
        if (isset($this->dbh) && $this->dbh->inTransaction()) {
            $this->dbh->rollBack();
        }
    }

    private function bill(int $id, string $number): void
    {
        $this->dbh->prepare('INSERT INTO bills SET id = ?, number = ?, session_id = ?, catch_line = ?,
            chief_patron_id = 0, summary_hash = ?, date_introduced = "2025-01-08", date_created = NOW()')
            ->execute([$id, $number, SESSION_ID, 'Catch line of ' . $number, md5($number)]);
    }

    /**
     * Relate bills to the test's bill.
     *
     * @param array<string, float> $scores Bill number => score, stored in this order.
     */
    private function relate(array $scores): void
    {
        $id = self::BILL;
        foreach ($scores as $number => $score) {
            $this->bill(++$id, $number);
            $this->dbh->prepare('INSERT INTO bills_related SET bill_id = ?, related_id = ?, score = ?,
                reason = ?, date_created = NOW()')->execute([self::BILL, $id, $score, 'Reason for ' . $number]);
        }
    }

    private function addStatus(int $bill_id, string $status, ?string $translation, string $date): void
    {
        $this->dbh->prepare('INSERT INTO bills_status SET bill_id = ?, session_id = ?, status = ?,
            translation = ?, date = ?, date_created = NOW()')
            ->execute([$bill_id, SESSION_ID, $status, $translation, $date]);
    }

    /** @return array<int, array<string, mixed>>|false|null */
    private function related(array $bill = [])
    {
        return new Bill2($this->dbh)->related(['id' => self::BILL, 'session_id' => SESSION_ID] + $bill);
    }

    /** @return list<string> */
    private function relatedNumbers(): array
    {
        return array_column($this->related() ?: [], 'number');
    }

    public function testTheHighestScoresComeFirst(): void
    {
        $this->relate(['hb7701' => 1.5, 'hb7702' => 7.25, 'hb7703' => 3, 'hb7704' => 9.1,
            'hb7705' => 0.4, 'hb7706' => 5, 'hb7707' => 2]);

        $this->assertSame(['hb7704', 'hb7702', 'hb7706', 'hb7703', 'hb7707'], $this->relatedNumbers());
    }

    /**
     * Where several bills tie for the last places, those with the lowest numbers get them, not
     * those with the lowest IDs.
     */
    public function testTiesForTheLastPlacesGoByNumber(): void
    {
        $this->relate(['hb7709' => 2.3, 'hb7708' => 2.3, 'hb7707' => 2.3, 'hb7703' => 2.3,
            'hb7702' => 2.3, 'hb7706' => 8.6, 'hb7705' => 4.7, 'hb7701' => 1]);

        $this->assertSame(['hb7706', 'hb7705', 'hb7702', 'hb7703', 'hb7707'], $this->relatedNumbers());
    }

    public function testWhenAllScoresTieTheyGoByNumber(): void
    {
        $this->relate(['hb7707' => 2.3, 'hb7706' => 2.3, 'hb7705' => 2.3, 'hb7704' => 2.3,
            'hb7703' => 2.3, 'hb7702' => 2.3, 'hb7701' => 2.3]);

        $this->assertSame(['hb7701', 'hb7702', 'hb7703', 'hb7704', 'hb7705'], $this->relatedNumbers());
    }

    public function testFewerThanFiveAreAllFound(): void
    {
        $this->relate(['hb7701' => 0, 'hb7702' => 3]);

        $this->assertSame(['hb7702', 'hb7701'], $this->relatedNumbers());
    }

    public function testARelatedBillHasWhatThePageShows(): void
    {
        $this->relate(['hb7701' => 3]);
        $this->addStatus(self::BILL + 1, 'Referred', 'introduced', '2025-01-09 00:00:00');

        $this->assertEquals([[
            'id' => self::BILL + 1,
            'number' => 'hb7701',
            'catch_line' => 'Catch line of hb7701',
            'date_introduced' => 'January 08, 2025',
            'name' => null,
            'year' => SESSION_YEAR,
            'status' => 'introduced',
            'reason' => 'Reason for hb7701',
        ]], $this->related());
    }

    /**
     * A bill that RelatedBills hasn't chosen any for gets those that share its tags.
     */
    public function testABillWithNoneChosenFallsBackOnTags(): void
    {
        foreach (['hb7701' => 1, 'hb7702' => 2] as $number => $shared) {
            $id = self::BILL + $shared;
            $this->bill($id, $number);
            foreach (array_slice(['zzquib', 'zzquob'], 0, $shared) as $tag) {
                $this->dbh->prepare('INSERT INTO tags SET bill_id = ?, tag = ?, date_created = NOW()')->execute([$id, $tag]);
            }
        }

        $related = $this->related(['tags' => ['zzquib', 'zzquob'], 'summary_hash' => md5('hb7700')]);

        $this->assertSame(['hb7702', 'hb7701'], array_column($related, 'number'));
    }

    /**
     * The latest status is the last by date, then by ID, of those with a translation.
     */
    public function testTheLatestStatus(): void
    {
        $this->relate(['hb7701' => 3]);
        foreach ([self::BILL, self::BILL + 1] as $id) {
            $this->addStatus($id, 'Passed House', 'passed house', '2025-02-01 10:00:00');
            $this->addStatus($id, 'Signed', 'signed by governor', '2025-02-01 10:00:00');
            $this->addStatus($id, 'Referred', 'introduced', '2025-01-09 10:00:00');
            $this->addStatus($id, 'Printed', null, '2025-03-01 10:00:00');
        }

        $this->assertSame('signed by governor', $this->related()[0]['status']);

        // info() caches what it finds, so it's given a cache that keeps nothing.
        $bill = new class ($this->dbh) extends Bill2 {
            protected function getCache(): ?Memcached
            {
                return null;
            }
        };
        $bill->id = self::BILL;
        $info = $bill->info();

        $this->assertSame('signed by governor', $info['status_detail']);
        $this->assertSame('02/01/2025', $info['status_detail_date']);
        $this->assertCount(4, $info['status_history']);
    }

    /**
     * bills_status has the index that finding the latest status needs, still refuses the same event
     * twice, and has no index that repeats the start of another.
     */
    public function testBillsStatusIndexes(): void
    {
        $indexes = $this->dbh->query('SELECT index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index)
            FROM information_schema.statistics
            WHERE table_schema = DATABASE() AND table_name = "bills_status"
            GROUP BY index_name')->fetchAll(PDO::FETCH_KEY_PAIR);

        $this->assertSame('bill_id,date,id,translation', $indexes['latest_translation'] ?? null);
        $this->assertSame('bill_id,session_id,status,date', $indexes['bills_status_unique'] ?? null);
        foreach ($indexes as $name => $columns) {
            foreach ($indexes as $other => $other_columns) {
                $this->assertFalse(
                    $name !== $other && $name !== 'PRIMARY' && str_starts_with($other_columns . ',', $columns . ','),
                    "$name repeats the start of $other"
                );
            }
        }

        $this->addStatus(self::BILL, 'Passed House', null, '2025-02-01 10:00:00');
        $this->expectException(PDOException::class);
        $this->addStatus(self::BILL, 'Passed House', null, '2025-02-01 10:00:00');
    }
}
