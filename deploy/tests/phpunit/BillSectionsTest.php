<?php

use PHPUnit\Framework\TestCase;

/**
 * bill_sections(): the sections of the Code a bill names, including those that aren't in the
 * current Code (code_sections), which the bill may create, or which may since have been repealed.
 */
class BillSectionsTest extends TestCase
{
    /** HB2049 (2025), made to name sections of a title that doesn't exist. */
    private const BILL = 77600;

    /** In the Code. */
    private const EXISTING = ['99.9-999.13' => 'Cats', '99.9-999.2' => 'Dogs'];

    /** Not in the Code. */
    private const ADDED = '99.9-1000';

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

    public function testABillThatNamesNoSectionsHasNone(): void
    {
        $this->assertFalse(bill_sections(16777214));
        $this->assertFalse(bill_sections(0));
    }
}
