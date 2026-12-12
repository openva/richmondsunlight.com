<?php

###
# Photosynthesis Public Portfolio Listing
#
# PURPOSE
# Lists the contents of a single public portfolio.
#
###

# INCLUDES
# Include any files or libraries that are necessary for this specific
# page to function.
include_once '../includes/functions.inc.php';
include_once '../includes/settings.inc.php';

# DECLARATIVE FUNCTIONS
# Run those functions that are necessary prior to loading this specific
# page.
$database = new Database();
$database->connect_mysqli();

# PAGE METADATA
$page_title = 'Portfolios';
$site_section = 'photosynthesis';

# LOCALIZE VARIABLES
# Portfolio hashes are five lowercase letters and numbers (see the URL rewrite rule).
$hash = $_GET['hash'] ?? '';
if (!is_string($hash) || !preg_match('/^[a-z0-9]{5}$/', $hash)) {
    http_response_code(404);
    include $_SERVER['DOCUMENT_ROOT'] . '/404.php';
    exit();
}

# ADDITIONAL HTML HEADERS
$html_head = '<link rel="stylesheet" href="/css/photosynthesis.css" type="text/css" />
<link rel="alternate" type="application/rss+xml" title="RSS 0.92" href="/portfolios/' . $hash . '/rss/" />';

# INITIALIZE SESSION
resume_session();

# If the user is logged in, get his data.
if (@logged_in()) {
    $user = @get_user();
}

# Start displaying the main page.
$page_body = '';

# Get this portfolio's basic data: its fields, its owner, and a smart portfolio's criteria.
$portfolio = Portfolio::find_public($hash);

# If this portfolio doesn't exist or isn't visible.
if ($portfolio === null) {
    http_response_code(404);
    include $_SERVER['DOCUMENT_ROOT'] . '/404.php';
    exit();
}

# If this portfolio does exist.
else {
    # Increment the view count.
    $sql = 'UPDATE dashboard_portfolios
			SET view_count = view_count + 1
			WHERE id = ?';
    mysqli_execute_query($GLOBALS['db'], $sql, [$portfolio['id']]);

    # Everything the owner typed is shown as text.
    $portfolio['user_name'] = Portfolio::text($portfolio['person']);
    $portfolio['organization'] = Portfolio::text($portfolio['organization']);
    $portfolio['url'] = Portfolio::text($portfolio['url']);

    # The page is titled with the portfolio's name.
    $page_title .= ' » ' . Portfolio::text($portfolio['name']);

    # What the portfolio is: its owner's description of it, and what a smart portfolio gathers.
    $about = '';
    if (!empty($portfolio['notes'])) {
        $about .= '<div class="portfolio-notes">' . Portfolio::notes_html($portfolio['notes']) . '</div>';
    }
    if ($portfolio['type'] == 'smart') {
        $about .= '<p class="criteria">' . Portfolio::describe($portfolio['criteria'])
            . ' are added to this portfolio automatically.</p>';
    }
    if ($about !== '') {
        $about = '<div id="portfolio-about">' . $about . '</div>';
    }

    # Establish a sidebar.
    $page_sidebar = '
		<h3>About This Portfolio</h3>
		<div class="box">
			<p>This is a collection of bills being tracked by ';

    # Make the user's name the link, unless there's an organization, in which case it should
    # be on that.
    if (empty($portfolio['url'])) {
        $page_sidebar .= $portfolio['user_name'];
    } elseif (empty($portfolio['organization'])) {
        $page_sidebar .= '<a href="' . $portfolio['url'] . '">' . $portfolio['user_name'] . '</a>';
    } else {
        $page_sidebar .= $portfolio['user_name'];
    }
    if (!empty($portfolio['url']) && !empty($portfolio['organization'])) {
        $page_sidebar .= ' for <a href="' . $portfolio['url'] . '">' . $portfolio['organization'] . '</a>';
    } elseif (!empty($portfolio['organization'])) {
        $page_sidebar .= ' for ' . $portfolio['organization'];
    }
    # End the sentence, unless it already ends with a period (a name's initial).
    $page_sidebar = rtrim($page_sidebar);
    $page_sidebar .= (str_ends_with(strip_tags($page_sidebar), '.') ? '' : '.') . '</p>

			<p><a href="/portfolios/">Keep your own portfolios</a> of the legislation that interests
			you: all you need is a Richmond Sunlight account.</p>

		</div>';

    # Display a tag cloud.
    $sql = 'SELECT COUNT(*) AS count, tags.tag
			FROM tags
			LEFT JOIN dashboard_bills
				ON tags.bill_id = dashboard_bills.bill_id
			LEFT JOIN bills
				ON dashboard_bills.bill_id=bills.id
			LEFT JOIN sessions
				ON bills.session_id = sessions.id
			WHERE dashboard_bills.portfolio_id = ? AND dashboard_bills.excluded = "n"
			AND sessions.year = ?
			GROUP BY tags.tag
			ORDER BY tags.tag ASC';
    $result = mysqli_execute_query($GLOBALS['db'], $sql, [$portfolio['id'], SESSION_YEAR]);
    if (mysqli_num_rows($result) > 0) {
        $page_sidebar .= '
		<h3>These Bills Are About .&thinsp;.&thinsp;.</h3>
		<div class="box">
			<ul class="tag-list">';
        while ($tag = mysqli_fetch_array($result)) {
            $tag = array_map(stripslashes_nullsafe(...), $tag);
            $page_sidebar .= '<li><a href="/bills/tags/' . urlencode($tag['tag']) . '/">' . Portfolio::text($tag['tag']) . '</a></li>';
        }
        $page_sidebar .= '
			</ul>
		</div>';
    }


    # List all of the bills in this portfolio.
    $sql = 'SELECT bills.id, bills.number, bills.session_id, bills.chamber,
			bills.catch_line, bills.summary, bills.status, bills.outcome, sessions.year,
			terms.name_formatted AS patron, people.shortname AS patron_shortname,
				(SELECT COUNT(*)
				FROM comments
				WHERE status = "published" AND bill_id = bills.id) AS comments,
			dashboard_bills.notes
			FROM bills
			LEFT JOIN sessions
				ON bills.session_id = sessions.id
			LEFT JOIN people
				ON people.id = bills.chief_patron_id'
			. Legislator::termJoin('bills.chief_patron_id', 'bills.date_introduced', 'bills.chamber') . '
			LEFT JOIN dashboard_bills
				ON dashboard_bills.bill_id = bills.id
			WHERE dashboard_bills.portfolio_id = ? AND dashboard_bills.excluded = "n"
			AND sessions.year = ?
			ORDER BY bills.chamber DESC,
			SUBSTRING(bills.number FROM 1 FOR 2) ASC,
			CAST(LPAD(SUBSTRING(bills.number FROM 3), 4, "0") AS unsigned) ASC';
    $result = mysqli_execute_query($GLOBALS['db'], $sql, [$portfolio['id'], SESSION_YEAR]);
    $bill_count = mysqli_num_rows($result);
    if ($bill_count == 0) {
        $page_body = $about . '<p>This portfolio has no bills.</p>';
    }

    # We've found bills in this portfolio.
    else {
        $page_body = $about . '<div id="public-portfolio">';
        if ($bill_count == 1) {
            $page_body .= '<p><em>Just one bill is being tracked.</em></p>';
        } else {
            $page_body .= '<p><em>' . $bill_count . ' bills are being tracked.</em></p>';
        }

        while ($bill = mysqli_fetch_array($result)) {
            $bill = array_map(stripslashes_nullsafe(...), $bill);

            # Remove the bit of the bill summary that just duplicates the catch line. (The summary
            # is HTML, and the catch line plain text.)
            $bill['summary'] = str_replace(htmlspecialchars((string) $bill['catch_line'], ENT_NOQUOTES), '', $bill['summary']);

            # Optionally establish a modifying status that will affect the look of the whole
            # bill in the portfolio.
            if ($bill['outcome'] == 'dead') {
                $bill['status_class'] = ' dead';
            } else {
                $bill['status_class'] = '';
            }

            $page_body .= '
			<div class="bill' . $bill['status_class'] . '">
				<h4><a href="/bill/' . $bill['year'] . '/' . $bill['number'] . '/">' . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES)
                . ' (' . mb_strtoupper($bill['number']) . ')</a></h4>
				<p class="bill-meta"><span class="label">Patron:</span> <a href="/legislator/' . $bill['patron_shortname'] . '/">'
                    . $bill['patron'] . '</a> &middot; <span class="label">Status:</span> ' . $bill['status'] . '</p>';

            # If the portfolio creator has provided notes on this bill.
            if (!empty($bill['notes'])) {
                $page_body .= '
				<div class="notes">
					' . Portfolio::notes_html($bill['notes']) . '
				</div>';
            }
            $page_body .= '<p class="comments">';
            if ($bill['comments'] == 0) {
                $page_body .= 'Be the first to comment on this bill';
            } else {
                if ($bill['comments'] == 1) {
                    $page_body .= 'One person has commented on this bill';
                } else {
                    $page_body .= 'There are ' . $bill['comments'] . ' comments about this bill';
                }
            }
            $page_body .= ' <a href="/bill/' . $bill['year'] . '/' . mb_strtolower($bill['number'])
                . '/#comments">»</a></p>
			</div>';
        }

        $page_body .= '</div>';
    }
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
