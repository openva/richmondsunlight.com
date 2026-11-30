<?php

use PHPUnit\Framework\TestCase;

/**
 * How Import::fetch_bill_text_from_api() reads LIS's bill text, which rs-machine's
 * cron/full_text.php stores as each version's text (bills_full_text.text).
 */
class ImportBillTextTest extends TestCase
{
    private function call(string $method, ...$arguments)
    {
        $import = new Import(new class extends Log {
            public function put($message, $level = 3)
            {
                return true;
            }
        });

        return (new ReflectionMethod(Import::class, $method))->invoke($import, ...$arguments);
    }

    /** HB1 of 2026, as LIS's GetLegislationTextByIDAsync gave it (from rs-machine's fixtures). */
    private function hb1(): string
    {
        $response = json_decode(file_get_contents(__DIR__ . '/data/HB1_text.json'), true);
        return $response['TextsList'][0]['DraftText'];
    }

    public function testTheTextBeginsWithTheEnactingClause(): void
    {
        $text = $this->call('sanitize_bill_text', $this->hb1());

        $this->assertStringStartsWith('<p class="enactstm">Be it enacted by the General Assembly of Virginia:</p>', $text);
        $this->assertStringNotContainsString('A BILL to amend', $text);
    }

    /**
     * LIS used to separate paragraphs with a space.
     */
    public function testTheTextBeginsWithTheEnactingClauseWhenParagraphsAreSpaced(): void
    {
        $text = $this->call('sanitize_bill_text', '<p class=ldtitle>A BILL to amend § 1-1.</p> '
            . '<p class=enactstm>Be it enacted by the General Assembly of Virginia:</p> <p class=section>1. That…</p>');

        $this->assertSame("<p class=enactstm>Be it enacted by the General Assembly of Virginia:</p>\n"
            . '<p class=section>1. That…</p>', $text);
    }

    /**
     * Language added to the law, which the bill's page highlights, and language removed from it.
     */
    public function testAddedLanguageIsMarkedAsInserted(): void
    {
        $text = $this->call('sanitize_bill_text', $this->hb1());

        $this->assertStringNotContainsString('<em', $text);
        $this->assertSame(substr_count($text, '<ins>'), substr_count($text, '</ins>'));
        $this->assertSame(11, substr_count($text, '<ins>'));
        $this->assertStringContainsString('<ins> $15.00</ins>', $text);
        $this->assertStringContainsString('<s> $9.50</s>', $text);
    }

    public function testAddedLanguageWasOnceMarkedWithoutQuotes(): void
    {
        $text = $this->call('sanitize_bill_text', '<p>Be it enacted by the General Assembly of Virginia:</p> '
            . '<p>A. <em class=new>New words</em> and <em>emphasis</em>.</p>');

        $this->assertStringEndsWith('<p>A. <ins>New words</ins> and <em>emphasis</em>.</p>', $text);
    }

    public function testAResolutionBeginsWithItsFirstWhereas(): void
    {
        $text = $this->call('sanitize_bill_text', '<p class=ldtitle>Commending Jane Doe.</p>'
            . '<p class=whereas>WHEREAS Jane Doe has served; and</p><p class=whereas>RESOLVED by the House of Delegates, That…</p>');

        $this->assertStringStartsWith('<p class=whereas>WHEREAS Jane Doe', $text);
    }

    public function testOnlyBasicTagsAreKept(): void
    {
        $text = $this->call('sanitize_bill_text', '<p>Be it enacted by the General Assembly of Virginia:</p>'
            . '<p>1. <span class="x">That</span> <script>alert(1)</script><table><tr><td>§ 1</td></tr></table></p>');

        $this->assertSame("<p>Be it enacted by the General Assembly of Virginia:</p>\n<p>1. That alert(1)§ 1</p>", $text);
    }

    /**
     * cron/full_text.php counts this as a failed retrieval, to try again.
     */
    public function testTextWithNoEnactingClauseIsEmpty(): void
    {
        $this->assertSame('', $this->call('sanitize_bill_text', '<p class=ldtitle>A BILL to amend § 1-1.</p>'));
        $this->assertSame('', $this->call('sanitize_bill_text', ''));
    }

    public function testLisSaysWhenThereIsNoText(): void
    {
        $this->assertTrue($this->call('contains_no_text_message',
            'There is no draft text for the provided document code and session code'));
        $this->assertTrue($this->call('contains_no_text_message',
            '<p>There is no HTML file for the provided document code and session code.</p>'));
        $this->assertFalse($this->call('contains_no_text_message', $this->hb1()));
    }

    /**
     * A session's LIS ID (251, for 2025's regular session) as LIS's API names it (20251).
     */
    public function testTheSessionCode(): void
    {
        $this->assertSame('20251', $this->call('normalize_session_code', '251'));
        $this->assertSame('20251', $this->call('normalize_session_code', 251));
        $this->assertSame('20261', $this->call('normalize_session_code', '20261'));
        $this->assertSame('20252', $this->call('normalize_session_code', ' 252 '));
        $this->assertSame('20' . SESSION_LIS_ID, $this->call('normalize_session_code', null));
        $this->assertSame('20' . SESSION_LIS_ID, $this->call('normalize_session_code', ''));
        $this->assertNull($this->call('normalize_session_code', 'none'));
    }
}
