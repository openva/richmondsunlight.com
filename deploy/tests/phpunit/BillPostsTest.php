<?php

use PHPUnit\Framework\TestCase;

/**
 * Posts to Bluesky about bills: what each action is worth, how a bill's standing and a vote count,
 * which candidates a run posts, and what the posts say. The database test uses January 26, 2026,
 * from deploy/mysql/day-page-fixtures.sql, where the House defeated HB 341, 45–52, at 12:44.
 */
class BillPostsTest extends TestCase
{
    private const int HB341 = 84141;

    private static function step(string $status, ?string $chamber, string $bill_chamber = 'house'): ?string
    {
        return BillPosts::step(Day::classify($status), $chamber, $bill_chamber);
    }

    public function testFindsWhatAnActionDidToABill(): void
    {
        $this->assertSame('passed_first', self::step('Read third time and passed House (63-Y 35-N 0-A)', 'house'));
        $this->assertSame('passed_second', self::step('Passed Senate (21-Y 19-N 0-A)', 'senate'));
        $this->assertSame('failed', self::step('Read third time and defeated by House (45-Y 52-N 0-A)', 'house'));
        $this->assertSame('committee_stopped', self::step('Continued to 2027 in Finance (15-Y 0-N)', 'house'));
        $this->assertSame('committee_stopped_second', self::step('Passed by indefinitely in Courts of Justice (8-Y 7-N)', 'senate'));
        $this->assertSame('committee_advanced', self::step('Reported from Appropriations (12-Y 10-N)', 'house'));
        $this->assertSame('subcommittee_stopped', self::step('Subcommittee recommends laying on the table (5-Y 3-N)', 'house'));
        $this->assertSame('conference_agreed', self::step('Conference report agreed to by Senate (21-Y 19-N 0-A)', 'senate'));
        $this->assertSame('concurred', self::step('Senate amendments agreed to by House (60-Y 38-N 0-A)', 'house'));
        $this->assertSame('signed', self::step('Approved by Governor-Chapter 123 (effective 7/1/26)', 'house'));
        $this->assertSame('vetoed', self::step('Vetoed by Governor', 'house'));
        $this->assertSame('governor_amended', self::step("Governor's recommendation received by House", 'house'));
        $this->assertSame('governor_recommendation', self::step("House concurred in Governor's recommendation (64-Y 34-N 0-A)", 'house'));
    }

    public function testLeavesOutWhatIsNotNews(): void
    {
        $this->assertNull(self::step('Referred to Committee on Finance', 'house'));
        $this->assertNull(self::step('Read second time and engrossed', 'house'));
        $this->assertNull(self::step('Passed by for the day', 'house'));
        $this->assertNull(self::step('Conferees appointed by House', 'house'));
        $this->assertNull(self::step('Incorporated by Courts of Justice (HB 12-Smith) (Voice Vote)', 'house'));
        $this->assertNull(self::step('Stricken at request of Patron in Finance (Voice Vote)', 'house'));
        $this->assertNull(self::step('Courts of Justice Amendments agreed to', 'house'));
        $this->assertNull(self::step('Communicated to Governor', 'house'));
    }

    public function testEveryStepHasAVerb(): void
    {
        foreach (array_keys(BillPosts::STEPS) as $step) {
            $text = BillPosts::text(self::candidate(['step' => $step]), '2026-02-10');
            $this->assertStringContainsString('SB 2', $text, $step);
        }
    }

    public function testAnActionArrivesWhenItWasStoredUnlessThatWasLongAfter(): void
    {
        $this->assertSame('2026-02-10 13:43:00', BillPosts::arrival('2026-02-10 13:40:00', '2026-02-10 13:43:00'));
        $this->assertSame('2026-02-11 10:05:00', BillPosts::arrival('2026-02-10 00:00:00', '2026-02-11 10:05:00'));
        // Stored again in November: a timed action arrived a little after it, and one without a
        // time, the next morning.
        $this->assertSame('2026-02-10 14:00:00', BillPosts::arrival('2026-02-10 13:40:00', '2026-11-07 19:00:00'));
        $this->assertSame('2026-02-11 10:00:00', BillPosts::arrival('2026-02-10 00:00:00', '2026-11-07 19:00:00'));
    }

    public function testStandingGrowsWithWhatIsKnownAboutABill(): void
    {
        $nothing = BillPosts::standing_points([]);
        $this->assertSame(BillPosts::STANDING['base'], $nothing);

        $known = BillPosts::standing_points(['portfolios' => 3, 'news' => 1, 'interest' => 40, 'recent' => 2, 'comments' => 1]);
        $this->assertGreaterThan($nothing * 10, $known);

        $budget = BillPosts::standing_points(['always' => true]);
        $this->assertEqualsWithDelta(BillPosts::STANDING['base'] + BillPosts::STANDING['always'], $budget, 0.001);
    }

    public function testAVoteCountsForMoreWhenSomeOfTheMajorityCrossed(): void
    {
        $vote = fn(int $yes, int $no) => ['yes' => $yes, 'no' => $no, 'abstaining' => 0, 'voice' => false];

        // A party-line Senate vote, with 19 seats in the minority, doesn't cross. A tie does.
        $this->assertFalse(BillPosts::crosses($vote(21, 19), 19));
        $this->assertTrue(BillPosts::crosses($vote(20, 20), 19));
        // A House vote, with 36 seats in the minority.
        $this->assertTrue(BillPosts::crosses($vote(52, 46), 36));
        $this->assertFalse(BillPosts::crosses($vote(63, 35), 36));
        $this->assertFalse(BillPosts::crosses(['yes' => null, 'no' => null, 'abstaining' => null, 'voice' => true], 36));

        $this->assertSame(1.0, BillPosts::vote_factor(null, false));
        $this->assertSame(BillPosts::VOTE['unanimous'], BillPosts::vote_factor($vote(40, 0), false));
        $this->assertGreaterThan(1.0, BillPosts::vote_factor($vote(39, 1), false));
        $this->assertGreaterThan(BillPosts::vote_factor($vote(21, 19), false), BillPosts::vote_factor($vote(20, 20), true));
    }

    public function testABigStepOnAnObscureBillRanksLow(): void
    {
        $obscure = BillPosts::score('passed_second', [], null, false)['score'];
        $known = ['portfolios' => 3, 'news' => 2, 'interest' => 50, 'recent' => 5];
        $small = BillPosts::score('committee_advanced', $known, null, false)['score'];
        $big = BillPosts::score('passed_second', $known, null, false)['score'];

        $this->assertLessThan(BillPosts::BAR, $obscure);
        $this->assertLessThan(BillPosts::BAR, $small);
        $this->assertGreaterThan(BillPosts::BAR, $big);
    }

    /**
     * A candidate, as candidates() makes them: SB 2, passed by the Senate on February 10, 2026.
     */
    public function testKnowsWhichRunIsDue(): void
    {
        $this->assertSame('2026-02-10 12:30:00', BillPosts::run_time('2026-02-10 12:30:04'));
        $this->assertSame('2026-02-10 15:30:00', BillPosts::run_time('2026-02-10 15:44:59'));
        $this->assertSame('2026-02-10 18:00:00', BillPosts::run_time('2026-02-10 18:00:01'));
        $this->assertNull(BillPosts::run_time('2026-02-10 15:45:00'));
        $this->assertNull(BillPosts::run_time('2026-02-10 12:00:02'));
    }

    public function testLooksBackToTheLastRun(): void
    {
        $this->assertSame('2026-02-10 12:30:00', BillPosts::since('2026-02-10 12:30:00', '2026-02-10 15:30:00'));
        $this->assertSame('2026-02-07 18:00:00', BillPosts::since('2026-02-07 18:00:00', '2026-02-09 12:30:00'));
        // None lately, as at the start of a session: the run before, as scheduled.
        $this->assertSame('2026-02-09 18:00:00', BillPosts::since(null, '2026-02-10 12:30:00'));
        $this->assertSame('2026-02-10 12:30:00', BillPosts::since('2025-03-01 18:00:00', '2026-02-10 15:30:00'));
    }

    public function testDrawsAPictureForAVoteAndForTheGovernor(): void
    {
        $stages = [
            ['label' => 'Senate committee', 'state' => 'done', 'current' => false],
            ['label' => 'Senate vote', 'state' => 'done', 'current' => true],
            ['label' => 'House committee', 'state' => null, 'current' => false],
            ['label' => 'House vote', 'state' => null, 'current' => false],
            ['label' => 'Governor', 'state' => null, 'current' => false],
        ];
        $details = ['patron' => ['name' => 'Sen. Jane Doe (D-Fairfax)', 'shortname' => 'nobody', 'party' => 'D'],
            'parties' => ['D' => ['Y' => 21], 'R' => ['N' => 19]], 'floor_votes' => [],
            'summary' => str_repeat('Creates a program of paid family and medical leave. ', 20), 'stages' => $stages];
        $vote = new BillPostImage(self::candidate(['details' => $details]))->png();
        $this->assertSame([1200, 630], array_slice(getimagesizefromstring($vote), 0, 2));

        $details['parties'] = null;
        $details['floor_votes'] = [['chamber' => 'senate', 'passed' => true, 'vote' => ['yes' => 21, 'no' => 19],
            'parties' => ['D' => ['Y' => 21], 'R' => ['N' => 19]]]];
        $signed = new BillPostImage(self::candidate(['step' => 'signed', 'details' => $details,
            'action' => ['vote' => null, 'type' => 'governor']]))->png();
        $this->assertSame([1200, 630], array_slice(getimagesizefromstring($signed), 0, 2));
        $this->assertNotSame($vote, $signed);

        $this->assertSame('https://www.richmondsunlight.com/bluesky/42.png', BillPosts::image_url(42));
    }

    public function testLinksTheBillAndShowsItsCard(): void
    {
        $candidate = self::candidate(['bill' => ['clause' => 'create paid family and medical leave', 'patron_bluesky' => 'someone.bsky.social']]);
        $text = BillPosts::text($candidate, '2026-02-10');
        $link = BillPosts::links($text, $candidate)[0];
        $this->assertSame('SB 2', substr($text, $link['start'], $link['end'] - $link['start']));
        $this->assertSame('https://www.richmondsunlight.com/bill/2026/sb2/', $link['uri']);

        $card = BillPosts::card($candidate);
        $this->assertSame('https://www.richmondsunlight.com/bill/2026/sb2/', $card['uri']);
        $this->assertStringStartsWith('SB 2: Paid family', $card['title']);
        $this->assertStringStartsWith('A bill to create paid family and medical leave. ', $card['description']);
    }

    private static function candidate(array $changes = []): array
    {
        $candidate = [
            'bill' => [
                'id' => 2,
                'number' => 'sb2',
                'year' => 2026,
                'catch_line' => 'Paid family & med. leave insurance program; definitions, notice requirements, civil action, report.',
                'chamber' => 'senate',
                'url' => 'https://www.richmondsunlight.com/bill/2026/sb2/',
            ],
            'step' => 'passed_first',
            'action' => [
                'status_id' => 1,
                'text' => 'Read third time and passed Senate',
                'type' => 'passed',
                'outcome' => 'advanced',
                'committee' => null,
                'chamber' => 'senate',
                'date' => '2026-02-10 13:40:00',
                'arrived' => '2026-02-10 13:43:00',
                'vote' => ['yes' => 21, 'no' => 19, 'abstaining' => 0, 'voice' => false],
            ],
            'score' => 50.0,
            'reasons' => [],
        ];
        foreach ($changes as $key => $value) {
            if (is_array($value) && isset($candidate[$key]) && is_array($candidate[$key])) {
                $candidate[$key] = array_merge($candidate[$key], $value);
            } else {
                $candidate[$key] = $value;
            }
        }

        return $candidate;
    }

    public function testChoosesTheBestAndASecondOnlyIfItClearsTheSecondBar(): void
    {
        $bar = BillPosts::BAR;
        $candidates = [
            self::candidate(['bill' => ['id' => 1], 'score' => $bar * 3]),
            self::candidate(['bill' => ['id' => 2], 'score' => $bar * 1.5]),
            self::candidate(['bill' => ['id' => 3], 'score' => $bar / 2]),
        ];
        $chosen = BillPosts::choose($candidates, [], '2026-02-10');
        $this->assertSame(['post', 'skip', 'skip'], array_column($chosen, 'decision'));
        $this->assertSame([null, 'the run has posted', 'below the bar'], array_column($chosen, 'why'));

        $this->assertGreaterThan($bar, BillPosts::SECOND_BAR - 1);
        $candidates[1]['score'] = BillPosts::SECOND_BAR - 1;
        $chosen = BillPosts::choose($candidates, [], '2026-02-10');
        $this->assertSame(['post', 'skip', 'skip'], array_column($chosen, 'decision'));

        $candidates[1]['score'] = BillPosts::SECOND_BAR;
        $chosen = BillPosts::choose($candidates, [], '2026-02-10');
        $this->assertSame(['post', 'post', 'skip'], array_column($chosen, 'decision'));
    }

    public function testPostsABillOnceADayAndOnceForEachStep(): void
    {
        $posted = [
            ['id' => 7, 'bill_id' => 1, 'step' => 'committee_advanced', 'date' => '2026-02-10'],
            ['id' => 8, 'bill_id' => 2, 'step' => 'passed_first', 'date' => '2026-02-09'],
            ['id' => 9, 'bill_id' => 4, 'step' => 'committee_advanced', 'date' => '2026-02-01'],
        ];
        $chosen = BillPosts::choose([
            self::candidate(['bill' => ['id' => 1], 'score' => 100]),
            self::candidate(['bill' => ['id' => 2], 'score' => 90]),
            self::candidate(['bill' => ['id' => 4], 'score' => 80]),
        ], $posted, '2026-02-10');

        $this->assertSame(['bill already posted today', 'step already posted', null], array_column($chosen, 'why'));
    }

    /**
     * What a run passed over only because it had posted is considered again by the next run, with
     * what's new, and a bill's best candidate counts.
     */
    public function testCarriesWhatARunHadNoRoomForToTheNext(): void
    {
        $bar = BillPosts::BAR;
        $chosen = BillPosts::choose([
            self::candidate(['bill' => ['id' => 1], 'score' => $bar * 3]),
            self::candidate(['bill' => ['id' => 2], 'score' => $bar * 1.5]),
            self::candidate(['bill' => ['id' => 3], 'score' => $bar / 2]),
        ], [], '2026-02-10');
        $carried = BillPosts::carried($chosen, '2026-02-10 14:00:00');
        $this->assertSame([2], array_column(array_column($carried, 'bill'), 'id'));
        $this->assertArrayNotHasKey('decision', $carried[0]);

        $posted = [['id' => 1, 'bill_id' => 1, 'step' => 'passed_first', 'date' => '2026-02-10']];
        $next = BillPosts::choose(array_merge($carried, [
            self::candidate(['bill' => ['id' => 2], 'score' => $bar * 1.2]),
            self::candidate(['bill' => ['id' => 4], 'score' => $bar * 1.1]),
        ]), $posted, '2026-02-10');
        $this->assertSame([2, 4], array_column(array_column($next, 'bill'), 'id'));
        $this->assertSame($bar * 1.5, $next[0]['score']);
        $this->assertSame('post', $next[0]['decision']);

        // Not once it's too old.
        $this->assertSame([], BillPosts::carried($chosen, '2026-02-20 10:30:00'));
    }

    public function testADayHasAtMostThreePosts(): void
    {
        $posted = [];
        for ($i = 1; $i <= BillPosts::MAX_PER_DAY; $i++) {
            $posted[] = ['id' => $i, 'bill_id' => 100 + $i, 'step' => 'passed_first', 'date' => '2026-02-10'];
        }
        $chosen = BillPosts::choose([self::candidate(['score' => 1000])], $posted, '2026-02-10');
        $this->assertSame('the day is full', $chosen[0]['why']);
    }

    public function testWritesWhoDidWhatToWhichBill(): void
    {
        $this->assertSame(
            'The Senate passed SB 2 (Paid family & med. leave insurance program), 21–19.',
            BillPosts::text(self::candidate(), '2026-02-10')
        );
        $this->assertSame(
            'Yesterday, the Senate passed SB 2 (Paid family & med. leave insurance program), 21–19.',
            BillPosts::text(self::candidate(), '2026-02-11')
        );
        $this->assertSame(
            'On Tuesday, the Senate passed SB 2 (Paid family & med. leave insurance program), 21–19.',
            BillPosts::text(self::candidate(), '2026-02-13')
        );
        $this->assertSame(
            'The House Finance Committee stopped SB 2 (Paid family & med. leave insurance program).',
            BillPosts::text(self::candidate([
                'step' => 'committee_stopped_second',
                'action' => ['type' => 'committee', 'committee' => 'Finance', 'chamber' => 'house', 'vote' => null],
            ]), '2026-02-10')
        );
        $this->assertSame(
            'The House Public Safety Committee stopped SB 2 (Paid family & med. leave insurance program).',
            BillPosts::text(self::candidate([
                'step' => 'committee_stopped_second',
                'action' => ['type' => 'committee', 'committee' => 'Committee Public Safety', 'chamber' => 'house', 'vote' => null],
            ]), '2026-02-10')
        );
        $this->assertSame(
            'A House subcommittee stopped SB 2 (Paid family & med. leave insurance program), 5–3.',
            BillPosts::text(self::candidate([
                'step' => 'subcommittee_stopped_second',
                'action' => ['type' => 'subcommittee', 'chamber' => 'house', 'vote' => ['yes' => 5, 'no' => 3, 'abstaining' => 0, 'voice' => false]],
            ]), '2026-02-10')
        );
        $this->assertSame(
            'The governor vetoed SB 2 (Paid family & med. leave insurance program).',
            BillPosts::text(self::candidate(['step' => 'vetoed', 'action' => ['type' => 'governor', 'vote' => null]]), '2026-02-10')
        );
    }

    public function testSaysWhatABillWouldDoAndTagsItsPatron(): void
    {
        $clause = ['bill' => ['clause' => 'create paid family and medical leave']];
        $this->assertSame(
            'The Senate passed SB 2, a bill to create paid family and medical leave, 21–19.',
            BillPosts::text(self::candidate($clause), '2026-02-10')
        );

        $tagged = self::candidate(['bill' => ['clause' => 'create paid family and medical leave', 'patron_bluesky' => 'jane.bsky.social']]);
        $text = BillPosts::text($tagged, '2026-02-10');
        $this->assertSame('The Senate passed SB 2, @jane.bsky.social’s bill to create paid family and medical leave, 21–19.', $text);

        // Without a clause, the catch line, still tagging the patron.
        $this->assertSame(
            'The Senate passed @jane.bsky.social’s SB 2 (Paid family & med. leave insurance program), 21–19.',
            BillPosts::text(self::candidate(['bill' => ['patron_bluesky' => 'jane.bsky.social']]), '2026-02-10')
        );

        // A constitutional amendment.
        $this->assertSame(
            'The Senate passed HJ 1, a constitutional amendment to guarantee a right to reproductive freedom.',
            BillPosts::text(self::candidate([
                'bill' => ['number' => 'hj1', 'catch_line' => 'Constitutional amendment (second reference); fundamental right to reproductive freedom.', 'chamber' => 'house', 'clause' => 'guarantee a right to reproductive freedom'],
                'step' => 'passed_second',
                'action' => ['vote' => null],
            ]), '2026-02-10')
        );
    }

    public function testFindsWhereThePatronIsTaggedInBytes(): void
    {
        // The curly apostrophe before the handle is three bytes, so bytes and characters differ.
        $candidate = self::candidate([
            'step' => 'concurred',
            'action' => ['type' => 'amendments', 'chamber' => 'senate'],
            'bill' => ['clause' => 'create paid family and medical leave', 'patron_bluesky' => 'jane.bsky.social'],
        ]);
        $text = BillPosts::text($candidate, '2026-02-10');
        $this->assertStringStartsWith('The Senate agreed to the House’s changes to SB 2, @jane.bsky.social’s bill', $text);

        $mentions = BillPosts::mentions($text, $candidate);
        $this->assertCount(1, $mentions);
        $this->assertSame('jane.bsky.social', $mentions[0]['handle']);
        $this->assertSame('@jane.bsky.social', substr($text, $mentions[0]['start'], $mentions[0]['end'] - $mentions[0]['start']));
        $this->assertNotSame(mb_strpos($text, '@'), $mentions[0]['start']);

        $this->assertSame([], BillPosts::mentions($text, self::candidate()));
    }

    public function testTagsOnlyWhatLooksLikeAHandle(): void
    {
        $this->assertSame('jane.bsky.social', BillPosts::handle('@jane.bsky.social'));
        $this->assertSame('senatordeeds.bsky.social', BillPosts::handle(' senatordeeds.bsky.social '));
        $this->assertSame('example.com', BillPosts::handle('example.com'));
        $this->assertNull(BillPosts::handle(null));
        $this->assertNull(BillPosts::handle(''));
        $this->assertNull(BillPosts::handle('jane'));
        $this->assertNull(BillPosts::handle('https://bsky.app/profile/jane.bsky.social'));
    }

    public function testSaysWhatABillIsAboutFromItsCatchLine(): void
    {
        $this->assertSame('Budget Bill', BillPosts::about('Budget Bill.'));
        $this->assertSame('Data centers', BillPosts::about('Data centers; siting, noise standards.'));
        $this->assertSame(
            'Constitutional amendment: fundamental right to reproductive freedom',
            BillPosts::about('Constitutional amendment (second reference); fundamental right to reproductive freedom.')
        );
        $this->assertSame('Reproductive freedom (submitting to voters)', BillPosts::about('Reproductive freedom(submitting to voters).'));
    }

    public function testShortensWhatABillIsAboutToFit(): void
    {
        $text = BillPosts::text(self::candidate(['bill' => ['catch_line' => str_repeat('Very long words ', 40)]]), '2026-02-10');
        $this->assertLessThanOrEqual(BillPosts::BLUESKY_LENGTH, DayBrief::length($text));
        $this->assertMatchesRegularExpression('/^The Senate passed SB 2 \(Very long words.*…\), 21–19\.$/u', $text);
    }

    /**
     * HB 341 was defeated at 12:44, so a run at 2 p.m. finds it, and one at 10:30 doesn't. Its
     * standing is what was known at the run before: not the comment posted at 2 p.m., nor the news
     * story of the next day. It has no clause, so its post uses its catch line.
     */
    public function testFindsWhatArrivedSinceTheLastRunAsItStoodThen(): void
    {
        $database = new Database();
        $database->connect_mysqli();

        // Its patron has a Bluesky account, which the fixtures don't give him.
        $patron = (int) mysqli_fetch_row(mysqli_query(
            $GLOBALS['db'],
            'SELECT chief_patron_id FROM bills WHERE id = ' . self::HB341
        ))[0];
        $handle = mysqli_fetch_row(mysqli_query($GLOBALS['db'], 'SELECT bluesky FROM people WHERE id = ' . $patron))[0];
        mysqli_query($GLOBALS['db'], 'UPDATE people SET bluesky = "martymartinez.bsky.social" WHERE id = ' . $patron);
        try {
            $this->checkHb341();
        } finally {
            $stmt = mysqli_prepare($GLOBALS['db'], 'UPDATE people SET bluesky = ? WHERE id = ?');
            mysqli_stmt_bind_param($stmt, 'si', $handle, $patron);
            mysqli_stmt_execute($stmt);
        }
    }

    private function checkHb341(): void
    {
        $morning = array_column(array_column(BillPosts::candidates('2026-01-25 17:30:00', '2026-01-26 10:30:00'), 'bill'), 'id');
        $this->assertNotContains(self::HB341, $morning);

        $afternoon = array_values(array_filter(
            BillPosts::candidates('2026-01-26 10:30:00', '2026-01-26 14:00:00'),
            fn($candidate) => $candidate['bill']['id'] === self::HB341
        ));
        $this->assertCount(1, $afternoon);
        $hb341 = $afternoon[0];
        $this->assertSame('failed', $hb341['step']);
        $this->assertSame(0, $hb341['reasons']['standing']['comments']);
        $this->assertSame(0, $hb341['reasons']['standing']['news']);
        $this->assertGreaterThan(0, $hb341['reasons']['standing']['interest']);
        // Its patron has a Bluesky account, so the post tags them.
        $this->assertSame('martymartinez.bsky.social', $hb341['bill']['patron_bluesky']);
        $text = BillPosts::text($hb341, '2026-01-26');
        $this->assertSame('The House defeated @martymartinez.bsky.social’s HB 341 (Plastic bag tax), 45–52.', $text);
        $this->assertSame('martymartinez.bsky.social', BillPosts::mentions($text, $hb341)[0]['handle']);

        // Once chosen, it's described by its clause, written then.
        $described = BillPosts::describe([$hb341], fn() => 'let towns share the plastic bag tax');
        $this->assertSame(
            'The House defeated HB 341, @martymartinez.bsky.social’s bill to let towns share the plastic bag tax, 45–52.',
            BillPosts::text($described[0], '2026-01-26')
        );
        $this->assertTrue($described[0]['clause']['written']);

        // And what its picture shows: its patron, and how far it came (it was defeated on the
        // House floor). Its vote has no roll call in the fixtures.
        $details = $described[0]['details'];
        $this->assertStringContainsString('Martinez', $details['patron']['name']);
        $this->assertNull($details['parties']);
        $this->assertSame(
            [['House committee', 'done', false], ['House vote', 'stopped', true], ['Senate committee', null, false],
                ['Senate vote', null, false], ['Governor', null, false]],
            array_map(fn($stage) => [$stage['label'], $stage['state'], $stage['current']], $details['stages'])
        );
        $this->assertSame('The House defeated HB 341', BillPosts::headline($described[0]));

        $png = new BillPostImage($described[0])->png();
        $this->assertSame([1200, 630], array_slice(getimagesizefromstring($png), 0, 2));
        $this->assertLessThan(1000000, strlen($png));
    }
}
