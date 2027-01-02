<?php

/*
 * Legislator Page
 * PURPOSE
 * Information about each legislator.
 */

// INCLUDES
// Include any files or libraries that are necessary for this specific
// page to function.
include_once 'settings.inc.php';
include_once 'vendor/autoload.php';

// DECLARATIVE FUNCTIONS
// Run those functions that are necessary prior to loading this specific
// page.
$database = new Database();
$database->connect_mysqli();

// INITIALIZE SESSION
resume_session();

// LOCALIZE AND CLEAN UP VARIABLES
$shortname = mysqli_real_escape_string($GLOBALS['db'], $_REQUEST['shortname']);

// Get the legislator's info. from the API.
// We append a query string, containing the current time, to avoid getting a cached copy.
$json_url = API_URL . '1.1/legislator/' . $shortname . '.json';
$json = get_content($json_url);

$debug_timing['JSON retrieved'] = microtime(true);

$legislator = json_decode($json);

if ($json == false || $legislator == false || isset($legislator->error)) {
    http_response_code(404);
    include '404.php';
    exit();
}

// Cast this bill as an array, rather than an object, in which the array is wrapped as a result of
// being stored in JSON.
$legislator = (array) $legislator;

// Externally, we call the shortname the "id," so rename that so it'll make sense here.
$legislator['id'] = $legislator['rs_id'];

// Get every video clip of this legislator speaking.
$video_clips = Video::cached_person_clips((int) $legislator['id']);

$html_head = '';

// PAGE METADATA
$page_title = $legislator['name_formatted'];
$site_section = 'legislators';

// A former legislator's page hardly ever changes, so it may be cached for longer, as a page about
// the year that they left office (see Page::is_archival()).
if (!empty($legislator['year_ended'])) {
    $session_year = $legislator['year_ended'];
}

/*
 * Twitter metadata.
 */
$html_head .= '<meta name="twitter:card" content="summary" />
	<meta property="twitter:title" content="' . $legislator['name_formatted'] . ' "/>
	<meta property="twitter:image" content="https://www.richmondsunlight.com/images/legislators/large/'
        . $legislator['shortname'] . '.jpg"/>
	<meta property="twitter:description" content="Representing Virginia ' . ucfirst($legislator['chamber'])
        . ' District ' . $legislator['district'] . ', including ' . $legislator['district_description'] . ', '
        . 'since ' . date('Y', strtotime($legislator['date_started'])) . '." />';

// Describe the legislator for search engines (https://schema.org/Person): their job, for those
// serving now, and their party.
$person = [
    '@type' => 'Person',
    'name' => $legislator['name'],
    'url' => 'https://www.richmondsunlight.com/legislator/' . $legislator['shortname'] . '/',
];
if (file_exists(__DIR__ . '/images/legislators/large/' . $legislator['shortname'] . '.jpg')) {
    $person['image'] = 'https://www.richmondsunlight.com/images/legislators/large/' . $legislator['shortname'] . '.jpg';
}
if (empty($legislator['date_ended'])) {
    $is_delegate = $legislator['chamber'] === 'house';
    $person['jobTitle'] = ($is_delegate ? 'Delegate' : 'Senator') . ', District ' . $legislator['district'];
    $person['worksFor'] = [
        '@type' => 'GovernmentOrganization',
        'name' => $is_delegate ? 'Virginia House of Delegates' : 'Senate of Virginia',
    ];
}
if (in_array($legislator['party_name'] ?? '', ['Democratic', 'Republican'], true)) {
    $person['affiliation'] = ['@type' => 'Organization', 'name' => $legislator['party_name'] . ' Party'];
}
$same_as = [];
if (!empty($legislator['bluesky'])) {
    $same_as[] = 'https://bsky.app/profile/' . $legislator['bluesky'];
}
if (!empty($legislator['website']) && empty($legislator['date_ended'])) {
    $same_as[] = $legislator['website'];
}
if ($same_as !== []) {
    $person['sameAs'] = $same_as;
}
$html_head .= Page::json_ld($person);

// PAGE SIDEBAR
$page_sidebar = '';

// Contact the rep.
$page_sidebar .= '<div class="box vcard">
	<h3>Contact ' . $legislator['name'] . '</h3>
	<span style="display: none;" class="fn">' . $legislator['name'] . '</span>';

// District Office
if (!empty($legislator['address_district'])) {
    $page_sidebar .= '<p class="adr"><strong>District Office</strong><br />
	' . $legislator['address_district'];
}
if (!empty($legislator['phone_district'])) {
    $page_sidebar .= '<br /><span class="tel">' . $legislator['phone_district'] . '</span>';
}
$page_sidebar .= '</p>';

// Richmond Office
$page_sidebar .= '
	<p class="adr"><strong>Richmond Office</strong> (during session)<br />
	P.O. Box ';
if ($legislator['chamber'] == 'house') {
    $page_sidebar .= '406';
} elseif ($legislator['chamber'] == 'senate') {
    $page_sidebar .= '396';
}
$page_sidebar .= '<br />
	Richmond, Virginia 23218';
if (!empty($legislator['phone_richmond'])) {
    $page_sidebar .= '<br /><span class="tel">' . $legislator['phone_richmond'] . '</span>';
}
$page_sidebar .= '</p>';
if (!empty($legislator['address_richmond'])) {
    $page_sidebar .= '<p>Room ' . $legislator['address_richmond'] . ' of the General Assembly Building</p>';
}

// E-Mail
if (!empty($legislator['email'])) {
    $page_sidebar .= '<p><strong>Email</strong><br />
	<a href="mailto:' . spam_proof($legislator['email']) . '" class="email">' . spam_proof($legislator['email']) . '</a></p>';
}

/*
 * Display a map of the district boundaries.
 */

if (MAPBOX_TOKEN !== '' && $legislator['district_boundaries'] != false) {
    /*
     * Pull out the district's shape from the GeoJSON, simplified, and find its middle.
     */
    $boundaries = json_decode((string) $legislator['district_boundaries'], true);
    $polygons = MapData::shrink($boundaries['features'][0]['geometry'] ?? null);
    $bounds = PlaceMap::bounds($polygons);
    $district_feature = json_encode(PlaceMap::feature($polygons, []));
    $district_center = $bounds === null
        ? [-78.57, 37.48]
        : [($bounds[0] + $bounds[2]) / 2, ($bounds[1] + $bounds[3]) / 2];

    $html_head .= '<style>
            #district_map { height: 250px; }
        </style>
        <script>
            $(function() {
                whenMapNear("district_map", function() {
                    mapboxgl.accessToken = "' . MAPBOX_TOKEN . '";
                    var map = new mapboxgl.Map({
                        container: "district_map",
                        style: "mapbox://styles/mapbox/streets-v11",
                        center: [-78.57,37.48],
                        zoom: 7
                    });

                    map.on("load", function() {
                        map.addSource("boundaries", {
                            "type": "geojson",
                            "data": ' . $district_feature . '
                        });
                        map.addLayer({
                            "id": "boundaries",
                            "type": "line",
                            "source": "boundaries",
                            "layout": {
                                "line-join": "round",
                                "line-cap": "round"
                            },
                            "paint": {
                                "line-color": "#888",
                                "line-width": 8
                            }
                        });
                        map.flyTo({
                            center: ' . json_encode($district_center) . ',
                            essential: true
                        });
                    });
                });
            });
        </script>';

    $page_sidebar .= '<div id="district_map"></div>';
}

$page_sidebar .= '</div>';

// Newest Comments
$sql = 'SELECT
            comments.id,
            comments.bill_id,
            comments.date_created AS date,
		    comments.name,
            comments.email,
            comments.url,
            comments.comment,
		    comments.type,
            bills.number AS bill_number,
            bills.catch_line AS bill_catch_line,
            sessions.year,
                (
                SELECT COUNT(*)
                FROM comments
                WHERE bill_id=bills.id AND status="published"
                AND date_created <= date
                ) AS number
		FROM comments
		LEFT JOIN bills
		    ON bills.id=comments.bill_id
		LEFT JOIN sessions
		    ON bills.session_id=sessions.id
		WHERE
            comments.status="published" AND
            bills.chief_patron_id=' . $legislator['id'] . '
		ORDER BY comments.date_created DESC
		LIMIT 5';
$result = mysqli_query($GLOBALS['db'], $sql);
if (mysqli_num_rows($result) > 0) {
    $page_sidebar .= '<div class="box" id="newest-comments">
			<h3>Newest Comments</h3>
			<ul>';
    while ($comment = mysqli_fetch_array($result)) {
        $comment = array_map(stripslashes_nullsafe(...), $comment);
        // As plain text, shortened (without what it quotes) if it's long.
        $text = $comment['comment'];
        if (mb_strlen($text) > 175) {
            $text = preg_replace('#<blockquote>(.*)</blockquote>#Ds', '', $text);
        }
        $text = trim(html_entity_decode(strip_tags(Comments::html($text)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (mb_strlen($comment['comment']) > 175) {
            $text = mb_substr($text, 0, 120) . '...';
        }
        $comment['comment'] = htmlspecialchars($text, ENT_QUOTES);
        $page_sidebar .= '
				<li style="margin-bottom: .75em;"><strong>' . mb_strtoupper($comment['bill_number']) . ': ' . htmlspecialchars((string) $comment['bill_catch_line'], ENT_QUOTES) . '</strong><br />
				<a href="/bill/' . $comment['year'] . '/' . $comment['bill_number'] . '/#comment-' . $comment['number'] . '">' . $comment['name'] . ' writes:</a>
				' . $comment['comment'] . '</li>';
    }
    $page_sidebar .= '</ul></div>';
}


// Voting Record
$page_sidebar .= '<div class="box">
		<h3>Voting Record</h3>
		' . $legislator['prefix'] . ' ' . $legislator['name'] . '’s voting record for ';

// Figure out when to start listing years. We don't have voting data prior to 2006.
if (!empty($legislator['year_started'])) {
    if ($legislator['year_started'] < 2006) {
        $start = 2006;
    } else {
        $start = $legislator['year_started'];
    }
} else {
    $start = 2006;
}

// Figure out when to stop listing years.
if (!empty($legislator['year_ended'])) {
    $end = $legislator['year_ended'];
} else {
    $end = date('Y');
}

// Iterate through the years and provide links.
for ($i = $start; $i <= $end; $i++) {
    $page_sidebar .= '<a href="/legislator/' . $legislator['shortname'] . '/votes/' . $i . '/">'
        . $i . '</a>';
    if (($i + 1) == $end) {
        $page_sidebar .= ', and ';
    } elseif ($i != $end) {
        $page_sidebar .= ', ';
    }
}
$page_sidebar .= ' is available to view or download.
	</div>';

// More info
$page_sidebar .= '<div class="box">
        <h3>More Info</h3>
        <ul>
            <li><a href="https://lis.virginia.gov/session-details/20' . SESSION_LIS_ID
                . '/member-information/'
                . ($legislator['chamber'] == 'house' ? 'H' : 'S')
                . str_pad(preg_replace('/[H,S]/', replacement: '',subject: $legislator['lis_id']), 4, '0', STR_PAD_LEFT)
                . '/member-details">View on the Legislature’s Site</a></li>
            <li><a href="https://api.richmondsunlight.com/1.1/legislator/'
                . $legislator['shortname'] . '.json">View as JSON</a></li>
        </ul>
    </div>';

// Corrections
$page_sidebar .= '<div class="box">
		<h3>Corrections? Additions?</h3>
		If any information about ' . $legislator['name'] . ' is missing, incomplete or wrong,
		please <a href="/contact/">correct it</a>.
	</div>';

// Get any posts from the legislator's website. Plenty of legislators' websites have a feed that's
// empty, or that doesn't work, so we only show these if there are any.
$website_posts = [];
if (!empty($legislator['rss_url']) && empty($legislator['date_ended'])) {
    $website_feed = new SimplePie();
    $website_feed->set_feed_url($legislator['rss_url']);
    $website_feed->init();
    $website_posts = $website_feed->get_items();
}

// PAGE CONTENT
$page_body = '<div class="tabs">
    <ul class="tabs">
	<li><a href="#bio">Bio</a></li>';
if (empty($legislator['date_ended'])) {
    $page_body .= '<li><a href="#media">Media</a></li>';
}
if (count($website_posts) > 0) {
    $page_body .= '<li><a href="#news">News</a></li>';
}
if (!empty($legislator['bluesky'])) {
    $page_body .= '<li><a href="#social">Social</a></li>';
}
if (count($video_clips) > 0) {
    $page_body .= '<li><a href="#video">Video</a></li>';
}
$page_body .= '</ul>

<div id="bio">
<div>
<img src="/images/legislators/thumbnails/' . $legislator['shortname'] . '.jpg" alt="Photo of '
    . $legislator['name'] . '" width="250" id="legislator" />
    <div class="text">
        <div class="pair">
            <div class="label">Party</div>
            <div class="content">' . $legislator['party_name'] . '</div>
        </div>
        <div class="pair">
            <div class="label">District</div>
            <div class="content">' . $legislator['district'];
if (!empty($legislator['district_description'])) {
    $page_body .= ': ' . $legislator['district_description'];
}
$page_body .= '</div>
        </div>';

// The counties and cities that a current legislator's district represents.
if (empty($legislator['date_ended']) && !empty($legislator['district_id'])) {
    $localities = new Places()->forDistrict((int) $legislator['district_id']);
    if (count($localities) > 0) {
        $links = [];
        foreach ($localities as $locality) {
            $links[] = '<a href="/places/' . $locality['slug'] . '/">' . htmlspecialchars($locality['name'])
                . '</a>' . ($locality['whole'] ? '' : ' (part)');
        }
        $page_body .= '
        <div class="pair">
            <div class="label">Represents</div>
            <div class="content">' . implode(', ', $links) . '</div>
        </div>';
    }
}

// Get the batting average data.  Use the current session's year if the session
// is finished.  Otherwise, use the prior year.
if (IN_SESSION == true) {
    $batting_year = SESSION_YEAR - 1;
} else {
    $batting_year = SESSION_YEAR;
}
$statistics = Legislator::statistics((int) $legislator['id'], $batting_year, empty($legislator['date_ended']));
if ($statistics['batting']['total'] > 0) {
    $legislator['batting'] = $statistics['batting'];
}

if (!empty($legislator['date_started'])) {
    $page_body .= '<div class="pair">
		<div class="label">Took Office</div>
		<div class="content">' . $legislator['date_started'] . '</div>
    </div>';
}
if (!empty($legislator['date_ended'])) {
    $page_body .= '<div class="pair">
		<div class="label">Left Office</div>
		<div class="content">' . $legislator['date_ended'] . '</div>
    </div>';
} else {
    $elections = [];
    $elections['house'] = [2025, 2027, 2029, 2031, 2033, 2035, 2037, 2039];
    $elections['senate'] = [2027, 2031, 2035, 2039];
    if ($legislator['chamber'] == 'house') {
        foreach ($elections['house'] as $election) {
            if (strtotime($election . '-11-15') > time()) {
                $next_election = 'November ' . $election;
                break;
            }
        }
    } elseif ($legislator['chamber'] == 'senate') {
        foreach ($elections['senate'] as $election) {
            if (strtotime($election . '-11-15') > time()) {
                $next_election = 'November ' . $election;
                break;
            }
        }
    }
    $page_body .= '<div class="pair">
		<div class="label">Next Election</div>
		<div class="content">' . $next_election . '</div>
    </div>';
}
if (isset($legislator['committees']) && (count($legislator['committees']) > 0)) {
    $page_body .= '<div class="pair">
		<div class="label">Committees</div>
		<div class="content">';
    $i = 0;
    foreach ($legislator['committees'] as $committee) {
        $page_body .= '<a href="/committee/' . $legislator['chamber'] . '/'
            . $committee->shortname . '/">' . $committee->name . '</a>';
        if ($committee->position == 'chair') {
            $page_body .= ' (Chair)';
        } elseif ($committee->position == 'vice chair') {
            $page_body .= ' (Vice Chair)';
        }
        if ($i < count($legislator['committees']) - 1) {
            $page_body .= ', ';
        }
        $i++;
    }
    $page_body .= '</div></div>';
}
if (($legislator['age'] != date('Y')) && !empty($legislator['age'])) {
    $page_body .= '<div class="pair">
        <div class="label">Age</div>
		<div class="content">' . $legislator['age'] . '</div>
        </div>';
}
// A former legislator's website is shown only as the Wayback Machine's copy from while they served:
// most of the sites themselves are lapsed campaign sites by now, many of them someone else's.
// (website_archived is missing from records cached before it was added.)
$website_archived = $legislator['website_archived'] ?? null;
if (!empty($legislator['website']) && (empty($legislator['date_ended']) || $website_archived !== null)) {
    $page_body .= '<div class="pair">
		<div class="label">Website</div>
		<div class="content"><a href="' . htmlspecialchars($legislator['website']) . '">'
            . htmlspecialchars($legislator['website_name']) . '</a>'
            . ($website_archived !== null
                ? ' (archived, ' . $website_archived . ')'
                : '')
            . '</div>
    </div>';
}

if (!empty($legislator['activity']) && IN_SESSION == true) {
    $html_head .= '<script src="/js/vendor/chart.js/dist/chart.umd.js"></script>';

    $activity_data = (array) $legislator['activity'];
    $activity_labels = array_keys($activity_data);
    $activity_values = array_values($activity_data);

    $page_body .= '<div class="pair">
        <div class="label">Daily Activity</div>
        <div class="content" id="activity">
            <canvas id="activityChart" width="400" height="70"></canvas>
        </div>
    </div>
    <script>
        (function() {
            var ctx = document.getElementById("activityChart").getContext("2d");
            new Chart(ctx, {
                type: "line",
                data: {
                    labels: ' . json_encode($activity_labels) . ',
                    datasets: [{
                        data: ' . json_encode($activity_values) . ',
                        borderColor: "#243a51",
                        backgroundColor: "rgba(36,58,81,0.12)",
                        fill: true,
                        tension: 0.35,
                        pointRadius: 0,
                        pointHitRadius: 8
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false }, tooltip: { enabled: false } },
                    scales: { x: { display: false }, y: { display: false } },
                    animation: false
                }
            });
        })();
    </script>';
}

// COPATRONING STATS
// Calculate the percentage of the bills copatroned by this legislator that were introduced by
// each party.
$tmp = $statistics['copatroned'];
$total = array_sum($tmp);
if ($total > 0) {
    arsort($tmp);

    // Create the text that we'll use below in the copatroning stats.
    $introduced = round((current($tmp) / $total) * 100) . '% of bills ' . $legislator['pronoun']
    . ' ' . (($legislator['pronoun'] == 'they') ? 'have' : 'has') . ' copatroned were introduced by '
    . ((key($tmp) == 'R') ? 'Republicans' : 'Democrats') . '. ';

    // Populate an array that we use to determine overall partisanship. 0 = Democratic and 100 =
    // Republican. Because our number is based on the majority support, we need to rescale it.
    if (key($tmp) == 'D') {
        $tmp = round((current($tmp) / $total) * 100);
        if ($tmp > 50) {
            $tmp = 50 - ($tmp - 50);
        }
    } else {
        $tmp = round((current($tmp) / $total) * 100);
    }
}

// Calculate the percentages of the legislators' party memberships who have cosponsored any bill
// introduced by this legislator.
$tmp = $statistics['copatrons'];
$total = array_sum($tmp);
if ($total > 0) {
    arsort($tmp);

    // Create the text that we'll use below in the copatroning stats.
    $supporters = 'Of all of the copatrons of ' . $legislator['possessive'] . ' bills, '
    . round((current($tmp) / $total) * 100) . '% of them are '
    . ((key($tmp) == 'R') ? 'Republicans' : 'Democrats') . '. ';

    // Populate an array that we use to determine overall partisanship. 0 = Democratic and 100 =
    // Republican. Because our number is based on the majority support, we need to rescale it.
    if (key($tmp) == 'D') {
        $tmp = round((current($tmp) / $total) * 100);
        if ($tmp > 50) {
            $tmp = 50 - ($tmp - 50);
        }
    } else {
        $tmp = round((current($tmp) / $total) * 100);
    }
}

// Calculate the percentages of the legislators' party memberships who are in the overall pool
// of bills copatroned by this legislator. Meaning, look at every bill that this legislator has
// copatroned, and look at every other copatron of those bills, and calculate the percentage of
// those copatrons that are Democrats, Republicans, and independents.
$tmp = $statistics['pool'];
$total = array_sum($tmp);
if ($total > 0) {
    arsort($tmp);
    // Create the text that we'll use below in the copatroning stats.
    $pool = 'Of all of ' . $legislator['possessive'] . ' fellow copatrons of the bills that '
        . $legislator['pronoun'] . ' copatroned, ' . round((current($tmp) / $total) * 100)
        . '% of them are ' . ((key($tmp) == 'R') ? 'Republicans' : 'Democrats') . '. ';

    // Populate an array that we use to determine overall partisanship. 0 = Democratic and 100 =
    // Republican. Because our number is based on the majority support, we need to rescale it.
    if (key($tmp) == 'D') {
        $tmp = round((current($tmp) / $total) * 100);
        if ($tmp > 50) {
            $tmp = 50 - ($tmp - 50);
        }
    } else {
        $tmp = round((current($tmp) / $total) * 100);
    }
}


// Display how partisan that this legislator's record is, in light of his copatroning habits.
// We've calculated these copatroning habits via a cron job already.
if (!empty($legislator['partisanship'])) {
    $partisanship = '<div class="content" id="partisanship-graph">
			<div style="width: ' . $legislator['partisanship'] . '%;"></div>
		</div>';
}

if (isset($introduced) || isset($supporters) || isset($pool)) {
    $page_body .= '<div class="pair">
        <div class="label">Copatroning Habits</div>
			<div class="content" id="copatron">';
    if (isset($introduced)) {
        $page_body .= $introduced;
    }
    if (isset($supporters)) {
        $page_body .= $supporters;
    }
    if (isset($pool)) {
        $page_body .= $pool;
    }
    $page_body .= '</div></div>';
}
if (isset($partisanship)) {
    $page_body .= '<div class="pair">
			<div class="label">Partisanship</div>
			<div class="content" id="partisanship">
			' . $partisanship . '   <a href="/help/partisanship/" class="help-icon-link" data-help-url="/help/partisanship/" title="Help"><img src="/images/help-f4eee5.gif" class="help-icon" alt="?" /></a>
			</div>
        </div>';
}

// Tag Cloud
$tags = $statistics['tags'];
$tag_count = count($tags);
if ($tag_count > 0) {
    $page_body .= '<div class="pair">
		<div class="label">Bill Topics <a href="/help/tag-clouds/" class="help-icon-link" data-help-url="/help/tag-clouds/" title="Help"><img src="/images/help-f4eee5.gif" class="help-icon" alt="?" /></a></div>
		<div class="content">
			<div class="tags">';
    $page_body .= tag_cloud($tags, 30);
    $page_body .= '</div></div>
		</div>';
}

if (!empty($legislator['batting'])) {
    $page_body .= '<div class="pair">
    <div class="label">Bills Passed</div>
		<div class="content">' . round(($legislator['batting']['passed'] / $legislator['batting']['total'] * 100), 1) . '%
		in ' . $batting_year . '</div>
    </div>';
}

if (!empty($legislator['bio'])) {
    $page_body .= '<div class="pair">
		<div class="label">Bio</div>
		<div class="content">' . nl2p($legislator['bio']) . '</div>
    </div>';
}

// Close the table and this tab's DIV.
$page_body .= '</div>
    </div>
	</div>';


// Recent news coverage, which we look up only for current legislators. (Each lookup is a
// request to Google News, which crawlers going through former legislators' pages would make by
// the hundreds.)
if (empty($legislator['date_ended'])) {
    // Start a new DIV for news mentions.
    $page_body .= '<div id="media">
    	<table style="width: 100%">
    	<caption>Recent Mentions in the Media</caption>
    	<tbody>';

    // Assemble the Google News URL.
    $google_rss = 'https://news.google.com/news/rss/search/section/q/%22+' .
        urlencode($legislator['name']) . '%22+' . (($legislator['chamber'] == 'house') ? 'del+OR+delegate' : 'sen+OR+senator');
    $google_link = 'https://news.google.com/news/search/section/q/%22' . urlencode($legislator['name']) .
        '%22+' . (($legislator['chamber'] == 'house') ? 'del+OR+delegate' : 'sen+OR+senator');

    /*
     * Instantiate SimplePie
     */
    $newsfeed = new SimplePie();
    $newsfeed->set_feed_url($google_rss);
    $newsfeed->init();
    $newsfeed->handle_content_type();

    /*
     * Iterate through the returned feed, limited to 5 items.
     */
    $rss_count = 0;
    foreach ($newsfeed->get_items() as $item) {
        $tmp = explode(' - ', $item->get_title());
        $title = '';
        for ($i = 0; $i < count($tmp); $i++) {
            if ($i < (count($tmp) - 1)) {
                $title .= $tmp[$i];
            } else {
                $source = $tmp[$i];
            }
        }

        /*
         * Clean up the description into a decent summary.
         */
        $summary = strip_tags($item->get_description());
        $summary = str_replace($tmp, '', $summary);
        // Don't trail off if we already have a period at the end.
        $summary = str_replace('. ...', '.', $summary);
        // Hack off the dateline.
        $summary = preg_replace('/([a-z]{3}) ([0-9]+), 20([0-9]{2})/Di', '', $summary);
        // Remove the indication of how many hours ago this news item was written.
        $summary = preg_replace('/([0-9]*) hour(s*) ago/Di', '', $summary);
        // Hack off the state that often leads off the article.
        $summary = preg_replace('/,&nbsp;([A-Z]{2})&nbsp;- /D', '', $summary);

        $page_body .= '<tr><td>
            <h3>' . $source . ': <a href="' . $item->get_permalink() . '">' . $title . '</a></h3>' .
            '<p>' . $item->get_date('F j, Y | g:i a') . '<br />' . $summary . '</p>
            </td></tr>';

        $rss_count++;
        if ($rss_count == 5) {
            break;
        }
    }

    // Provide a link to read more.
    $page_body .= '<tr><td><div style="float: right;">
            <a href="' . $google_link . '">More Media Mentions &gt;&gt;</a>
        </div></td></tr>';

    // End the DIV for news mentions.
    $page_body .= '</tbody></table></div>';
}

// News from the legislator's website.
if (count($website_posts) > 0) {
    // Start a new DIV for legislator's blogs, etc.
    $page_body .= '<div id="news">
		<table style="width: 100%">
            <tbody>
            <caption>From the Legislator’s Website</caption>';

    foreach ($website_posts as $item) {
        $page_body .= '<tr><td>
            <h3><a href="' . $item->get_permalink() . '">' . $item->get_title() . '</a></h3>' .
            '<p>';
        $page_body .= $item->get_date('F j, Y') . '<br />';

        // Some feeds have entire posts, so show only the beginning, without WordPress's "The post
        // ... appeared first on ..." line.
        $excerpt = preg_replace('/\s*The post .+ appeared first on .+$/su', '', $item->get_description());
        $page_body .= htmlspecialchars(first_sentences($excerpt, 4)) . '</p></td></tr>';
    }
    // End the DIV for news mentions.
    $page_body .= '</tbody>
			</table>
	</div>';
}

// The legislator's latest posts on Bluesky, which each visitor's browser gets from Bluesky (see
// /js/bluesky-feed.js) when the tab is opened.
if (!empty($legislator['bluesky'])) {
    $html_head .= '
		<script src="/js/bluesky-feed.js?v=' . Page::asset_version() . '" defer></script>';
    $bluesky = htmlspecialchars($legislator['bluesky']);
    $page_body .= '
	<div id="social" class="bluesky-feed" data-handle="' . $bluesky . '">
		<p>Recent posts by ' . htmlspecialchars($legislator['name']) . ', <a href="https://bsky.app/profile/'
        . $bluesky . '">@' . $bluesky . '</a>, on Bluesky.</p>
		<ol class="bluesky-posts"></ol>
		<p class="bluesky-status" role="status"></p>
	</div>';
}

if (count($video_clips) > 0) {
    $html_head .= '
		<script src="/js/clip-player.js" defer></script>';

    // Newest days first (but each day's clips in order), grouped by year.
    usort($video_clips, fn($a, $b) => [$b['date'], $a['file_id'], $a['start']] <=> [$a['date'], $b['file_id'], $b['start']]);
    $years = [];
    foreach ($video_clips as $i => $clip) {
        $years[mb_substr($clip['date'], 0, 4)][$i] = $clip;
    }
    $clip_count = count($video_clips);

    $page_body .= '
	<div id="video" class="clip-player" aria-label="Video of ' . htmlspecialchars($legislator['name']) . '">
		<p>We have ' . ($clip_count === 1 ? 'one video clip' : $clip_count . ' video clips') . ' of '
        . htmlspecialchars($legislator['name']) . ' speaking'
        . (count($years) > 1 ? ', from ' . array_key_last($years) . ' through ' . array_key_first($years) : ', in ' . array_key_first($years))
        . '. Choose one to watch it and follow along with its transcript.</p>
		<form method="get" action="/search/" class="legislator-video-search" role="search" aria-label="Video">
			<input type="hidden" name="type" value="video" />
			<input type="hidden" name="speaker" value="' . htmlspecialchars($legislator['shortname']) . '" />
			<label for="legislator-video-q">Search what ' . htmlspecialchars($legislator['name']) . ' has said</label>
			<input type="search" name="q" id="legislator-video-q" required />
			<input type="submit" value="Search" />
		</form>
		' . Video::player_html($video_clips[0]);

    foreach ($years as $year => $year_clips) {
        $page_body .= '
		<details class="clip-player-year"' . ($year === array_key_first($years) ? ' open' : '') . '>
			<summary>' . $year . ' <span>' . (count($year_clips) === 1 ? '1 clip' : count($year_clips) . ' clips') . '</span></summary>
			<ol class="clip-player-clips">';

        foreach ($year_clips as $i => $clip) {
            $id = 'video-clip-' . ($i + 1);
            $date = date('F j, Y', strtotime($clip['date']));
            $bill = $clip['bill'];
            $bill_number = $bill ? mb_strtoupper(preg_replace('/^([a-z]+)/', '$1 ', $bill['number'])) : null;
            $page_body .= '
				<li class="clip-player-clip' . ($i === 0 ? ' is-active' : '') . '" id="' . $id . '"
					data-src="' . htmlspecialchars($clip['path']) . '"
					data-start="' . $clip['start'] . '" data-end="' . $clip['end'] . '" data-poster=""
					data-captions="' . htmlspecialchars(Video::captions_url($clip['file_id'], $clip['start'], $clip['end'])) . '"
					data-label="' . htmlspecialchars($clip['meeting'] . ', ' . $date) . '">
					<h3>
						<button type="button" class="clip-player-select" aria-controls="' . $id . '-transcript"
							aria-expanded="' . ($i === 0 ? 'true' : 'false') . '">
							<span class="clip-player-meeting">' . htmlspecialchars($clip['meeting']) . '</span>
							<span class="clip-player-meta"><time datetime="' . htmlspecialchars($clip['date']) . '">'
                . $date . '</time> · ' . Video::clock($clip['duration']) . '</span>'
                . ($bill ? '
							<span class="clip-player-topic">' . $bill_number . ': '
                    . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES) . '</span>' : '') . '
						</button>
					</h3>
					<div class="clip-player-transcript video-transcript" id="' . $id . '-transcript">'
                . ($bill ? '
						<p class="clip-player-about">About <a href="/bill/' . $bill['year'] . '/' . $bill['number'] . '/">'
                    . $bill_number . '</a>, ' . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES) . '</p>' : '') . '
						<div data-transcript-src="/video-transcript.php?file=' . $clip['file_id']
                . '&amp;start=' . $clip['start'] . '&amp;end=' . $clip['end'] . '"></div>'
                . (!empty($clip['slug']) ? '
						<p class="video-transcript-source"><a href="'
                    . htmlspecialchars(Video::page_path($clip['slug'], max(0, $clip['start']))) . '">Watch the full
						recording of this meeting</a></p>' : '') . '
					</div>
				</li>';
        }

        $page_body .= '
			</ol>
		</details>';
    }

    $page_body .= '
		<p class="clip-player-disclaimer">Transcripts are generated automatically from closed captions,
		and may contain errors. Clips begin when ' . htmlspecialchars($legislator['name']) . ' is
		identified on screen, and end when the next speaker is.</p>
	</div>';
}

// Close the DIV that contains these tabs.
$page_body .= '</div>';

// List the legislator's bills
if (isset($legislator['bills']) && count($legislator['bills']) > 0) {
    $page_body .= '<div style="clear: both;" id="bills" class="tabs">
		<h2>Bills</h2>';

    $year = 0;
    $i = 0;
    foreach ($legislator['bills'] as $bill) {
        $bill = (array) $bill;
        $bills[$bill['year']][] = $bill;
    }

    // Start the tab header code
    $page_body .= '<ul>';

    // Step through each year and generate a tab.
    foreach ($bills as $year => $bill) {
        $page_body .= '<li><a href="#' . $year . '">' . $year . '</a></li>';
    }

    // End the tab header code.
    $page_body .= '</ul>';

    // Now step through each year, and each bill within each year, and generate the tab's data.
    foreach ($bills as $year => $year_bills) {
        $page_body .= '<div id="' . $year . '" class="bills"><ul>';

        foreach ($year_bills as $bill) {
            $number = mb_strtolower($bill['number']);
            $page_body .= '<li><a href="/bill/' . $bill['year'] . '/' . $number . '/" class="balloon bill-number">'
                . mb_strtoupper(preg_replace('/^([a-z]+)/', '$1 ', $number)) . balloon($bill, 'bill-noleg') . '</a>'
                . '<span class="bill-catch-line">' . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES) . '</span></li>';
        }

        $page_body .= '</ul></div>';
    }

    // Close the Bills DIV
    $page_body .= '</div>';
}

// The title and the description say what's on the page, which people look for as a legislator's
// "voting record."
$has_bills = isset($legislator['bills']) && count($legislator['bills']) > 0;
$browser_title = $legislator['name_formatted'] . ': ' . ($has_bills ? 'Bills and Voting Record' : 'Voting Record');
$description = $legislator['name_formatted'] . ': ' . $legislator['possessive'] . ' '
    . ($has_bills ? 'bills, voting record' : 'voting record') . ', committees, and contact information'
    . (empty($legislator['date_ended']) ? ', recent news coverage' : '')
    . (count($video_clips) > 0 ? ', and video of ' . $legislator['possessive'] . ' remarks in the General Assembly' : '')
    . '.';

// OUTPUT THE PAGE
$page = new Page();
foreach ([
    'page_title',
    'page_body',
    'page_sidebar',
    'site_section',
    'browser_title',
    'html_head',
    'body_tag',
    'description',
    'session_year',
] as $prop) {
    if (isset(${$prop})) {
        $page->{$prop} = ${$prop};
    }
}
$page->process();
