<?php

use PHPUnit\Framework\TestCase;

/**
 * Page::json_ld(), which writes structured data into a page's head.
 */
class PageJsonLdTest extends TestCase
{
    public function testItIsAScriptWithTheContextFirst(): void
    {
        $html = Page::json_ld(['@type' => 'Person', 'name' => 'Jeion Ward']);
        $this->assertSame(
            "\n" . '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Person",'
                . '"name":"Jeion Ward"}</script>',
            $html
        );
    }

    public function testDataCannotEndTheScriptEarly(): void
    {
        $html = Page::json_ld(['name' => 'A </script><script>alert(1)</script> bill']);
        $this->assertSame(1, substr_count($html, '</script>'));
        $this->assertStringContainsString('</script>', $html);
    }

    public function testUrlsAndPunctuationAreLeftReadable(): void
    {
        $html = Page::json_ld(['url' => 'https://www.richmondsunlight.com/bill/2025/hb41/', 'name' => 'Schools’ budgets']);
        $this->assertStringContainsString('"https://www.richmondsunlight.com/bill/2025/hb41/"', $html);
        $this->assertStringContainsString('Schools’ budgets', $html);
    }
}
