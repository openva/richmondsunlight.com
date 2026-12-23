<?php

###
# List Votes
#
# PURPOSE
# List how legislators voted on this particular vote.
#
###

# INCLUDES
# Include any files or libraries that are necessary for this specific
# page to function.
include_once 'includes/settings.inc.php';
include_once 'vendor/autoload.php';

# DECLARATIVE FUNCTIONS
# Run those functions that are necessary prior to loading this specific
# page.
$database = new Database();
$database->connect_mysqli();

# INITIALIZE SESSION
resume_session();

# LOCALIZE AND CLEAN UP VARIABLES
# Allow only what the URL rewrite rule does, since these all go into SQL queries.
$lis_id = mb_strtoupper((string) ($_GET['lis_id'] ?? ''));
$year = (string) ($_GET['year'] ?? '');
$bill = strtolower((string) ($_GET['bill'] ?? ''));
if (
    !preg_match('/^[A-Z0-9]{3,8}$/', $lis_id)
    || !preg_match('/^[0-9]{4}$/', $year)
    || !preg_match('/^[hs][bjr]{1,2}[0-9]{1,4}$/', $bill)
) {
    http_response_code(404);
    include '404.php';
    exit();
}

$html_head = '';

# PAGE METADATA
$page_title = 'Vote';
$site_section = '';

# PAGE CONTENT

# Select information about this bill.
$sql = 'SELECT bills.id, bills.number, bills.session_id, bills.chamber, bills.catch_line,
		bills.chief_patron_id, bills.summary, bills.notes, people.name AS patron,
		districts.number AS patron_district, sessions.year, bills_status.status AS status_line,
		bills_status.translation AS status_line_translation,
		DATE_FORMAT("%m/%d/%Y", bills_status.date) AS status_line_date,
		terms.party AS patron_party, terms.chamber AS patron_chamber,
		people.shortname AS patron_shortname, committees.name AS committee_name,
		committees.shortname AS committee_shortname, votes.lis_id AS vote_lis_id
		FROM bills
		LEFT JOIN votes
			ON bills.id=votes.bill_id AND votes.lis_id = ? AND votes.session_id = bills.session_id
		LEFT JOIN sessions
			ON sessions.id=bills.session_id
		LEFT JOIN people
			ON people.id = bills.chief_patron_id'
			. Legislator::termJoin('bills.chief_patron_id', 'bills.date_introduced', 'bills.chamber') . '
		LEFT JOIN districts
			ON terms.district_id=districts.id
		LEFT JOIN bills_status
			ON bills_status.lis_vote_id=votes.lis_id AND bills_status.bill_id = bills.id
		LEFT JOIN committees
			ON votes.committee_id=committees.id
        WHERE bills.number = ? AND sessions.year = ?
        LIMIT 1';
$result = mysqli_execute_query($GLOBALS['db'], $sql, [$lis_id, $bill, $year]);

# A bill that doesn't exist, or that doesn't have this vote, isn't found. (Vote::get_aggregate()
# would otherwise end the page with only "No such vote found.")
$row = mysqli_num_rows($result) > 0 ? mysqli_fetch_assoc($result) : null;
if ($row === null || empty($row['vote_lis_id'])) {
    http_response_code(404);
    include '404.php';
    exit();
}

$bill = $row;
$bill = array_map(stripslashes_nullsafe(...), $bill);
$bill = array_map(trim(...), $bill);
$session_year = $bill['year'];

/*
 * Create a new instance of the Vote class, and get aggregate data about the outcome.
 */
$vote_info = new Vote();
$vote_info->lis_id = $lis_id;
$vote_info->session_id = $bill['session_id'];
$vote = $vote_info->get_aggregate();

$page_sidebar = <<<EOD

	<div class="box">
		<h3>Explanation</h3>
		<p>At left is the tally of who voted how on this bill.</p>

		<p>It’s important to understand that most bills are voted on multiple times, and the
		vote is not necessarily simply whether or not the bill should pass.  Be sure to look at
		the bill’s history to determine what, exactly, was being voted on, and at what point in
		the bill’s progress.</p>
	</div>
EOD;


# The status table.
$sql = 'SELECT DISTINCT bills_status.status, bills_status.translation,
		DATE_FORMAT(bills_status.date, "%m/%d/%Y") AS date, bills_status.date AS date_raw,
		bills_status.lis_vote_id, votes.total AS vote_count
		FROM bills_status
		LEFT JOIN votes
			ON bills_status.lis_vote_id = votes.lis_id
		WHERE bills_status.bill_id = ' . $bill['id'] . '
        AND (votes.session_id=bills_status.session_id OR votes.session_id IS NULL)
		ORDER BY date_raw DESC, bills_status.id DESC';
$result = mysqli_query($GLOBALS['db'], $sql);
if (mysqli_num_rows($result) > 0) {
    $bill['status_history'] = '';
    while ($status = mysqli_fetch_array($result)) {
        # Provide a link to view this vote, but only if it's not the vote that we're currently
        # viewing.
        if (!empty($status['lis_vote_id']) && ($status['vote_count'] > 0) && ($status['lis_vote_id'] != $lis_id)) {
            $tmp = '<a href="/bill/' . $bill['year'] . '/' . mb_strtolower($bill['number']) . '/' . mb_strtolower($status['lis_vote_id']) . '/">' . $status['status'] . '</a>';
            $status['status'] = $tmp;
        }

        # If we've found this vote in the status history, save it for use in the page text.
        elseif ($status['lis_vote_id'] == $lis_id) {
            $vote_description = trim(preg_replace('/\((.+)\)/', '', $status['status']));
            $vote_date = $status['date_raw'];
        }

        $bill['status_history'] = '<li' . ($status['lis_vote_id'] == $lis_id ? ' class="highlight"' : '') . '>' . $status['date'] . ' ' . $status['status'] . '</li>' . $bill['status_history'];
    }
    $page_sidebar .= '

		<div class="box">
			<h3>Progress History</h3>
			' . $bill['status_history'] . '
		</div>';
}


$page_title = mb_strtoupper($bill['number']) . ': ' . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES);

# A bill has many votes, so each one's title says which this is: where it was held, when, and
# the tally, such as "SB1466: Senate Courts of Justice Committee vote, January 27, 2025 (9–3)."
$vote_where = ucfirst($vote['chamber']);
if (!empty($bill['committee_name'])) {
    $vote_where .= ' ' . $bill['committee_name'] . ' Committee';
}
$vote_when = !empty($vote_date) ? ', ' . date('F j, Y', strtotime($vote_date)) : '';
$vote_tally = str_replace('-', '–', (string) $vote['tally']);
$browser_title = mb_strtoupper($bill['number']) . ': ' . $vote_where . ' vote' . $vote_when
    . ($vote_tally !== '' ? ' (' . $vote_tally . ')' : '');

if (!empty($bill['committee_name'])) {
    $voters = 'member of the ' . $vote_where;
} elseif ($vote['chamber'] == 'house') {
    $voters = 'delegate';
} else {
    $voters = 'senator';
}
# The tally and the date come first, since a search engine shows only about 155 characters.
$description = 'How each ' . $voters . ' voted'
    . ($vote_tally !== '' ? ', ' . $vote_tally . ',' : '')
    . ' on ' . mb_strtoupper($bill['number'])
    . ' (' . rtrim(html_entity_decode((string) $bill['catch_line'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), '.') . ')'
    . ($vote_when !== '' ? ' on' . substr($vote_when, 1) : '')
    . (isset($vote_description) ? ': “' . rtrim($vote_description, '.') . '.”' : '.');

$page_body = '<p>';
if (!empty($bill['committee_name'])) {
    $page_body .= 'This vote on <a href="/bill/' . $year . '/' . $bill['number'] . '/">' . mb_strtoupper($bill['number']) . '</a>
	was held in the <a href="/committee/' . $vote['chamber'] . '/' . $bill['committee_shortname'] . '/">' . ucfirst($vote['chamber']) . '
	' . $bill['committee_name'] . '</a> committee.  ';
} else {
    $page_body .= 'This vote on <a href="/bill/' . $year . '/' . $bill['number'] . '/">'
        . mb_strtoupper($bill['number']) . '</a> was held in the ' . ucfirst($vote['chamber']) . '.  ';
}

if (isset($vote_description)) {
    $page_body .= 'The vote was on this subject: “' . $vote_description . '”. ';
}

$page_body .= 'This vote ' . $vote['outcome'] . 'ed ' . $vote['tally']
    . (!empty($vote_date)
        ? ', on <a href="' . Day::page_path(substr($vote_date, 0, 10)) . '">' . date('F j, Y', strtotime($vote_date)) . '</a>'
        : '')
    . '.</p>';

/*
 * Get detailed information about the vote -- who voted how.
 */
$legislators = $vote_info->get_detailed() ?: [];

# Step through the legislators data to establish which party voted which way, building up
# an array of data.
$graph = [];
$parties = [];
foreach ($legislators as $legislator) {
    $legislator['vote'] = mb_strtolower($legislator['vote']);
    $legislator['party'] = mb_strtolower($legislator['party']);
    $graph[$legislator['vote']][$legislator['party']] = ($graph[$legislator['vote']][$legislator['party']] ?? 0) + 1;
    $parties[$legislator['party']] = 1;
}

# Make sure that we don't have any missing data, party-wise. That is, Google gets sad if
# we list Democrats, Republicans, and Independents for a "yes" vote, but only Democrats
# and Republicans for a "no" vote. So if any Independents voted anywhere, we need to make
# sure that they're listed everywhere, with a "0".
foreach ($parties as $party => $blargh) {
    foreach ($graph as &$vote) {
        $vote[$party] ??= 0;
    }
    unset($vote);
}

# Sort our parties in the same order. Otherwise they won't match up.
if (isset($graph['y'])) {
    ksort($graph['y']);
}
if (isset($graph['n'])) {
    ksort($graph['n']);
}
if (isset($graph['x'])) {
    ksort($graph['x']);
}
if (isset($graph['a'])) {
    ksort($graph['a']);
}

# Again, sort our parties in the same order.
ksort($parties);

# Only bother displaying a graph if this vote wasn't unanimous. (Most votes are unanimous,
# so this is a real time-saver.)
if (count($graph) > 1) {
    // Build Chart.js datasets keyed by party to mirror the Google Charts output.
    $party_labels = [];
    $party_colors = [];
    foreach ($parties as $party => $blargh) {
        if ($party === 'r') {
            $party_labels[$party] = 'Rep.';
            $party_colors[$party] = '#d32f2f';
        } elseif ($party === 'd') {
            $party_labels[$party] = 'Dem.';
            $party_colors[$party] = '#1e88e5';
        } elseif ($party === 'i') {
            $party_labels[$party] = 'Ind.';
            $party_colors[$party] = '#43a047';
        } else {
            $party_labels[$party] = strtoupper($party);
            $party_colors[$party] = '#9e9e9e';
        }
    }

    $chart_labels = [];
    $datasets = [];
    foreach ($parties as $party => $blargh) {
        $datasets[$party] = [
            'label' => $party_labels[$party],
            'data' => [],
            'backgroundColor' => $party_colors[$party]
        ];
    }

    foreach ($graph as $outcome => $tally) {
        if ($outcome == 'y') {
            $outcome = 'Voted Yes';
        } elseif ($outcome == 'n') {
            $outcome = 'Voted No';
        } elseif ($outcome == 'x') {
            $outcome = 'Didn\'t Vote';
        } elseif ($outcome == 'a') {
            $outcome = 'Abstained';
        }
        $chart_labels[] = $outcome;

        foreach ($parties as $party => $blargh) {
            $datasets[$party]['data'][] = (int)$tally[$party];
        }
    }

    $chart_data = [
        'labels' => $chart_labels,
        'datasets' => array_values($datasets)
    ];

    $html_head .= '<script src="/js/vendor/chart.js/dist/chart.umd.js"></script>';
    $page_body .= '<div id="chart-container" style="width: 400px; height: 240px"><canvas id="chart"></canvas></div>';
    $page_body .= '<script>
        document.addEventListener("DOMContentLoaded", function() {
            var ctx = document.getElementById("chart").getContext("2d");
            new Chart(ctx, {
                type: "bar",
                data: ' . json_encode($chart_data) . ',
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        x: { stacked: true },
                        y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } }
                    },
                    plugins: {
                        legend: { position: "top" }
                    }
                }
            });
        });
    </script>';
}

# Display the actual vote results.
if ($legislators === []) {
    $page_body .= '
	<p>The legislature’s records don’t say how each member voted on this.</p>';
}
$page_body .= '<div>';
foreach ($legislators as $legislator) {
    if (!isset($vote)) {
        $vote = $legislator['vote'];
        if ($vote == 'Y') {
            $display_vote = 'Yes';
        } elseif ($vote == 'N') {
            $display_vote = 'No';
        } elseif ($vote == 'X') {
            $display_vote = 'Didn’t Vote';
        } elseif ($vote == 'A') {
            $display_vote = 'Abstain';
        }
        $page_body .= '<h2>' . $display_vote . '</h2>
		<ul>';
    } elseif ($vote != $legislator['vote']) {
        $vote = $legislator['vote'];
        if ($vote == 'Y') {
            $display_vote = 'Yes';
        } elseif ($vote == 'N') {
            $display_vote = 'No';
        } elseif ($vote == 'X') {
            $display_vote = 'Didn’t Vote';
        } elseif ($vote == 'A') {
            $display_vote = 'Abstain';
        }
        $page_body .= '
		</ul>
			<h2>' . $display_vote . '</h2>
		<ul>';
    }
    $legislator = array_map(stripslashes_nullsafe(...), $legislator);
    $legislator['patron'] = $legislator['name'];
    $legislator['patron_suffix'] = '(' . $legislator['party'] . '-' . $legislator['district'] . ')';
    $legislator['patron_chamber'] = $legislator['chamber'];
    $legislator['patron_started'] = $legislator['started'];
    $legislator['patron_address'] = $legislator['address'];
    $legislator['patron_shortname'] = $legislator['shortname'];

    $page_body .= '
			<li><a href="/legislator/' . $legislator['shortname'] . '/" class="legislator">' . pivot($legislator['name']) .
             balloon($legislator, 'legislator') . ' ' . $legislator['patron_suffix'] . '</a></li>';
}
$page_body .= ($legislators === [] ? '' : '
		</ul>') . '
	</div>';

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
