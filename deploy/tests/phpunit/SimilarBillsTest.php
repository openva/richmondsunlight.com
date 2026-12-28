<?php

use PHPUnit\Framework\TestCase;

/**
 * SimilarBills: which bills from past years are like a bill, and storing them.
 */
class SimilarBillsTest extends TestCase
{
    private const string LEAF_BLOWERS = '<p><b>Leaf blowers; local regulation.</b> Permits any locality to prohibit '
        . 'or regulate gas-powered leaf blowers by ordinance, with a civil penalty for each violation of it.</p>';

    /** Mostly the same as LEAF_BLOWERS, but not enough to be a match by itself (see testCutoffs()). */
    private const string FAIRLY_ALIKE = '<p><b>Leaf blowers; local regulation.</b> Permits any locality to prohibit '
        . 'gas-powered leaf blowers by ordinance, with a civil penalty for each violation, and a study of noise, exhaust, and dust.</p>';

    /** Summaries of nothing in particular, so that words have different rarities. */
    private const array OTHERS = [
        'Increases the minimum wage incrementally, and directs the Commissioner of Labor to report on tipped employees.',
        'Establishes an income tax credit for employers who hire apprentices, in taxable years beginning next January.',
        'Directs the Board of Education to amend its regulations on graduation, so that a student may study civics.',
        'Prohibits a landlord from charging a tenant a fee to pay the rent by check, and allows the tenant damages.',
        'Requires the driver of a motor vehicle to stop for a pedestrian in a crosswalk that is marked by a sign.',
        'Allows a hospital to employ an evaluator for temporary detention in its psychiatric emergency department.',
    ];

    private static function bill(int $id, int $year, array $bill = []): array
    {
        return $bill + ['id' => $id, 'year' => $year, 'chamber' => 'house', 'patron_id' => 1,
            'title' => 'Leaf blowers; local regulation.', 'summary' => self::LEAF_BLOWERS,
            'sections' => ['15.2-926.1'], 'eligible' => true];
    }

    /**
     * What's similar to a 2025 bill about leaf blowers, with scores.
     *
     * @param list<array<string, mixed>> $past
     * @return list<array{similar_id: int, score: float}>
     */
    private static function scored(array $past, array $bill = []): array
    {
        foreach (self::OTHERS as $i => $summary) {
            $past[] = self::bill(900 + $i, 2010, ['summary' => $summary, 'title' => 'Other ' . $i,
                'sections' => ['1-' . $i], 'patron_id' => 900 + $i]);
        }

        return SimilarBills::compute([self::bill(1, 2025, $bill)], static fn(): array => $past)[1] ?? [];
    }

    /**
     * @param list<array<string, mixed>> $past
     * @return list<int>
     */
    private static function similar(array $past, array $bill = []): array
    {
        return array_column(self::scored($past, $bill), 'similar_id');
    }

    public function testTheSameProposalIsFoundWhoeverItsPatronIs(): void
    {
        $this->assertSame([10], self::similar([
            self::bill(10, 2024, ['patron_id' => 2, 'title' => 'Something else', 'sections' => []]),
        ]));
    }

    public function testTheLatestIsFirst(): void
    {
        $this->assertSame([12, 11, 10], self::similar([
            self::bill(11, 2022), self::bill(10, 2019), self::bill(12, 2024),
        ]));
    }

    /** Neither this year's bills nor later ones are from past years. */
    public function testOnlyEarlierYears(): void
    {
        $this->assertSame([], self::similar([self::bill(10, 2025), self::bill(11, 2026)]));
    }

    /** Where a year has several, one is chosen: the most alike, then the same patron's. */
    public function testOneFromEachYear(): void
    {
        $this->assertSame([12], self::similar([
            self::bill(10, 2024, ['summary' => self::FAIRLY_ALIKE]),
            self::bill(11, 2024, ['patron_id' => 2]),
            self::bill(12, 2024, ['chamber' => 'senate']),
            self::bill(13, 2024, ['patron_id' => 3]),
        ]));
    }

    /** A fairly alike summary needs the patron, the title, or the sections to agree. */
    public function testCutoffs(): void
    {
        $nothing = ['summary' => self::FAIRLY_ALIKE, 'patron_id' => 2, 'title' => 'Noise', 'sections' => ['1-200']];
        $score = self::scored([self::bill(10, 2024, ['patron_id' => 1] + $nothing)])[0]['score'];
        $this->assertGreaterThanOrEqual(SimilarBills::FAIRLY_ALIKE, $score);
        $this->assertLessThan(SimilarBills::ALIKE, $score);

        $this->assertSame([], self::similar([self::bill(10, 2024, $nothing)]));
        foreach (['patron_id' => 1, 'title' => 'Leaf blowers; local regulation.', 'sections' => ['15.2-926.1']] as $key => $value) {
            $this->assertSame([10], self::similar([self::bill(10, 2024, [$key => $value] + $nothing)]), $key);
        }
    }

    public function testIneligibleBillsArentFound(): void
    {
        $this->assertSame([], self::similar([self::bill(10, 2024, ['eligible' => false])]));
    }

    public function testBudgetBillsAndShortSummariesArentCompared(): void
    {
        $this->assertSame([], self::similar([self::bill(10, 2024)], ['title' => 'Budget Bill.']));

        $short = ['summary' => '<b>Leaf blowers; local regulation of gas-powered leaf blowers.</b>'];
        $this->assertSame([], self::similar([self::bill(10, 2024, $short)], $short));
    }

    /**
     * save() leaves out bills that became law, bills that carried on into the next session, and
     * resolutions, and replaces what was stored before.
     */
    public function testSaving(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
        $db = $GLOBALS['db'];

        // Sessions of the test's own, long ago, so that save() rewrites only the test's bills. They
        // get the next IDs, since a higher one would use up the few that the column has room for.
        $next = 1 + (int) mysqli_query($db, 'SELECT MAX(id) FROM sessions WHERE year > 1910')->fetch_row()[0];
        [$first, $second, $third, $last] = range($next, $next + 3);
        $sessions = [$first => 1901, $second => 1902, $third => 1903, $last => 1905];
        $bills = [
            // ID, session, number, patron, outcome
            [16777001, $first, 'hb1', 1, 'passed'],
            [16777002, $second, 'hb1', 1, null],
            [16777003, $third, 'hb1', 1, 'failed'],
            [16777004, $second, 'hj1', 1, 'failed'],
            [16777005, $last, 'hb1', 1, null],
        ];
        $clean = static function () use ($db): void {
            mysqli_query($db, 'DELETE FROM bills_similar WHERE bill_id BETWEEN 16777001 AND 16777020');
            mysqli_query($db, 'DELETE FROM bills WHERE id BETWEEN 16777001 AND 16777020');
            mysqli_query($db, 'DELETE FROM sessions WHERE year BETWEEN 1901 AND 1905');
        };
        $clean();
        try {
            foreach ($sessions as $id => $year) {
                mysqli_execute_query($db, 'INSERT INTO sessions SET id = ?, year = ?, date_started = ?,
                    notes = "", date_created = NOW()', [$id, $year, $year . '-01-10']);
            }
            $insert = static function (int $id, int $session, string $number, int $patron, ?string $outcome,
                string $summary) use ($db): void {
                mysqli_execute_query($db, 'INSERT INTO bills SET id = ?, session_id = ?, number = ?,
                    chief_patron_id = ?, outcome = ?, summary = ?, catch_line = "Leaf blowers", date_created = NOW()',
                    [$id, $session, $number, $patron, $outcome, $summary]);
            };
            foreach ($bills as $bill) {
                $insert(...[...$bill, self::LEAF_BLOWERS]);
            }
            foreach (self::OTHERS as $i => $summary) {
                $insert(16777010 + $i, $first, 'hb' . (10 + $i), 2, 'failed', $summary);
            }
            mysqli_query($db, 'INSERT INTO bills_similar VALUES (16777005, 16777010, 0.9, NOW())');

            $this->assertSame(1, SimilarBills::save($last));
            $this->assertSame(1, SimilarBills::save($last));

            $stored = mysqli_query($db, 'SELECT similar_id, score FROM bills_similar WHERE bill_id = 16777005');
            $this->assertSame([['similar_id' => '16777003', 'score' => '1.000']], array_map(
                static fn(array $row): array => array_map(strval(...), $row),
                $stored->fetch_all(MYSQLI_ASSOC)
            ));
        } finally {
            $clean();
        }
    }

    /** From similar-bills-fixtures.sql. */
    public function testABillsRecordHasThem(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }

        $bill = new Bill2();
        $similar = $bill->similar(76873);
        $this->assertSame(['sb28'], array_column($similar, 'number'));
        $this->assertSame([2024], array_column($similar, 'year'));
        $this->assertSame('failed', $similar[0]['outcome']);
        $this->assertSame([], $bill->similar(76483));
    }
}
