<?php

use PHPUnit\Framework\TestCase;

/**
 * Catch lines are stored as plain text: Import::plain_catch_line() makes them so, from LIS's text,
 * and from what was stored as HTML before December 2026.
 */
class ImportPlainCatchLineTest extends TestCase
{
    public static function catchLines(): array
    {
        return [
            'plain text' => ['Absentee voting; no excuse required.', 'Absentee voting; no excuse required.'],
            'an ampersand' => ['Kratom; analysis of enforcement & regulation, report.', 'Kratom; analysis of enforcement & regulation, report.'],
            'an encoded ampersand' => ['Kratom; analysis of enforcement &amp; regulation, report.', 'Kratom; analysis of enforcement & regulation, report.'],
            'an ampersand against a word' => ['Landlord &Tenant Act', 'Landlord &Tenant Act'],
            'something like an entity' => ['USBC &SFPC; proposal', 'USBC &SFPC; proposal'],
            'quotation marks' => ['Rules of construction; use of "shall," report.', 'Rules of construction; use of "shall," report.'],
            'a less-than sign' => ['Speed limits; under 25 < 35.', 'Speed limits; under 25 < 35.'],
            'italics' => ['Commending <i>The Korea Times</i>.', 'Commending The Korea Times.'],
            'underlining' => ['Commending the <u>Oyster Pointer.</u>', 'Commending the Oyster Pointer.'],
            'a script' => ['Governor’s powers; <script>alert(1)</script><b>limits</b>.', 'Governor’s powers; limits.'],
            'extra whitespace' => ["  Taxes;\n  relief.  ", 'Taxes; relief.'],
            'nothing' => [null, ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('catchLines')]
    public function testACatchLineIsMadePlainText(?string $catch_line, string $plain): void
    {
        $this->assertSame($plain, Import::plain_catch_line($catch_line));

        // Plain text stays as it is.
        $this->assertSame($plain, Import::plain_catch_line($plain));
    }

    public function testADoublyEncodedCatchLineTakesTwoPasses(): void
    {
        $once = Import::plain_catch_line('Commending &lt;i&gt;The Virginian-Pilot&lt;/i&gt;.');
        $this->assertSame('Commending <i>The Virginian-Pilot</i>.', $once);
        $this->assertSame('Commending The Virginian-Pilot.', Import::plain_catch_line($once));
    }
}
