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
}
