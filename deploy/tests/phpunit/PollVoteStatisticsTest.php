<?php

use PHPUnit\Framework\TestCase;

/**
 * Small classes that read what people and legislators voted: a bill's poll (Poll), a recorded vote
 * (Vote, for vote.php), and a legislator's votes by day (Statistics, for the API's legislator
 * records). The polls, votes, and users are the test's, deleted afterward.
 */
class PollVoteStatisticsTest extends TestCase
{
    /** 2025's HB2049, and Sen. Creigh Deeds (people.id). */
    private const int BILL = 77600;
    private const int DEEDS = 269;
    private const string LIS_ID = 'TEST0001';

    private array $users = [];

    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
        $this->tearDown();
    }

    protected function tearDown(): void
    {
        if (!isset($GLOBALS['db'])) {
            return;
        }
        mysqli_execute_query($GLOBALS['db'], 'DELETE FROM polls WHERE bill_id = ? AND ip LIKE "192.0.2.%"', [self::BILL]);
        mysqli_execute_query($GLOBALS['db'], 'DELETE representatives_votes FROM representatives_votes
            JOIN votes ON votes.id = representatives_votes.vote_id WHERE votes.lis_id LIKE "TEST%"');
        mysqli_execute_query($GLOBALS['db'], 'DELETE FROM votes WHERE lis_id LIKE "TEST%"');
        foreach ($this->users as $user_id) {
            mysqli_execute_query($GLOBALS['db'], 'DELETE FROM users WHERE id = ?', [$user_id]);
        }
        $this->users = [];
        if (MEMCACHED_SERVER != '') {
            $mc = new Memcached();
            $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
            $mc->delete('poll-' . self::BILL);
            if (isset($_SESSION['id'])) {
                $mc->delete('user-session-' . $_SESSION['id']);
            }
        }
        $_SESSION = [];
    }

    private function user(): int
    {
        $hash = create_session_id();
        mysqli_execute_query($GLOBALS['db'], 'INSERT INTO users SET cookie_hash = ?, date_created = NOW()', [$hash]);
        $user_id = (int) mysqli_insert_id($GLOBALS['db']);
        $this->users[] = $user_id;
        $_SESSION['id'] = $hash;
        return $user_id;
    }

    /** A vote in the poll (one per address: polls.bill_id_4), from 192.0.2.{n}. */
    private function vote_in_poll(?int $user_id, string $vote, int $n = 99): void
    {
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO polls SET bill_id = ?, vote = ?, user_id = ?, ip = ?, date_created = NOW()',
            [self::BILL, $vote, $user_id, '192.0.2.' . $n]
        );
    }

    /** A recorded vote, with how Deeds voted. */
    private function vote(string $lis_id, string $date, string $how): void
    {
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO votes SET lis_id = ?, bill_id = ?, chamber = "senate", session_id = ?, outcome = "pass",
                tally = "30-9", date = ?, date_created = NOW()',
            [$lis_id, self::BILL, SESSION_ID, $date]
        );
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO representatives_votes SET representative_id = ?, vote_id = ?, vote = ?, date_created = NOW()',
            [self::DEEDS, mysqli_insert_id($GLOBALS['db']), $how]
        );
    }

    public function testWhetherAVisitorHasVotedInAPoll(): void
    {
        $poll = new Poll();
        $poll->bill_id = self::BILL;
        $user_id = $this->user();
        $this->assertFalse($poll->has_voted());

        $this->vote_in_poll($user_id, 'y');
        $this->assertTrue($poll->has_voted());

        // Somebody without an account hasn't voted.
        $_SESSION = [];
        $this->assertFalse($poll->has_voted());
    }

    public function testAPollsResults(): void
    {
        $poll = new Poll();
        $poll->bill_id = self::BILL;
        $this->assertTrue($poll->get_results());
        [$total, $yes] = [(int) $poll->results['total'], (int) $poll->results['yes']];

        // (Without the cached results, which process-polls.php forgets when somebody votes.)
        $this->tearDown();
        foreach (['y', 'y', 'n'] as $n => $vote) {
            $this->vote_in_poll(null, $vote, 90 + $n);
        }
        $this->assertTrue($poll->get_results());

        $this->assertSame($total + 3, (int) $poll->results['total']);
        $this->assertSame($yes + 2, (int) $poll->results['yes']);
    }

    public function testAPollWithoutABill(): void
    {
        $this->assertFalse(new Poll()->get_results());
        $this->assertFalse(new Poll()->has_voted());
    }

    public function testARecordedVote(): void
    {
        $this->vote(self::LIS_ID, '2025-02-01', 'Y');

        $vote = new Vote();
        $vote->lis_id = self::LIS_ID;
        $vote->session_id = SESSION_ID;
        $this->assertSame(['chamber' => 'senate', 'outcome' => 'pass', 'tally' => '30-9'], $vote->get_aggregate());

        // By the session's year, too.
        $vote = new Vote();
        $vote->lis_id = self::LIS_ID;
        $vote->session_year = SESSION_YEAR;
        $this->assertSame('30-9', $vote->get_aggregate()['tally']);
    }

    public function testHowLegislatorsVoted(): void
    {
        $this->vote(self::LIS_ID, '2025-02-01', 'N');

        $vote = new Vote();
        $vote->lis_id = self::LIS_ID;
        $vote->session_id = SESSION_ID;
        $legislators = $vote->get_detailed();

        $this->assertCount(1, $legislators);
        $this->assertSame('rcdeeds', $legislators[0]['shortname']);
        $this->assertSame('N', $legislators[0]['vote']);
    }

    public function testAVoteWithoutMembersVotesHasNobodyToList(): void
    {
        // A tally, but no record of how each member voted.
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO votes SET lis_id = ?, bill_id = ?, chamber = "senate", session_id = ?, outcome = "pass",
                tally = "30-9", date = "2025-02-01", date_created = NOW()',
            [self::LIS_ID, self::BILL, SESSION_ID]
        );

        $vote = new Vote();
        $vote->lis_id = self::LIS_ID;
        $vote->session_id = SESSION_ID;
        $this->assertFalse($vote->get_detailed());
    }

    public function testAVoteIsNeededToLookUp(): void
    {
        $this->assertFalse(new Vote()->get_aggregate());
        $this->assertFalse(new Vote()->get_detailed());
        $vote = new Vote();
        $vote->lis_id = 'TOO-LONG-FOR-AN-ID';
        $vote->session_id = SESSION_ID;
        $this->assertFalse($vote->get_detailed());
    }

    /**
     * How many votes a legislator cast each day of the session, by people.id (as the API's
     * legislator records give it, and representatives_votes holds it).
     */
    public function testALegislatorsVotesByDay(): void
    {
        $before = new Statistics()->legislator_activity(self::DEEDS);
        $this->vote('TEST0001', '2025-02-01', 'Y');
        $this->vote('TEST0002', '2025-02-01', 'N');
        $this->vote('TEST0003', '2025-02-03', 'Y');

        $activity = new Statistics()->legislator_activity(self::DEEDS);

        $this->assertEquals(($before['2025-02-01'] ?? 0) + 2, $activity['2025-02-01']);
        $this->assertEquals(($before['2025-02-03'] ?? 0) + 1, $activity['2025-02-03']);
        $dates = array_keys($activity);
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates);
    }
}
