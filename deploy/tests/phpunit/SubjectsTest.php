<?php

use PHPUnit\Framework\TestCase;

/**
 * Subjects, the subjects of bills, each made of tags. Only the test of counts() needs a database
 * (and Memcached).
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

    /**
     * counts() counts the bills once, and then gives what Memcached has.
     */
    public function testCountsAreCached(): void
    {
        if (MEMCACHED_SERVER == '' || !class_exists('Memcached')) {
            $this->markTestSkipped('Memcached is not available');
        }
        if (!(@new Database()->connect() instanceof PDO)) {
            $this->markTestSkipped('Database not available');
        }
        $cache = new Memcached();
        $cache->addServer(MEMCACHED_SERVER, (int) MEMCACHED_PORT);
        $key = new ReflectionMethod(Subjects::class, 'counts_key')->invoke(null);
        $cache->delete($key);

        try {
            $counts = Subjects::counts();
            $this->assertSame(array_keys(Subjects::SUBJECTS), array_keys($counts));
            $this->assertGreaterThan(0, array_sum(array_map(array_sum(...), $counts)));
            $this->assertSame($counts, $cache->get($key));

            // What's cached is what's given, without counting again.
            $cached = ['guns' => [2025 => 12345]] + $counts;
            $cache->set($key, $cached, 60);
            $this->assertSame($cached, Subjects::counts());
        } finally {
            $cache->delete($key);
        }
    }
}
