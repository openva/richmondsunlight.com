<?php

use PHPUnit\Framework\TestCase;

/**
 * bill_sections(): the sections of the Code a bill names, including those that aren't in the
 * current Code (code_sections), which the bill may create, or which may since have been repealed.
 */
class BillSectionsTest extends TestCase
{
    /** HB2049 (2025), made to name sections of a title that doesn't exist. */
    private const int BILL = 77600;

    /** In the Code. */
    private const array EXISTING = ['99.9-999.13' => 'Cats', '99.9-999.2' => 'Dogs'];

    /** Not in the Code. */
    private const string ADDED = '99.9-1000';

    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
        $this->forget();
        foreach (self::EXISTING as $number => $catchLine) {
            mysqli_execute_query($GLOBALS['db'], 'INSERT INTO code_sections SET section_number = ?, catch_line = ?',
                [$number, $catchLine]);
        }
        mysqli_execute_query($GLOBALS['db'], 'INSERT INTO code_references SET section_number = "99.9-999.13",
            cites = "99.9-999.2"');
        foreach ([...array_keys(self::EXISTING), self::ADDED] as $number) {
            mysqli_execute_query($GLOBALS['db'], 'INSERT INTO bills_section_numbers SET full_text_id = 0, bill_id = ?,
                section_number = ?, date_created = NOW()', [self::BILL, $number]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($GLOBALS['db'])) {
            $this->forget();
        }
    }

    private function forget(): void
    {
        mysqli_execute_query($GLOBALS['db'], 'DELETE FROM bills_section_numbers WHERE section_number LIKE "99.9-%"');
        mysqli_execute_query($GLOBALS['db'], 'DELETE FROM code_sections WHERE section_number LIKE "99.9-%"');
        mysqli_execute_query($GLOBALS['db'], 'DELETE FROM code_references WHERE section_number LIKE "99.9-%"');
    }

    /**
     * Every section, in numeric order, with those in the Code linked to vacode.org, and how many
     * sections cite each.
     */
    public function testListsEverySectionInNumericOrder(): void
    {
        $sections = array_values(array_filter(
            bill_sections(self::BILL),
            static fn(array $section): bool => str_starts_with($section['section_number'], '99.9-')
        ));

        $this->assertSame([
            ['section_number' => '99.9-999.2', 'catch_line' => 'Dogs', 'in_code' => true, 'cited_by' => 1,
                'url' => 'https://vacode.org/99.9-999.2/'],
            ['section_number' => '99.9-999.13', 'catch_line' => 'Cats', 'in_code' => true, 'cited_by' => 0,
                'url' => 'https://vacode.org/99.9-999.13/'],
            ['section_number' => self::ADDED, 'catch_line' => null, 'in_code' => false, 'cited_by' => 0,
                'url' => null],
        ], $sections);
    }

    /**
     * Misreadings of a bill's text, which aren't section numbers, are left out. Sections in the
     * Code with letters in their titles, or colons in their numbers, aren't.
     */
    public function testWhatIsntASectionNumberIsLeftOut(): void
    {
        foreach (['60-day', '59.1-364of', '54-1-4407', '22.-212.14'] as $misread) {
            $this->assertDoesNotMatchRegularExpression(SECTION_NUMBER_PATTERN, $misread);
        }
        foreach (['8.9A-503', '19.2-83.6:1', '16.1-69.48:1.01', '2.2-3705.7', '1-200'] as $number) {
            $this->assertMatchesRegularExpression(SECTION_NUMBER_PATTERN, $number);
        }

        mysqli_execute_query($GLOBALS['db'], 'INSERT INTO bills_section_numbers SET full_text_id = 0, bill_id = ?,
            section_number = "99.9-12of", date_created = NOW()', [self::BILL]);
        $this->assertNotContains('99.9-12of', array_column(bill_sections(self::BILL), 'section_number'));
    }

    /**
     * In a bill's text, LIS's links to sections, in both the forms it has used, go to vacode.org,
     * except for sections that aren't in the Code, which aren't linked. Other links are left alone.
     */
    public function testLinksInABillsTextGoToVacode(): void
    {
        $lis = 'law.lis.virginia.gov/vacode/';
        $other = '<a href="https://law.lis.virginia.gov/constitution/article4/section6/">Article IV</a>';

        $this->assertSame(
            '<p>§§ <a href="https://vacode.org/99.9-999.2/" class="code" data-section="99.9-999.2"'
                . ' data-catch-line="Dogs" data-location="[]" data-cited-by="1">99.9-999.2</a>, '
                . '<a href="https://vacode.org/99.9-999.13/" class="code" data-section="99.9-999.13"'
                . ' data-catch-line="Cats" data-location="[]" data-cited-by="0">99.9-999.13</a>, and '
                . '<span title="Not in the current Code of Virginia">99.9-1000</span>; ' . $other . '</p>',
            link_text_to_vacode(
                '<p>§§ <a href="http://' . $lis . '99.9-999.2">99.9-999.2</a>, '
                . "<a href='https://" . $lis . "99.9-999.13/'>99.9-999.13</a>, and "
                . "<a href='https://" . $lis . "99.9-1000/'>99.9-1000</a>; " . $other . '</p>'
            )
        );
        $this->assertSame('<p>No links.</p>', link_text_to_vacode('<p>No links.</p>'));
    }

    public function testABillThatNamesNoSectionsHasNone(): void
    {
        $this->assertFalse(bill_sections(16777214));
        $this->assertFalse(bill_sections(0));
    }

    /**
     * The section a bill adds, if it adds exactly one, in the wordings that bills use.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('enactingClauses')]
    public function testFindsTheOneSectionThatABillAdds(?string $expected, string $clauses): void
    {
        $this->assertSame($expected, new_section_number(
            '<i>An Act to amend the Code of Virginia by adding a section numbered 1-1, relating to cats.</i>'
            . '<p>Be it enacted by the General Assembly of Virginia:</p>\n<p>' . $clauses . '</p>'
        ));
    }

    /** @return array<string, array{?string, string}> */
    public static function enactingClauses(): array
    {
        $add = '1. That the Code of Virginia is amended by adding ';
        $chapter = 'in Title 2.2 a chapter numbered 57, consisting of ';

        return [
            'one' => ['22.1-79.3:1', $add . "a section numbered <a href='https://law.lis.virginia.gov/vacode/"
                . "22.1-79.3:1/'>22.1-79.3:1</a> as follows:"],
            'one, and amends others' => ['2.2-2833', '1. That § 54.1-3408 of the Code of Virginia is amended and '
                . 'reenacted and that the Code of Virginia is amended by adding in Chapter 28 of Title 2.2 a section '
                . 'numbered 2.2-2833 as follows:'],
            'one, in a new chapter' => ['2.2-5700', $add . $chapter . 'a section numbered 2.2-5700, as follows:'],
            'the same one twice' => ['2.2-5', $add . 'a section numbered 2.2-5 as follows:</p><p>2. That the Code of '
                . 'Virginia is amended by adding a section numbered 2.2-5 as follows:'],
            'two' => [null, $add . 'sections numbered 2.2-5 and 2.2-6 as follows:'],
            'a range' => [null, $add . $chapter . 'sections numbered 2.2-5700 through 2.2-5705, as follows:'],
            'two, separately' => [null, $add . 'a section numbered 2.2-5 and by adding in Chapter 3 of Title 4.1 a '
                . 'section numbered 4.1-300 as follows:'],
            'two, in separate clauses' => [null, $add . 'a section numbered 2.2-5 as follows:</p><p>2. That the Code '
                . 'of Virginia is amended by adding a section numbered 2.2-6 as follows:'],
            'one, and an article of who knows how many' => [null, $add . 'a section numbered 2.2-5 and by adding in '
                . 'Chapter 3 of Title 4.1 an article numbered 4 as follows:'],
            'none' => [null, '1. That § 2.2-5 of the Code of Virginia is amended and reenacted as follows:'],
            "a city charter's" => [null, '1. That Chapter 5 of the Acts of Assembly of 1980 is amended by adding a '
                . 'section numbered 15.1 as follows:'],
        ];
    }

    public function testABillWithoutTextAddsNoSection(): void
    {
        $this->assertNull(new_section_number(null));
        $this->assertNull(new_section_number(''));
    }

    /**
     * A section in the Code is the bill's if their catch lines are alike, not just their numbers.
     */
    public function testASectionInTheCodeIsTheBillsOnlyIfTheirCatchLinesAreAlike(): void
    {
        $text = '<p>§ <a href="#">22.1-274.7</a>. School boards; bleeding control programs; bleeding control kits.'
            . '</p><p>A. As used in this section, "bleeding control kit" means a first aid kit.</p>';
        $matches = static fn(string $catchLine): bool => is_section_in_bill($text, '22.1-274.7', $catchLine);

        $this->assertTrue($matches('School boards; bleeding control programs; bleeding control kits'));
        $this->assertTrue($matches('(Expires July 1, 2029) School boards; bleeding control programs and kits'));
        $this->assertTrue($matches('(Contingent effective date — See Article 11) School boards; bleeding control '
            . 'programs; bleeding control kits'));
        // The law that has the number that HB1700 (2025) gave its own.
        $this->assertFalse($matches('Students with disabilities; individualized education programs; individualized '
            . 'accommodations and supports during emergency situations and evacuations'));
        $this->assertFalse($matches('Repealed'));
    }

    /**
     * From the database: SB738 (2025) amended one section and added another. HB2049 has no such law.
     */
    public function testTheSectionThatABillEstablished(): void
    {
        $this->assertSame('22.1-79.3:1', established_section(76873)['section_number'] ?? null);
        $this->assertNull(established_section(self::BILL));
    }
}
