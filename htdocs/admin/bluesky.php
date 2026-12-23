<?php

###
# Posts to Bluesky
#
# PURPOSE
# A day's posts to Bluesky (see docs/bluesky.md): the evening's post about the day, and each run of
# the posts about single bills, with every candidate the run scored, the posts first (with their
# pictures), and why each of the others was passed over, with each signal's points, for tuning the
# score. In a dry run
# (BLUESKY_POST is dry-run), the posts are what would have been posted. rs-machine's day_post and
# bill_posts tasks store them in bluesky_posts.
#
# /admin/bluesky.php?date=2026-02-17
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

/**
 * A post's address on Bluesky's website, from its AT Protocol URI.
 */
function bluesky_url(?string $uri): ?string
{
    return $uri !== null && preg_match('#^at://([^/]+)/app\.bsky\.feed\.post/([^/]+)$#', $uri, $m)
        ? 'https://bsky.app/profile/' . $m[1] . '/post/' . $m[2]
        : null;
}

/**
 * Run a prepared query, and return all of its rows.
 */
function rows(string $sql, string $types = '', array $params = []): array
{
    $stmt = mysqli_prepare($GLOBALS['db'], $sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

# The day asked for, or else the latest with any posts.
$date = (string) ($_GET['date'] ?? '');
if (!Day::is_date($date)) {
    $date = rows('SELECT MAX(date) AS date FROM bluesky_posts')[0]['date'] ?? date('Y-m-d');
}
$previous = rows('SELECT MAX(date) AS date FROM bluesky_posts WHERE date < ?', 's', [$date])[0]['date'] ?? null;
$next = rows('SELECT MIN(date) AS date FROM bluesky_posts WHERE date > ?', 's', [$date])[0]['date'] ?? null;

$posts = rows('SELECT id, kind, run, bill_id, step, score, why, candidate, text, clause, source, model,
        draft, problems, status, uri, error, date_posted, date_created
    FROM bluesky_posts
    WHERE date = ?
    ORDER BY kind = "day", run, status = "skipped", score DESC, id', 's', [$date]);

# The bill posts, by run.
$runs = [];
$day_posts = [];
foreach ($posts as $post) {
    if ($post['kind'] === 'day') {
        $day_posts[] = $post;
    } else {
        $runs[(string) $post['run']][] = $post;
    }
}

$status_names = [
    'dry-run' => 'Would have posted (dry run)',
    'posting' => 'Being posted, or it stopped midway: check Bluesky',
    'posted' => 'Posted',
    'failed' => 'Couldn’t be posted',
    'skipped' => 'Passed over',
];

# PAGE METADATA
$page_title = 'Posts to Bluesky, ' . date('l, F j, Y', strtotime($date));
$browser_title = 'Posts to Bluesky, ' . $date;
$site_section = 'admin';
$html_head = '
<style>
	.admin-day { margin-bottom: 1em; display: flex; gap: 1em; flex-wrap: wrap; align-items: center; }
	.admin-day form { display: inline; margin: 0; }
	table.bluesky-posts { width: 100%; margin-bottom: 1.5em; }
	table.bluesky-posts td { vertical-align: top; }
	table.bluesky-posts tr.post { background-color: #e8d9b5; }
	table.bluesky-posts tr.skipped td { color: #666; }
	.signals, .why { font-size: .9em; color: #555; }
	.problem { color: #a00; }
	.bluesky-posts img { max-width: 100%; height: auto; }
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
<?php if (count($posts) === 0) { ?>
	<p>Nothing was posted, or considered, on this day.</p>
<?php } ?>
<?php foreach ($runs as $run => $candidates) {
    $posted = count(array_filter($candidates, fn($c) => $c['status'] !== 'skipped'));
    ?>
	<h2>Bill posts, <?= h(date('g:i a', strtotime($run))) ?></h2>
	<p><?= h(count($candidates)) ?> candidates; <?= h($posted) ?> chosen. A post must score
	<?= h(BillPosts::BAR) ?>, and a run’s second, <?= h(BillPosts::SECOND_BAR) ?>.</p>
	<table class="bluesky-posts">
		<thead><tr><th>Score</th><th>Post</th><th>Status</th></tr></thead>
		<tbody>
<?php foreach ($candidates as $post) {
    $candidate = json_decode((string) $post['candidate'], true) ?: [];
    $reasons = $candidate['reasons'] ?? [];
    $standing = $reasons['standing'] ?? [];
    $url = bluesky_url($post['uri']);
    ?>
			<tr class="<?= $post['status'] === 'skipped' ? 'skipped' : 'post' ?>">
				<td><?= h(number_format((float) $post['score'], 1)) ?></td>
				<td>
					<?= h($post['text']) ?>
					<?php if ($reasons !== []) { ?>
						<div class="signals"><?= h(sprintf(
                            '%s %g × standing %.2f (portfolios %d, news %d, comments %d, interest %g, recent %g%s) × vote %.2f%s',
                            $reasons['step'],
                            $reasons['step_points'],
                            $reasons['standing_points'],
                            $standing['portfolios'] ?? 0,
                            $standing['news'] ?? 0,
                            $standing['comments'] ?? 0,
                            $standing['interest'] ?? 0,
                            $standing['recent'] ?? 0,
                            !empty($standing['always']) ? ', always' : '',
                            $reasons['vote_factor'],
                            !empty($reasons['crosses']) ? ' (crosses party lines)' : ''
                        )) ?>. LIS: “<?= h($candidate['action']['text'] ?? '') ?>”</div>
					<?php } ?>
					<?php if ($post['status'] !== 'skipped') { ?>
						<div><img src="/bluesky/<?= h($post['id']) ?>.png" width="480" height="252" loading="lazy" alt="The post’s picture"></div>
					<?php } ?>
					<?php if ($post['status'] !== 'skipped' && $post['clause'] === null) { ?>
						<div class="why">Named by its catch line<?= $post['draft'] !== null
                            ? ', since the model’s description failed its checks: “' . h($post['draft']) . '” '
                                . '<span class="problem">' . h($post['problems']) . '</span>'
                            : ', since the model couldn’t be asked' ?>.</div>
					<?php } ?>
				</td>
				<td>
					<?= h($status_names[$post['status']] ?? $post['status']) ?><?= $post['why'] !== null ? ': ' . h($post['why']) : '' ?>
					<?php if ($url !== null) { ?><br><a href="<?= h($url) ?>">On Bluesky</a><?php } ?>
					<?php if ($post['error'] !== null) { ?><div class="problem"><?= h($post['error']) ?></div><?php } ?>
				</td>
			</tr>
<?php } ?>
		</tbody>
	</table>
<?php } ?>
<?php foreach ($day_posts as $post) {
    $url = bluesky_url($post['uri']);
    ?>
	<h2>The day’s post</h2>
	<p><?= nl2br(h($post['text'])) ?></p>
	<p class="why"><?= h($status_names[$post['status']] ?? $post['status']) ?>,
	<?= h(date('g:i a', strtotime($post['date_posted'] ?? $post['date_created']))) ?>;
	<?= $post['source'] === 'model' ? 'written by ' . h($post['model']) : 'made from the day’s summary' ?>.
	<?php if ($url !== null) { ?><a href="<?= h($url) ?>">On Bluesky</a><?php } ?></p>
	<?php if ($post['draft'] !== null) { ?>
		<p class="why">The model’s draft, which failed its checks: “<?= h($post['draft']) ?>”
		<span class="problem"><?= h($post['problems']) ?></span></p>
	<?php } ?>
	<?php if ($post['error'] !== null) { ?><p class="problem"><?= h($post['error']) ?></p><?php } ?>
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
