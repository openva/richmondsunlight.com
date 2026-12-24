<?php

###
# A Day's Highlights
#
# PURPOSE
# Every bill scored on a day (see includes/class.DayHighlights.php), with each signal's points, for
# tuning the weights, and buttons to hide a highlight that shouldn't be one (a clip of the wrong
# bill, say, or a news story that only mentions it), or to show it again. Hiding one chooses the
# day's highlights again, without it. rs-machine keeps it hidden when it scores the day again.
#
# /admin/day-highlights.php?date=2026-01-26
#
###

# INCLUDES
include_once $_SERVER['DOCUMENT_ROOT'] . '/includes/functions.inc.php';
include_once $_SERVER['DOCUMENT_ROOT'] . '/includes/settings.inc.php';

$database = new Database();
$database->connect_mysqli();

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$date = (string) ($_GET['date'] ?? date('Y-m-d'));
if (!Day::is_date($date)) {
    $date = date('Y-m-d');
}

# Hide a highlight, or show it again. Only a form on this site may do this.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!same_site_request()) {
        http_response_code(403);
        die('This can only be done from this page.');
    }
    $bill_id = (int) ($_POST['bill_id'] ?? 0);
    if ($bill_id > 0) {
        DayHighlights::set_hidden($date, $bill_id, ($_POST['hidden'] ?? '') === 'y');
    }
    header('Location: /admin/day-highlights.php?date=' . $date, true, 303);
    exit();
}

$scores = DayHighlights::scores($date);
$previous = Day::adjacent($date, false);
$next = Day::adjacent($date, true);

# PAGE METADATA
$page_title = 'Highlights of ' . date('l, F j, Y', strtotime($date));
$browser_title = 'Highlights of ' . $date;
$site_section = 'admin';
$html_head = '
<style>
	.admin-day { margin-bottom: 1em; display: flex; gap: 1em; flex-wrap: wrap; align-items: center; }
	.admin-day form { display: inline; margin: 0; }
	#day-highlights { width: 100%; }
	#day-highlights td { vertical-align: top; }
	#day-highlights tr.highlight { background-color: #e8d9b5; }
	#day-highlights tr.hidden td { color: #666; }
	#day-highlights .signals { font-size: .9em; color: #555; }
	#day-highlights .labels { font-size: .9em; }
	#day-highlights form { margin: 0; }
</style>';

# PAGE CONTENT
ob_start();
?>
	<div class="admin-day">
		<a href="/admin/">Admin</a>
		<?php if ($previous) { ?><a href="?date=<?= h($previous) ?>">← <?= h($previous) ?></a><?php } ?>
		<?php if ($next) { ?><a href="?date=<?= h($next) ?>"><?= h($next) ?> →</a><?php } ?>
		<a href="<?= h(Day::page_path($date)) ?>">The day’s page</a>
		<form method="get"><label for="date">Another day</label> <input type="date" id="date" name="date" value="<?= h($date) ?>"> <button>Go</button></form>
	</div>
<?php if (count($scores) === 0) { ?>
	<p>No bills have been scored for this day. (rs-machine’s <code>cron/day_highlights.php</code>
	scores the past two weeks, and <code>utilities/backfill_day_highlights.php</code> earlier days.)</p>
<?php } else { ?>
	<p>Scored at <?= h(max(array_column($scores, 'date_modified'))) ?>. The page’s API response is
	cached for up to 15 minutes, so a change may take that long to show.</p>
	<table id="day-highlights">
		<thead><tr><th>#</th><th>Bill</th><th>Score</th><th>What happened, and why</th><th>Highlight</th></tr></thead>
		<tbody>
<?php foreach ($scores as $row) {
    $reasons = $row['reasons'];
    $classes = trim(($row['position'] !== null ? 'highlight ' : '') . ($row['hidden'] === 'y' ? 'hidden' : ''));
    ?>
			<tr class="<?= h($classes) ?>">
				<td><?= h($row['position'] ?? '') ?></td>
				<td><a href="<?= h(parse_url($reasons['bill']['url'], PHP_URL_PATH)) ?>"><?= h(strtoupper($reasons['bill']['number'])) ?></a>
					<?= h($row['chamber']) ?></td>
				<td><?= h(number_format((float) $row['score'], 2)) ?></td>
				<td>
					<?= h($reasons['action']['text']) ?>
					<?php if (!empty($reasons['action']['vote']) && !$reasons['action']['vote']['voice']) { ?>
						(<?= h($reasons['action']['vote']['yes'] . '–' . $reasons['action']['vote']['no']) ?>)
					<?php } ?>
					<div class="signals"><?= h(implode(' · ', array_map(
                        fn($signal) => $signal['signal'] . ' ' . $signal['points']
                            . (is_array($signal['value']) ? '' : ' (' . $signal['value'] . ')'),
                        $reasons['signals']
                    ))) ?></div>
					<?php if (count($reasons['labels']) > 0) { ?>
						<div class="labels">“<?= h(implode('”, “', $reasons['labels'])) ?>”</div>
					<?php } ?>
				</td>
				<td>
					<form method="post">
						<input type="hidden" name="bill_id" value="<?= h($row['bill_id']) ?>">
						<input type="hidden" name="hidden" value="<?= $row['hidden'] === 'y' ? 'n' : 'y' ?>">
						<button aria-label="<?= h(($row['hidden'] === 'y' ? 'Show ' : 'Hide ') . strtoupper($reasons['bill']['number'])) ?>"><?= $row['hidden'] === 'y' ? 'Show' : 'Hide' ?></button>
					</form>
				</td>
			</tr>
<?php } ?>
		</tbody>
	</table>
<?php }
$page_body = ob_get_clean();

# OUTPUT THE PAGE
$page = new Page();
$page->page_title = $page_title;
$page->browser_title = $browser_title;
$page->page_body = $page_body;
$page->site_section = $site_section;
$page->html_head = $html_head;
$page->process();
