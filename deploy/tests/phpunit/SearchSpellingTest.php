<?php

use PHPUnit\Framework\TestCase;

/**
 * SearchSpelling, against the spelling index of the fixtures' bills (search-fixtures.sql, whose
 * invented words are in no other bill) and legislators.
 */
class SearchSpellingTest extends TestCase
{
    protected function setUp(): void
    {
        $search = SearchServer::connect();
        if ($search === null) {
            $this->markTestSkipped('The search engine is not running.');
        }
        $search->close();
    }

    #[PHPUnit\Framework\Attributes\DataProvider('misspellings')]
    public function testCorrects(string $q, string $corrected): void
    {
        $this->assertSame($corrected, SearchSpelling::correct($q));
    }

    public static function misspellings(): array
    {
        return [
            'an extra letter' => ['zorblatt', 'zorblat'],
            'a missing letter' => ['zorbla', 'zorblat'],
            'two letters swapped' => ['zorbalt', 'zorblat'],
            'a legislator' => ['Surrovell', 'Surovell'],
            'two letters, in a long word' => ['glimerwik', 'glimmerwick'],
            'one word of several' => ['zorblatt licensing', 'zorblat licensing'],
            'a phrase, and an operator' => ['"zorblatt operators" -kettle', '"zorblat operators" -kettle'],
        ];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('notMisspellings')]
    public function testLeavesAlone(string $q): void
    {
        $this->assertNull(SearchSpelling::correct($q));
    }

    public static function notMisspellings(): array
    {
        return [
            'spelled correctly' => ['zorblat'],
            'nothing like it' => ['xylophonist'],
            'two letters, in a short word' => ['zorbbt'],
            'to be found as it is' => ['=zorblatt'],
            'a wildcard' => ['zorblatt*'],
            'a field' => ['@zorblatt'],
            'with a number' => ['zorblatt2'],
            'nothing' => [''],
            'only punctuation' => ['"\'\\'],
            'not UTF-8' => ["zorblatt\xff"],
        ];
    }
}
