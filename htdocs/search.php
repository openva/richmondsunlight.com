<?php

###
# Search
#
# PURPOSE
# Searches bills, legislators, committees, and video (see docs/search.md). Each has its own index,
# and they're searched together, in one batch. Matching legislators and committees are listed first,
# a few of each, above the bills, and videos below them; each list links to all of its results
# (?type=legislators, committees, or video).
#
###

# INCLUDES
# Include any files or libraries that are necessary for this specific
# page to function.
include_once 'settings.inc.php';
include_once 'includes/vendor/sphinxapi.php'; # Manticore's client, which keeps Sphinx's name
include_once 'vendor/autoload.php';

# DECLARATIVE FUNCTIONS
# Run those functions that are necessary prior to loading this specific
# page.
$database = new Database();
$database->connect_mysqli();

# INITIALIZE SESSION
resume_session();

# PAGE METADATA
$page_title = 'Search';
$site_section = 'search';

# The kinds of things searched besides bills: their indexes, how their results are ranked, how many
# are listed with the bills, and whether above them or below.
$sections = [
    'legislators' => [
        'title'   => 'Legislators',
        'index'   => 'people',
        'weights' => ['name' => 10, 'name_formatted' => 5, 'shortname' => 5],
        # Current legislators first.
        'sort'    => 'current DESC, @weight DESC',
        'preview' => 3,
    ],
    'committees' => [
        'title'   => 'Committees',
        'index'   => 'committees',
        'weights' => ['name' => 10, 'parent' => 3],
        # Committees before subcommittees, since a search for a committee's name finds its
        # subcommittees too.
        'sort'    => 'subcommittee ASC, @weight DESC',
        'preview' => 3,
    ],
    # Videos and their transcripts' passages (see VideoSearch), one result for each video: its best
    # match, which may be the video itself (its title, committee, or chyrons) or a moment in it.
    'video' => [
        'title'   => 'Video',
        'index'   => 'videos videos_delta',
        'weights' => [
            'title' => 5, 'committee' => 5, 'bills' => 3, 'legislators' => 3, 'description' => 2,
            'text' => 3,
        ],
        'sort'    => '@weight DESC, date DESC',
        'group'   => 'file_id',
        'preview' => 3,
        'below'   => true,
    ],
];

/**
 * Set up the search client for a search of bills, as /search/ has always searched them.
 */
function search_bills_settings(SphinxClient $manticore, int $offset, int $limit, $year): void
{
    $manticore->ResetFilters();
    $manticore->ResetGroupBy();
    $manticore->SetLimits($offset, $limit);
    $manticore->SetSortMode(SPH_SORT_RELEVANCE);
    $manticore->SetFieldWeights(
        [
            'catch_line' => 50,
            'tags' => 50,
            'summary' => 30,
            'full_text' => 20,
            # The summaries of its fiscal impact statements (see deploy/manticore.conf).
            'fiscal_summaries' => 10,
        ]
    );

    # If a year has been specified in which to search, filter against that.
    if (!empty($year)) {
        $manticore->SetFilter('year', [$year]);
    }
}

/**
 * Set up the search client for a search of one of $sections, narrowed by any video filters
 * (VideoSearch::filters()).
 */
function search_section_settings(SphinxClient $manticore, array $section, int $offset, int $limit, array $filters = []): void
{
    $manticore->ResetFilters();
    $manticore->ResetGroupBy();
    $manticore->SetLimits($offset, $limit);
    $manticore->SetSortMode(SPH_SORT_EXTENDED, $section['sort']);
    $manticore->SetFieldWeights($section['weights']);
    if (isset($section['group'])) {
        $manticore->SetGroupBy($section['group'], SPH_GROUPBY_ATTR, $section['sort']);
    }
    VideoSearch::apply($manticore, $filters);
}

/**
 * The legislators with these IDs (people.id), in this order, each with a link to their page and a
 * description of them, from the term they're serving now or, if none, their latest one: their
 * name, chamber, and district, and, for a former legislator, when they served until.
 */
function search_legislators(array $ids): array
{
    if (count($ids) == 0) {
        return [];
    }
    $sql = 'SELECT people.id, people.shortname, terms.name_formatted, terms.chamber,
                districts.number AS district,
                (terms.date_started <= CURDATE()
                    AND (terms.date_ended IS NULL OR terms.date_ended >= CURDATE())) AS current,
                YEAR(terms.date_ended) AS year_ended
            FROM people'
        . Legislator::termJoin('people.id', 'CURDATE()') . '
            LEFT JOIN districts
                ON districts.id = terms.district_id
            WHERE people.id IN (' . implode(',', array_map(intval(...), $ids)) . ')';
    $result = mysqli_query($GLOBALS['db'], $sql);
    $found = [];
    while ($result && $row = mysqli_fetch_assoc($result)) {
        $found[$row['id']] = [
            'url'       => '/legislator/' . $row['shortname'] . '/',
            'shortname' => $row['shortname'],
            'name'      => $row['name_formatted'],
            'chamber'   => $row['chamber'],
            'district'  => $row['district'] !== null
                ? ($row['chamber'] === 'senate' ? 'Senate' : 'House') . ' District ' . $row['district']
                : '',
            'note'      => $row['current'] ? '' : 'Served until ' . $row['year_ended'],
        ];
    }
    return search_in_order($ids, $found);
}

/**
 * Legislators, as search_legislators() returns them, each as a card with their photo, as the
 * Places page lists a locality's legislators.
 */
function search_legislator_cards(array $items): string
{
    $html = '<ul class="legislator-cards">';
    foreach ($items as $item) {
        $details = [];
        if ($item['district'] !== '') {
            $details[] = htmlspecialchars($item['district']);
        }
        if ($item['note'] !== '') {
            $details[] = '<span class="note">' . htmlspecialchars($item['note']) . '</span>';
        }
        $html .= '
				<li class="' . htmlspecialchars($item['chamber']) . '">
					<a href="' . htmlspecialchars($item['url']) . '"><img src="/images/legislators/thumbnails/'
                    . htmlspecialchars($item['shortname']) . '.jpg" alt="" width="60" loading="lazy"><span class="legislator-card-name">'
                    . htmlspecialchars($item['name']) . '</span></a>
					<span class="legislator-card-detail">' . implode(' · ', $details) . '</span>
				</li>';
    }
    return $html . '
			</ul>';
}

/**
 * The committees with these IDs, in this order, each with a link to its page (or, for a
 * subcommittee, which has none, its committee's page) and its name.
 */
function search_committees(array $ids): array
{
    if (count($ids) == 0) {
        return [];
    }
    $sql = 'SELECT committees.id, committees.name, committees.chamber, committees.shortname,
                parents.name AS parent_name, parents.shortname AS parent_shortname
            FROM committees
            LEFT JOIN committees AS parents
                ON parents.id = committees.parent_id
            WHERE committees.id IN (' . implode(',', array_map(intval(...), $ids)) . ')';
    $result = mysqli_query($GLOBALS['db'], $sql);
    $found = [];
    while ($result && $row = mysqli_fetch_assoc($result)) {
        $chamber = ucfirst($row['chamber']);
        if ($row['parent_name'] === null) {
            $found[$row['id']] = [
                'url'  => '/committee/' . $row['chamber'] . '/' . $row['shortname'] . '/',
                'name' => $chamber . ' ' . $row['name'] . ' Committee',
                'note' => '',
            ];
        } else {
            $found[$row['id']] = [
                'url'  => '/committee/' . $row['chamber'] . '/' . $row['parent_shortname'] . '/',
                'name' => $row['name'] . ' Subcommittee',
                'note' => 'Of the ' . $chamber . ' ' . $row['parent_name'] . ' Committee',
            ];
        }
    }
    return search_in_order($ids, $found);
}

/**
 * Those of $found (keyed by ID) whose IDs are in $ids, in that order.
 */
function search_in_order(array $ids, array $found): array
{
    $ordered = [];
    foreach ($ids as $id) {
        if (isset($found[$id])) {
            $ordered[] = $found[$id];
        }
    }
    return $ordered;
}

/**
 * A list of legislators or committees, as search_legislators() and search_committees() return.
 */
function search_list(array $items): string
{
    $html = '<ul>';
    foreach ($items as $item) {
        $html .= '<li><a href="' . htmlspecialchars($item['url']) . '">' . htmlspecialchars($item['name'])
            . '</a>' . ($item['note'] !== '' ? ' <span class="note">' . htmlspecialchars($item['note']) . '</span>' : '')
            . '</li>';
    }
    return $html . '</ul>';
}

/**
 * Links to each page of results.
 */
function search_paging(int $total, int $per_page, int $current, string $base_url): string
{
    if ($total <= $per_page) {
        return '';
    }
    $html = '<ul class="paging">';
    for ($i = 1; ($i * $per_page) <= (ceil($total / 10) * 10); $i++) {
        $html .= '<li><a href="' . $base_url . '&amp;p=' . $i . '"' . ($i == $current ? ' class="current"' : '')
            . '>' . $i . '</a></li>';
    }
    return $html . '</ul>';
}

# LOCALIZE VARIABLES
if (isset($_REQUEST['q'])) {
    $q = $_REQUEST['q'];
}
if (isset($_REQUEST['year'])) {
    $year = $_REQUEST['year'];
}
if (isset($_REQUEST['p'])) {
    $p = $_REQUEST['p'];
}

# Only one kind of result (legislators, committees, or video), or, if none is given, bills, with a
# few of each of the others.
$type = '';
if (isset($_REQUEST['type']) && isset($sections[$_REQUEST['type']])) {
    $type = $_REQUEST['type'];
}

# Video's filters, which apply only to all of the video results.
$video_filters = $type === 'video' ? VideoSearch::filters($_REQUEST) : [];

# Clean up the variables.
$per_page = 10;
if (empty($p) || !is_numeric($p)) {
    $p = 1;
}
$p = (int) $p;

# If a year isn't set, assume the current session.  Be sure to keep this as !isset,
# rather than empty, because an empty variable signifies all years, whereas *no*
# variable means a year has not been selected, and thus the current year is defaulted
# to.
if (!isset($year) || !is_numeric($p)) {
    $year = SESSION_YEAR;
}


# SIDEBAR
$page_sidebar = '

	<div class="box">
		<h3>Options</h3>
		<form method="get" action="/search/">
			<fieldset name="year">
				<legend name="year">Year</legend>';
for ($i = 2006; $i <= SESSION_YEAR; $i++) {
    $page_sidebar .= '<input type="radio" name="year" id="year-' . $i . ' " value="' . $i . ' "' . ($year == $i ? ' checked="checked"' : '') . ' /><label for="year-' . $i . ' ">' . $i . ' </label><br />';
}

$page_sidebar .= '
				<input type="radio" name="year" id="all" value=""' . ($year == '' ? ' checked="checked"' : '') . ' /><label for="all">All</label>
			</fieldset>
			<input type="submit" name="submit" value="Go" />
		</form>
	</div>
';

# PAGE CONTENT

if (!empty($q)) {
    # Clean up the query.
    $q = trim($q);

    # If it's a bill, just redirect to the bill page.
    if (preg_match('/([hs]{1})([bjr]{1})([[:space:]]?)([0-9]+)/Di', $q)) {
        $q = str_replace(' ', '', $q);
        header('Location: ' . SITE_BASE_URL . '/bill/' . SESSION_YEAR . '/' . mb_strtolower($q) . '/');
        exit;
    }

    # Display the search form again.
    $page_body = @search_form(stripslashes($q));

    # Connect to Manticore, and build up the batch of searches: bills (unless only one other kind is
    # wanted), and the legislators, committees, and videos to list with them (only on the first page
    # of bills), or all of the one kind wanted, a page at a time.
    $manticore = new SphinxClient();
    $manticore->SetServer('localhost', 9312);

    # Each search: a function that sets it up, and the indexes it searches.
    $searches = [];
    if ($type === '') {
        # Search the nightly index of bills and the recent changes (see deploy/manticore.conf).
        $searches['bills'] = [function () use ($manticore, $p, $per_page, $year) {
            search_bills_settings($manticore, (($p - 1) * $per_page), $per_page, $year);
        }, 'bills bills_delta'];
    }
    foreach ($sections as $name => $section) {
        if ($type === $name) {
            $searches[$name] = [function () use ($manticore, $section, $p, $per_page, $video_filters) {
                search_section_settings($manticore, $section, (($p - 1) * $per_page), $per_page, $video_filters);
            }, $section['index']];
        } elseif ($type === '' && $p == 1) {
            $searches[$name] = [function () use ($manticore, $section) {
                search_section_settings($manticore, $section, 0, $section['preview']);
            }, $section['index']];
        }
    }

    # Run them together. Each result is keyed by the search's name.
    $results = [];
    foreach ($searches as $name => [$settings, $indexes]) {
        $settings();
        $manticore->AddQuery($q, $indexes);
    }
    $batch = $manticore->RunQueries();
    $failed = ['status' => SEARCHD_ERROR, 'error' => $manticore->GetLastError()];
    foreach (array_keys($searches) as $i => $name) {
        $results[$name] = is_array($batch) ? $batch[$i] : $failed;
    }

    # If any index is missing (a delta, people, committees, or videos, before they're first built and
    # served), searchd fails every search in the batch. So run them one at a time, and search without
    # a delta if need be.
    $missing = false;
    foreach ($results as $found) {
        if (str_contains($found['error'], 'unknown local table')) {
            $missing = true;
        }
    }
    if ($missing) {
        foreach ($searches as $name => [$settings, $indexes]) {
            $settings();
            $found = $manticore->Query($q, $indexes);
            if ($found === false && str_contains($manticore->GetLastError(), '_delta')) {
                $settings();
                $found = $manticore->Query($q, trim(preg_replace('/\s*\w+_delta\b/', '', $indexes)));
            }
            $results[$name] = is_array($found)
                ? $found
                : ['status' => SEARCHD_ERROR, 'error' => $manticore->GetLastError()];
        }
    }

    # The results of the search that this page is about (bills, or the one kind wanted), which, if
    # it fails, fails the page. If any other search fails, its results are simply left out.
    $result = $results[$type === '' ? 'bills' : $type];
    $error = $result['error'];
    if ($result['status'] == SEARCHD_ERROR) {
        $result = false;
    }

    # If the search failed, show the search engine's error message.
    if ($error) {
        $page_body .= '<p class="error">Search error: ' . htmlspecialchars($error) . '</p>';
        $result = false;
    }

    # Define the options that we'll use for our excerption query.
    $options = [
        'before_match'      => '<strong>',
        'after_match'       => '</strong>',
        'chunk_separator'   => ' .&thinsp;.&thinsp;. ',
        'limit'             => 250,
        'around'            => 25,
        'single_passage'    => true,
    ];

    # Ask Manticore to provide us with excerpts for each of these results, which it gives in the
    # same order, and put each with its bill. It's given the query's words, any of which may match
    # ("local | government"), rather than the query itself: Manticore reads the query as a search,
    # and so would highlight nothing in a summary that lacks any of the words. (The words are
    # lowercased because Manticore reads some capitalized words, such as NEAR, as operators.)
    $excerpt_query = implode(' | ', preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($q), -1, PREG_SPLIT_NO_EMPTY));
    if ($excerpt_query === '') {
        $excerpt_query = $q;
    }

    # If there's an error, return a warning and bail.
    if ($result === false) {
        $page_body .= '<p>An error occurred, so no results could be found.</p>';
    }

    # All of the videos.
    elseif ($type === 'video') {
        $page_body .= '
		<section class="search-section" id="search-video">
			<h2>Video</h2>
			' . VideoSearch::form_html($q, $video_filters) . '
			<p class="found">' . number_format($result['total_found']) . ' found.</p>
			' . VideoSearch::list_html(VideoSearch::results($result['matches'] ?? [], $manticore, $q, $excerpt_query, $options)) . '
			<p class="disclaimer">' . VideoSearch::DISCLAIMER . '</p>
			' . search_paging($result['total_found'], $per_page, $p, '/search/?q=' . urlencode($q)
                . '&amp;type=video' . VideoSearch::query_string($video_filters)) . '
			<p><a href="/search/?q=' . urlencode($q) . '">All results</a></p>
		</section>';
    }

    # All of one kind of result (legislators or committees).
    elseif ($type !== '') {
        $ids = array_keys($result['matches'] ?? []);
        $list = $type === 'legislators'
            ? search_legislator_cards(search_legislators($ids))
            : search_list(search_committees($ids));
        $page_body .= '
		<section class="search-section" id="search-' . $type . '">
			<h2>' . $sections[$type]['title'] . '</h2>
			<p class="found">' . number_format($result['total_found']) . ' found.</p>
			' . $list . '
			' . search_paging($result['total_found'], $per_page, $p, '/search/?q=' . urlencode($q)
                . '&amp;type=' . urlencode($type)) . '
			<p><a href="/search/?q=' . urlencode($q) . '">All results</a></p>
		</section>';
    }

    # If everything is A-OK, then list the results.
    else {
        # The legislators, committees, and videos that match, each as a section of the page.
        $above = $below = '';
        foreach ($sections as $name => $section) {
            if (!isset($results[$name]) || $results[$name]['status'] == SEARCHD_ERROR) {
                continue;
            }
            $found = $results[$name];
            if ($name === 'video') {
                $items = VideoSearch::results($found['matches'] ?? [], $manticore, $q, $excerpt_query, $options);
                $list = VideoSearch::list_html($items);
            } else {
                $ids = array_keys($found['matches'] ?? []);
                if ($name === 'legislators') {
                    $items = search_legislators($ids);
                    $list = search_legislator_cards($items);
                } else {
                    $items = search_committees($ids);
                    $list = search_list($items);
                }
            }
            if (count($items) == 0) {
                continue;
            }
            $html = '
		<section class="search-section" id="search-' . $name . '">
			<h2>' . $section['title'] . '</h2>
			' . $list;
            if ($found['total_found'] > count($items)) {
                $html .= '
			<p class="more"><a href="/search/?q=' . urlencode($q) . '&amp;type=' . $name . '">All '
                    . number_format($found['total_found']) . ' ' . ($name === 'video' ? 'videos' : mb_strtolower($section['title'])) . '</a></p>';
            }
            if ($name === 'video') {
                $html .= '
			<p class="disclaimer">' . VideoSearch::DISCLAIMER . '</p>';
            }
            $html .= '
		</section>';
            if (!empty($section['below'])) {
                $below .= $html;
            } else {
                $above .= $html;
            }
        }
        $page_body .= $above;
        if ($above !== '' || $below !== '') {
            $page_body .= '<h2>Bills</h2>';
        }

        $page_body .= '<p>' . number_format($result['total_found']) . ' results found.</p>
		<div class="results">';

        # Iterate through the results and build up a list of IDs. (With none, Manticore gives
        # no matches.)
        $ids = array_keys($result['matches'] ?? []);

        # Feed the resulting list of IDs to the function that will retrieve them.
        $bills = new Bill2();
        $bill_list = new stdClass();
        $i = 0;
        $documents = [];

        # (Only a bill with a summary gets an excerpt: an empty document once crashed searchd, and with
        # it, until it restarted, everybody's searches.)
        foreach ($ids as $bills->id) {
            $tmp = $bills->info();
            $bill_list->$i = $tmp;
            $summary = trim(strip_tags((string) ($tmp['summary'] ?? '')));
            if ($summary !== '') {
                $documents[$i] = $summary;
            }
            $i++;
        }

        # Excerpts of the bills' summaries.
        $excerpts = [];
        if (count($documents) > 0) {
            $built = $manticore->BuildExcerpts(array_values($documents), 'bills', $excerpt_query, $options);
            if (is_array($built)) {
                $excerpts = array_combine(array_keys($documents), $built);
            }
        }

        $i = 0;
        foreach ($bill_list as $search_result) {
            $page_body .= '<h2><a href="' . $search_result['url'] . '">' . htmlspecialchars((string) $search_result['catch_line'], ENT_QUOTES)
                . ' (' . mb_strtoupper($search_result['number']) . ')</a></h2>
				<p class="excerpt">' . ($excerpts[$i] ?? '') . '</p>
				<p class="url"><a href="'
                    . $search_result['url'] . '">' . htmlspecialchars($search_result['url']) . '</a></p>';
            $i++;
        }

        # List the page numbers.
        $url = '/search/?q=' . urlencode($q);
        if (isset($year)) {
            $url .= '&amp;year=' . urlencode($year);
        }
        $page_body .= search_paging($result['total_found'], $per_page, $p, $url);

        # Close the results DIV.
        $page_body .= '</div>';

        # Then any videos.
        $page_body .= $below;
    }
}

# If the page is being loaded straight.
else {
    # Display a blank form.
    $page_body = search_form();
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
] as $prop) {
    if (isset(${$prop})) {
        $page->{$prop} = ${$prop};
    }
}
$page->process();
