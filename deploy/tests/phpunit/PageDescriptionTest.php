<?php

use PHPUnit\Framework\TestCase;

/**
 * Page::meta_description(), which makes a page's description fit for its meta description.
 */
class PageDescriptionTest extends TestCase
{
    public function testAShortDescriptionIsUnchanged(): void
    {
        $this->assertSame(
            'Every bill introduced in the Virginia General Assembly in the past 7 days.',
            Page::meta_description('Every bill introduced in the Virginia General Assembly in the past 7 days.')
        );
    }

    public function testNoDescriptionIsNone(): void
    {
        $this->assertNull(Page::meta_description(null));
        $this->assertNull(Page::meta_description(''));
        $this->assertNull(Page::meta_description(" \n <p></p> "));
    }

    public function testHtmlAndLineBreaksBecomePlainText(): void
    {
        $this->assertSame(
            'Public elementary & secondary schools; cell phones.',
            Page::meta_description("<p>Public elementary &amp; secondary\n   schools; <b>cell phones</b>.</p>")
        );
    }

    /**
     * A bill's summary can run to thousands of characters.
     */
    public function testALongDescriptionIsCutAtAWord(): void
    {
        $text = 'Criminal records; expungement and sealing of records. Amends numerous statutes related to the '
            . 'expungement and sealing of criminal records that are scheduled to go into effect on July 1, 2025.';
        $description = Page::meta_description($text);

        $this->assertLessThanOrEqual(156, mb_strlen($description));
        $this->assertStringEndsWith('…', $description);
        $this->assertStringStartsWith(mb_substr($description, 0, -1), $text);
        // It ends with a whole word, not part of one.
        $this->assertSame(' ', mb_substr($text, mb_strlen($description) - 1, 1));
    }

    public function testPunctuationIsntLeftBeforeTheEllipsis(): void
    {
        $text = str_repeat('word ', 29) . 'endings, ' . str_repeat('more ', 10);
        $this->assertStringEndsWith('endings…', Page::meta_description($text));
    }
}
