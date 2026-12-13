<?php

require_once __DIR__ . '/../htdocs/includes/settings.inc.php';
require_once __DIR__ . '/../htdocs/includes/class.Database.php';
require_once __DIR__ . '/../htdocs/includes/class.Legislator.php';
require_once __DIR__ . '/../htdocs/includes/class.Log.php';
require_once __DIR__ . '/../htdocs/includes/class.Places.php';
require_once __DIR__ . '/../htdocs/includes/class.Subjects.php';
require_once __DIR__ . '/../htdocs/includes/class.Video.php';
require_once __DIR__ . '/../htdocs/includes/vendor/autoload.php';

$database = new Database();
$db = $database->connect_mysqli();
$log = new Log();

if ($db === false) {
    $log->put(
        message: 'Sitemap generation aborted: database connection failed for host '
            . PDO_SERVER . ' database ' . MYSQL_DATABASE,
        level: 6
    );
    exit(1);
}

/*
 * The version of the sitemaps' format, marked in each one. A sitemap in an older format is written
 * again, even one for a year that's long over, which is otherwise never written again. Increase
 * this whenever what's written changes.
 */
const SITEMAP_FORMAT = 2;
$format_marker = '<!-- format ' . SITEMAP_FORMAT . ' -->';

/*
 * Whether a sitemap is up to date: it exists, in this format, and (if it can go out of date) it was
 * written since $max_age ago, such as "-1 day".
 */
$is_current = function (string $filename, ?string $max_age = null) use ($format_marker): bool {
    if (!file_exists($filename)) {
        return false;
    }
    if ($max_age !== null && filemtime($filename) < strtotime($max_age)) {
        return false;
    }
    $start = file_get_contents($filename, false, null, 0, 1024);

    return $start !== false && str_contains($start, $format_marker);
};

/*
 * Sitemap XML header and footer, which we'll reuse repeatedly.
 */
$sitemap_xml_header = '<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
' . $format_marker;
$sitemap_xml_footer = '</urlset>';

/*
 * A <url> element, with its <lastmod> if there is one.
 */
$url_element = fn(string $loc, ?string $lastmod = null): string => '<url><loc>'
    . htmlspecialchars($loc, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>'
    . (!empty($lastmod) ? '<lastmod>' . $lastmod . '</lastmod>' : '') . '</url>' . "\n";

/*
 * Where the sitemaps go. These paths are relative to this script, not to the current directory,
 * which, when this is run during a deployment, is CodeDeploy's.
 */
$sitemap_dir = __DIR__ . '/../htdocs/sitemaps';
$sitemap_index = __DIR__ . '/../htdocs/sitemap.xml';

/*
 * If the sitemaps directory doesn't exist, create it.
 */
if (!file_exists(filename: $sitemap_dir)) {
    if (
        !mkdir(directory: $sitemap_dir, permissions: 0755, recursive: true)
        && !is_dir(filename: $sitemap_dir)
    ) {
        $log->put(message: 'Failed to create sitemaps directory', level: 6);
        exit(1);
    }
}

/*
 * List of sitemaps that we generated, to list in the master sitemap.xml.
 */
$sitemap_list = [];

/*
 * Every legislator, once (a legislator who has served more than one term has more than one row in
 * terms), with when any of their terms last changed. Only people with a term have a page.
 */
$filename = $sitemap_dir . '/legislators.xml';
if ($is_current($filename, '-7 day')) {
    $sitemap_list[] = 'legislators.xml';
} else {
    $sql = 'SELECT people.shortname,
                DATE_FORMAT(MAX(terms.date_modified), "%Y-%m-%d") AS date_modified
            FROM people
            INNER JOIN terms
                ON people.id = terms.person_id
            GROUP BY people.shortname
            ORDER BY people.shortname ASC';
    $result = mysqli_query(mysql: $GLOBALS['db'], query: $sql);
    if ($result && mysqli_num_rows(result: $result) > 0) {
        $sitemap_file = fopen(filename: $filename, mode: 'w');
        fwrite(stream: $sitemap_file, data: $sitemap_xml_header . "\n");
        while ($legislator = $result->fetch_assoc()) {
            fwrite(stream: $sitemap_file, data: $url_element(
                'https://www.richmondsunlight.com/legislator/' . $legislator['shortname'] . '/',
                $legislator['date_modified']
            ));
        }
        fwrite(stream: $sitemap_file, data: $sitemap_xml_footer . "\n");
        fclose(stream: $sitemap_file);
        $sitemap_list[] = 'legislators.xml';
        $log->put(message: 'Regenerated legislators sitemap', level: 3);
    } elseif ($result === false) {
        $log->put(
            message: 'Legislator sitemap query failed: ' . mysqli_error(mysql: $GLOBALS['db']),
            level: 6
        );
    } else {
        $log->put(message: 'No legislators found for sitemap generation', level: 5);
    }
}

/*
 * Generate one bills sitemap per year, with each bill's page and its full text. A year's bills can
 * still change during the next year, so those two years' sitemaps are written again daily.
 */
$bill_years = [];
for ($year = 2006; $year <= SESSION_YEAR; $year++) {
    $filename = $sitemap_dir . '/bills-' . $year . '.xml';
    if ($is_current($filename, $year >= SESSION_YEAR - 1 ? '-1 day' : null)) {
        $sitemap_list[] = 'bills-' . $year . '.xml';
        $bill_years[] = $year;
        continue;
    }

    /*
     * Each bill, once, with the date of its latest action. A year's special sessions number their
     * bills from 1 again, but those bills' pages share the regular session's URLs
     * (/bill/2021/hb1/), so a number is listed once. A bill's full text page is listed only if
     * it has some text, since the page is a 404 otherwise.
     */
    $sql = 'SELECT b.number,
                DATE_FORMAT(MAX(bills_status.date), "%Y-%m-%d") AS date,
                MAX(b.has_text) AS has_text
            FROM (
                SELECT bills.id, bills.number,
                    EXISTS (
                        SELECT 1
                        FROM bills_full_text
                        WHERE bills_full_text.bill_id = bills.id
                            AND bills_full_text.text IS NOT NULL
                    ) AS has_text
                FROM bills
                INNER JOIN sessions
                    ON bills.session_id = sessions.id
                WHERE sessions.year = ' . $year . '
            ) AS b
            LEFT JOIN bills_status
                ON bills_status.bill_id = b.id
            GROUP BY b.number
            ORDER BY b.number ASC';
    $result = mysqli_query(mysql: $GLOBALS['db'], query: $sql);
    if ($result === false) {
        $log->put(
            message: 'Bills sitemap query failed for year ' . $year . ': ' . mysqli_error(mysql: $GLOBALS['db']),
            level: 6
        );
        // Database error - exit entire script
        exit(1);
    }
    if (mysqli_num_rows(result: $result) === 0) {
        $log->put(message: 'No bills found for year ' . $year . ' when generating sitemap -- '
            . 'skipping this year', level: 4);
        continue;
    }

    $sitemap_file = fopen(filename: $filename, mode: 'w');
    fwrite(stream: $sitemap_file, data: $sitemap_xml_header . "\n");
    while ($bill = $result->fetch_assoc()) {
        $url = 'https://www.richmondsunlight.com/bill/' . $year . '/' . $bill['number'] . '/';
        fwrite(stream: $sitemap_file, data: $url_element($url, $bill['date']));
        if ($bill['has_text']) {
            fwrite(stream: $sitemap_file, data: $url_element($url . 'fulltext/'));
        }
    }
    fwrite(stream: $sitemap_file, data: $sitemap_xml_footer . "\n");
    fclose(stream: $sitemap_file);

    $sitemap_list[] = 'bills-' . $year . '.xml';
    $bill_years[] = $year;
    $log->put(message: 'Regenerated bills sitemap for ' . $year, level: 3);
}

/*
 * Generate a sitemap of the places pages: the list of places, and every county and independent
 * city (but not towns) in the gazetteer.
 */
$sql = 'SELECT name
        FROM gazetteer
        WHERE municipality IS NULL OR municipality = CONCAT(name, " (city)")
        ORDER BY name ASC';
$result = mysqli_query(mysql: $GLOBALS['db'], query: $sql);
if ($result && mysqli_num_rows(result: $result) > 0) {
    $sitemap_file = fopen(filename: $sitemap_dir . '/places.xml', mode: 'w');
    fwrite(stream: $sitemap_file, data: $sitemap_xml_header . "\n");
    fwrite(stream: $sitemap_file, data: '<url><loc>https://www.richmondsunlight.com/places/</loc></url>' . "\n");
    while ($place = $result->fetch_assoc()) {
        fwrite(stream: $sitemap_file, data: '<url><loc>https://www.richmondsunlight.com/places/'
            . Places::slug($place['name']) . '/</loc></url>' . "\n");
    }
    fwrite(stream: $sitemap_file, data: $sitemap_xml_footer . "\n");
    fclose(stream: $sitemap_file);
    $sitemap_list[] = 'places.xml';
    $log->put(message: 'Regenerated places sitemap', level: 3);
} else {
    $log->put(
        message: 'Places sitemap query failed or found no places: ' . mysqli_error(mysql: $GLOBALS['db']),
        level: 5
    );
}

/*
 * Generate one sitemap of videos per year, from the API, with Google's video extensions
 * (https://developers.google.com/search/docs/crawling-indexing/sitemaps/video-sitemaps), so that
 * video of committee meetings, in particular, can be found.
 */
$video_xml_header = '<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">
' . $format_marker;
$xml = fn($text) => htmlspecialchars((string) $text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
for ($year = 2009; $year <= (int) date('Y'); $year++) {
    $filename = $sitemap_dir . '/videos-' . $year . '.xml';

    // Videos of this year or last year may still be being processed, so regenerate those daily.
    if ($is_current($filename, $year >= (int) date('Y') - 1 ? '-1 day' : null)) {
        $sitemap_list[] = 'videos-' . $year . '.xml';
        continue;
    }

    $videos = Video::list_from_api(['year' => $year]);
    if (count($videos) === 0) {
        continue;
    }

    $sitemap_file = fopen(filename: $filename, mode: 'w');
    fwrite(stream: $sitemap_file, data: $video_xml_header . "\n");
    fwrite(stream: $sitemap_file, data: $url_element('https://www.richmondsunlight.com/video/' . $year . '/'));
    foreach ($videos as $video) {
        fwrite(stream: $sitemap_file, data: '<url><loc>' . $xml($video['url']) . '</loc>');

        // Google requires a thumbnail, and something to play.
        $mp4 = Video::media_url($video['path']);
        $youtube_id = Video::youtube_id(null, $video['path']);
        if ($video['status'] === 'available' && !empty($video['poster']) && ($mp4 || $youtube_id)) {
            $title = $video['meeting']['label'] . ', ' . date('F j, Y', strtotime($video['date']));
            fwrite(stream: $sitemap_file, data: '<video:video>'
                . '<video:thumbnail_loc>' . $xml($video['poster']) . '</video:thumbnail_loc>'
                . '<video:title>' . $xml($title) . '</video:title>'
                . '<video:description>' . $xml('Video of the ' . $video['meeting']['label'] . ' of the Virginia General Assembly, '
                    . date('F j, Y', strtotime($video['date'])) . '.') . '</video:description>'
                . ($mp4 ? '<video:content_loc>' . $xml($mp4) . '</video:content_loc>'
                    : '<video:player_loc>' . $xml('https://www.youtube.com/embed/' . $youtube_id) . '</video:player_loc>')
                . (!empty($video['length']) && $video['length'] <= 28800
                    ? '<video:duration>' . (int) $video['length'] . '</video:duration>' : '')
                . '<video:publication_date>' . $xml($video['date']) . '</video:publication_date>'
                . '</video:video>');
        }
        fwrite(stream: $sitemap_file, data: '</url>' . "\n");
    }
    fwrite(stream: $sitemap_file, data: $sitemap_xml_footer . "\n");
    fclose(stream: $sitemap_file);

    $sitemap_list[] = 'videos-' . $year . '.xml';
    $log->put(message: 'Regenerated videos sitemap for ' . $year, level: 3);
}

/*
 * Generate one sitemap of days per year (/day/YYYY-MM-DD/), from the API, with each year's calendar.
 */
for ($year = 2008; $year <= (int) date('Y'); $year++) {
    $filename = $sitemap_dir . '/days-' . $year . '.xml';

    // This year's and last year's days may still be filling in, so regenerate those daily.
    if ($is_current($filename, $year >= (int) date('Y') - 1 ? '-1 day' : null)) {
        $sitemap_list[] = 'days-' . $year . '.xml';
        continue;
    }

    $days = Day::list_from_api($year);
    if (count($days) === 0) {
        continue;
    }

    $sitemap_file = fopen(filename: $filename, mode: 'w');
    fwrite(stream: $sitemap_file, data: $sitemap_xml_header . "\n");
    fwrite(stream: $sitemap_file, data: $url_element('https://www.richmondsunlight.com/day/' . $year . '/'));
    foreach ($days as $day) {
        fwrite(stream: $sitemap_file, data: $url_element($day['url']));
    }
    fwrite(stream: $sitemap_file, data: $sitemap_xml_footer . "\n");
    fclose(stream: $sitemap_file);

    $sitemap_list[] = 'days-' . $year . '.xml';
    $log->put(message: 'Regenerated days sitemap for ' . $year, level: 3);
}

/*
 * The site's other pages that lead to the rest: the home page, the lists of bills, legislators,
 * committees, video, and days, each committee, and the pages about the site. It's small, so it's
 * written every time.
 */
$pages = ['/', '/bills/', '/legislators/', '/committees/', '/video/', '/day/', '/your-legislators/',
    '/about/', '/about/how-a-bill-becomes-law/', '/about/site/', '/about/api/', '/downloads/', '/statistics/', '/bills/subject/'];
foreach ($bill_years as $year) {
    $pages[] = '/bills/' . $year . '/';
}
// Each subject's bills (see class.Subjects.php): this session's, and each other year's that has some.
foreach (Subjects::counts() as $slug => $years) {
    $pages[] = '/bills/subject/' . $slug . '/';
    foreach (array_keys($years) as $year) {
        if ($year !== (int) SESSION_YEAR) {
            $pages[] = '/bills/subject/' . $slug . '/' . $year . '/';
        }
    }
}
$sql = 'SELECT chamber, shortname
        FROM committees
        WHERE parent_id IS NULL AND date_ended IS NULL
        ORDER BY chamber, shortname';
$result = mysqli_query(mysql: $GLOBALS['db'], query: $sql);
if ($result) {
    while ($committee = $result->fetch_assoc()) {
        $pages[] = '/committee/' . $committee['chamber'] . '/' . $committee['shortname'] . '/';
    }
} else {
    $log->put(
        message: 'Committees sitemap query failed: ' . mysqli_error(mysql: $GLOBALS['db']),
        level: 5
    );
}
$sitemap_file = fopen(filename: $sitemap_dir . '/pages.xml', mode: 'w');
fwrite(stream: $sitemap_file, data: $sitemap_xml_header . "\n");
foreach ($pages as $page) {
    fwrite(stream: $sitemap_file, data: $url_element('https://www.richmondsunlight.com' . $page));
}
fwrite(stream: $sitemap_file, data: $sitemap_xml_footer . "\n");
fclose(stream: $sitemap_file);
array_unshift($sitemap_list, 'pages.xml');

/*
 * Create a master sitemap.xml that refers to all the other sitemaps.
 */
$filename = $sitemap_index;
$sitemap_file = fopen(filename: $filename, mode: 'w');

$sitemap_index_header = '<?xml version="1.0" encoding="UTF-8"?>
    <sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
$sitemap_index_footer = '</sitemapindex>';

// Write XML header.
fwrite(stream: $sitemap_file, data: $sitemap_index_header . "\n");

foreach ($sitemap_list as $file) {
    fwrite(stream: $sitemap_file, data: '<sitemap>
        <loc>https://www.richmondsunlight.com/sitemaps/' . $file . '</loc>
    </sitemap>' . "\n");
}

// Write XML footer.
fwrite(stream: $sitemap_file, data: $sitemap_index_footer . "\n");

fclose(stream: $sitemap_file);
$log->put(
    message: 'Sitemap index updated with ' . count(value: $sitemap_list) . ' entries',
    level: 3
);
