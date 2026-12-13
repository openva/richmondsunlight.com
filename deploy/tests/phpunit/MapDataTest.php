<?php

use PHPUnit\Framework\TestCase;

/**
 * MapData, which serves the shapes for the maps of districts and localities. These don't need a
 * database or a cache.
 */
class MapDataTest extends TestCase
{
    public function testShapesAreSimplifiedAndRounded(): void
    {
        // A square with a point along each side that's a hair off the line, and so is dropped.
        $ring = [
            [-78.123456, 37.0], [-78.123456, 37.5], [-78.1235, 38.0], [-77.5, 38.000004],
            [-77.0, 38.0], [-77.0, 37.0], [-78.123456, 37.0],
        ];
        $polygons = MapData::shrink(['type' => 'Polygon', 'coordinates' => [$ring]]);

        $this->assertSame(
            [[[[-78.1235, 37.0], [-78.1235, 38.0], [-77.0, 38.0], [-77.0, 37.0], [-78.1235, 37.0]]]],
            $polygons
        );
    }

    public function testRoundingDoesNotRepeatAPoint(): void
    {
        $ring = [[0.0, 0.0], [0.0, 1.0], [0.00001, 1.00001], [1.0, 1.0], [1.0, 0.0], [0.0, 0.0]];
        $polygons = MapData::shrink(['type' => 'Polygon', 'coordinates' => [$ring]]);
        $points = $polygons[0][0];
        for ($i = 1; $i < count($points); $i++) {
            $this->assertNotSame($points[$i - 1], $points[$i]);
        }
    }

    public function testATinyShapeIsDropped(): void
    {
        // Smaller than the rounding, so it rounds to a point.
        $speck = [[0.00001, 0.00001], [0.00001, 0.00002], [0.00002, 0.00002], [0.00001, 0.00001]];
        $this->assertSame([], MapData::shrink(['type' => 'Polygon', 'coordinates' => [$speck]]));
        $this->assertSame([], MapData::shrink(null));
    }

    public function testACollectionHasTheBoxAroundItsShapes(): void
    {
        $square = fn ($x, $y) => PlaceMap::feature([[[[$x, $y], [$x + 1, $y], [$x + 1, $y + 1], [$x, $y + 1], [$x, $y]]]], []);
        $collection = MapData::collection([$square(-80, 37), $square(-77, 38)]);

        $this->assertSame('FeatureCollection', $collection['type']);
        $this->assertSame([-80, 37, -76, 39], $collection['bbox']);
        $this->assertCount(2, $collection['features']);

        $this->assertArrayNotHasKey('bbox', MapData::collection([]));
    }

    public function testAnUnknownSetIsNull(): void
    {
        $this->assertNull(new MapData(null, false)->get('nope'));
    }
}
