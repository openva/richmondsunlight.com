<?php

###
# Bills Listing Page
#
# PURPOSE
# Lists all current bills.
#
###

# INCLUDES
# Include any files or libraries that are necessary for this specific
# page to function.
include_once 'settings.inc.php';
include_once 'vendor/autoload.php';

# DECLARATIVE FUNCTIONS
# Run those functions that are necessary prior to loading this specific
# page.
$database = new Database();
$database->connect_mysqli();

# INITIALIZE SESSION
resume_session();

# LOCALIZE VARIABLES
if (!empty($_GET['tag'])) {
    $tag = mysqli_real_escape_string($GLOBALS['db'], urldecode($_GET['tag']));
    // A tag's bills from one year: this session's, unless the URL names another
    // (/bills/2024/tags/disabilities/).
    $tag_year = !empty($_GET['year']) ? (int) $_GET['year'] : (int) SESSION_YEAR;
    if ($tag_year < 2006 || $tag_year > (int) SESSION_YEAR) {
        http_response_code(404);
        include '404.php';
        exit();
    }
    // This session's bills are at the tag's own URL.
    if (!empty($_GET['year']) && $tag_year === (int) SESSION_YEAR) {
        header('Location: https://www.richmondsunlight.com/bills/tags/' . urlencode(urldecode($_GET['tag'])) . '/', true, 301);
        exit();
    }
} elseif (!empty($_GET['year'])) {
    $year = mysqli_real_escape_string($GLOBALS['db'], $_GET['year']);
} elseif (!empty($_GET['committee']) && !empty($_GET['chamber'])) {
    $committee = mysqli_real_escape_string($GLOBALS['db'], $_GET['committee']);
    $chamber = mysqli_real_escape_string($GLOBALS['db'], $_GET['chamber']);
} else {
    $year = SESSION_YEAR;
    $session_suffix = SESSION_SUFFIX;
}
if (!empty($_GET['status'])) {
    if (($_GET['status'] == 'passed') || ($_GET['status'] == 'failed')) {
        $status = mysqli_real_escape_string($GLOBALS['db'], $_GET['status']);
    } else {
        # There's no such list (/bills/2025/anything/), so rather than the year's whole list, which
        # would make every such URL a page, there's nothing.
        http_response_code(404);
        include '404.php';
        exit();
    }
}
if (!empty($_GET['session_suffix'])) {
    $session_suffix = $_GET['session_suffix'] + 0;
}
if (!empty($_GET['tagless'])) {
    $tagless = true;
}

# Initialize variables. Committee and tag listings aren't for a single year.
$year ??= null;
$html_head = '';
$page_body = '';

# PAGE METADATA
if (!empty($tag)) {
    $page_title = $tag_year . ' Bills Tagged with “' . ucwords($tag) . '”';
} else {
    $page_title = $year . ' Bills';
    if (!empty($status)) {
        $page_title .= ' That ' . ucfirst($status);
    }
}
# "2025 Virginia General Assembly Bills That Passed." (A committee's list is titled below.)
$browser_title = preg_replace('/ Bills\b/', ' Virginia General Assembly Bills', $page_title, 1);
$site_section = 'bills';

# PAGE CONTENT

# If we're searching by tag.
if (!empty($tag)) {
    # Select all bills from the database.
    $sql = 'SELECT bills.number, bills.chamber, bills.status AS status_raw,
			bills.catch_line, people.name AS patron, sessions.year,
			bills.date_introduced, bills.status
			FROM bills
			LEFT JOIN people
				ON people.id = bills.chief_patron_id
			LEFT JOIN sessions
				ON bills.session_id = sessions.id
			LEFT JOIN tags
				ON bills.id = tags.bill_id
			WHERE sessions.id = bills.session_id';
    if ($tag == 'untagged') {
        $sql .= ' AND tags.tag IS NULL';
    } else {
        $sql .= ' AND tags.tag = "' . $tag . '"';
    }
    $sql .= '
			AND sessions.year = ' . $tag_year . '
			ORDER BY bills.chamber DESC,
			SUBSTRING(bills.number FROM 1 FOR 2) ASC,
			CAST(LPAD(SUBSTRING(bills.number FROM 3), 4, "0") AS unsigned) ASC';
}

# If we're searching by committee.
elseif (!empty($committee)) {
    # Select all bills from the database.
    $sql = 'SELECT bills.number, bills.chamber, bills.catch_line, people.name AS patron,
			bills.status AS status_raw, sessions.year, committees.name, committees.chamber,
			bills.date_introduced, bills.status
			FROM bills
			LEFT JOIN people
				ON people.id = bills.chief_patron_id
			LEFT JOIN sessions
				ON bills.session_id = sessions.id
			LEFT JOIN committees
				ON bills.last_committee_id = committees.id
			WHERE sessions.id = bills.session_id
			AND committees.shortname = "' . $committee . '"
			AND committees.chamber = "' . $chamber . '"
			AND committees.date_ended IS NULL
			AND sessions.year = ' . SESSION_YEAR . '
			AND bills.status != "failed" AND bills.status != "passed ' . $chamber . '" AND
			bills.status != "passed committee" AND bills.status != "failed committee"
			AND bills.outcome IS NULL
			ORDER BY bills.chamber DESC,
			SUBSTRING(bills.number FROM 1 FOR 2) ASC,
			CAST(LPAD(SUBSTRING(bills.number FROM 3), 4, "0") AS unsigned) ASC';
}

# If we're searching by year.
else {
    # If we're also searching by status.
    if (!empty($status)) {
        if ($status == 'passed') {
            $where_sql = 'AND outcome="passed"';
        } elseif ($status == 'failed') {
            $where_sql = 'AND outcome="failed"';
        }
    }

    # If we're also searching by the presence of tags
    if (!empty($tagless)) {
        $where_sql = '
			AND
				(SELECT COUNT(*)
				FROM tags
				WHERE tags.bill_id=bills.id)
			= 0';
    }

    # If we're also searching by session ID suffix.
    if (!empty($session_suffix)) {
        $where_sql = 'AND sessions.suffix="' . $session_suffix . '"';
    }

    # Select all bills from the database.
    $sql = 'SELECT bills.number, bills.chamber, bills.catch_line, bills.status AS status_raw,
			people.name AS patron, sessions.year, bills.date_introduced, bills.status
			FROM bills
			LEFT JOIN people
				ON people.id = bills.chief_patron_id
			LEFT JOIN sessions
				ON bills.session_id = sessions.id
			WHERE sessions.year = ' . $year . ' ' . (!empty($where_sql) ? $where_sql : '') . '
			ORDER BY bills.chamber DESC,
			SUBSTRING(bills.number FROM 1 FOR 2) ASC,
			CAST(LPAD(SUBSTRING(bills.number FROM 3), 4, "0") AS unsigned) ASC';
}

$result = mysqli_query($GLOBALS['db'], $sql);
$num_results = mysqli_num_rows($result);

// A past year's list of a tag's bills exists only if there are some.
if (!empty($tag) && $num_results === 0 && $tag_year !== (int) SESSION_YEAR) {
    http_response_code(404);
    include '404.php';
    exit();
}
if ($num_results > 0) {
    $session_year = $year;
}
if ($num_results > 0) {
    $page_body .= '<p>' . number_format($num_results) . ' bill' . ($num_results > 1 ? 's' : '') . ' found.</p>';

    # If this is a listing of bills currently in a given committee.
    if (!empty($committee) && !empty($chamber)) {
        $page_body .= '
			<table id="' . $committee . '" class="bill-listing sortable">
				<thead>
					<tr>
						<th>#</th>
						<th>Title</th>
						<th>Status</th>
					</tr>
				</thead>
				<tbody>';
    }

    # Loop through the bill results.
    while ($bill = mysqli_fetch_array($result)) {
        $bill = array_map(stripslashes_nullsafe(...), $bill);

        # Simplify the status text.
        if (mb_stristr($bill['status'], 'failed') !== false) {
            $bill['status'] = 'dead';
        }

        # We want to display the house bills, then the senate bills. But we need some way to
        # know when we've crossed that boundary, and that's what we use the $chamber flag for.
        if (!isset($chamber)) {
            $chamber = $bill['chamber'];
            $page_body .= '
			<div class="tabs">
			<ul>
				<li><a href="#house">House</a></li>
				<li><a href="#senate">Senate</a></li>
			</ul>
			<div id="' . $chamber . '">
				<table id="' . $chamber . '" class="bill-listing sortable">
					<thead>
						<tr>
							<th>#</th>
							<th>Title</th>
							<th>Status</th>
						</tr>
					</thead>
					<tbody>';
        } elseif ($chamber != $bill['chamber']) {
            $chamber = $bill['chamber'];
            $page_body .= '</tbody>
				</table>
			</div>
			<div id="' . $chamber . '">
				<table id="' . $chamber . '" class="bill-listing sortable">
					<thead>
						<tr>
							<th>#</th>
							<th>Title</th>
							<th>Status</th>
						</tr>
					</thead>
					<tbody>';
        }
        $page_body .= '<tr>
						<td><a href="/bill/' . $bill['year'] . '/' . $bill['number'] .
                            '/" class="balloon">' . mb_strtoupper($bill['number']) .
                            balloon($bill, 'bill') . '</a></td>
						<td>' . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES) . '</td>
						<td>' . $bill['status'] . '</td>
					</tr>';
    }
    $page_body .= '</tbody></table></div></div>';
} else {
    if (!empty($committee) && !empty($chamber)) {
        $page_body = '<p>There are no bills currently in this committee.</p>';
    } elseif (!empty($year)) {
        $page_body = '<p>No bills have yet been filed for the ' . $year . ' session.</p>';
    } else {
        $page_body = '<p>No bills were found.</p>';
    }
}

# PAGE SIDEBAR
$page_sidebar = '';
if (!empty($year)) {
    $page_sidebar = '
	<div class="box" id="options">
		<h3>Options</h3>
		<p>View bills for:</p>
		<ul>
			<li><a href="/bills/2006/">2006</a></li>
			<li><a href="/bills/2007/">2007</a></li>
			<li><a href="/bills/2008/">2008</a>
			<ul>
				<li><a href="/bills/2008/1/">General Session</a></li>
				<li><a href="/bills/2008/3/">Transportation Session</a></li>
			</ul></li>
			<li><a href="/bills/2009/">2009</a>
			<ul>
				<li><a href="/bills/2009/1/">General Session</a></li>
				<li><a href="/bills/2009/2/">Special Session</a></li>
			</ul></li>
			<li><a href="/bills/2010/">2010</a></li>
			<li><a href="/bills/2011/">2011</a>
				<ul>
					<li><a href="/bills/2011/1/">General Session</a></li>
					<li><a href="/bills/2011/2/">Redistricting Session</a></li>
				</ul>
			</li>
			<li><a href="/bills/2012/">2012</a>
				<ul>
					<li><a href="/bills/2012/1/">General Session</a></li>
					<li><a href="/bills/2012/2/">Budget Session</a></li>
				</ul>
			</li>
			<li><a href="/bills/2013/">2013</a></li>
			<li><a href="/bills/2014/">2014</a>
				<ul>
					<li><a href="/bills/2014/1/">General Session</a></li>
					<li><a href="/bills/2014/2/">Budget Session</a></li>
				</ul>
			</li>
			<li><a href="/bills/2015/">2015</a></li>
			<li><a href="/bills/2016/">2016</a></li>
			<li><a href="/bills/2017/">2017</a></li>
			<li><a href="/bills/2018/">2018</a></li>
			<li><a href="/bills/2019/">2019</a></li>
			<li><a href="/bills/2020/">2020</a>
			<ul>
				<li><a href="/bills/2020/1/">General Session</a></li>
				<li><a href="/bills/2020/2/">Special Session</a></li>
			</ul>
		</li>
			<li><a href="/bills/2021/">2021</a></li>
			<li><a href="/bills/2022/">2022</a></li>
			<li><a href="/bills/2023/">2023</a></li>
			<li><a href="/bills/2024/">2024</a></li>
			<li><a href="/bills/2025/">2025</a></li>
			<li><a href="/bills/2026/">2026</a></li>
			<li><a href="/bills/2027/">2027</a></li>
		</ul>

		<p style="margin-top: 1em;">View bills that:</p>
		<ul>
			<li><a href="/bills/' . $year . '/passed/">passed</a></li>
			<li><a href="/bills/' . $year . '/failed/">failed</a></li>
			<li><a href="/bills/' . $year . '/">all</a></li>
		</ul>
	</div>';

    // Each subject's bills (see class.Subjects.php), linked from this session's list.
    if ((int) $year === (int) SESSION_YEAR && empty($status)) {
        $subjects = Subjects::SUBJECTS;
        uasort($subjects, fn ($a, $b) => strcmp($a['name'], $b['name']));
        $page_sidebar .= '
	<div class="box" id="subjects">
		<h3>Bills by Subject</h3>
		<ul class="subject-links">';
        foreach ($subjects as $subject_slug => $subject) {
            $page_sidebar .= '
			<li><a href="/bills/subject/' . $subject_slug . '/">' . htmlspecialchars($subject['name']) . '</a></li>';
        }
        $page_sidebar .= '
		</ul>
		<p><a href="/bills/subject/">All subjects</a></p>
	</div>';
    }

    $page_sidebar .= '
	<div class="box">
		<h3>Explanation</h3>
		<p>These are all of the bills proposed for ' . $year;

    if (isset($status)) {
        if ($status == 'passed') {
            $page_sidebar .= ' that passed into law.';
        } elseif ($status == 'failed') {
            $page_sidebar .= ' that failed to become law. They may have simply
			never made it out of committee, they could have been vetoed by the
			governor, or they could have run into trouble anywhere in the long
			path between those two points.';
        }
    } else {
        if ($year < SESSION_YEAR) {
            $page_sidebar .= '. Some of these bills passed,
		becoming a part of Virginia’s laws, but most of them failed.</p>';
        } else {
            $page_sidebar .= '. Some of these bills will pass, becoming a part of
		Virginia law, but the overwhelming majority will not make it. It’s
		kind of like sea turtle hatchlings: out of dozens and dozens of eggs,
		only a few make it safely past the seagulls to the water, and of those
		just one is likely to grow to adulthood.</p>

		<p>That being the world’s only known sea turtle / lawmaking analogy.</p>';
        }
    }
    $page_sidebar .= '
	</div>';

    # Tag Cloud
    $sql = 'SELECT COUNT(*) AS count, tags.tag
			FROM tags
			LEFT JOIN bills
				ON tags.bill_id = bills.id
			LEFT JOIN sessions
				ON sessions.id=bills.session_id
			WHERE sessions.year=' . $year;
    if (!empty($session_suffix)) {
        $sql .= ' AND sessions.suffix="' . $session_suffix . '"';
    }
    $sql .= '
		GROUP BY tags.tag';
    if ($year >= 2007) {
        $sql .= ' HAVING count > 5';
    }
    $sql .= ' ORDER BY tags.tag ASC';
    $result = mysqli_query($GLOBALS['db'], $sql);
    if (mysqli_num_rows($result) > 0) {
        $page_sidebar .= '
	<a href="/help/tag-clouds/" class="help-icon-link" data-help-url="/help/tag-clouds/"><img src="/images/help-gray.gif" class="help-icon" alt="?" /></a>

	<div class="box">
		<h3>Tag Cloud</h3>
		<div class="tags">';
        $top_tag = 1;
        $top_tag_size = 3;
        while ($tag = mysqli_fetch_array($result)) {
            $tags[] = array_map(stripslashes_nullsafe(...), $tag);
            if (($tag['count'] > $top_tag) && ($tag['tag'] != 'commendation')) {
                $top_tag = $tag['count'];
            }
        }

        for ($i = 0; $i < count($tags); $i++) {
            $font_size = $tags[$i]['count'] / $top_tag * $top_tag_size;
            if ($font_size < '.75') {
                $font_size = '.75';
            } elseif ($font_size > $top_tag_size) {
                $font_size = $top_tag_size;
            }
            $page_sidebar .= '<span style="font-size: ' . $font_size . 'em;">
				<a href="/bills/tags/' . urlencode($tags[$i]['tag']) . '/">' . $tags[$i]['tag'] . '</a>
			</span>';
        }
        $page_sidebar .= '
		</div>
	</div>';
    }
}

if (!empty($tag)) {
    # Tag Cloud
    # Show every tag cloud of all tags related to this tag.
    $sql = 'SELECT COUNT(*) AS count, tags2.tag
			FROM tags
			LEFT JOIN tags AS tags2
				ON tags.bill_id=tags2.bill_id
			LEFT JOIN bills
				ON tags2.bill_id = bills.id
			LEFT JOIN sessions
				ON bills.session_id = sessions.id
			WHERE tags.tag="' . $tag . '" AND tags2.tag != "' . $tag . '"
			AND sessions.year = ' . $tag_year . '
			GROUP BY tags2.tag
			ORDER BY tag ASC';
    $result = mysqli_query($GLOBALS['db'], $sql);
    if (mysqli_num_rows($result) > 0) {
        $page_sidebar .= '
	<a href="/help/tag-clouds/" class="help-icon-link" data-help-url="/help/tag-clouds/"><img src="/images/help-gray.gif" class="help-icon" alt="?" /></a>

	<div class="box">
		<h3>Related Tag Cloud</h3>
		<div class="tags">';
        while ($tag_data = mysqli_fetch_array($result)) {
            $tags[] = array_map(stripslashes_nullsafe(...), $tag_data);
        }
        for ($i = 0; $i < count($tags); $i++) {
            $font_size = round(sqrt($tags[$i]['count']), 2);
            if ($font_size < '.75') {
                $font_size = '.75';
            }
            $page_sidebar .= '<span style="font-size: ' . $font_size . 'em;">
				<a href="/bills/' . ($tag_year === (int) SESSION_YEAR ? '' : $tag_year . '/') . 'tags/'
                . urlencode($tags[$i]['tag']) . '/">' . $tags[$i]['tag'] . '</a>
			</span>';
        }
        $page_sidebar .= '
		</div>
	</div>';
    }

    // The other years with bills tagged with this, and how many.
    $sql = 'SELECT sessions.year, COUNT(DISTINCT bills.number) AS count
			FROM tags
			INNER JOIN bills
				ON tags.bill_id = bills.id
			INNER JOIN sessions
				ON bills.session_id = sessions.id
			WHERE tags.tag = "' . $tag . '"
			GROUP BY sessions.year
			ORDER BY sessions.year DESC';
    $result = mysqli_query($GLOBALS['db'], $sql);
    if ($result && mysqli_num_rows($result) > 0) {
        $page_sidebar .= '
	<div class="box">
		<h3>Other Years</h3>
		<ul class="tag-years">';
        while ($tag_year_row = mysqli_fetch_assoc($result)) {
            $row_year = (int) $tag_year_row['year'];
            $page_sidebar .= '
			<li>' . ($row_year === $tag_year
                ? '<strong>' . $row_year . '</strong>'
                : '<a href="/bills/' . ($row_year === (int) SESSION_YEAR ? '' : $row_year . '/') . 'tags/'
                    . urlencode($tag) . '/">' . $row_year . '</a>')
                . ' (' . number_format((int) $tag_year_row['count']) . ')</li>';
        }
        $page_sidebar .= '
		</ul>
	</div>';
    }

    // The subjects that this tag is part of (see class.Subjects.php).
    $tag_subjects = Subjects::for_tags([$tag]);
    if ($tag_subjects !== []) {
        $page_sidebar .= '
	<div class="box">
		<h3>Subject</h3>
		<p>Bills tagged with this are part of ' . implode(' and ', array_map(
            fn ($slug) => '<a href="/bills/subject/' . $slug . '/">'
                . htmlspecialchars(Subjects::SUBJECTS[$slug]['name']) . '</a>',
            $tag_subjects
        )) . '.</p>
	</div>';
    }

    $page_sidebar .= '
	<div class="box">
		<h3>Subscribe</h3>
		<p><a href="/rss/tag/' . urlencode($tag) . '/"><img src="/images/rss-icon.png"
		width="14" height="14" alt="RSS Feed" /></a>
		Keep track of all bills tagged with &ldquo;' . $tag . '&rdquo; &mdash;
		<a href="/rss/tag/' . urlencode($tag) . '/">subscribe via RSS</a>.</p>
	</div>';

    # Insert the RSS header.
    $html_head .= '
<link rel="alternate" type="application/rss+xml" title="RSS 0.92" href="/rss/tag/' . urlencode($tag) . '/" />';
}

if (!empty($committee) && !empty($chamber)) {
    # Get the committee's name and chamber.
    $sql = 'SELECT name, chamber
			FROM committees
			WHERE shortname="' . $committee . '"
			AND chamber="' . $chamber . '"
			AND date_ended IS NULL';
    $result = mysqli_query($GLOBALS['db'], $sql);
    if (mysqli_num_rows($result) > 0) {
        $committee = mysqli_fetch_array($result);
        $page_title = ucfirst($committee['chamber']) . ' ' . $committee['name'] . ' Bills';
        $browser_title = 'Bills in the Virginia ' . ucfirst($committee['chamber']) . ' ' . $committee['name'] . ' Committee';
    }
}

if (is_array($committee ?? null)) {
    $description = 'Bills referred to the Virginia ' . ($committee['chamber'] == 'house' ? 'House' : 'Senate') . ' '
        . $committee['name'] . ' Committee, with each one’s status.';
} elseif (!empty($tag)) {
    $description = 'Bills of the ' . SESSION_YEAR . ' Virginia General Assembly session tagged “' . ucwords($tag)
        . '”, with each one’s status.';
} elseif (!empty($status)) {
    $description = 'Bills of the ' . $year . ' Virginia General Assembly session that ' . $status
        . ', in the House and the Senate.';
} else {
    $description = 'Every bill of the ' . $year . ' Virginia General Assembly session, in the House and the Senate, '
        . 'with each one’s status.';
}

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
    'session_year',
    'description',
] as $prop) {
    if (isset(${$prop})) {
        $page->{$prop} = ${$prop};
    }
}
$page->process();
