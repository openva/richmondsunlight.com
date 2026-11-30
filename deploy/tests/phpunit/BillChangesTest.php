<?php

use PHPUnit\Framework\TestCase;

/**
 * Bill2::list_changes(), the changes a bill would make to the law, which the API's bill records
 * (/1.1/bill/{year}/{number}.json) list as "changes": each insertion and deletion, with the text on
 * either side of it.
 */
class BillChangesTest extends TestCase
{
    /** @return array|false */
    private function changes(string $text)
    {
        // Without Memcached, which keeps each text's changes for three days.
        $bill = new class extends Bill2 {
            protected function getCache(): ?Memcached
            {
                return null;
            }
        };
        $bill->text = $text;
        return $bill->list_changes();
    }

    /** HB1 of 2026, as stored (sanitized from LIS's text: data/HB1_text.json). */
    private function hb1(): string
    {
        $response = json_decode(file_get_contents(__DIR__ . '/data/HB1_text.json'), true);
        $import = new Import(new class extends Log {
            public function put($message, $level = 3)
            {
                return true;
            }
        });
        return (new ReflectionMethod(Import::class, 'sanitize_bill_text'))->invoke($import, $response['TextsList'][0]['DraftText']);
    }

    /**
     * Every insertion and deletion, in order, even those beside each other ("<s> May 1, 2021</s>
     * <ins> January 1, 2026</ins>").
     */
    public function testEveryChangeIsListed(): void
    {
        $text = $this->hb1();

        $changes = $this->changes($text);

        $this->assertCount(substr_count($text, '<ins>') + substr_count($text, '<s>'), $changes);
        $this->assertSame(['delete', ' May 1, 2021'], [$changes[0]['type'], $changes[0]['text']]);
        $this->assertSame(['insert', ' January 1, 2026'], [$changes[1]['type'], $changes[1]['text']]);
        $this->assertSame(['delete', ' 2022'], [$changes[2]['type'], $changes[2]['text']]);
        $positions = array_column($changes, 'position');
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
    }

    /**
     * A change's context is the law as it stands, on either side of it, without the markup of the
     * changes beside it.
     */
    public function testAChangeIsShownInContext(): void
    {
        $changes = $this->changes($this->hb1());

        $deleted = $changes[0];
        $this->assertStringEndsWith('B. From', $deleted['preceded_by']);
        $this->assertStringStartsWith(', until January 1, 2022, every employer', $deleted['followed_by']);
        $this->assertSame($deleted['preceded_by'] . ' May 1, 2021' . $deleted['followed_by'], $deleted['original']);
        $this->assertSame($deleted['preceded_by'] . $deleted['followed_by'], $deleted['new']);
        $this->assertSame($deleted['preceded_by'] . '<s> May 1, 2021</s>' . $deleted['followed_by'], $deleted['diff']);

        $inserted = $changes[1];
        $this->assertStringEndsWith('B. From May 1, 2021', $inserted['preceded_by']);
        $this->assertSame($inserted['preceded_by'] . $inserted['followed_by'], $inserted['original']);
        $this->assertSame($inserted['preceded_by'] . ' January 1, 2026' . $inserted['followed_by'], $inserted['new']);

        foreach ($changes as $change) {
            $this->assertLessThanOrEqual(50, mb_strlen($change['preceded_by']));
            $this->assertLessThanOrEqual(50, mb_strlen($change['followed_by']));
            $this->assertStringNotContainsString('<', $change['preceded_by'] . $change['followed_by']);
        }
    }

    /**
     * The law starts after the enacting clause's "as follows:", and the section's heading is left
     * out.
     */
    public function testTheLawStartsAfterTheEnactingClause(): void
    {
        $changes = $this->changes($this->hb1());

        $this->assertStringNotContainsString('Be it enacted', $changes[0]['preceded_by']);
        $this->assertStringNotContainsString('Minimum wages.', $changes[0]['preceded_by']);
    }

    /**
     * Bills' text until 2025 began with the title, and had a space between "as follows:" and the
     * section (and a line break after the section's heading).
     */
    public function testEarlierBillsTextToo(): void
    {
        $changes = $this->changes("A BILL to amend and reenact § 1-1 of the Code of Virginia, relating to dogs.\n"
            . "Be it enacted by the General Assembly of Virginia:\n"
            . "1. That § 1-1 of the Code of Virginia is amended and reenacted as follows: § 1-1. Dogs.\n"
            . 'A. A dog shall be kept <s>indoors</s><ins>on a leash</ins>.');

        $this->assertSame(['delete', 'indoors'], [$changes[0]['type'], $changes[0]['text']]);
        $this->assertSame('A. A dog shall be kept ', $changes[0]['preceded_by']);
        $this->assertSame(['insert', 'on a leash'], [$changes[1]['type'], $changes[1]['text']]);
        $this->assertSame('A. A dog shall be kept indoors', $changes[1]['preceded_by']);
        $this->assertSame('.', $changes[1]['followed_by']);
    }

    /**
     * Text from LIS since 2025 has a non-breaking space after the "§", and a section that the bill
     * adds begins with <ins>.
     */
    public function testANonBreakingSpaceAfterTheSection(): void
    {
        $changes = $this->changes("Be it enacted by the General Assembly of Virginia:\n"
            . "1. That § 1-1 of the Code of Virginia is amended and reenacted as follows:\n"
            . "§&nbsp;1-1. Dogs.\nA. A dog shall be kept <s>indoors</s> on a leash.");

        $this->assertCount(1, $changes);
        $this->assertSame('indoors', $changes[0]['text']);

        // Or the character itself.
        $changes = $this->changes("Be it enacted by the General Assembly of Virginia:\n"
            . "1. That § 1-1 of the Code of Virginia is amended and reenacted as follows:\n"
            . "§\u{a0}1-1. Dogs.\nA. A dog shall be kept <s>indoors</s> on a leash.");
        $this->assertSame('indoors', $changes[0]['text'] ?? null);
    }

    /**
     * A bill that only adds to the law changes none of it.
     */
    public function testABillThatAmendsNothing(): void
    {
        $this->assertFalse($this->changes("Be it enacted by the General Assembly of Virginia:\n"
            . "1. That the Code of Virginia is amended by adding a section numbered 1-2 as follows:\n"
            . '§ 1-2. Cats.<ins>A cat may roam.</ins>'));
        $this->assertFalse($this->changes(''));
        $this->assertFalse($this->changes("Be it enacted by the General Assembly of Virginia:\n"
            . '1. That § 1-1 of the Code of Virginia is amended and reenacted as follows:'));
    }
}
