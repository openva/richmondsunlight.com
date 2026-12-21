<?php

use PHPUnit\Framework\TestCase;

class ProcedureTest extends TestCase
{
    public function testMotionsAndVotesAreProcedure(): void
    {
        $this->assertSame(0.0, Procedure::substance(
            'It’s been moved and seconded that we report House Bill 944. Any questions from any member of the '
            . 'committee? Seeing none, I’ll ask the clerk to open the roll. All those in favor, say aye. Okay.'
        ));
        $this->assertSame(0.0, Procedure::substance('Does anybody wish to speak against the bill? CLERK, PLEASE OPEN THE ROLL.'));
    }

    public function testAnythingElseIsSubstance(): void
    {
        $this->assertSame(1.0, Procedure::substance(
            'We’re starting to hear about Virginians who have been evacuated from embassies overseas. '
            . 'What are we doing for those folks, and how is that operation going?'
        ));
        // Not a motion's second.
        $this->assertSame(1.0, Procedure::substance('This is the second year that we have funded the program.'));
    }

    public function testMeasuresTheShareOfWords(): void
    {
        // Two sentences of four words, and one of two. Sounds, like "[clears throat]", aren't words.
        $this->assertSame(0.4, Procedure::substance('Is there a motion? This costs localities money. [clears throat] Second, please.'));
        // ">>" starts a new sentence, too.
        $this->assertSame(0.5, Procedure::substance('there is a motion &gt;&gt; this costs localities money'));
    }

    public function testNothingSaidIsNeither(): void
    {
        $this->assertNull(Procedure::substance(''));
        $this->assertNull(Procedure::substance('[ Applause ]'));
    }

    public function testTellsSomebodysWordsByWhenTheyAreHeard(): void
    {
        $lines = [
            ['start' => 8, 'end' => 12, 'text' => 'not yet now heard'],
            ['start' => 20, 'end' => 20, 'text' => 'somebody else'],
            ['start' => 30, 'end' => 34, 'text' => 'heard again after that'],
        ];
        $voice = [['start' => 0, 'end' => 15], ['start' => 30, 'end' => 50]];
        $this->assertSame('now heard heard again', Procedure::heard($lines, $voice, 10, 31));
    }
}
