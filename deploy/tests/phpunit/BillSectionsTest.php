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
}
