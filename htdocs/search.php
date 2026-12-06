<?php

###
# Search
#
# PURPOSE
# Searches all bills.
#
###

# INCLUDES
# Include any files or libraries that are necessary for this specific
# page to function.
include_once 'settings.inc.php';
include_once 'includes/vendor/sphinxapi.php';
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

# Clean up the variables.
$per_page = 10;
if (empty($p) || !is_numeric($p)) {
    $p = 1;
}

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

    # Connect to Sphinx and issue a query.
    $sphinx = new SphinxClient();
    $sphinx->SetServer('localhost', 9312);
    $sphinx->SetLimits((($p - 1) * $per_page), $per_page);
    $sphinx->SetFieldWeights(
        array(
            'catch_line' => 50,
            'tags' => 50,
            'summary' => 30,
            'full_text' => 20,
        )
    );

    # If a year has been specified in which to search, filter against that.
    if (!empty($year)) {
        $sphinx->SetFilter('year', array($year));
    }

    # Issue the query, against the nightly index and the recent changes (see deploy/manticore.conf).
    # If there's no index of recent changes yet, search the nightly one alone.
    $result = $sphinx->Query($q, 'bills bills_delta');
    if ($result === false && strpos($sphinx->GetLastError(), 'bills_delta') !== false) {
        $result = $sphinx->Query($q, 'bills');
    }

    # If there was an error getting Sphinx results, show Sphinx's error message.
    if ($sphinx->GetLastError()) {
        $page_body .= '<p class="error">Sphinx error: ' . htmlspecialchars($sphinx->GetLastError()) . '</p>';
        $result = false;
    }

    # If there's an error, return a warning and bail.
    if ($result === false) {
        $page_body .= '<p>An error occurred, so no results could be found.</p>';
    }
    # If everything is A-OK, then list the results.
    else {
        $page_body .= '<p>' . number_format($result['total_found']) . ' results found.</p>
		<div class="results">';

        # Iterate through the results and build up a list of IDs. (With none, Sphinx gives no
        # matches.)
        $ids = array_keys($result['matches'] ?? []);

        # Feed the resulting list of IDs to the function that will retrieve them.
        $bills = new Bill2();
        $bill_list = new stdClass();
        $i = 0;
        $documents = array();

        # (Only a bill with a summary gets an excerpt: an empty document crashes Sphinx's searchd, and
        # with it, until it restarts, everybody's searches.)
        foreach ($ids as $bills->id) {
            $tmp = $bills->info();
            $bill_list->$i = $tmp;
            $summary = trim(strip_tags((string) ($tmp['summary'] ?? '')));
            if ($summary !== '') {
                $documents[$i] = $summary;
            }
            $i++;
        }

        # Define the options that we'll use for our excerption query.
        $options = array(
            'before_match'      => '<strong>',
            'after_match'       => '</strong>',
            'chunk_separator'   => ' .&thinsp;.&thinsp;. ',
            'limit'             => 250,
            'around'            => 25,
            'single_passage'    => true,
        );

        # Ask Sphinx to provide us with excerpts for each of these results, which it gives in the same
        # order, and put each with its bill. It's given the query's words, any of which may match
        # ("local | government"), rather than the query itself: Sphinx 2.2 treats the query as a bag
        # of words anyway, but Manticore reads it as a search, and so highlights nothing in a summary
        # that lacks any of the words. (The words are lowercased because Manticore reads some
        # capitalized words, such as NEAR, as operators.)
        $excerpt_query = implode(' | ', preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($q), -1, PREG_SPLIT_NO_EMPTY));
        if ($excerpt_query === '') {
            $excerpt_query = $q;
        }
        $excerpts = array();
        if (count($documents) > 0) {
            $built = $sphinx->BuildExcerpts(array_values($documents), 'bills', $excerpt_query, $options);
            if (is_array($built)) {
                $excerpts = array_combine(array_keys($documents), $built);
            }
        }

        $i = 0;
        foreach ($bill_list as $search_result) {
            $page_body .= '<h2><a href="' . $search_result['url'] . '">' . $search_result['catch_line']
                . ' (' . mb_strtoupper($search_result['number']) . ')</a></h2>
				<p class="excerpt">' . ($excerpts[$i] ?? '') . '</p>
				<p class="url"><a href="'
                    . $search_result['url'] . '">' . htmlspecialchars($search_result['url']) . '</a></p>';
            $i++;
        }

        # List the page numbers.
        if ($result['total_found'] > $per_page) {
            $page_body .= '<ul class="paging">';

            for ($i = 1; ($i * $per_page) <= (ceil($result['total_found'] / 10) * 10); $i++) {
                # Assemble the URL for this page link.
                $url = '/search/?q=' . urlencode($q) . '&amp;p=' . $i;
                if (isset($year)) {
                    $url .= '&amp;year=' . urlencode($year);
                }
                if (isset($sort)) {
                    $url .= '&amp;sort=' . urlencode($sort);
                }
                if (isset($per_page)) {
                    $url .= '&amp;per_page=' . urlencode($per_page);
                }
                $page_body .= '<li><a href="' . $url . '"';
                if ($i == $p) {
                    $page_body .= ' class="current"';
                }
                $page_body .= '>' . $i . '</a></li>';
            }

            $page_body .= '</ul>';
        }

        # Close the results DIV.
        $page_body .= '</div>';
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
