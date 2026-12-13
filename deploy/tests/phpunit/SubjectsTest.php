<?php

use PHPUnit\Framework\TestCase;

/**
 * Subjects, the subjects of bills, each made of tags. These don't need a database.
 */
class SubjectsTest extends TestCase
{
    public function testEachSubjectIsWellFormed(): void
    {
        foreach (Subjects::SUBJECTS as $slug => $subject) {
            // As the URL's rewrite rule allows.
            $this->assertMatchesRegularExpression('/^[a-z-]+$/', $slug);
            $this->assertNotSame('', $subject['name']);
            $this->assertNotEmpty($subject['tags']);
            foreach ($subject['tags'] as $tag) {
                // Tags are stored in lowercase, and no longer than the column.
                $this->assertSame(mb_strtolower($tag), $tag);
                $this->assertLessThanOrEqual(30, strlen($tag));
            }
        }
    }

    public function testATagIsInOneSubject(): void
    {
        $seen = [];
        foreach (Subjects::SUBJECTS as $slug => $subject) {
            foreach ($subject['tags'] as $tag) {
                $this->assertArrayNotHasKey($tag, $seen, '“' . $tag . '” is in two subjects, one of them ' . $slug);
                $seen[$tag] = $slug;
            }
        }
    }

    public function testABillsTagsPutItInSubjects(): void
    {
        $this->assertSame(['guns'], Subjects::for_tags(['firearms', 'gun', 'second amendment']));
        // In alphabetical order of their names: "Crime and Criminal Justice," then "Police."
        $this->assertSame(['crime', 'police'], Subjects::for_tags(['Police ', 'felony']));
        $this->assertSame([], Subjects::for_tags(['commendation']));
        $this->assertSame([], Subjects::for_tags([]));
    }

    public function testWhereABillStands(): void
    {
        $this->assertSame('passed', Subjects::standing('passed'));
        $this->assertSame('failed', Subjects::standing('failed'));
        $this->assertSame('pending', Subjects::standing(null));
        $this->assertSame('pending', Subjects::standing(''));
    }

    public function testAnUnknownSubjectIsNull(): void
    {
        $this->assertNull(Subjects::get('nope'));
        $this->assertSame('Guns', Subjects::get('guns')['name']);
    }
}
