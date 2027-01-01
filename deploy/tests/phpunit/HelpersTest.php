<?php

use PHPUnit\Framework\TestCase;

/**
 * Small helpers in functions.inc.php: bills' statuses, comments' ages, email addresses, and the
 * marking of defined terms.
 */
class HelpersTest extends TestCase
{
    /**
     * Each status rs-machine gives a bill (bills.status) has words for people.
     */
    public function testEveryStatusIsExplained(): void
    {
        foreach ([
            'introduced' => 'Introduced',
            'in committee' => 'In Committee',
            'in subcommittee' => 'In Subcommittee',
            'failed subcommittee' => 'Subcommittee Recommends Killing the Bill',
            'passed subcommittee' => 'Subcommittee Recommends Passing the Bill',
            'failed committee' => 'Failed to Pass in Committee',
            'passed committee' => 'Passed Committee',
            'continued' => 'Continued to Next Session',
            'stricken' => 'Bill Killed at Sponsor’s Request',
            'incorporated' => 'Incorporated into Another Bill',
            'passed house' => 'Passed the House',
            'failed house' => 'Failed in the House',
            'passed senate' => 'Passed the Senate',
            'failed senate' => 'Failed in the Senate',
            'passed' => 'Passed the General Assembly',
            'failed' => 'Failed to Advance',
            'signed by governor' => 'Signed into Law',
            'vetoed by governor' => 'Vetoed by the Governor',
            'enacted' => 'Became Law',
        ] as $status => $explained) {
            $this->assertSame($explained, explain_status($status), $status);
        }
    }

    public function testAnUnknownStatusIsItself(): void
    {
        $this->assertSame('something new', explain_status('something new'));
        $this->assertFalse(explain_status(''));
        $this->assertFalse(explain_status(null));
    }

    /**
     * How long ago a comment was posted.
     */
    public function testHowLongAgo(): void
    {
        foreach ([
            0 => 'just now',
            1 => '1 second ago',
            45 => '45 seconds ago',
            60 => '1 minute ago',
            90 => '2 minutes ago',
            3600 => '1 hour ago',
            7200 => '2 hours ago',
            86400 => '1 day ago',
            86400 * 3 => '3 days ago',
            86400 * 30 => '1 month ago',
            86400 * 400 => '13 months ago',
        ] as $seconds => $ago) {
            $this->assertSame($ago, seconds_to_units($seconds), (string) $seconds);
        }
    }

    public function testEmailAddresses(): void
    {
        $this->assertTrue(validate_email('jo@example.com'));
        $this->assertTrue(validate_email('jo.smith+bills@example.co.uk'));
        $this->assertFalse(validate_email('jo@'));
        $this->assertFalse(validate_email('not an address'));
        $this->assertFalse(validate_email(''));
    }

    /**
     * The whole match is marked, as Bill2::get_terms()'s pattern finds it (with its plural).
     */
    public function testATermIsMarked(): void
    {
        $this->assertSame('<span class="dictionary">persons</span>', replace_terms(['persons', 's']));
        $this->assertSame('<span class="dictionary">Board</span>', replace_terms('Board'));
    }

    /**
     * Each tag's size in a tag cloud, in the order shown.
     *
     * @return array<string, float>
     */
    private function cloudSizes(string $html): array
    {
        preg_match_all('#font-size: ([\d.]+)em;"><a href="[^"]+">([^<]+)</a>#', $html, $matches);

        return array_combine($matches[2], array_map(floatval(...), $matches[1]));
    }

    /**
     * Tags are in alphabetical order, and sized on a logarithmic scale: 10 is a third of the way from 1 to 1,000.
     */
    public function testATagCloudIsSizedLogarithmically(): void
    {
        $this->assertSame(
            ['Animals' => 1.4, 'budget' => 2.5, 'cats' => .85],
            $this->cloudSizes(tag_cloud(['cats' => '1', 'budget' => '1000', 'Animals' => '10']))
        );
    }

    public function testATagCloudOfEquallyCommonTagsIsAnOrdinarySize(): void
    {
        $this->assertSame(['a' => 1.0, 'b' => 1.0], $this->cloudSizes(tag_cloud(['a' => 7, 'b' => 7])));
        $this->assertSame('', tag_cloud([]));
    }

    /**
     * The least common tags are left out, and the smallest size is the least common one shown.
     * (A tag that's a number, which PHP makes an integer key, keeps its name.)
     */
    public function testATagCloudHasOnlyTheMostCommonTags(): void
    {
        $sizes = $this->cloudSizes(tag_cloud(['a' => 1, '2020' => 50, 'c' => 5], 2));
        $this->assertSame(['2020' => 2.5, 'c' => .85], $sizes);
    }

    /**
     * Clouds given the same range can be compared: a tag as common in each is the same size.
     */
    public function testTagCloudsCanShareAScale(): void
    {
        $range = [1000, 10, 10, 1];
        $this->assertSame(1.4, $this->cloudSizes(tag_cloud(['a' => 1000, 'b' => 10], range: $range))['b']);
        $this->assertSame(1.4, $this->cloudSizes(tag_cloud(['a' => 10, 'c' => 1], range: $range))['a']);
    }

    public function testTagCloudLinks(): void
    {
        $this->assertSame(
            '<span style="font-size: 1em;"><a href="/bills/2024/tags/r%26d+money/">r&amp;d money</a></span> ',
            tag_cloud(['r&d money' => 3], path: '/bills/2024/tags/')
        );
    }
}
