<?php

use PHPUnit\Framework\TestCase;

/**
 * Page::canonical_url(), the canonical URL given to a page that doesn't name its own.
 */
class PageCanonicalTest extends TestCase
{
    public function testAPageIsOnTheProductionHost(): void
    {
        $this->assertSame(
            'https://www.richmondsunlight.com/bill/2025/sb1466/',
            Page::canonical_url('/bill/2025/sb1466/')
        );
    }

    public function testTheHomePage(): void
    {
        $this->assertSame('https://www.richmondsunlight.com/', Page::canonical_url('/'));
    }

    public function testATrailingSlashIsAdded(): void
    {
        $this->assertSame(
            'https://www.richmondsunlight.com/legislator/vewatts/',
            Page::canonical_url('/legislator/vewatts')
        );
    }

    public function testTheQueryStringIsDropped(): void
    {
        $this->assertSame(
            'https://www.richmondsunlight.com/bills/2025/',
            Page::canonical_url('/bills/2025/?utm_source=x&page=2')
        );
        $this->assertSame(
            'https://www.richmondsunlight.com/your-legislators/',
            Page::canonical_url('/your-legislators/?street=1+Main+St&zip=23219')
        );
    }

    /**
     * A script requested by its file name, like /vote.php?year=..., has a canonical URL that only
     * it knows.
     */
    public function testAFileNameHasNone(): void
    {
        $this->assertNull(Page::canonical_url('/vote.php?year=2025&bill=sb839&lis_id=S07V270'));
        $this->assertNull(Page::canonical_url('/index.php'));
    }

    public function testNoRequestHasNone(): void
    {
        $this->assertNull(Page::canonical_url(null));
        $this->assertNull(Page::canonical_url(''));
    }

    /**
     * A URI that's a full URL, or that starts with two slashes, could otherwise name another host.
     */
    public function testAnotherHostIsNeverNamed(): void
    {
        foreach (['//evil.example/bills/', 'https://evil.example/bills/', '/bills//evil.example/'] as $uri) {
            $url = Page::canonical_url($uri);
            $this->assertTrue(
                $url === null || str_starts_with($url, 'https://www.richmondsunlight.com/'),
                $uri . ' gave ' . var_export($url, true)
            );
            $this->assertStringNotContainsString('//evil', (string) $url);
        }
    }
}
