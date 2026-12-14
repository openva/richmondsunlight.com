<?php

###
# A Day in the Legislature
#
# PURPOSE
# Shows what happened in the General Assembly on one day: each chamber's floor session (its video,
# its votes, everything else it did, and its minutes), and every committee and subcommittee meeting
# (its video, what it did with each bill, and the rest of its docket). It starts with the day's
# highlights (the bills most likely to interest a reader, and why), and ends with what people said
# about the day's bills here, and the news about them. On the most recent day, it also shows what's
# scheduled next. A day that hasn't happened yet shows what's scheduled for it: each chamber's floor
# session, and each meeting and its docket. See docs/minutes-replacement.md.
#
# The URL is /day/YYYY-MM-DD/. /day/latest/ redirects to the most recent day, and /day/next/ to the
# next day with anything scheduled (or, if there isn't one, to the most recent day). #house or
# #senate shows only that chamber.
#
# Everything about the day comes from the API (/1.1/day/{date}.json).
#
###

# INCLUDES
include_once 'includes/settings.inc.php';
include_once 'vendor/autoload.php';

# The session and the page template use the database (the day itself comes from the API).
$database = new Database();
$database->connect_mysqli();

# INITIALIZE SESSION
resume_session();

# LOCALIZE AND CLEAN UP VARIABLES
$date = (string) ($_GET['date'] ?? '');

if ($date === 'latest' || $date === 'next') {
    $day = Day::from_api($date);
    // Without /1.1/day/next.json (as before rs-api has it), the most recent day says what's coming
    // up next, if anything is, and is the place to go if nothing is.
    if ($day === null && $date === 'next') {
        $day = Day::from_api('latest');
        if (!empty($day['coming_up']['date'])) {
            $day = ['date' => $day['coming_up']['date']];
        }
    }
    if ($day !== null) {
        header('Location: ' . Day::page_path($day['date']), true, 302);
        exit();
    }
} else {
    $day = Day::is_date($date) ? Day::from_api($date) : null;
}
if ($day === null) {
    http_response_code(404);
    include '404.php';
    exit();
}

# Send any other URL for this day (one without a trailing slash, say) to its own.
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== Day::page_path($day['date'])) {
    header('Location: ' . Day::page_path($day['date']), true, 301);
    exit();
}

$year = (int) substr($day['date'], 0, 4);
$session_year = $year;
$long_date = date('l, F j, Y', strtotime($day['date']));

# Whether the day is yet to happen. (The API says so, but the date does too.)
$upcoming = !empty($day['upcoming']) || $day['date'] > date('Y-m-d');

/**
 * A bill's number as people write it (e.g., "HB 1384").
 */
$bill_number = fn(string $number) => mb_strtoupper(preg_replace('/^([a-z]+)/', '$1 ', $number));

/**
 * A bill, linked, with its title and patron.
 */
$bill_html = function (array $bill) use ($bill_number): string {
    $html = '<a class="day-bill-number" href="' . htmlspecialchars(parse_url($bill['url'], PHP_URL_PATH)) . '">'
        . htmlspecialchars($bill_number($bill['number'])) . '</a>'
        . ' <span class="day-bill-title">' . htmlspecialchars($bill['catch_line']) . '</span>';
    if (!empty($bill['patron'])) {
        $html .= ' <span class="day-bill-patron">' . htmlspecialchars($bill['patron']['name']) . '</span>';
    }

    return $html;
};

/**
 * A vote: its tally (linked to the roll call, if there is one), or that it was a voice vote, and
 * whether it was close.
 */
$vote_html = function (?array $vote): string {
    if ($vote === null) {
        return '';
    }
    if ($vote['voice']) {
        return ' <span class="day-vote">voice vote</span>';
    }
    // A link's name starts with the tally as it's shown, so that people using voice control can
    // say what they see (WCAG 2.5.3).
    $tally = $vote['yes'] . '–' . $vote['no'];
    $html = !empty($vote['url'])
        ? ' <a class="day-vote" href="' . htmlspecialchars(parse_url($vote['url'], PHP_URL_PATH)) . '" aria-label="'
            . $tally . ', the roll call">' . $tally . '</a>'
        : ' <span class="day-vote">' . $tally . '</span>';
    if ($vote['close']) {
        $html .= ' <span class="day-close">close vote</span>';
    }

    return $html;
};

/**
 * Actions, one item per bill, each with what was done to it.
 */
$actions_html = function (array $actions, bool $show_text = true, string $class = 'day-actions') use ($bill_html, $vote_html): string {
    $bills = [];
    foreach ($actions as $action) {
        $bills[$action['bill']['number']]['bill'] = $action['bill'];
        $bills[$action['bill']['number']]['actions'][] = $action;
        if ($action['outcome'] !== null) {
            $bills[$action['bill']['number']]['outcome'] = $action['outcome'];
        }
    }
    $html = '
			<ul class="' . $class . '">';
    foreach ($bills as $bill) {
        $html .= '
				<li' . (!empty($bill['outcome']) ? ' class="day-outcome-' . htmlspecialchars($bill['outcome']) . '"' : '') . '>'
            . $bill_html($bill['bill']);
        $parts = [];
        foreach ($bill['actions'] as $action) {
            $parts[] = ($show_text ? htmlspecialchars($action['text']) : '') . $vote_html($action['vote']);
        }
        $parts = array_filter(array_map(trim(...), $parts));
        if (count($parts) > 0) {
            $html .= '
					<span class="day-action-text">' . implode('; ', $parts) . '</span>';
        }
        $html .= '</li>';
    }

    return $html . '
			</ul>';
};

/**
 * Videos of a meeting, each linked to its page.
 */
$videos_html = function (array $videos): string {
    if (count($videos) === 0) {
        return '';
    }
    $html = '
			<ul class="day-videos">';
    foreach ($videos as $i => $video) {
        $label = count($videos) > 1 ? 'Video, part ' . ($i + 1) : 'Video';
        $html .= '
				<li><a href="' . htmlspecialchars(parse_url($video['url'], PHP_URL_PATH)) . '">'
            . (!empty($video['poster']) && $video['status'] === 'available'
                ? '<img src="' . htmlspecialchars($video['poster']) . '" alt="" loading="lazy" width="160" height="90">' : '')
            . '<span class="day-video-label">' . $label . '</span>'
            . ($video['status'] !== 'available'
                ? ' <small>(processing)</small>'
                : (!empty($video['length']) ? ' <small>' . Video::clock($video['length']) . '</small>' : ''))
            . '</a></li>';
    }

    return $html . '
			</ul>';
};

/**
 * When and where a meeting was (or will be).
 */
$when_html = function (array $meeting): string {
    $parts = [];
    if (!empty($meeting['time'])) {
        $parts[] = date('g:i a', strtotime($meeting['time']));
    } elseif (!empty($meeting['time_description'])) {
        $parts[] = htmlspecialchars($meeting['time_description']);
    }
    if (!empty($meeting['location'])) {
        $parts[] = htmlspecialchars($meeting['location']);
    }

    return count($parts) > 0 ? '
			<p class="day-meeting-when">' . implode(', ', $parts) . '</p>' : '';
};

/**
 * A meeting's ID on the page, which committees' pages link to: "meeting-house-courts". Only a
 * committee's meeting has one.
 */
$meeting_id = fn(array $meeting): ?string => $meeting['type'] === 'committee' && !empty($meeting['chamber'])
    && !empty($meeting['committee']['shortname'])
    ? 'meeting-' . $meeting['chamber'] . '-' . $meeting['committee']['shortname'] : null;

/**
 * A meeting's heading, linked to its committee's page, if it has one.
 */
$meeting_heading = function (array $meeting, string $tag): string {
    $url = $meeting['committee']['url'] ?? $meeting['parent_committee']['url'] ?? null;
    $label = htmlspecialchars($meeting['label']);
    if ($meeting['type'] === 'committee' && $url !== null) {
        $label = '<a href="' . htmlspecialchars(parse_url($url, PHP_URL_PATH)) . '">' . $label . '</a>';
    }

    return '<' . $tag . '>' . $label . '</' . $tag . '>';
};

# How much happened, in a sentence or two.
$committee_meetings = array_filter($day['meetings'], fn($m) => $m['type'] !== 'other');
$summary = Day::summary($day);
$description = ($upcoming ? 'What’s scheduled in the Virginia General Assembly on ' : 'What happened in the Virginia General Assembly on ')
    . $long_date . '.';

# PAGE METADATA
$page_title = ($upcoming ? 'Scheduled: ' : '') . $long_date;
# The title in search results says what this is a day of.
$browser_title = 'Virginia General Assembly' . ($upcoming ? ', Scheduled for ' : ': ') . $long_date;
$site_section = 'day';

$html_head = '
	<link rel="canonical" href="' . htmlspecialchars($day['url']) . '">
	<meta name="description" content="' . htmlspecialchars($description . ' ' . implode(' ', $summary)) . '">
	<meta property="og:title" content="' . htmlspecialchars('The General Assembly, ' . $long_date . ($upcoming ? ' (scheduled)' : '')) . '">
	<meta property="og:description" content="' . htmlspecialchars($description) . '">
	<meta property="og:url" content="' . htmlspecialchars($day['url']) . '">
	<meta property="og:type" content="website">
	<meta property="og:site_name" content="Richmond Sunlight">
	<link rel="alternate" type="application/rss+xml" href="/rss/days/" title="Richmond Sunlight: Today (RSS)">
	<script src="/js/day.js" defer></script>
	<script src="/js/day-reel.js" defer></script>';

# PAGE BODY
$page_body = '
	<nav class="day-nav" aria-label="Other days">'
    . (!empty($day['previous'])
        ? '<a class="day-nav-previous" href="' . Day::page_path($day['previous']) . '" rel="prev">← '
            . date('l, F j', strtotime($day['previous'])) . '</a>'
        : '<span></span>')
    . '<a class="day-nav-calendar" href="/day/' . $year . '/">' . $year . ' calendar</a>'
    . (!empty($day['next'])
        ? '<a class="day-nav-next" href="' . Day::page_path($day['next']) . '" rel="next">'
            . date('l, F j', strtotime($day['next'])) . ' →</a>'
        : '<span></span>')
    . '</nav>';

# A day yet to happen is only what's scheduled, which can change.
if ($upcoming) {
    $page_body .= '
	<p class="day-scheduled-note">This day hasn’t happened yet, so this is what’s scheduled for it,
	which can change. Once it happens, this page will fill in with the votes, the video, and the
	minutes.</p>';
}

# The day's brief, if a language model has written one that passed its checks, and otherwise how
# much happened.
if (!empty($day['brief'])) {
    $page_body .= '
	<div class="day-brief">
		<p class="day-summary">' . DayBrief::html($day['brief']['text'], $day) . '</p>
		<p class="day-brief-note">Written automatically, by a language model, from this day’s records,
		and checked against them. <a href="#about-this-page">How this works</a></p>
	</div>';
} elseif (count($summary) > 0) {
    $page_body .= '
	<p class="day-summary">' . implode(' ', $summary) . '</p>';
}

# Choosing a chamber. (It does nothing without JavaScript, so it's hidden until day.js shows it.)
$chambers_present = array_unique(array_filter(array_merge(
    array_map(fn($c) => $c['chamber'], $day['chambers']),
    array_map(fn($m) => $m['chamber'], $day['meetings'])
)));
if (count($chambers_present) > 1) {
    $page_body .= '
	<div class="day-filter" role="group" aria-label="Show" hidden>
		<button type="button" data-show="" aria-pressed="true">House and Senate</button>
		<button type="button" data-show="house" aria-pressed="false">House</button>
		<button type="button" data-show="senate" aria-pressed="false">Senate</button>
	</div>';
}

/**
 * One of this site's URLs, without its scheme and host.
 */
$local_url = function (string $url): string {
    $parts = parse_url($url);
    return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '')
        . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
};

# The day's highlights: the bills most likely to interest a reader, and why.
$highlights = $day['highlights'] ?? [];
if (count($highlights) > 0) {
    $page_body .= '
	<section id="highlights" class="day-section">
		<h2>Highlights</h2>';

    // The highlight reel: a part of each highlight's clip, one after another.
    $page_body .= DayHighlights::reel_html($highlights);

    $page_body .= '
		<ol class="day-highlights">';
    foreach ($highlights as $highlight) {
        $action = $highlight['action'];
        $page_body .= '
			<li' . (!empty($highlight['chamber']) ? ' data-chamber="' . htmlspecialchars($highlight['chamber']) . '"' : '') . '>
				<p class="day-highlight-bill">' . $bill_html($highlight['bill']) . '</p>
				<p class="day-highlight-action">' . htmlspecialchars($action['text']) . $vote_html($action['vote'])
            // A subcommittee's action doesn't say which subcommittee it was.
            . (in_array($action['place'], ['subcommittee', 'other'], true) && !empty($action['where'])
                ? ' <span class="day-highlight-where">(' . htmlspecialchars($action['where']) . ')</span>' : '')
            . '</p>';
        if (count($highlight['reasons']) > 0) {
            $page_body .= '
				<ul class="day-reasons" aria-label="Why it’s a highlight">';
            foreach ($highlight['reasons'] as $reason) {
                $page_body .= '<li>' . htmlspecialchars($reason) . '</li>';
            }
            $page_body .= '</ul>';
        }
        if (!empty($highlight['clip'])) {
            $clip = $highlight['clip'];
            $page_body .= '
				<p class="day-highlight-clip"><a href="' . htmlspecialchars($local_url($clip['url'])) . '">Watch the discussion</a>
				<small>(' . Video::clock($clip['duration']) . ', ' . htmlspecialchars($clip['label']) . ')</small></p>';
        }
        $page_body .= '
			</li>';
    }
    $page_body .= '
		</ol>';

    // A recent day's highlights are still being recomputed (for two weeks).
    if (!empty($day['highlights_updated']) && $day['date'] >= date('Y-m-d', strtotime('-14 days'))) {
        $page_body .= '
		<p class="day-updated">Chosen at ' . date('g:i a \o\n F j', strtotime($day['highlights_updated'])) . '.
		They can change for a few days, as the day’s video, news, and comments arrive.</p>';
    }
    $page_body .= '
	</section>';
}

# Each chamber's floor session, and any of its actions that weren't in a committee.
if (count($day['chambers']) > 0) {
    $page_body .= '
	<section id="floor" class="day-section">
		<h2>Floor Sessions</h2>';
    foreach ($day['chambers'] as $chamber) {
        $name = ucfirst($chamber['chamber']);
        $passed = array_filter($chamber['actions'], fn($a) => $a['type'] === 'passed');
        $failed = array_filter($chamber['actions'], fn($a) => $a['type'] === 'failed');
        $votes = array_filter($chamber['actions'], fn($a) => $a['vote'] !== null && !$a['vote']['voice']
            && !in_array($a['type'], ['passed', 'failed', 'procedural', 'reading'], true));
        $rest = array_filter($chamber['actions'], fn($a) => !in_array($a, $passed, true)
            && !in_array($a, $failed, true) && !in_array($a, $votes, true));

        $scheduled = !empty($chamber['scheduled']);
        $page_body .= '
		<section class="day-chamber" id="floor-' . $chamber['chamber'] . '" data-chamber="' . $chamber['chamber'] . '">
			<h3>' . ($chamber['floor'] || $scheduled ? 'The ' . $name : 'Other ' . $name . ' Actions') . '</h3>';
        if ($scheduled) {
            $page_body .= '
			<p class="day-meeting-when">Scheduled to meet'
                . (!empty($chamber['time']) ? ' at ' . date('g:i a', strtotime($chamber['time'])) : '') . '.</p>';
        }
        if ($chamber['floor'] && count($chamber['videos']) === 0) {
            $page_body .= '
			<p class="day-pending">There’s no video of this floor session yet.</p>';
        }
        $page_body .= $videos_html($chamber['videos']);

        if (count($passed) > 0) {
            $page_body .= '
			<h4>Passed <small>(' . count($passed) . ')</small></h4>' . $actions_html($passed, false);
        }
        if (count($failed) > 0) {
            $page_body .= '
			<h4>Failed <small>(' . count($failed) . ')</small></h4>' . $actions_html($failed, false);
        }
        if (count($votes) > 0) {
            $page_body .= '
			<h4>Other Votes <small>(' . count($votes) . ')</small></h4>' . $actions_html($votes);
        }
        if (count($rest) > 0) {
            $page_body .= '
			<details class="day-everything-else">
				<summary>' . ($chamber['floor'] ? 'Everything else the ' . $name . ' did' : 'Show them') . ' <small>('
                . count($rest) . ')</small></summary>' . $actions_html($rest) . '
			</details>';
        }
        if ($chamber['floor'] && count($passed) + count($failed) + count($votes) + count($rest) === 0) {
            $page_body .= '
			<p class="day-pending">No actions on bills have been recorded yet.</p>';
        }

        if (!empty($chamber['minutes'])) {
            $page_body .= '
			<details class="day-minutes" id="minutes-' . $chamber['chamber'] . '">
				<summary>The ' . $name . '’s minutes</summary>
				<div class="day-minutes-text">' . Day::minutes_html($chamber['minutes'], $year) . '</div>
			</details>';
        } elseif ($chamber['floor']) {
            $page_body .= '
			<p class="day-pending">The clerk’s minutes aren’t available yet. They usually take a day or two.</p>';
        }
        $page_body .= '
		</section>';
    }
    $page_body .= '
	</section>';
}

# Committee and subcommittee meetings (or, outside of a session, any meetings).
if (count($day['meetings']) > 0) {
    $page_body .= '
	<section id="meetings" class="day-section">
		<h2>' . (count($committee_meetings) > 0 ? 'Committee and Subcommittee Meetings' : 'Meetings') . '</h2>';
    foreach ($day['meetings'] as $meeting) {
        $page_body .= '
		<article class="day-meeting day-meeting-' . htmlspecialchars($meeting['type']) . '"'
            . ($meeting_id($meeting) !== null ? ' id="' . htmlspecialchars($meeting_id($meeting)) . '"' : '')
            . (!empty($meeting['chamber']) ? ' data-chamber="' . htmlspecialchars($meeting['chamber']) . '"' : '') . '>
			' . $meeting_heading($meeting, 'h3') . $when_html($meeting) . $videos_html($meeting['videos']);
        if (count($meeting['actions']) > 0) {
            $page_body .= $actions_html($meeting['actions']);
        }
        if (count($meeting['docket']) > 0) {
            if (count($meeting['actions']) > 0) {
                $page_body .= '
			<details class="day-docket">
				<summary>Also on the docket, with no action recorded <small>(' . count($meeting['docket']) . ')</small></summary>'
                    . $actions_html(array_map(fn($bill) => ['bill' => $bill, 'text' => '', 'outcome' => null, 'vote' => null], $meeting['docket']), false) . '
			</details>';
            } else {
                $page_body .= '
			<h4>On the Docket <small>(' . count($meeting['docket']) . ')</small></h4>'
                    . ($upcoming ? '' : '
			<p class="day-pending">No actions have been recorded yet.</p>')
                    . $actions_html(array_map(fn($bill) => ['bill' => $bill, 'text' => '', 'outcome' => null, 'vote' => null], $meeting['docket']), false);
            }
        }
        if (!$upcoming && count($meeting['videos']) + count($meeting['actions']) + count($meeting['docket']) === 0) {
            $page_body .= '
			<p class="day-pending">Nothing more is recorded about this meeting yet.</p>';
        }
        $page_body .= '
		</article>';
    }
    $page_body .= '
	</section>';
}

# What people did with the day's bills on this site.
$activity = $day['site_activity'] ?? ['comments' => [], 'polls' => [], 'most_viewed' => []];
if (count($activity['comments']) + count($activity['polls']) + count($activity['most_viewed']) > 0) {
    $page_body .= '
	<section id="what-people-said" class="day-section">
		<h2>What People Said</h2>';
    if (count($activity['comments']) > 0) {
        $page_body .= '
		<h3>Comments on the Day’s Bills</h3>
		<ul class="day-comments">';
        foreach ($activity['comments'] as $comment) {
            $page_body .= '
			<li>
				<p>' . $bill_html($comment['bill']) . '</p>
				<blockquote><p>' . htmlspecialchars($comment['excerpt']) . '</p></blockquote>
				<p class="day-comment-by">— ' . htmlspecialchars($comment['name'])
                . ' <a href="' . htmlspecialchars($local_url($comment['url'])) . '">(all comments)</a></p>
			</li>';
        }
        $page_body .= '
		</ul>';
    }
    if (count($activity['polls']) > 0) {
        $page_body .= '
		<h3>Our Polls</h3>
		<ul class="day-polls">';
        foreach ($activity['polls'] as $poll) {
            $total = $poll['yes'] + $poll['no'];
            $page_body .= '
			<li>' . $bill_html($poll['bill']) . ' <span class="day-poll-result">' . round(100 * $poll['yes'] / $total)
                . '% of ' . number_format($total) . ' voters support it</span></li>';
        }
        $page_body .= '
		</ul>';
    }
    if (count($activity['most_viewed']) > 0) {
        $page_body .= '
		<h3>The Most-Viewed Bills That Day</h3>
		<ol class="day-most-viewed">';
        foreach ($activity['most_viewed'] as $viewed) {
            $page_body .= '
			<li>' . $bill_html($viewed['bill']) . '</li>';
        }
        $page_body .= '
		</ol>';
    }
    $page_body .= '
	</section>';
}

# News stories about the day's bills.
if (count($day['news'] ?? []) > 0) {
    $page_body .= '
	<section id="in-the-news" class="day-section">
		<h2>In the News</h2>
		<ul class="day-news">';
    foreach ($day['news'] as $story) {
        $page_body .= '
			<li>
				<a href="' . htmlspecialchars($story['url']) . '">' . htmlspecialchars($story['title']) . '</a>
				<span class="day-news-source">' . htmlspecialchars($story['publication']) . ', '
            . date('F j', strtotime($story['date'])) . '</span>
				<span class="day-news-bills">About ' . implode(', ', array_map(
                fn($bill) => '<a href="' . htmlspecialchars($local_url($bill['url'])) . '">'
                    . htmlspecialchars($bill_number($bill['number'])) . '</a>',
                $story['bills']
            )) . '</span>
			</li>';
    }
    $page_body .= '
		</ul>
	</section>';
}

# On the most recent day, what's next.
if (!empty($day['coming_up'])) {
    $next = $day['coming_up'];
    $page_body .= '
	<section id="coming-up" class="day-section">
		<h2>Coming Up: ' . date('l, F j', strtotime($next['date'])) . '</h2>';
    foreach ($next['floor'] as $chamber => $time) {
        $page_body .= '
		<p data-chamber="' . htmlspecialchars($chamber) . '">The ' . ucfirst($chamber) . ' meets'
            . (!empty($time) ? ' at ' . date('g:i a', strtotime($time)) : '') . '.</p>';
    }
    if (count($next['meetings']) > 0) {
        $page_body .= '
		<ul class="day-coming-up">';
        foreach ($next['meetings'] as $meeting) {
            $when = trim(strip_tags($when_html($meeting)));
            $page_body .= '
			<li' . (!empty($meeting['chamber']) ? ' data-chamber="' . htmlspecialchars($meeting['chamber']) . '"' : '') . '>'
                . htmlspecialchars($meeting['label'])
                . ($when !== '' ? ' <span class="day-meeting-when">' . $when . '</span>' : '')
                . (count($meeting['docket']) > 0
                    ? ' <small>(' . count($meeting['docket']) . (count($meeting['docket']) === 1 ? ' bill' : ' bills') . ' on the docket)</small>'
                    : '')
                . '</li>';
        }
        $page_body .= '
		</ul>';
    }
    $page_body .= '
		<p><a href="' . htmlspecialchars(parse_url($next['url'] ?? $next['schedule_url'], PHP_URL_PATH)) . '">The full schedule and dockets</a></p>
	</section>';
}

# PAGE SIDEBAR
$page_sidebar = '
	<div class="box" id="about-this-page">
		<h3>About This Page</h3>' . ($upcoming ? '
		<p>What the General Assembly has scheduled for this day, from the legislature’s schedule
		and its committees’ dockets. Committees post their dockets a few days ahead, and change
		them up to the last minute, so check back.</p>' : '') . '
		<p>Everything that the General Assembly did on this day, gathered from the legislature’s
		records: its votes and other actions on bills, its committees’ dockets and schedules, the
		clerks’ minutes of each floor session, and video of the floor sessions and meetings.</p>
		<p>The highlights are chosen automatically, from what was done to each bill, how close
		and how partisan its votes were, how long it was debated, whether it was in the news, and
		how many people looked at it here. Each one says why it was chosen.</p>' . (!empty($day['brief']) ? '
		<p>The account at the top of the page is written by a language model (OpenAI’s
		' . htmlspecialchars($day['brief']['model']) . '), that evening and again the morning after, from this day’s records
		alone: its summary, its highlights, and the news about them. Before it’s shown, every bill and
		every number in it is checked against those records. If anything doesn’t match, it isn’t
		shown.</p>' : '') . '
		<p>A day’s records arrive over a day or two: votes during the day, video that evening, and
		the minutes a day or so later.</p>
	</div>
	<div class="box">
		<h3>More</h3>
		<ul>
			<li><a href="/day/' . $year . '/">Every day of ' . $year . '</a></li>
			<li><a href="/video/' . $year . '/">Every video of ' . $year . '</a></li>
			<li><a href="/day/next/">What’s coming up</a></li>
			<li><a href="/rss/days/">Get each day by RSS</a>, the morning after</li>
		</ul>
	</div>' . DailyEmail::signup_form();

# OUTPUT THE PAGE
$page = new Page();
foreach ([
    'page_title',
    'browser_title',
    'page_body',
    'page_sidebar',
    'site_section',
    'html_head',
    'session_year',
] as $prop) {
    if (isset(${$prop})) {
        $page->{$prop} = ${$prop};
    }
}
$page->process();
