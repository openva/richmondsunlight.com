<?php

use PHPUnit\Framework\TestCase;

/**
 * Bill2's call to the Virginia Decoded API for the defined terms in a bill's section of the Code.
 * Bill pages wait on it, so it has to give up quickly, and a bill has to be identified by its `id`.
 */
class BillTermsTest extends TestCase
{
    private function fetch(string $url)
    {
        $method = new ReflectionMethod(Bill2::class, 'fetchTerms');

        return $method->invoke(new Bill2(), $url);
    }

    public function testAnUnreachableApiIsGivenUpOnQuickly(): void
    {
        $start = microtime(true);
        $result = $this->fetch('http://192.0.2.1/api/dictionary/');
        $elapsed = microtime(true) - $start;

        $this->assertFalse($result);
        $this->assertLessThan(6, $elapsed);
    }

    public function testAReplyIsReturned(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'terms');
        file_put_contents($file, '["person","state"]');
        $result = $this->fetch('file://' . $file);
        unlink($file);

        $this->assertSame('["person","state"]', $result);
    }

    public function testAnEmptyReplyIsAFailure(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'terms');
        $result = $this->fetch('file://' . $file);
        unlink($file);

        $this->assertFalse($result);
    }

    /**
     * get_terms() reads `id`. The bill pages once set `bill_id`, so the terms never loaded.
     */
    public function testATermsLookupWithoutAnIdFails(): void
    {
        $this->assertFalse((new Bill2())->get_terms());
    }

    /**
     * A section of the Code that's no real section, which HB2049 (77600) is made to cite. It comes
     * before the bill's real sections, so it's the first.
     */
    private const SECTION = '0.0-1';
    private const BILL = 77600;

    /**
     * get_terms() for HB2049, citing SECTION, with Virginia Decoded's reply (and no Memcached).
     */
    private function terms(?string $reply): Bill2
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
        $this->forgetSection();
        mysqli_execute_query($GLOBALS['db'], 'INSERT INTO code_sections SET section_number = ?, catch_line = "Dogs"', [self::SECTION]);
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO bills_section_numbers SET full_text_id = 0, bill_id = ?, section_number = ?, date_created = NOW()',
            [self::BILL, self::SECTION]
        );

        $bill = new class ($reply) extends Bill2 {
            public ?string $requested = null;

            public function __construct(private ?string $reply)
            {
            }

            protected function getCache(): ?Memcached
            {
                return null;
            }

            protected function fetchTerms(string $url)
            {
                $this->requested = $url;
                return $this->reply ?? false;
            }
        };
        $bill->id = self::BILL;
        $bill->get_terms();
        return $bill;
    }

    private function forgetSection(): void
    {
        mysqli_execute_query($GLOBALS['db'], 'DELETE FROM bills_section_numbers WHERE section_number = ?', [self::SECTION]);
        mysqli_execute_query($GLOBALS['db'], 'DELETE FROM code_sections WHERE section_number = ?', [self::SECTION]);
    }

    protected function tearDown(): void
    {
        if (isset($GLOBALS['db'])) {
            $this->forgetSection();
        }
    }

    /**
     * The terms defined in the first section the bill cites, longest first (so that "person of
     * interest" is marked, rather than "person"), each matched with its plural, but not in a tag.
     */
    public function testTheBillsTermsAreMarked(): void
    {
        $bill = $this->terms('["person", "person of interest", "Board"]');

        $this->assertStringEndsWith('&section=' . self::SECTION, $bill->requested);
        $this->assertStringContainsString('var section_number = "' . self::SECTION . '"', $bill->javascript);
        $this->assertSame(
            ['/(?<!\w)(?:(?i:person of interest)|(?i:person)|Board)(s?)(?!\w)(?![^<]*>)/u'],
            $bill->term_pcres
        );

        $marked = preg_replace_callback($bill->term_pcres, 'replace_terms', 'The Board shall notify persons. <a title="board">x</a>');
        $this->assertSame('The <span class="dictionary">Board</span> shall notify <span class="dictionary">persons</span>. <a title="board">x</a>', $marked);
        $this->assertSame('the board met', preg_replace_callback($bill->term_pcres, 'replace_terms', 'the board met'));
    }

    /**
     * Virginia Decoded numbers its terms, and ends the list with its API's version, which isn't one.
     */
    public function testTheApisVersionIsntATerm(): void
    {
        $bill = $this->terms('{"0":"person","1":"Board","api_version":"1.0"}');

        $this->assertSame(['/(?<!\w)(?:(?i:person)|Board)(s?)(?!\w)(?![^<]*>)/u'], $bill->term_pcres);
    }

    /**
     * Where a longer term is marked, a shorter one in it isn't marked within it.
     */
    public function testATermInALongerTermIsntMarkedAgain(): void
    {
        $bill = $this->terms('["person", "person of interest"]');

        $marked = preg_replace_callback($bill->term_pcres, 'replace_terms', 'A person of interest, and a person.');
        $this->assertSame('A <span class="dictionary">person of interest</span>, and a <span class="dictionary">person</span>.', $marked);
    }

    /**
     * A term's characters are only its own. A "/" or a "(" would make its pattern, and so the
     * marking of every term (in the bill's whole summary), fail.
     */
    public function testATermWithPunctuationIsJustThatTerm(): void
    {
        $bill = $this->terms('["and/or", "Fund (the Fund)", "U.S.C."]');

        $marked = preg_replace_callback($bill->term_pcres, 'replace_terms', 'Pay into the Fund (the Fund) and/or USxC.');
        $this->assertSame('Pay into the <span class="dictionary">Fund (the Fund)</span> <span class="dictionary">and/or</span> USxC.', $marked);
    }

    /**
     * Without a reply, or a reply of terms, there are no terms.
     */
    public function testNoTerms(): void
    {
        foreach ([null, '', '[]', '{"error": "Invalid key"}', '[null, 3]', '{"terms":"Term list not available.","api_version":"1.0"}'] as $reply) {
            $bill = $this->terms($reply);
            $this->assertNull($bill->term_pcres ?? null, var_export($reply, true));
        }
    }

    /**
     * A section that isn't in the Code (one the bill creates, say) has no definitions on
     * vacode.org, so the first section that is in the Code is looked up instead.
     */
    public function testASectionNotInTheCodeIsntLookedUp(): void
    {
        $bill = $this->terms('["person"]');
        mysqli_execute_query($GLOBALS['db'], 'DELETE FROM code_sections WHERE section_number = ?', [self::SECTION]);

        $bill->get_terms();
        $this->assertStringNotContainsString('&section=' . self::SECTION, $bill->requested);
        $this->assertStringNotContainsString('"' . self::SECTION . '"', $bill->javascript);
    }

    public function testABillThatCitesNoSectionHasNoTerms(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
        $bill = new Bill2();
        $bill->id = 16777214;
        $this->assertFalse($bill->get_terms());
    }
}
