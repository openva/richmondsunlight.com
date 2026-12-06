<?php

use PHPUnit\Framework\TestCase;

/**
 * Related bills: scored by the sections, units of the Code, and tags that bills share.
 *
 * The made-up session: in Title 46.2, chapter 6 (Registration) has article 1 (Fees for
 * Registration, with §§ 46.2-694 and 46.2-697) and article 2 (Decals, § 46.2-720), and chapter 1
 * has article 1 (General Provisions), with § 46.2-100 (Definitions) and § 46.2-101. Chapter 10 has
 * § 46.2-1000. Twenty more bills, each with a tag of its own, make the rest of the session.
 */
class RelatedBillsTest extends TestCase
{
    private const UNITS = [
        '46.2' => ['parent_token' => null, 'label' => 'title', 'name' => 'Motor Vehicles'],
        '46.2/1' => ['parent_token' => '46.2', 'label' => 'chapter', 'name' => 'General Provisions'],
        '46.2/1/1' => ['parent_token' => '46.2/1', 'label' => 'article', 'name' => 'General Provisions'],
        '46.2/6' => ['parent_token' => '46.2', 'label' => 'chapter', 'name' => 'Registration'],
        '46.2/6/1' => ['parent_token' => '46.2/6', 'label' => 'article', 'name' => 'Fees for Registration'],
        '46.2/6/2' => ['parent_token' => '46.2/6', 'label' => 'article', 'name' => 'Decals'],
        '46.2/10' => ['parent_token' => '46.2', 'label' => 'chapter', 'name' => 'Motor Vehicle Dealers'],
    ];

    /** @return array<int, list<array{related_id: int, score: float, reason: string}>> */
    private function related(): array
    {
        $bills = [];
        $sections = [];
        $tags = [];
        $bill = function (int $id, string $number, array $billSections = [], array $billTags = [], ?string $hash = null)
            use (&$bills, &$sections, &$tags) {
            $bills[$id] = ['number' => $number, 'summary_hash' => $hash ?? 'hash' . $id];
            foreach ($billSections as [$section, $token, $catchLine]) {
                $sections[] = [$id, $section, $token, $catchLine];
            }
            foreach ($billTags as $tag) {
                $tags[] = [$id, $tag];
            }
        };

        $fee = ['46.2-694', '46.2/6/1', 'Registration fees'];
        $bill(1, 'hb1', [$fee], ['EMS'], 'companions');
        $bill(2, 'hb2', [$fee]);
        $bill(3, 'hb3', [['46.2-697', '46.2/6/1', 'Fees for trailers']]);
        $bill(4, 'hb4', [['46.2-720', '46.2/6/2', 'Decals']]);
        $bill(5, 'hb5', [['46.2-1000', '46.2/10', 'Dealers']]);
        $bill(6, 'sb1', [$fee], ['ems'], 'companions');
        $bill(7, 'hb7', [], ['ems', 'fire']);
        $bill(8, 'hb8', [['46.2-100', '46.2/1/1', 'Definitions']]);
        $bill(9, 'hb9', [['46.2-100', '46.2/1/1', 'Definitions']]);
        $bill(10, 'hb10', [['46.2-101', '46.2/1/1', 'Applicability']]);
        for ($i = 100; $i < 120; $i++) {
            $bill($i, 'hb' . $i, [], ['filler ' . $i]);
        }

        return RelatedBills::compute($bills, $sections, $tags, self::UNITS);
    }

    /** @return array<int, string> Related bill ID => reason. */
    private function reasons(int $bill): array
    {
        return array_column($this->related()[$bill] ?? [], 'reason', 'related_id');
    }

    /**
     * The same section, then the same article, then a shared tag, then the same chapter.
     */
    public function testScoresWhatBillsShare(): void
    {
        $this->assertSame([
            2 => 'Also amends § 46.2-694',
            3 => 'Same article: Fees for Registration',
            7 => 'Shares a tag: ems',
            4 => 'Same chapter: Registration',
        ], $this->reasons(1));
    }

    /**
     * Its companion, filed in the other chamber, isn't a related bill, and being in the same title
     * isn't enough.
     */
    public function testLeavesOutCompanionsAndBillsOnlyInTheSameTitle(): void
    {
        $related = array_keys($this->reasons(1));

        $this->assertNotContains(6, $related);
        $this->assertNotContains(5, $related);
        $this->assertNotContains(10, $related);
    }

    /**
     * A definitions section counts for less than another section, and doesn't put a bill in its
     * article: § 46.2-100 and § 46.2-101 are both in General Provisions.
     */
    public function testADefinitionsSectionCountsOnlyAsItself(): void
    {
        $this->assertSame([9 => 'Also amends § 46.2-100'], $this->reasons(8));
        $this->assertLessThan($this->related()[1][0]['score'], $this->related()[8][0]['score']);
        $this->assertTrue(RelatedBills::isDefinitions('Definitions.'));
        $this->assertTrue(RelatedBills::isDefinitions('Definition; applicability'));
        $this->assertTrue(RelatedBills::isDefinitions('(Effective July 1, 2026) Definitions'));
        $this->assertFalse(RelatedBills::isDefinitions('Defined terms in contracts'));
        $this->assertFalse(RelatedBills::isDefinitions(null));
    }

    /**
     * A section that many others cite (such as § 58.1-3, the secrecy of tax information) is
     * general, like a definitions section: it counts for less, and only as itself.
     */
    public function testAWidelyCitedSectionCountsOnlyAsItself(): void
    {
        $bills = [];
        for ($i = 1; $i <= 20; $i++) {
            $bills[$i] = ['number' => 'hb' . $i, 'summary_hash' => 'h' . $i];
        }
        $section = fn(int $bill, string $number, int $citedBy) => [$bill, $number, '46.2/6/1', 'Fees', $citedBy];

        // The rest of the session, each bill with a tag of its own.
        $tags = array_map(static fn(int $i): array => [$i, 'own ' . $i], array_keys($bills));

        $sections = [$section(1, '46.2-694', 0), $section(2, '46.2-694', 0)];
        $narrow = RelatedBills::compute($bills, $sections, $tags, self::UNITS)[1][0];
        $sections = [$section(1, '46.2-694', RelatedBills::WIDELY_CITED), $section(2, '46.2-694', RelatedBills::WIDELY_CITED)];
        $wide = RelatedBills::compute($bills, $sections, $tags, self::UNITS)[1][0];

        $this->assertSame('Also amends § 46.2-694', $wide['reason']);
        $this->assertLessThan($narrow['score'] / 4, $wide['score']);
        $this->assertTrue(RelatedBills::isGeneral('Fees', RelatedBills::WIDELY_CITED));
        $this->assertFalse(RelatedBills::isGeneral('Fees', RelatedBills::WIDELY_CITED - 1));
    }

    /**
     * Bills are related, for less, when one amends a section that cites one the other amends,
     * unless that's a general section, which so many cite.
     */
    public function testRelatesBillsThroughCrossReferences(): void
    {
        $bills = [];
        for ($i = 1; $i <= 20; $i++) {
            $bills[$i] = ['number' => 'hb' . $i, 'summary_hash' => 'h' . $i];
        }
        $sections = [
            [1, '1-10', null, 'Duties', 0],
            [2, '2-20', null, 'Powers', 0],
            [3, '3-30', null, 'Definitions', 0],
        ];
        $references = [['1-10', '2-20'], ['1-10', '3-30']];

        $related = RelatedBills::compute($bills, $sections, [], [], $references);

        $this->assertSame([['related_id' => 2, 'score' => $related[1][0]['score'],
            'reason' => 'Cross-reference: § 1-10 cites § 2-20']], $related[1]);
        $this->assertSame(1, $related[2][0]['related_id'], 'Both ways.');
        $this->assertArrayNotHasKey(3, $related);
        $this->assertArrayNotHasKey(1, RelatedBills::compute($bills, $sections, [], []));
    }

    /**
     * A section, or a tag, that more bills share counts for less.
     */
    public function testWhatManyBillsShareCountsForLess(): void
    {
        $bills = [];
        $tags = [];
        for ($i = 1; $i <= 30; $i++) {
            $bills[$i] = ['number' => 'hb' . $i, 'summary_hash' => 'h' . $i];
            $tags[] = [$i, $i <= 10 ? 'common' : 'own ' . $i];
        }
        $tags[] = [1, 'rare'];
        $tags[] = [2, 'rare'];

        $related = RelatedBills::compute($bills, [], $tags, []);

        $this->assertSame(2, $related[1][0]['related_id']);
        $this->assertSame('Shares tags: rare and common', $related[1][0]['reason']);
        $this->assertGreaterThan($related[1][1]['score'] * 2, $related[1][0]['score']);
    }

    public function testNamesWhatTheyShare(): void
    {
        // In numeric order, naming three.
        $this->assertSame('Also amends §§ 1-1, 1-2, 1-3, and 1 more', RelatedBills::reason([
            'section' => [20.0, ['1-3' => 5.0, '1-10' => 5.0, '1-2' => 5.0, '1-1' => 5.0]],
        ]));
        $this->assertSame('Also amends §§ 1-2 and 1-10', RelatedBills::reason([
            'section' => [10.0, ['1-10' => 5.0, '1-2' => 5.0]],
        ]));
        $this->assertSame('Shares tags: housing, rent, and tenant', RelatedBills::reason([
            'tag' => [9.0, ['tenant' => 2.0, 'housing' => 4.0, 'rent' => 3.0, 'lease' => 1.0]],
            'chapter' => [8.0, ['chapter: Landlord and Tenant' => 8.0]],
        ]));
        $this->assertSame('Same chapter: Landlord and Tenant', RelatedBills::reason([
            'tag' => [7.0, ['tenant' => 7.0]],
            'chapter' => [8.0, ['chapter: Landlord and Tenant' => 8.0]],
        ]));
    }

    /**
     * Each bill's related bills are stored, replacing its session's, and Bill2 reads them, with
     * their reasons. (The 2025 session's fixtures: test-records.sql and code-fixtures.sql.)
     */
    public function testStoresThemForTheBillPages(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
        $session = 31;

        try {
            $count = RelatedBills::save($session);
            $this->assertGreaterThan(0, $count);
            $this->assertSame($count, RelatedBills::save($session), 'Saving again replaces them.');

            $row = mysqli_query($GLOBALS['db'], 'SELECT r.bill_id, r.reason, b.number FROM bills_related r
                JOIN bills b ON b.id = r.bill_id
                WHERE b.session_id = ' . $session . ' ORDER BY r.score DESC LIMIT 1')->fetch_assoc();

            $bill = new Bill2();
            $related = $bill->related(['id' => (int) $row['bill_id'], 'session_id' => $session]);

            $this->assertNotEmpty($related);
            $this->assertLessThanOrEqual(RelatedBills::SHOWN, count($related));
            $this->assertSame($row['reason'], $related[0]['reason']);
        } finally {
            mysqli_query($GLOBALS['db'], 'DELETE bills_related FROM bills_related
                JOIN bills ON bills.id = bills_related.bill_id WHERE bills.session_id = ' . $session);
        }
    }
}
