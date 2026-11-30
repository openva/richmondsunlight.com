<?php

use PHPUnit\Framework\TestCase;

/**
 * Location, which finds where an address is (from VGIN's geocoder) and its legislative districts
 * (from Open States), for your-legislators.php and register.php. The services' answers are the
 * test's.
 */
class LocationTest extends TestCase
{
    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
    }

    /**
     * A Location whose services answer with $replies, in turn, and which keeps the URLs it asked.
     *
     * @param array<int,string|false> $replies
     */
    private function location(array $replies): Location
    {
        return new class ($replies) extends Location {
            public array $requested = [];

            public function __construct(private array $replies)
            {
            }

            protected function fetch(string $url)
            {
                $this->requested[] = $url;
                return array_shift($this->replies) ?? false;
            }
        };
    }

    private const FOUND = '{"candidates": [{"address": "1000 Bank St, Richmond, VA, 23219",
        "location": {"x": -77.4329, "y": 37.5385}, "score": 100}]}';

    public function testAnAddressIsFound(): void
    {
        $location = $this->location([self::FOUND]);
        $location->street = '1000 Bank St';
        $location->city = 'Richmond';
        $location->zip = '23219';

        $this->assertSame(['latitude' => 37.5385, 'longitude' => -77.4329], $location->get_coordinates());
        $this->assertStringContainsString('SingleLine=' . urlencode('1000 Bank St, Richmond, VA 23219'), $location->requested[0]);
        $this->assertSame(37.5385, $location->latitude);
    }

    /**
     * Registering gives only a ZIP code.
     */
    public function testAZipCodeIsFound(): void
    {
        $location = $this->location([self::FOUND]);
        $location->zip = '23219';

        $this->assertNotFalse($location->get_coordinates());
        $this->assertStringContainsString('?ZIP=23219&', $location->requested[0]);
    }

    public function testNothingIsFound(): void
    {
        foreach ([false, '', '{"candidates": []}', '{"error": {"code": 500}}'] as $reply) {
            $location = $this->location([$reply]);
            $location->zip = '00000';
            $this->assertFalse($location->get_coordinates(), var_export($reply, true));
        }

        // Without anything to look up, nothing's asked.
        $location = $this->location([]);
        $this->assertFalse($location->get_coordinates());
        $this->assertSame([], $location->requested);
    }

    /**
     * Open States' state legislators for a place, as our districts.
     */
    public function testThePlacesDistricts(): void
    {
        $house = mysqli_fetch_assoc(mysqli_query($GLOBALS['db'], 'SELECT id FROM districts WHERE chamber = "house" AND number = 66 AND date_ended IS NULL'));
        $senate = mysqli_fetch_assoc(mysqli_query($GLOBALS['db'], 'SELECT id FROM districts WHERE chamber = "senate" AND number = 11 AND date_ended IS NULL'));
        if (!$house || !$senate) {
            $this->markTestSkipped('The districts aren’t loaded.');
        }
        $location = $this->location([json_encode(['results' => [
            ['jurisdiction' => ['classification' => 'state'], 'current_role' => ['org_classification' => 'lower', 'district' => '66']],
            ['jurisdiction' => ['classification' => 'state'], 'current_role' => ['org_classification' => 'upper', 'district' => '11']],
            // Members of Congress aren't the state's.
            ['jurisdiction' => ['classification' => 'country'], 'current_role' => ['org_classification' => 'lower', 'district' => '4']],
        ]])]);
        $location->latitude = 37.5385;
        $location->longitude = -77.4329;

        $districts = $location->coords_to_districts();

        $this->assertEquals($house['id'], $districts->house);
        $this->assertEquals($senate['id'], $districts->senate);
        $this->assertStringContainsString('&lat=37.5385&lng=-77.4329', $location->requested[0]);
    }

    public function testDistrictsNeedBothLegislators(): void
    {
        $location = $this->location([json_encode(['results' => [
            ['jurisdiction' => ['classification' => 'state'], 'current_role' => ['org_classification' => 'lower', 'district' => '66']],
        ]])]);
        $location->latitude = 37.5;
        $location->longitude = -77.4;
        $this->assertFalse($location->coords_to_districts());

        $this->assertFalse((new Location())->coords_to_districts());
    }
}
