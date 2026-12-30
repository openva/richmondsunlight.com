<?php

use PHPUnit\Framework\TestCase;

/**
 * SearchSuggestions, from the suggestions index of the committed legislators, committees, and tags.
 */
class SearchSuggestionsTest extends TestCase
{
    protected function setUp(): void
    {
        $search = SearchServer::connect();
        if ($search === null) {
            $this->markTestSkipped('The search engine is not running.');
        }
        $search->close();
    }

    /** @return list<string> */
    private static function labels(string $typed, ?string $kind = null): array
    {
        return array_column(array_filter(
            SearchSuggestions::find($typed),
            static fn(array $suggestion): bool => $kind === null || $suggestion['kind'] === $kind
        ), 'label');
    }

    public function testALegislatorByEitherName(): void
    {
        $deeds = ['kind' => 'Legislator', 'label' => 'Sen. Creigh Deeds (D-Charlottesville)',
            'url' => '/legislator/rcdeeds/'];
        foreach (['deed', 'Creigh', 'creigh de', 'deeds, cr', 'Sen. Deeds', 'senator creigh deeds'] as $typed) {
            $this->assertContains($deeds, SearchSuggestions::find($typed), $typed);
        }
    }

    /** Every legislator's title is in their label, but isn't part of their name. */
    public function testATitleIsNotAName(): void
    {
        foreach (self::labels('del', 'Legislator') as $label) {
            $this->assertMatchesRegularExpression('/\. .*\bDel/', $label);
        }
    }

    public function testCommitteesSubjectsAndTags(): void
    {
        $suggestions = SearchSuggestions::find('educ');

        $this->assertContains(['kind' => 'Committee', 'label' => 'House Education',
            'url' => '/committee/house/education/'], $suggestions);
        $this->assertContains(['kind' => 'Subject', 'label' => 'Education and Schools',
            'url' => '/bills/subject/education/'], $suggestions);
        // A tag has no address, since choosing it searches for it.
        $this->assertContains(['kind' => 'Search', 'label' => 'education'], $suggestions);
    }

    public function testBillsByNumber(): void
    {
        $this->assertSame('/bill/' . SESSION_YEAR . '/hb41/', SearchSuggestions::find('HB 41')[0]['url']);
        $this->assertSame(
            ['HB9901', 'HB9902', 'HB9903', 'HB9904', 'HB9905'],
            array_map(static fn(string $label): string => explode(':', $label)[0], self::labels('hb990'))
        );
        $this->assertSame([], SearchSuggestions::find('hb9999'));
    }

    public function testNothing(): void
    {
        foreach (['', ' ', 'x', '"', "'", '\\', '*', 'xylophonist', str_repeat('data ', 20), "dee\xff"] as $typed) {
            $this->assertSame([], SearchSuggestions::find($typed), $typed);
        }
    }

    /** A last word of one letter is too little to go by, but the rest isn't. */
    public function testAnUnfinishedLastWord(): void
    {
        $this->assertSame(['Data Centers'], self::labels('data c', 'Subject'));
    }
}
