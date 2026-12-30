<?php

use PHPUnit\Framework\TestCase;

/**
 * Bills' records, as Bill2 builds them and keeps them in Memcached.
 */
class BillRecordTest extends TestCase
{
    /** 2025's HB41. */
    private const int HB41 = 76483;

    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
    }

    /**
     * Not everything that changes a bill's record clears it from Memcached, so it's kept for only an
     * hour.
     */
    public function testARecordIsCachedForAnHour(): void
    {
        if (!class_exists('Memcached')) {
            $this->markTestSkipped('The Memcached extension is not installed');
        }
        $cache = new class extends Memcached {
            public array $expirations = [];

            public function __construct()
            {
            }

            public function get(string $key, ?callable $cache_cb = null, int $get_flags = 0): mixed
            {
                return false;
            }

            public function set(string $key, mixed $value, int $expiration = 0): bool
            {
                $this->expirations[$key] = $expiration;
                return true;
            }

            public function getResultCode(): int
            {
                return Memcached::RES_NOTFOUND;
            }
        };

        $bill = new Bill2(null, $cache);
        $bill->id = self::HB41;
        $this->assertSame('hb41', $bill->info()['number']);

        $this->assertSame(3600, $cache->expirations['bill-' . self::HB41]);
    }

    /**
     * HB41 has a status narrative and news articles, and no video.
     */
    public function testARecordHasTheBillsNarrativeAndNews(): void
    {
        $bill = Bill2::record(2025, 'hb41');

        $this->assertSame(self::HB41, (int) $bill['id']);
        $this->assertSame('hb41', $bill['number']);
        $this->assertSame('2025', $bill['year']);
        $this->assertNotEmpty($bill['status_history']);
        $this->assertStringStartsWith('<p>', $bill['narrative']);
        $this->assertCount(5, $bill['news']);
        $this->assertFalse($bill['video']);
    }

    /**
     * 2025's SB738 has video (from video-bill-fixtures.sql), and no news articles.
     */
    public function testARecordHasTheBillsVideo(): void
    {
        $bill = Bill2::record('2025', 'SB738');

        $this->assertNotEmpty($bill['video']);
        $this->assertArrayNotHasKey('news', $bill);
    }

    public function testABillThatDoesntExistHasNoRecord(): void
    {
        $this->assertNull(Bill2::record(2025, 'hb99999'));
        $this->assertNull(Bill2::record(2025, 'not a bill'));
        $this->assertNull(Bill2::record('', ''));
    }

    /**
     * The API publishes a bill's record, so other people's programs rely on its fields: don't remove or
     * rename one, or change its type, without meaning to change the API. A new field needn't be
     * listed for this test to pass, but should be.
     */
    public function testARecordKeepsTheFieldsThatTheApiPublishes(): void
    {
        // Every bill has these, though those with a "?" may be null.
        $always = [
            'id' => 'int', 'number' => 'string', 'year' => 'string', 'session_id' => 'int',
            'session_lis_id' => 'string', 'chamber' => 'string', 'type' => 'string', 'url' => 'string',
            'catch_line' => 'string', 'summary' => '?string', 'summary_hash' => '?string',
            'full_text' => '?string', 'word_count' => 'int', 'version' => '?string', 'notes' => '?string',
            'date_introduced' => 'string', 'status' => 'string', 'status_detail' => '?string',
            'status_detail_date' => '?string', 'outcome' => '?string', 'incorporated_into' => '?string',
            'chief_patron_id' => 'int', 'patron' => 'string', 'patron_name_formatted' => 'string',
            'patron_shortname' => 'string', 'patron_prefix' => 'string', 'patron_suffix' => 'string',
            'patron_party' => 'string', 'patron_chamber' => 'string', 'patron_district' => 'int',
            'patron_place' => 'string', 'patron_address' => 'string', 'patron_started' => 'string',
            'copatron_count' => '?int', 'committee' => '?string', 'committee_shortname' => '?string',
            'committee_chamber' => '?string',
        ];
        // Lists, each on a bill that has it, and the fields of what's in them.
        $lists = [
            ['2024', 'hb1', 'copatron', ['shortname', 'name_formatted', 'partisanship']],
            ['2024', 'hb1', 'duplicates', ['number', 'chamber', 'catch_line', 'status', 'patron', 'year',
                'date_introduced']],
            ['2024', 'hj14', 'places', ['name', 'latitude', 'longitude']],
            ['2025', 'hb41', 'status_history', ['status', 'translation', 'date', 'date_raw', 'lis_vote_id',
                'vote_count']],
            ['2025', 'hb41', 'text', ['date', 'number']],
            ['2025', 'hb41', 'related', ['id', 'number', 'catch_line', 'date_introduced', 'name', 'year',
                'status']],
            ['2025', 'sb738', 'similar', ['id', 'number', 'year', 'chamber', 'catch_line', 'date_introduced',
                'status', 'outcome', 'patron', 'patron_shortname']],
            ['2025', 'hb41', 'news', ['publication', 'title', 'url', 'date', 'image', 'description']],
            ['2025', 'sb738', 'video', ['file_id', 'path', 'date', 'chamber', 'screenshot', 'start', 'end',
                'duration']],
        ];

        foreach ([['2024', 'hb1'], ['2024', 'hj14'], ['2025', 'hb41'], ['2025', 'sb738']] as [$year, $number]) {
            $bill = Bill2::record($year, $number);
            foreach ($always as $field => $type) {
                $this->assertArrayHasKey($field, $bill, $number);
                if ($type[0] === '?' && $bill[$field] === null) {
                    continue;
                }
                $this->assertSame(ltrim($type, '?'), get_debug_type($bill[$field]), $number . ' ' . $field);
            }
        }

        foreach ($lists as [$year, $number, $list, $fields]) {
            $items = Bill2::record($year, $number)[$list] ?? [];
            $this->assertNotEmpty($items, $number . ' ' . $list);
            $this->assertSame([], array_diff($fields, array_keys((array) reset($items))), $number . ' ' . $list);
        }

        $bill = Bill2::record('2025', 'hb41');
        $this->assertContains('civics', $bill['tags']);
        $this->assertIsString($bill['narrative']);
    }
}
