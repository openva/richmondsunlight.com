<?php

use PHPUnit\Framework\TestCase;

/**
 * Comments::get(), which gathers a bill's comments for its page: those on it, and those on identical
 * bills (with the same summary) in the same session. These use the comments in test-records.sql.
 */
class CommentsTest extends TestCase
{
    /** 2024's HB1 and SB1, which are identical. Each has one comment. */
    private const HB1 = 72883;
    private const SB1 = 72954;

    /** 2024's HB858, which has three published comments, and a deleted one. */
    private const HB858 = 74117;

    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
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
