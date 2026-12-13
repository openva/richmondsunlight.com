<?php

/**
 * The shapes for the maps of districts (on /legislators/) and of localities (on the home page), as
 * GeoJSON, served by map-data.php at /map/{set}.json. They were written into those pages, which
 * made /legislators/ 6.7 MB and the home page 1.5 MB. Here they're simplified, which takes them to
 * about a seventh of that, and a browser can cache them.
 */
class MapData
{
    /**
     * The sets of shapes, by the names in their URLs.
     */
    public const SETS = ['house-districts', 'senate-districts', 'localities'];

    /**
     * How far, in degrees, a simplified outline may stray from the real one (0.0005° is about 45
     * meters), and the decimal places a point is rounded to (four is about 10 meters).
     */
    public const TOLERANCE = 0.0005;
    public const PRECISION = 4;

    /**
     * How long to cache each set, in seconds, here and in browsers. Districts show who represents
     * them, which changes now and then; localities' borders hardly ever change.
     */
    public const CACHE = [
        'house-districts' => 60 * 60,
        'senate-districts' => 60 * 60,
        'localities' => 60 * 60 * 24,
    ];
    private const string CACHE_KEY = 'map-data-v1-';
    private const CACHE_SERVER = 60 * 60 * 24 * 30;
    protected ?Memcached $cache;

    /**
     * @param PDO|null             $db    A database connection, or null to open one when it's first
     *                                    needed (which, if the set is cached, it isn't).
     * @param Memcached|false|null $cache A cache connection, null to open one, or false not to cache.
     */
    public function __construct(protected ?PDO $db = null, Memcached|false|null $cache = null)
    {
        if ($cache === null && defined('MEMCACHED_SERVER') && MEMCACHED_SERVER != ''
            && class_exists('Memcached')) {
            $cache = new Memcached();
            $cache->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
        }
        $this->cache = $cache ?: null;
    }

    private function db(): PDO
    {
        $this->db ??= new Database()->connect();
        return $this->db;
    }

    /**
     * A set of shapes, as GeoJSON, or null if there's no such set.
     */
    public function get(string $set): ?string
    {
        if (!in_array($set, self::SETS, true)) {
            return null;
        }

        // Districts are cached for as long as browsers keep them, since who represents them can
        // change; localities for a month.
        $expiration = $set === 'localities' ? self::CACHE_SERVER : self::CACHE[$set];
        if ($this->cache !== null) {
            $json = $this->cache->get(self::CACHE_KEY . $set);
            if ($this->cache->getResultCode() === Memcached::RES_SUCCESS && is_string($json)) {
                return $json;
            }
        }

        $features = $set === 'localities'
            ? $this->localities()
            : $this->districts(substr($set, 0, strpos($set, '-')));
        $json = json_encode(self::collection($features));

        if ($this->cache !== null) {
            $this->cache->set(self::CACHE_KEY . $set, $json, $expiration);
        }
        return $json;
    }

    /**
     * Each of a chamber's districts, with who represents it now.
     *
     * @return array<int, array<string, mixed>>
     */
    private function districts(string $chamber): array
    {
        $sql = 'SELECT terms.name_formatted, people.shortname, terms.party, districts.boundaries,
                    districts.number
                FROM terms
                INNER JOIN people
                    ON terms.person_id = people.id
                INNER JOIN districts
                    ON terms.district_id = districts.id
                WHERE (terms.date_ended IS NULL OR terms.date_ended > NOW())
                    AND districts.chamber = :chamber
                    AND districts.boundaries IS NOT NULL
                ORDER BY districts.number';
        $stmt = $this->db()->prepare($sql);
        $stmt->execute([':chamber' => $chamber]);

        $features = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $boundary = json_decode((string) $row['boundaries'], true);
            $polygons = self::shrink($boundary['features'][0]['geometry'] ?? null);
            if ($polygons === []) {
                continue;
            }
            $features[] = PlaceMap::feature($polygons, [
                'name' => $row['name_formatted'],
                'chamber' => $chamber,
                'number' => $row['number'],
                'shortname' => $row['shortname'],
                'party' => $row['party'],
            ]);
        }
        return $features;
    }

    /**
     * Each county, city, and town. Counties and independent cities link to their places pages,
     * but towns don't have one.
     *
     * @return array<int, array<string, mixed>>
     */
    private function localities(): array
    {
        $sql = "SELECT name, ST_AsGeoJSON(boundaries) AS geometry,
                    (municipality IS NULL OR municipality = CONCAT(name, ' (city)')) AS is_locality
                FROM gazetteer
                WHERE boundaries IS NOT NULL";
        $features = [];
        foreach ($this->db()->query($sql, PDO::FETCH_ASSOC) as $row) {
            $polygons = self::shrink(json_decode((string) $row['geometry'], true));
            if ($polygons === []) {
                continue;
            }
            $features[] = PlaceMap::feature($polygons, [
                'name' => $row['name'],
                'url' => $row['is_locality'] ? '/places/' . Places::slug($row['name']) . '/' : null,
            ]);
        }
        return $features;
    }

    /**
     * A geometry's polygons, simplified and rounded.
     *
     * @param array<string, mixed>|null $geometry A decoded GeoJSON geometry.
     * @return array<int, array<int, array<int, array{0: float, 1: float}>>>
     */
    public static function shrink(?array $geometry): array
    {
        $polygons = PlaceMap::clean(PlaceMap::polygons($geometry), self::TOLERANCE, 0);
        foreach ($polygons as &$polygon) {
            foreach ($polygon as &$ring) {
                $rounded = [];
                foreach ($ring as [$x, $y]) {
                    $point = [round($x, self::PRECISION), round($y, self::PRECISION)];
                    // Rounding can make neighboring points the same.
                    if ($rounded === [] || end($rounded) !== $point) {
                        $rounded[] = $point;
                    }
                }
                $ring = $rounded;
            }
            unset($ring);
            // Without its outline, the polygon is gone, holes and all.
            $polygon = count($polygon[0]) < 4
                ? []
                : array_values(array_filter($polygon, fn ($ring) => count($ring) >= 4));
        }
        unset($polygon);
        return array_values(array_filter($polygons, fn ($polygon) => $polygon !== []));
    }

    /**
     * A GeoJSON feature collection, with the box that holds it all ([west, south, east, north]),
     * which a map can zoom to.
     *
     * @param array<int, array<string, mixed>> $features
     * @return array<string, mixed>
     */
    public static function collection(array $features): array
    {
        $collection = ['type' => 'FeatureCollection'];
        $polygons = array_merge(...array_map(fn ($feature) => $feature['geometry']['coordinates'], $features));
        $bounds = PlaceMap::bounds($polygons);
        if ($bounds !== null) {
            $collection['bbox'] = $bounds;
        }
        $collection['features'] = $features;
        return $collection;
    }
}
