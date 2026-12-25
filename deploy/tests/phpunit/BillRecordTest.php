<?php

use PHPUnit\Framework\TestCase;

/**
 * Bills' records, as Bill2 builds them and keeps them in Memcached.
 */
class BillRecordTest extends TestCase
{
    /** 2025's HB41. */
    private const HB41 = 76483;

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
}
