<?php

/*
 * Replay days as the bill posts would have gone (see htdocs/includes/class.BillPosts.php): run
 * each day's runs (BillPosts::RUN_TIMES), with only what had arrived by each, and show what each
 * would have posted, and the best of what it passed over. Nothing is stored or posted. This is for
 * tuning the weights and the bar against past sessions.
 *
 *     php deploy/bill-posts.php 2026-02-10 [2026-02-11 ...]
 *     php deploy/bill-posts.php 2026-01-14..2026-03-14
 *     php deploy/bill-posts.php --posts-only 2026-01-14..2026-03-14
 *     php deploy/bill-posts.php --runs=11:00,14:00,17:00 2026-01-14..2026-03-14   (try other run times)
 *     php deploy/bill-posts.php --skipped=10 2026-02-10     (show the 10 best skipped, not 3)
 *     php deploy/bill-posts.php --clauses=clauses.json 2026-01-14..2026-03-14
 *
 * With --clauses, bills' clauses (see htdocs/includes/class.BillClause.php) come from that JSON
 * file (by bill ID), not from earlier posts in bluesky_posts, which a replayed session hasn't; and a
 * posted bill that hasn't one in the file gets one from the model (this needs OPENAI_KEY), which is
 * added to the file. The model is asked only about posted bills, so a replay asks it only once for
 * each, and a replay run again asks it nothing.
 */

set_include_path(__DIR__ . '/../htdocs/includes' . PATH_SEPARATOR . get_include_path());
require_once __DIR__ . '/../htdocs/includes/settings.inc.php';
require_once __DIR__ . '/../htdocs/includes/vendor/autoload.php';

$database = new Database();
$database->connect_mysqli();

$posts_only = false;
$show_skipped = 3;
$run_times = BillPosts::RUN_TIMES;
$clauses_file = null;
$dates = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--posts-only') {
        $posts_only = true;
    } elseif (preg_match('/^--runs=((?:\d{1,2}:\d{2},?)+)$/', $arg, $matches)) {
        $run_times = array_map(fn($time) => str_pad($time, 5, '0', STR_PAD_LEFT), explode(',', rtrim($matches[1], ',')));
        sort($run_times);
    } elseif (preg_match('/^--clauses=(.+)$/', $arg, $matches)) {
        $clauses_file = $matches[1];
    } elseif (preg_match('/^--skipped=(\d+)$/', $arg, $matches)) {
        $show_skipped = (int) $matches[1];
    } elseif (preg_match('/^(\d{4}-\d{2}-\d{2})\.\.(\d{4}-\d{2}-\d{2})$/', $arg, $matches)) {
        for ($date = $matches[1]; $date <= $matches[2]; $date = date('Y-m-d', strtotime($date . ' +1 day'))) {
            $dates[] = $date;
        }
    } elseif (Day::is_date($arg)) {
        $dates[] = $arg;
    } else {
        fwrite(STDERR, "Usage: php deploy/bill-posts.php [--posts-only] [--skipped=N] [--runs=HH:MM,...] [--clauses=FILE] YYYY-MM-DD[..YYYY-MM-DD] [...]\n");
        exit(1);
    }
}
if (count($dates) === 0) {
    fwrite(STDERR, "Usage: php deploy/bill-posts.php [--posts-only] [--skipped=N] [--runs=HH:MM,...] [--clauses=FILE] YYYY-MM-DD[..YYYY-MM-DD] [...]\n");
    exit(1);
}
sort($dates);

// Bills' clauses, from the file: each bill's clause, or null if the model's failed its checks.
$clauses = [];
$complete = null;
if ($clauses_file !== null) {
    if (file_exists($clauses_file)) {
        $clauses = json_decode((string) file_get_contents($clauses_file), true) ?: [];
    }
    BillClause::preset(array_filter($clauses));
    $complete = require_once __DIR__ . '/openai-completer.php';
}

/**
 * A bill's clause, from the file or, if it hasn't one, the model, which is added to the file.
 */
$clause_for = function (int $bill_id) use (&$clauses, $clauses_file, $complete): ?string {
    if ($clauses_file === null) {
        return null;
    }
    if (!array_key_exists($bill_id, $clauses)) {
        $stmt = mysqli_prepare($GLOBALS['db'], 'SELECT number, catch_line, summary FROM bills WHERE id = ?');
        $stmt->bind_param('i', $bill_id);
        $stmt->execute();
        $bill = $stmt->get_result()->fetch_assoc();
        if ($bill === null) {
            return null;
        }
        $written = BillClause::write(BillClause::input($bill), $complete);
        if ($written['clause'] === null && $written['draft'] === null) {
            // The model couldn't be asked: try again next time.
            return null;
        }
        $clauses[$bill_id] = $written['clause'];
        if ($written['clause'] === null) {
            fwrite(STDERR, strtoupper($bill['number']) . "'s clause failed its checks: " . implode(' ', $written['problems'])
                . ' (' . $written['draft'] . ")\n");
        }
        file_put_contents($clauses_file, json_encode($clauses, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        BillClause::preset(array_filter($clauses));
    }

    return $clauses[$bill_id];
};

$posted = [];
$per_day = [];
$by_step = [];
$last_run = null;
$carried = [];
foreach ($dates as $date) {
    // The first run looks back to the last run of the day before, as it would in a session.
    if ($last_run === null || substr($last_run, 0, 10) < date('Y-m-d', strtotime($date . ' -1 day'))) {
        $last_run = date('Y-m-d', strtotime($date . ' -1 day')) . ' ' . $run_times[count($run_times) - 1] . ':00';
    }
    $per_day[$date] = 0;
    foreach ($run_times as $time) {
        $run = $date . ' ' . $time . ':00';
        $candidates = BillPosts::choose(array_merge($carried, BillPosts::candidates($last_run, $run)), $posted, $date);
        // BillPosts treats a failed query as finding nothing, which would make a replay look like
        // a quiet day.
        if (mysqli_errno($GLOBALS['db']) !== 0) {
            fwrite(STDERR, $run . ': ' . mysqli_error($GLOBALS['db']) . "\n");
            exit(1);
        }
        $last_run = $run;
        $carried_ids = array_map(fn($c) => $c['action']['status_id'], $carried);
        $carried = BillPosts::carried($candidates, $run);
        if (count($candidates) === 0) {
            continue;
        }
        $above = count(array_filter($candidates, fn($c) => $c['score'] >= BillPosts::BAR));
        if (!$posts_only) {
            printf("\n%s %s  %d candidates, %d above the bar\n", $date, $time, count($candidates), $above);
        }
        $skipped = 0;
        foreach ($candidates as $candidate) {
            $post = $candidate['decision'] === 'post';
            if (!$post && ($posts_only || $skipped >= $show_skipped)) {
                continue;
            }
            if ($post) {
                $candidate['bill']['clause'] ??= $clause_for($candidate['bill']['id']);
                $id = count($posted) + 1;
                $posted[] = ['id' => $id, 'bill_id' => $candidate['bill']['id'], 'step' => $candidate['step'], 'date' => $date];
                $per_day[$date]++;
                $by_step[$candidate['step']] = ($by_step[$candidate['step']] ?? 0) + 1;
                echo ($posts_only ? $date . ' ' . $time : '') . '  POST ' . BillPosts::text($candidate, $date)
                    . (in_array($candidate['action']['status_id'], $carried_ids, true) ? '  [carried over]' : '') . "\n";
            } else {
                $skipped++;
                echo '  skip (' . $candidate['why'] . ') ' . BillPosts::text($candidate, $date) . "\n";
            }
            $reasons = $candidate['reasons'];
            $standing = $reasons['standing'];
            printf(
                "       %.1f = %s %g × standing %.2f (portfolios %d, news %d, comments %d, interest %g, recent %g%s) × vote %.2f%s; arrived %s\n",
                $candidate['score'],
                $reasons['step'],
                $reasons['step_points'],
                $reasons['standing_points'],
                $standing['portfolios'],
                $standing['news'],
                $standing['comments'],
                $standing['interest'],
                $standing['recent'],
                !empty($standing['always']) ? ', always' : '',
                $reasons['vote_factor'],
                $reasons['crosses'] ? ' (crosses)' : '',
                substr($candidate['action']['arrived'], 5, 11)
            );
        }
    }
}

echo "\nPosts a day: ";
$counts = array_count_values(array_values($per_day));
ksort($counts);
echo implode(', ', array_map(fn($n, $days) => $n . ': ' . $days . ' days', array_keys($counts), $counts)) . "\n";
echo 'Posts by step: ';
arsort($by_step);
echo implode(', ', array_map(fn($step, $n) => $step . ' ' . $n, array_keys($by_step), $by_step)) . "\n";
