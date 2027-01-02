<?php

###
# Bills by Subject
#
# PURPOSE
# /bills/subject/ lists the subjects of bills; /bills/subject/{slug}/ lists a subject's bills this
# session, and /bills/subject/{slug}/{year}/ those of another year. A subject is made of tags (see
# class.Subjects.php).
#
###

include_once 'includes/settings.inc.php';
include_once 'vendor/autoload.php';

$database = new Database();
$database->connect_mysqli();

resume_session();

$slug = (string) ($_GET['subject'] ?? '');
$year = isset($_GET['year']) && $_GET['year'] !== '' ? (int) $_GET['year'] : (int) SESSION_YEAR;
$site_section = 'bills';
$html_head = '';

/**
 * A table of bills, with their patrons and statuses.
 */
function subject_bill_table(array $bills, int $year): string
{
    $html = '
		<table class="bill-listing sortable">
			<thead>
				<tr>
					<th>#</th>
					<th>Title</th>
					<th>Patron</th>
					<th>Status</th>
				</tr>
			</thead>
			<tbody>';
    foreach ($bills as $bill) {
        $html .= '
				<tr>
					<td><a href="/bill/' . $year . '/' . $bill['number'] . '/" class="balloon">' . mb_strtoupper($bill['number']) . '</a></td>
					<td>' . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES) . '</td>
					<td data-sort-value="' . htmlspecialchars((string) $bill['patron_sort'], ENT_QUOTES) . '">' . (!empty($bill['patron_shortname'])
                        ? '<a href="/legislator/' . $bill['patron_shortname'] . '/" class="legislator">' . htmlspecialchars((string) $bill['patron']) . '</a>'
                        : '') . '</td>
					<td>' . htmlspecialchars((string) $bill['status']) . '</td>
				</tr>';
    }
    return $html . '
			</tbody>
		</table>';
}

$counts = Subjects::counts();

/*
 * The list of subjects.
 */
if ($slug === '') {
    $page_title = 'Bills by Subject';
    $browser_title = 'Virginia General Assembly Bills by Subject';
    $description = 'Bills of the Virginia General Assembly, by subject: guns, housing, taxes, schools, elections, health '
        . 'care, and more, from ' . SESSION_YEAR . ' back to 2006.';

    $page_body = '
		<p>The bills of each subject, from this session back to 2006. Click on a subject to see its bills.</p>
		<table class="bill-listing sortable subject-list">
			<thead>
				<tr>
					<th>Subject</th>
					<th>Bills in ' . SESSION_YEAR . '</th>
					<th>Since 2006</th>
				</tr>
			</thead>
			<tbody>';
    $subjects = Subjects::SUBJECTS;
    uasort($subjects, fn ($a, $b) => strcmp($a['name'], $b['name']));
    foreach ($subjects as $key => $subject) {
        $page_body .= '
				<tr>
					<td><a href="/bills/subject/' . $key . '/">' . htmlspecialchars($subject['name']) . '</a></td>
					<td data-sort-value="' . ($counts[$key][SESSION_YEAR] ?? 0) . '">'
                        . number_format($counts[$key][SESSION_YEAR] ?? 0) . '</td>
					<td data-sort-value="' . array_sum($counts[$key]) . '">' . number_format(array_sum($counts[$key])) . '</td>
				</tr>';
    }
    $page_body .= '
			</tbody>
		</table>';

    $page_sidebar = '
		<div class="box">
			<h3>Explanation</h3>
			<p>Each subject is made of the topics that bills have been tagged with, by visitors to
			Richmond Sunlight and, since 2024, by software. A bill can have several subjects, or
			none. So these lists are a good guide, but they aren’t complete. Every bill’s tags are
			listed on its page.</p>
		</div>';
} else {
    $subject = Subjects::get($slug);
    if ($subject === null || $year < 2006 || $year > (int) SESSION_YEAR) {
        http_response_code(404);
        include '404.php';
        exit;
    }

    // This session's bills are at the subject's own URL.
    if (isset($_GET['year']) && $year === (int) SESSION_YEAR) {
        header('Location: https://www.richmondsunlight.com/bills/subject/' . $slug . '/', true, 301);
        exit;
    }

    $bills = Subjects::bills($slug, $year);

    // Another year's page exists only if it has bills.
    if ($bills === [] && $year !== (int) SESSION_YEAR) {
        http_response_code(404);
        include '404.php';
        exit;
    }

    $name = $subject['name'];
    $topic = mb_strtolower($name);
    $page_title = $year . ' Bills » ' . $name;
    $browser_title = 'Virginia ' . $name . ' Bills, ' . $year . ' General Assembly';

    $standings = ['passed' => [], 'pending' => [], 'failed' => []];
    foreach ($bills as $bill) {
        $standings[Subjects::standing($bill['outcome'])][] = $bill;
    }
    $current = $year === (int) SESSION_YEAR;
    $session_year = $year;

    // A sentence about the year's bills: how many, and what became of them.
    $total = count($bills);
    if ($total === 0) {
        $summary = 'No bills about ' . $topic . ' have been introduced in the ' . $year . ' session yet.';
    } else {
        $parts = [];
        if (count($standings['passed']) > 0) {
            $parts[] = number_format(count($standings['passed'])) . ' passed';
        }
        if (count($standings['failed']) > 0) {
            $parts[] = number_format(count($standings['failed'])) . ' failed';
        }
        if (count($standings['pending']) > 0) {
            $parts[] = number_format(count($standings['pending'])) . ' '
                . (count($standings['pending']) === 1 ? 'is' : 'are') . ' '
                . ($current ? 'still pending' : 'without a final outcome recorded');
        }
        $last = array_pop($parts);
        $summary = 'In ' . ($current ? 'the ' . $year . ' session' : $year) . ', legislators '
            . ($current ? 'have introduced ' : 'introduced ') . number_format($total) . ' bill'
            . ($total === 1 ? '' : 's') . ' about ' . $topic . '. '
            . ucfirst(($parts !== [] ? implode(', ', $parts) . (count($parts) > 1 ? ',' : '') . ' and ' : '') . $last) . '.';
    }
    $description = $summary . ' Each bill, with its patron and status.';

    $page_body = '<p class="subject-summary">' . $summary . '</p>';
    foreach (['passed' => 'Passed', 'pending' => $current ? 'Pending' : 'No Final Outcome', 'failed' => 'Failed'] as $standing => $heading) {
        if (count($standings[$standing]) === 0) {
            continue;
        }
        $page_body .= '
		<h2 id="' . $standing . '">' . $heading . ' (' . number_format(count($standings[$standing])) . ')</h2>'
            . subject_bill_table($standings[$standing], $year);
    }

    // Other years, and how many bills each had.
    $page_sidebar = '
		<div class="box">
			<h3>Other Years</h3>
			<ul class="subject-years">';
    foreach ($counts[$slug] as $count_year => $count) {
        $path = '/bills/subject/' . $slug . '/' . ($count_year === (int) SESSION_YEAR ? '' : $count_year . '/');
        $page_sidebar .= '
				<li>' . ($count_year === $year ? '<strong>' . $count_year . '</strong>' : '<a href="' . $path . '">' . $count_year . '</a>')
                    . ' (' . number_format($count) . ')</li>';
    }
    $page_sidebar .= '
			</ul>
		</div>
		<div class="box">
			<h3>Explanation</h3>
			<p>These are the bills tagged with any of these topics, by visitors to Richmond
			Sunlight or, since 2024, by software:</p>
			<p>';
    $tag_links = [];
    foreach ($subject['tags'] as $tag) {
        $tag_links[] = '<a href="/bills/' . $year . '/tags/' . urlencode($tag) . '/">' . htmlspecialchars($tag) . '</a>';
    }
    $page_sidebar .= implode(', ', $tag_links) . '</p>
			<p>A bill about ' . htmlspecialchars($topic) . ' that hasn’t been tagged with one of them
			isn’t listed. <a href="/bills/subject/">Other subjects</a></p>
		</div>';

    // Describe the list for search engines.
    $html_head .= Page::json_ld([
        '@type' => 'CollectionPage',
        'name' => $browser_title,
        'description' => $summary,
        'url' => 'https://www.richmondsunlight.com/bills/subject/' . $slug . '/' . ($current ? '' : $year . '/'),
        'about' => $name,
    ]);
}

# OUTPUT THE PAGE
$page = new Page();
foreach ([
    'page_title',
    'page_body',
    'page_sidebar',
    'site_section',
    'browser_title',
    'html_head',
    'description',
    'session_year',
] as $prop) {
    if (isset(${$prop})) {
        $page->{$prop} = ${$prop};
    }
}
$page->process();
