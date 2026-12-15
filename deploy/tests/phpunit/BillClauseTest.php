<?php

use PHPUnit\Framework\TestCase;

/**
 * Bills' clauses, for posts on Bluesky: what the model is told, how what it writes is tidied and
 * checked, and how clauses are stored. No model is asked: write() is given a stand-in. The stored
 * clause is HB 341's, from deploy/mysql/day-page-fixtures.sql, and is removed afterward.
 */
class BillClauseTest extends TestCase
{
    private const int HB341 = 84141;

    private static function input(): array
    {
        return BillClause::input([
            'number' => 'sb2',
            'catch_line' => 'Paid family & med. leave insurance program; definitions, notice requirements, civil action, report.',
            'summary' => '<b>Paid family and medical leave insurance program.</b> Requires the Virginia Employment'
                . ' Commission to establish a paid family and medical leave insurance program with benefits'
                . ' beginning April 1, 2028.&nbsp;Funding is provided by premiums of 1.1 percent of wages.',
        ]);
    }

    public function testSaysWhatKindOfMeasureABillIs(): void
    {
        $this->assertSame('bill', BillClause::noun('hb30', 'Budget Bill.'));
        $this->assertSame('constitutional amendment', BillClause::noun('hj1', 'Constitutional amendment (second reference); fundamental right to reproductive freedom.'));
        $this->assertSame('resolution', BillClause::noun('sj40', 'Study; Joint Commission on Health Care; report.'));
        $this->assertSame('resolution', BillClause::noun('hr12', 'House rules; amendments.'));
    }

    public function testGivesTheModelTheBillAsPlainText(): void
    {
        $input = self::input();
        $this->assertSame('SB 2', $input['number']);
        $this->assertSame('bill', $input['noun']);
        $this->assertStringStartsWith('Paid family and medical leave insurance program. Requires', $input['summary']);
        $this->assertStringNotContainsString('<b>', $input['summary']);
        $this->assertStringNotContainsString('&nbsp;', $input['summary']);

        $prompt = BillClause::prompt($input);
        $this->assertStringContainsString('"The Senate passed SB 2, a bill to …"', $prompt);
        $this->assertStringContainsString('Title: Paid family & med. leave insurance program;', $prompt);
        $this->assertStringContainsString('Summary: Paid family and medical leave insurance program.', $prompt);

        $this->assertSame(BillClause::hash($input), BillClause::hash(self::input()));
        $changed = $input;
        $changed['summary'] .= ' Amended.';
        $this->assertNotSame(BillClause::hash($input), BillClause::hash($changed));
    }

    public function testTidiesWhatTheModelWrites(): void
    {
        $this->assertSame('create paid family leave', BillClause::normalize(' "to create paid family leave." '));
        $this->assertSame('create paid family leave', BillClause::normalize('a bill to create paid family leave'));
        $this->assertSame('amend the state’s budget', BillClause::normalize("amend the state's budget"));
    }

    public function testAcceptsAShortPlainPhrase(): void
    {
        $this->assertSame([], BillClause::check('create paid family and medical leave, starting in 2028', self::input()));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badClauses(): array
    {
        return [
            'empty' => ['', 'empty'],
            'too long' => ['create ' . str_repeat('a very long program ', 8), 'too long'],
            'not a verb' => ['Creates paid family leave', 'begin with a verb'],
            'sentences' => ['create paid leave. It is funded by premiums', 'one short phrase'],
            'formatting' => ['create *paid* leave', 'plain text'],
            'jargon' => ['amend § 60.2-100 of the Code of Virginia', 'plain words'],
            'a bill number' => ['do what HB 5 does', 'name no bills'],
            'an invented number' => ['give workers 12 weeks of paid leave', 'The number 12'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badClauses')]
    public function testRejectsWhatIsNotAShortPlainPhrase(string $clause, string $problem): void
    {
        $this->assertStringContainsString($problem, implode(' ', BillClause::check($clause, self::input())));
    }

    public function testAsksAgainWithTheProblemsAndThenGivesUp(): void
    {
        $asked = [];
        $answers = ['Creates paid leave.', 'create paid family and medical leave'];
        $complete = function (array $messages) use (&$asked, &$answers) {
            $asked[] = $messages;
            return array_shift($answers);
        };
        $written = BillClause::write(self::input(), $complete);
        $this->assertSame('create paid family and medical leave', $written['clause']);
        $this->assertSame([], $written['problems']);
        $this->assertCount(2, $asked);
        $this->assertStringContainsString('begin with a verb', end($asked[1])['content']);

        $failing = BillClause::write(self::input(), fn() => 'Creates 12 weeks of leave.');
        $this->assertNull($failing['clause']);
        $this->assertSame('Creates 12 weeks of leave', $failing['draft']);
        $this->assertNotEmpty($failing['problems']);

        $unasked = BillClause::write(self::input(), fn() => null);
        $this->assertNull($unasked['clause']);
        $this->assertNull($unasked['draft']);
    }

    /** Record a post about HB 341 with a clause, as rs-machine does. */
    private static function post(?string $clause, ?string $hash): void
    {
        $stmt = mysqli_prepare($GLOBALS['db'], 'INSERT INTO bluesky_posts
                (kind, date, bill_id, text, clause, clause_hash, source, status, date_created)
            VALUES ("bill", "2026-01-26", ?, "BillClauseTest", ?, ?, "model", "dry-run", NOW())');
        $id = self::HB341;
        $stmt->bind_param('iss', $id, $clause, $hash);
        $stmt->execute();
    }

    private static function forget(): void
    {
        mysqli_query($GLOBALS['db'], 'DELETE FROM bluesky_posts WHERE text = "BillClauseTest"');
    }

    public function testWritesAClauseOnlyWhenNeededAndReusesItUntilTheBillChanges(): void
    {
        $database = new Database();
        $database->connect_mysqli();
        self::forget();
        $asked = 0;
        $model = function () use (&$asked) {
            $asked++;
            return 'let towns share the plastic bag tax';
        };
        try {
            // The model can't be reached: no clause, and no hash to store, so it's asked next time.
            $unasked = BillClause::ensure([self::HB341], fn() => null)[self::HB341];
            $this->assertNull($unasked['clause']);
            $this->assertNull($unasked['clause_hash']);

            // Written, for its post.
            $first = BillClause::ensure([self::HB341], $model)[self::HB341];
            $this->assertSame('let towns share the plastic bag tax', $first['clause']);
            $this->assertTrue($first['written']);
            $this->assertSame(32, strlen($first['clause_hash']));
            $this->assertSame([], BillClause::for_bills([self::HB341]));
            self::post($first['clause'], $first['clause_hash']);

            // The bill's next post reuses it.
            $this->assertSame([self::HB341 => 'let towns share the plastic bag tax'], BillClause::for_bills([self::HB341]));
            $again = BillClause::ensure([self::HB341], $model)[self::HB341];
            $this->assertSame('let towns share the plastic bag tax', $again['clause']);
            $this->assertFalse($again['written']);
            $this->assertSame(1, $asked);

            // Written again when the bill's catch line or summary has changed since.
            self::post('do something older', 'an older hash');
            $this->assertSame([], BillClause::for_bills([self::HB341]));
            $this->assertTrue(BillClause::ensure([self::HB341], $model)[self::HB341]['written']);
            $this->assertSame(2, $asked);

            // One that failed its checks isn't used, nor asked for again until the bill changes.
            $failed = BillClause::ensure([self::HB341], fn() => 'Lets towns.')[self::HB341];
            $this->assertNull($failed['clause']);
            $this->assertSame('Lets towns', $failed['draft']);
            $this->assertNotEmpty($failed['problems']);
            self::post(null, $failed['clause_hash']);
            $this->assertNull(BillClause::ensure([self::HB341], $model)[self::HB341]['clause']);
            $this->assertSame(2, $asked);
        } finally {
            self::forget();
        }
    }

    public function testPresetClausesReplaceTheStoredOnes(): void
    {
        BillClause::preset([1 => 'do one thing', 2 => 'do another']);
        try {
            $this->assertSame([2 => 'do another'], BillClause::for_bills([2, 3]));
        } finally {
            BillClause::preset(null);
        }
    }
}
