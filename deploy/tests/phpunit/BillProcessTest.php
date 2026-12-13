<?php

use PHPUnit\Framework\TestCase;

/**
 * BillProcess, the stages of how a bill becomes law, recognized by LIS's wording. These don't
 * need a database: the stages' patterns are MySQL regular expressions, which PCRE reads the same.
 */
class BillProcessTest extends TestCase
{
    /**
     * Real LIS actions, from the 2025 and 2026 sessions, and the stage each means (null if none).
     */
    public static function actions(): array
    {
        return [
            ['Prefiled and ordered printed; Offered 01-08-2025 25102146D', 'filed'],
            ['Presented and ordered printed 26105263D', 'filed'],
            ['Subcommittee recommends reporting with substitute (4-Y 2-N)', 'subcommittee'],
            ['Subcommittee recommends laying on the table (5-Y 3-N)', 'subcommittee'],
            ['Subcommittee recommends continuing to 2027 (Voice Vote)', 'subcommittee'],
            ['Reported from Courts of Justice with substitute (12-Y 3-N)', 'reported'],
            ['Reported from Finance and Appropriations (15-Y 0-N)', 'reported'],
            ['Passed by indefinitely in Finance and Appropriations (13-Y 2-N)', 'killed'],
            ['Failed to report (defeated) in Local Government (5-Y 7-N 3-A)', 'killed'],
            ['Left in Committee Appropriations', 'killed'],
            ['Tabled in Appropriations (14-Y 8-N)', 'killed'],
            ['Continued to 2027 in Rules (Voice Vote)', 'killed'],
            ['Stricken at request of Patron in Commerce and Labor (15-Y 0-N)', 'stricken'],
            ['Incorporated by Education', 'stricken'],
            ['Read third time and passed House (96-Y 0-N)', 'passed'],
            ['Read third time and passed Senate  Block Vote (40-Y 0-N 0-A)', 'passed'],
            ['Senate substitute agreed to by House (60-Y 38-N 0-A)', 'amended'],
            ['Senate Amendments agreed to by House (Y-62 N-34 A-0)', 'amended'],
            ['Conference report agreed to by Senate (22-Y 18-N 0-A)', 'conference'],
            ['Approved by Governor-Chapter 218 (Effective 07/01/25)', 'signed'],
            ['Approved by Governor - Chapter 12 (effective - see bill)', 'signed'],
            ["House concurred in Governor's recommendation (96-Y 0-N 0-A)", 'recommended'],
            ["Senate sustained Governor's veto", 'vetoed'],
            ['Referred to Committee on Education', null],
            ['Read second time and engrossed', null],
            ['Vetoed by Governor', null],
            ['Senate substitute rejected by House (12-Y 85-N)', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('actions')]
    public function testEachActionMeansOneStage(string $action, ?string $stage): void
    {
        $matches = array_keys(array_filter(
            BillProcess::STAGES,
            fn($pattern) => preg_match('/' . str_replace('/', '\/', $pattern) . '/i', $action) === 1
        ));
        $this->assertSame($stage === null ? [] : [$stage], $matches, $action);
    }

    public function testActionTextDropsTheDraftNumber(): void
    {
        $this->assertSame('Prefiled and ordered printed',
            BillProcess::action_text(' Prefiled and ordered printed; Offered 01-08-2025 25102146D'));
        $this->assertSame('Presented and ordered printed',
            BillProcess::action_text('Presented and ordered printed 26105263D'));
        $this->assertSame('Read third time and passed Senate Block Vote (40-Y 0-N 0-A)',
            BillProcess::action_text('Read third time and passed Senate  Block Vote (40-Y 0-N 0-A)'));
    }

    public function testAnUnknownStageHasNoExamples(): void
    {
        $this->assertSame([], BillProcess::examples('nonsense', ['id' => 31, 'year' => 2025, 'since' => null]));
    }
}
