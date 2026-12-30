<?php

use PHPUnit\Framework\TestCase;

/**
 * Comments::get(): a bill's comments, and those on its companions (bills in the same session with
 * the same summary). The test covers both isolated bills it creates and the comments in test-records.sql.
 */
class CommentsTest extends TestCase
{
    /** IDs that no real bill has, near the largest that a mediumint holds. */
    private const int BILL = 16777101;
    private const int COMPANION = 16777102;
    private const int LAST_YEARS = 16777103;
    private const int UNRELATED = 16777104;
    private const array BILLS = [self::BILL, self::COMPANION, self::LAST_YEARS, self::UNRELATED];

    /** 2024's HB1 and SB1, which are identical. Each has one comment. */
    private const int HB1 = 72883;
    private const int SB1 = 72954;

    /** 2024's HB858, which has three published comments, and a deleted one. */
    private const int HB858 = 74117;

    private ?int $user_id = null;

    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
        $this->deleteRecords();

        $this->bill(self::BILL, 'hb7701', SESSION_ID, 'same summary');
        $this->bill(self::COMPANION, 'sb7701', SESSION_ID, 'same summary');
        $this->bill(self::LAST_YEARS, 'hb7701', SESSION_ID - 1, 'same summary');
        $this->bill(self::UNRELATED, 'hb7702', SESSION_ID, 'another summary');
    }

    protected function tearDown(): void
    {
        if (isset($GLOBALS['db']) && $GLOBALS['db'] instanceof mysqli) {
            $this->deleteRecords();
        }
    }

    private function deleteRecords(): void
    {
        $ids = implode(',', self::BILLS);
        mysqli_query($GLOBALS['db'], 'DELETE FROM comments WHERE bill_id IN (' . $ids . ')');
        mysqli_query($GLOBALS['db'], 'DELETE FROM bills WHERE id IN (' . $ids . ')');
        if ($this->user_id !== null) {
            mysqli_execute_query($GLOBALS['db'], 'DELETE FROM users WHERE id = ?', [$this->user_id]);
        }

        // Bill2::info() caches each bill that it reads.
        if (class_exists('Memcached') && MEMCACHED_SERVER != '') {
            $cache = new Memcached();
            $cache->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
            foreach (self::BILLS as $id) {
                $cache->delete('bill-' . $id);
            }
            foreach (['hb7701', 'sb7701', 'hb7702'] as $number) {
                $cache->delete('bill-' . SESSION_YEAR . '-' . $number);
            }
        }
    }

    /** Run an INSERT, which must work: mysqli may only warn if it doesn't. */
    private function insert(string $sql, array $values): void
    {
        $this->assertTrue(
            mysqli_execute_query($GLOBALS['db'], $sql, $values),
            mysqli_error($GLOBALS['db'])
        );
    }

    private function bill(int $id, string $number, int $session_id, string $summary): void
    {
        $this->insert(
            'INSERT INTO bills SET id = ?, number = ?, session_id = ?, chamber = ?, catch_line = "A test bill.",
                chief_patron_id = 0, summary = ?, summary_hash = ?, date_introduced = "2025-01-08", date_created = NOW()',
            [$id, $number, $session_id, $number[0] === 'h' ? 'house' : 'senate', $summary, md5($summary)]
        );
    }

    private function comment(int $bill_id, string $comment, string $date, string $status = 'published', int $user_id = 0): void
    {
        $this->insert(
            'INSERT INTO comments SET bill_id = ?, user_id = ?, name = "Pat Doe", comment = ?, status = ?, date_created = ?',
            [$bill_id, $user_id, $comment, $status, $date]
        );
    }

    /** @return list<string> The text of the bill's comments, in order. */
    private function commentsOn(int $bill_id): array
    {
        $comments = new Comments();
        $comments->bill_id = $bill_id;
        $found = $comments->get();

        return $found === false ? [] : array_map(
            static fn(array $comment): string => trim(strip_tags((string) $comment['comment'])),
            array_values($found)
        );
    }

    public function testABillWithNoCommentsHasNone(): void
    {
        $this->comment(self::UNRELATED, 'On another bill', '2025-01-10 09:00:00');

        $comments = new Comments();
        $comments->bill_id = self::BILL;
        $this->assertFalse($comments->get());
    }

    /**
     * When each of a bill's comments was posted, in order.
     *
     * @return string[]
     */
    private function dates(int $bill_id): array
    {
        $comments = new Comments();
        $comments->bill_id = $bill_id;
        $dates = array_column($comments->get() ?: [], 'date_created');
        sort($dates);

        return $dates;
    }

    public function testIdenticalBillsShareTheirComments(): void
    {
        $both = ['2023-12-31 15:16:06', '2023-12-31 15:17:08'];

        $this->assertSame($both, $this->dates(self::HB1));
        $this->assertSame($both, $this->dates(self::SB1));
    }

    public function testOnlyPublishedCommentsAreIncluded(): void
    {
        $this->assertSame(
            ['2024-02-11 01:32:39', '2024-02-17 03:35:00', '2024-08-09 14:49:26'],
            $this->dates(self::HB858)
        );
    }

    public function testABillThatDoesntExistHasNoComments(): void
    {
        $comments = new Comments();
        $this->assertFalse($comments->get());

        $comments->bill_id = 16777214;
        $this->assertFalse($comments->get());
    }

    /**
     * Companions share their comments, oldest first, whichever of them is asked for.
     */
    public function testCompanionsShareTheirComments(): void
    {
        $this->comment(self::COMPANION, 'Third', '2025-01-12 09:00:00');
        $this->comment(self::BILL, 'Second', '2025-01-11 09:00:00');
        $this->comment(self::COMPANION, 'First', '2025-01-10 09:00:00');
        $this->comment(self::UNRELATED, 'On another bill', '2025-01-10 12:00:00');

        $this->assertSame(['First', 'Second', 'Third'], $this->commentsOn(self::BILL));
        $this->assertSame(['First', 'Second', 'Third'], $this->commentsOn(self::COMPANION));
        $this->assertSame(['On another bill'], $this->commentsOn(self::UNRELATED));
    }

    /**
     * A bill that was filed again the next year has the same summary, but its own comments.
     */
    public function testTheSameBillInAnotherSessionHasItsOwnComments(): void
    {
        $this->comment(self::BILL, 'This year', '2025-01-10 09:00:00');
        $this->comment(self::LAST_YEARS, 'Last year', '2024-01-10 09:00:00');

        $this->assertSame(['This year'], $this->commentsOn(self::BILL));
        $this->assertSame(['Last year'], $this->commentsOn(self::LAST_YEARS));
    }

    public function testOnlyPublishedCommentsAreFound(): void
    {
        $this->comment(self::BILL, 'Published', '2025-01-10 09:00:00');
        foreach ([self::BILL, self::COMPANION] as $i => $bill_id) {
            $this->comment($bill_id, 'Spam', '2025-01-11 0' . $i . ':01:00', 'spam');
            $this->comment($bill_id, 'Awaiting moderation', '2025-01-11 0' . $i . ':02:00', 'awaiting moderation');
            $this->comment($bill_id, 'Deleted', '2025-01-11 0' . $i . ':03:00', 'deleted');
        }

        $this->assertSame(['Published'], $this->commentsOn(self::BILL));
    }

    /**
     * A bill with no summary has no summary_hash, and so no companions, but it has its comments.
     */
    public function testABillWithoutASummaryHasItsComments(): void
    {
        mysqli_query($GLOBALS['db'], 'UPDATE bills SET summary = NULL, summary_hash = NULL
            WHERE id IN (' . self::BILL . ',' . self::COMPANION . ')');
        $this->comment(self::BILL, 'Mine', '2025-01-10 09:00:00');
        $this->comment(self::COMPANION, 'Not mine', '2025-01-11 09:00:00');

        $this->assertSame(['Mine'], $this->commentsOn(self::BILL));
    }

    /**
     * What the bill's page shows of each comment, including which legislator wrote it.
     */
    public function testACommentHasWhatThePageShows(): void
    {
        $this->insert(
            'INSERT INTO users SET cookie_hash = ?, name = "A Legislator", representative_id = 42, date_created = NOW()',
            [create_session_id()]
        );
        $this->user_id = (int) mysqli_insert_id($GLOBALS['db']);
        $this->comment(self::BILL, 'Mine', '2025-01-10 09:00:00', 'published', $this->user_id);
        $this->comment(self::BILL, 'From nobody with an account', '2025-01-10 10:00:00');

        $comments = new Comments();
        $comments->bill_id = self::BILL;
        $found = array_values($comments->get());

        $this->assertCount(2, $found);
        $this->assertEquals(42, $found[0]['representative_id']);
        $this->assertNull($found[1]['representative_id']);
        $this->assertSame('Pat Doe', $found[0]['name']);
        $this->assertSame('2025-01-10 09:00:00', $found[0]['date_created']);
        $this->assertSame('n', $found[0]['editors_pick']);
        foreach (['email', 'url', 'timestamp'] as $field) {
            $this->assertArrayHasKey($field, $found[0]);
        }
    }

    /**
     * Building a bill's whole record takes many queries, and bill pages already have it, so getting
     * its comments doesn't build it (which would leave it in Memcached).
     */
    public function testTheBillsWholeRecordIsntBuilt(): void
    {
        if (MEMCACHED_SERVER == '' || !class_exists('Memcached')) {
            $this->markTestSkipped('Memcached is not available');
        }
        $cache = new Memcached();
        $cache->addServer(MEMCACHED_SERVER, (int) MEMCACHED_PORT);
        $cache->delete('bill-' . self::HB1);

        $this->assertCount(2, $this->dates(self::HB1));

        $cache->get('bill-' . self::HB1);
        $this->assertSame(Memcached::RES_NOTFOUND, $cache->getResultCode());
    }
}
