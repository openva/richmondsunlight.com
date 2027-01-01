<?php

/*
 * Bills
 *
 * PURPOSE
 * Individual bills introduced into the GA.
 *
 */

// Store debug information.
$debug_timing = [];
$debug_timing['start'] = microtime(true);

// INCLUDES
// Include any files or libraries that are necessary for this specific
// page to function.
include_once 'settings.inc.php';
include_once 'vendor/autoload.php';

// DECLARATIVE FUNCTIONS
// Run those functions that are necessary prior to loading this specific
// page.
$database = new Database();
$database->connect_mysqli();

// Detect bots early so we can skip session overhead for them.
$is_bot = false;
$bots = ['Googlebot', 'msnbot', 'Gigabot', 'Slurp', 'Teoma', 'ia_archiver', 'Yandex',
            'Heritrix', 'twiceler', 'bingbot', 'bot', 'updown.io'];
if (isset($_SERVER['HTTP_USER_AGENT'])) {
    foreach ($bots as $bot) {
        if (mb_stripos($_SERVER['HTTP_USER_AGENT'], $bot) !== false) {
            $is_bot = true;
            break;
        }
    }
}

// Only resume a session for real users.
if (!$is_bot) {
    resume_session();
    if (logged_in() === true) {
        $user = get_user();
    }
}

$debug_timing['logged in'] = microtime(true);

// LOCALIZE AND CLEAN UP VARIABLES
$year = mysqli_real_escape_string($GLOBALS['db'], $_REQUEST['year']);
$bill = mb_strtolower(mysqli_real_escape_string($GLOBALS['db'], $_REQUEST['bill']));

// Initialize variables.
$html_head = '';
$page_body = '';

// Get the bill.
$bill = Bill2::record($year, $bill);

$debug_timing['bill retrieved'] = microtime(true);

/*
 * This bill does not exist, so return a 404
 */
if ($bill === null) {
    http_response_code(404);
    include '404.php';
    exit();
}

// The lists within the bill (its copatrons, status history, and so on) are used below as objects, as
// they are in the API's JSON.
$bill = (array) json_decode(json_encode($bill, JSON_THROW_ON_ERROR));
$session_year = $bill['year'];

// There's a bit of Unicode (a non-breaking space) included in summaries. Realistically, those
// all need to be stripped out at the time of import, and retroactively, and summary hashes need
// to be re-calculated. Between now and then, though, this needs to be done.
$bill['summary'] = str_replace('\u00a0', ' ', $bill['summary']);

/*
 * Retrieve from Virginia Decoded all defined terms that apply to the text that this bill proposes
 * to amend (if, indeed, it is amending the Code).
 */
$bill_text = new Bill2();
$bill_text->id = $bill['id'];
if ($bill_text->get_terms() === true) {
    /* Send a bit of JavaScript to the browser, which we use in each API call. */
    $html_head .= $bill_text->javascript;
    $term_pcres = $bill_text->term_pcres;
    if (is_array($term_pcres)) {
        $bill['summary'] = preg_replace_callback($term_pcres, replace_terms(...), $bill['summary']);
    }
}

$debug_timing['definitions retrieved'] = microtime(true);

/*
 * Retreive the impact statements, if any exist.
 */
$fis = new Bill2();
$fis->id = $bill['id'];
$impact_statements = $fis->impact_statements();

if ($impact_statements === false) {
    unset($impact_statements);
}

// PAGE METADATA
$page_title = $bill['year'] . ' » ' . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES) . ' (' . mb_strtoupper($bill['number']) . ')';
$site_section = 'bills';

/*
 * Preview image URL for social media cards.
 */
$preview_image_url = 'https://www.richmondsunlight.com/bill/' . $bill['year'] . '/'
    . mb_strtolower($bill['number']) . '/preview.png';

/*
 * Facebook/Open Graph metadata.
 */
$html_head .= '
    <meta property="og:title" content="' . mb_strtoupper($bill['number']) . ': '
    . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES) . '"/>
    <meta property="og:url" content="' . $bill['url'] . '"/>
    <meta property="og:type" content="website" />
    <meta property="og:site_name" content="Richmond Sunlight" />
    <meta property="og:locale" content="en_US" />
    <meta property="og:image" content="' . $preview_image_url . '" />
    <meta property="og:image:width" content="1200" />
    <meta property="og:image:height" content="630" />';

/*
 * Twitter metadata.
 */
$html_head .= '
    <meta name="twitter:card" content="summary_large_image" />
    <meta property="twitter:title" content="' . mb_strtoupper($bill['number']) . ': '
        . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES) . '"/>
    <meta property="twitter:image" content="' . $preview_image_url . '"/>
    <meta property="twitter:description" content="Introduced by ' . $bill['patron_name_formatted']
        . '. ' . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES) . '" />
    <meta name="twitter:label1" value="Introduced By" />
    <meta name="twitter:data1" value="' . $bill['patron_name_formatted'] . '" />
    <meta name="twitter:label2" value="Status" />
    <meta name="twitter:data2" value="' . (!empty($bill['outcome']) ? $bill['outcome'] : $bill['status']) . '" />';

/*
 * Alternate representations of the data on this page.
 */
$html_head .= '
	<link rel="alternate" type="application/rss+xml" href="https://www.richmondsunlight.com/rss/bill/'
        . $bill['number'] . '/" title="RSS for ' . strtoupper($bill['number']) . '" />
	<link rel="alternate" type="application/json" href="http://api.richmondsunlight.com/1.1/bill/'
        . $bill['year'] . '/' . $bill['number'] . '.json" title="JSON for ' . strtoupper($bill['number']) . '" />
	<link rel="alternate" type="application/pdf" href="http://legacylis.virginia.gov/cgi-bin/legp604.exe?'
        . $bill['session_lis_id'] . '+ful+' . mb_strtoupper($bill['number']) . '+pdf" title="PDF of '
        . strtoupper($bill['number']) . '" />';

// Describe the bill with its summary, which often starts with its catch line, already in the
// title. A bill without a summary is described with what's known of it. Page shortens it.
$catch_line = html_entity_decode((string) $bill['catch_line'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
$bill_description = html_entity_decode(strip_tags((string) $bill['summary']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$bill_description = trim(preg_replace('/\s+/u', ' ', $bill_description));
$catch_line_bare = rtrim($catch_line, '.');
if ($catch_line_bare !== '' && str_starts_with($bill_description, $catch_line_bare)) {
    $bill_description = ltrim(mb_substr($bill_description, mb_strlen($catch_line_bare)), ' .;:');
}
if ($bill_description === '') {
    $bill_description = mb_strtoupper($bill['number']) . ', introduced in ' . $bill['year'];
    if (!empty($bill['patron_name_formatted'])) {
        $bill_description .= ' by ' . strip_tags($bill['patron_name_formatted']);
    }
    $bill_description .= ': ' . $catch_line;
    $status_text = !empty($bill['outcome']) ? $bill['outcome'] : ($bill['status'] ?? '');
    if (!empty($status_text)) {
        $bill_description = rtrim($bill_description, '.') . '. Status: ' . ucfirst(strip_tags($status_text)) . '.';
    }
}

// Describe the bill for search engines (https://schema.org/Legislation). It doesn't say whether a
// bill has the force of law (legislationLegalForce): signing it doesn't settle that, since a law
// can take effect later, need reenacting, or be repealed.
$legislation_types = ['b' => 'Bill', 'j' => 'Joint Resolution', 'r' => 'Resolution'];
$legislation = [
    '@type' => 'Legislation',
    'name' => mb_strtoupper($bill['number']) . ': ' . $catch_line,
    'url' => $bill['url'],
    'legislationIdentifier' => mb_strtoupper($bill['number']),
    'legislationType' => $legislation_types[substr($bill['number'], 1, 1)] ?? 'Bill',
    'legislationJurisdiction' => ['@type' => 'State', 'name' => 'Virginia'],
    'description' => Page::meta_description($bill_description),
    'image' => $preview_image_url,
    'inLanguage' => 'en-US',
];
if (!empty($bill['date_introduced'])) {
    $legislation['legislationDate'] = $bill['date_introduced'];
}
if (!empty($bill['patron_shortname']) && !empty($bill['patron_name_formatted'])) {
    // "Del. Chad Green (R-Newport News)" is Chad Green.
    $patron_name = preg_replace(['/^(?:Del|Sen)\.\s+/', '/\s+\([^)]*\)$/'], '', strip_tags($bill['patron_name_formatted']));
    $legislation['creator'] = [
        '@type' => 'Person',
        'name' => $patron_name,
        'url' => 'https://www.richmondsunlight.com/legislator/' . $bill['patron_shortname'] . '/',
    ];
}
if (($bill['outcome'] ?? null) === 'passed') {
    $legislation['legislationPassedBy'] = [
        '@type' => 'GovernmentOrganization',
        'name' => 'Virginia General Assembly',
    ];
}
$html_head .= Page::json_ld(array_filter($legislation, fn ($value) => $value !== null));

// PAGE SIDEBAR
$page_sidebar = '';

// Photosynthesis, for bills of the current session: the user's own portfolios, with a checkbox for
// each normal one (checked if the bill is in it), the smart portfolios that have it, and who else
// is tracking it. See docs/portfolios.md.
if ($bill['session_id'] == SESSION_ID) {
    $ps_status = null;
    if (Portfolio::can_use($user ?? null)) {
        $user_portfolios = Portfolio::for_user((int) $user['id']);
        $containing = Portfolio::containing((int) $user['id'], (int) $bill['id']);

        $checkboxes = '';
        $smart = '';
        foreach ($user_portfolios as $portfolio) {
            $name = Portfolio::text(stripslashes_nullsafe($portfolio['name']));
            $hash = Portfolio::text($portfolio['hash']);
            if ($portfolio['type'] == 'normal') {
                $record = $containing[$portfolio['id']]['record_id'] ?? '';
                $checkboxes .= '
                <li><label><input type="checkbox" class="track-portfolio" data-portfolio="' . $hash . '"'
                    . ' data-record="' . $record . '"' . ($record !== '' ? ' checked' : '') . ' /> ' . $name . '</label></li>';
            } elseif (isset($containing[$portfolio['id']])) {
                // A smart portfolio with this bill, which can hide it (or show it again).
                $record = $containing[$portfolio['id']];
                $hidden = $record['excluded'];
                $smart .= '
            <p class="track-smart" data-record="' . $hash . '-' . $record['record_id'] . '">'
                    . ($hidden ? 'Hidden from ' : 'In ') . '<a href="/portfolios/#' . $hash . '"><em>' . $name . '</em></a> ('
                    . lcfirst(Portfolio::describe($portfolio['criteria'] ?? [])) . ').
                <button type="button" class="track-smart-toggle" data-action="' . ($hidden ? 'show-bill' : 'hide-bill') . '">'
                    . ($hidden ? 'Show it again' : 'Hide it from this portfolio') . '</button></p>';
            }
        }
        // Somebody with no portfolios yet gets "Bills" when they first check it.
        if ($checkboxes === '') {
            $checkboxes = '
                <li><label><input type="checkbox" class="track-portfolio" data-portfolio="new" data-record="" /> Bills</label></li>';
        }

        $ps_status = '
        <div id="track-bill" data-bill="' . Portfolio::text($bill['number']) . '">
            <p>Track this bill in:</p>
            <ul class="track-portfolios">' . $checkboxes . '
            </ul>' . $smart . '
            <p class="track-message" aria-live="polite"></p>
            <p><a href="/portfolios/">Your portfolios »</a></p>
        </div>';

        $html_head .= '<script>
$(document).ready(function() {
    var csrfToken = ' . json_encode(Csrf::token()) . ';
    var $tracker = $("#track-bill");
    $tracker.on("click", "button.track-smart-toggle", function() {
        var $button = $(this);
        var $line = $button.closest(".track-smart");
        var data = { "csrf_token": csrfToken };
        data[$button.attr("data-action")] = $line.attr("data-record");
        $button.prop("disabled", true);
        $.ajax({ type: "POST", url: "/photosynthesis/process-actions.php", data: data, dataType: "json" })
            .done(function() {
                location.reload();
            })
            .fail(function() {
                $button.prop("disabled", false);
                $tracker.find(".track-message").text("Sorry: that didn’t work. Please reload the page and try again.");
            });
    });
    $tracker.on("change", "input.track-portfolio", function() {
        var $box = $(this);
        var adding = $box.prop("checked");
        var portfolio = String($box.attr("data-portfolio"));
        var data = adding
            ? { "add-bill": $tracker.attr("data-bill"), "portfolio": portfolio, "csrf_token": csrfToken }
            : { "delete-bill": portfolio + "-" + $box.attr("data-record"), "csrf_token": csrfToken };
        $box.prop("disabled", true);
        $tracker.find(".track-message").text("");
        $.ajax({ type: "POST", url: "/photosynthesis/process-actions.php", data: data, dataType: "json" })
            .done(function(response) {
                if (adding) {
                    $box.attr("data-record", response.record_id);
                    if (response.portfolio) {
                        $box.attr("data-portfolio", response.portfolio);
                    }
                } else {
                    $box.attr("data-record", "");
                }
            })
            .fail(function() {
                $box.prop("checked", !adding);
                $tracker.find(".track-message").text(adding
                    ? "Sorry: the bill couldn’t be added. Please reload the page and try again."
                    : "Sorry: the bill couldn’t be removed. Please reload the page and try again.");
            })
            .always(function() {
                $box.prop("disabled", false);
            });
    });
});
</script>';
    }

    // Who else is tracking this bill, in public portfolios: each person or organization once.
    $trackers = Portfolio::trackers((int) $bill['id'], Portfolio::can_use($user ?? null) ? (int) $user['id'] : null);
    $ps_portfolios = null;
    if (count($trackers) > 0) {
        $links = array_map(
            fn($tracker) => '<a href="/portfolios/' . Portfolio::text($tracker['hash']) . '/">'
                . Portfolio::text($tracker['name']) . '</a>',
            $trackers
        );
        if (count($links) == 1) {
            $list = 'one member, ' . $links[0];
        } else {
            $last = array_pop($links);
            $list = implode(', ', $links) . ' and ' . $last;
        }
        $ps_portfolios = '<p>This bill is being tracked by ' . $list . '.</p>';
    }

    // If we have Photosynthesis status or portfolio data, display it in the sidebar.
    if ($ps_status !== null || $ps_portfolios !== null) {
        $page_sidebar .= '
		<div class="box">
			<h3>Portfolios</h3>' . ($ps_portfolios ?? '') . ($ps_status ?? '') . '
		</div>';
    }
}

$debug_timing['portfolio data retrieved'] = microtime(true);

// The poll's, tags', and comments' forms carry the visitor's CSRF token (see class.Csrf.php), which
// process-polls.php and process-comments.php require from anybody logged in. Only somebody with
// a session can be, and only their pages aren't cached (see Page::display()), so nobody else gets
// one: making one would start a session for them, and keep their page out of Cloudflare's cache.
// (process-tags.php and delete-tags.php require it too.)
$csrf_field = (session_status() === PHP_SESSION_ACTIVE) ? Csrf::field() : '';

// Instantiate our poll functionality.
$poll = new Poll();
$poll->bill_id = $bill['id'];

$page_sidebar .= '<div class="box" id="poll">';

// Display the poll voting form, but only if this user hasn't voted on this bill and
// this bill is from the current session. Voting replaces the form with the results, without
// leaving the page (see the script below).
$poll_open = ($bill['session_id'] == SESSION_ID) && ($poll->has_voted() === false);
if ($poll_open) {
    $page_sidebar .= '
		<h3 id="poll-heading">Cast Your Vote</h3>
		<div id="poll-vote">
		<p>Do you think this bill should become law?</p>
		<form method="post" action="/process-polls.php" id="poll-form">
			<label><input type="radio" name="poll[vote]" value="y" />Yes</label><br />
			<label><input type="radio" name="poll[vote]" value="n" />No</label><br />
			<div style="display: none;"><label><input type="radio" name="poll[vote]" value="x" />I’m a Spammer</label><br /></div>
			<input type="hidden" name="poll[bill_id]" value="' . $bill['id'] . '">
			<input type="hidden" name="poll[return_to]" value="' . htmlspecialchars($_SERVER['REQUEST_URI']) . '" />
			' . $csrf_field . '
			<input type="submit" name="submit" value="Vote"><br />
			<p id="poll-error" role="alert"></p>
			<p><a id="show-poll-results" style="cursor: pointer;">View Results</a></p>
		</form>
		</div>';
} else {
    $page_sidebar .= '
	<h3>Poll Results</h3>';
}

// Get poll results. The script below draws the chart from the numbers in data-total and
// data-yes.
if ($poll->get_results() !== false) {
    $debug_timing['poll results retrieved'] = microtime(true);

    $poll_total = (int) $poll->results['total'];
    $page_sidebar .= '<div id="poll-results" data-total="' . $poll_total . '" data-yes="'
        . (int) $poll->results['yes'] . '"' . ($poll_open ? ' style="display: none;"' : '') . '>';
    if ($poll_total === 0) {
        if ($bill['session_id'] == SESSION_ID) {
            $page_sidebar .= '<p>No Richmond Sunlight visitors have voted on this bill yet.</p>';
        } else {
            $page_sidebar .= '<p>No Richmond Sunlight visitors voted on this bill while voting was open.</p>';
        }
    }
    $page_sidebar .= '</div>';

    // The chart is needed if there are votes, or if this person can vote now, and add one.
    if (($poll_total > 0) || $poll_open) {
        $html_head .= '<script src="/js/vendor/chart.js/dist/chart.umd.js"></script>';
        $page_sidebar .= <<<'JS_WRAP'
                <script>
                (function () {
                    var results = document.getElementById('poll-results');
                    var chart;
        
                    // Show the poll's results: a bar each for the yes and no votes, and how many there
                    // were. The colors, the site's navy and a dark orange, differ in hue and in
                    // lightness, so they stay distinct to people with any common color blindness;
                    // each bar is labeled with its percentage too.
                    function showResults(total, yes) {
                        if (total < 1) {
                            return;
                        }
                        var yesPercent = Math.round((yes / total) * 100);
                        var noPercent = 100 - yesPercent;
                        var canvas = document.createElement('canvas');
                        canvas.width = 215;
                        canvas.height = 80;
                        canvas.setAttribute('role', 'img');
                        canvas.setAttribute('aria-label', 'Yes ' + yesPercent + '%, no ' + noPercent + '%');
                        var count = document.createElement('p');
                        count.textContent = total + ' vote' + (total > 1 ? 's' : '');
                        results.replaceChildren(canvas, count);
                        if (chart) {
                            chart.destroy();
                        }
                        chart = new Chart(canvas.getContext('2d'), {
                            type: 'bar',
                            data: {
                                labels: ['Yes ' + yesPercent + '%', 'No ' + noPercent + '%'],
                                datasets: [{
                                    data: [yesPercent, noPercent],
                                    backgroundColor: ['#243a51', '#c56a00'],
                                    barPercentage: 0.8,
                                    categoryPercentage: 0.9
                                }]
                            },
                            options: {
                                indexAxis: 'y',
                                responsive: true,
                                maintainAspectRatio: true,
                                scales: {
                                    x: {
                                        min: 0,
                                        max: 100,
                                        ticks: {
                                            stepSize: 50,
                                            callback: function (value) {
                                                return value + '%';
                                            }
                                        }
                                    },
                                    y: {
                                        grid: { display: false }
                                    }
                                },
                                plugins: {
                                    legend: { display: false },
                                    tooltip: {
                                        callbacks: {
                                            label: function (context) {
                                                return context.parsed.x + '%';
                                            }
                                        }
                                    }
                                }
                            }
                        });
                    }
        
                    showResults(Number(results.dataset.total), Number(results.dataset.yes));
        
                    // Send the vote as JSON, and then show the results in place of the form.
                    var form = document.getElementById('poll-form');
                    if (!form) {
                        return;
                    }
                    var error = document.getElementById('poll-error');
                    var button = form.querySelector('input[type="submit"]');
                    var failed = 'Your vote could not be counted. Please try again.';
                    form.addEventListener('submit', function (event) {
                        event.preventDefault();
                        var vote = form.querySelector('input[name="poll[vote]"]:checked');
                        if (!vote) {
                            error.textContent = 'Choose yes or no.';
                            return;
                        }
                        error.textContent = '';
                        button.disabled = true;
                        var headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
                        if (form.elements.csrf_token) {
                            headers['X-CSRF-Token'] = form.elements.csrf_token.value;
                        }
                        fetch(form.action, {
                            method: 'POST',
                            headers: headers,
                            body: JSON.stringify({
                                bill_id: Number(form.elements['poll[bill_id]'].value),
                                vote: vote.value
                            })
                        })
                            .then(function (response) {
                                return response.json().catch(function () {
                                    return {};
                                });
                            })
                            .then(function (data) {
                                if (!data.results) {
                                    error.textContent = data.error || failed;
                                    button.disabled = false;
                                    return;
                                }
                                // The results, which follow a vote that was counted, or one that
                                // already had been.
                                document.getElementById('poll-vote').remove();
                                document.getElementById('poll-heading').textContent = 'Poll Results';
                                showResults(data.results.total, data.results.yes);
                                results.style.display = '';
                            })
                            .catch(function () {
                                error.textContent = failed;
                                button.disabled = false;
                            });
                    });
                })();
                </script>
        JS_WRAP;
    }
}
$page_sidebar .= '</div>';

// Subjects, from the bill's tags (see class.Subjects.php)
$bill_subjects = Subjects::for_tags(array_values((array) ($bill['tags'] ?? [])));
if ($bill_subjects !== []) {
    $subject_year = (int) $bill['year'] === (int) SESSION_YEAR ? '' : $bill['year'] . '/';
    $page_sidebar .= '
	<div class="box">
		<h3>Subjects</h3>
		<ul class="bill-subjects">';
    foreach ($bill_subjects as $subject_slug) {
        $page_sidebar .= '
			<li><a href="/bills/subject/' . $subject_slug . '/' . $subject_year . '">'
            . htmlspecialchars(Subjects::SUBJECTS[$subject_slug]['name']) . '</a></li>';
    }
    $page_sidebar .= '
		</ul>
	</div>';
}

// Tags
$page_sidebar .= '
	<div class="box">
        <h3>Tags</h3>
        <ul class="tags" id="tags_list">';

if (isset($bill['tags']) && (count((array)$bill['tags']) > 0)) {
    $html_head .= <<<'JS'
        <script>
        $(document).on('click', '.delete-tag', function(e) {
            e.preventDefault();
            var $link = $(this),
                tagId = $link.data('id'),
                billId = $link.data('bill'),
                tagName = $link.data('tag');
            $.post('/delete-tags.php', {
                tag_id: tagId, bill_id: billId, tag: tagName,
                csrf_token: $('form[action="/process-tags.php"] input[name=csrf_token]').val() || ''
            })
                .done(function() {
                    // Remove the tag from the list on success
                    $link.closest('li').remove();
                })
                .fail(function(xhr) {
                    console.error('Failed to delete tag', xhr.responseText);
                });
        });
        </script>
JS;

    foreach ($bill['tags'] as $tag_id => $tag) {
        // We're saving this list for use below, in the list of related bills.
        $tags[] = $tag;
        $page_sidebar .= '<li><a href="/bills/tags/' . urlencode($tag) . '/">' . $tag . '</a>';
        if (isset($user) && ($user['trusted'] == 'y')) {
            $page_sidebar .= '<a href="#" data-id="' . $tag_id . '" data-bill="' . $bill['id']
                . '" data-tag="' . htmlspecialchars($tag, ENT_QUOTES) . '" class="delete-tag" aria-label="Delete tag: '
                . htmlspecialchars($tag, ENT_QUOTES) . '">×</a>';
        }
        $page_sidebar .= '</li>';
    }

    $page_sidebar .= '</ul>';
} else {
    $page_sidebar .= '</ul><p id="tag_admonition"><em>Hey! This bill has no tags! Why not add some
    so that other people can find it?</em></p>';
}


// Provide a much longer maxlength for the tag input field for trusted users than for
// the general public.
if (isset($user) && ($user['trusted'] == 'y')) {
    $maxlength = '200';
} else {
    $maxlength = '50';
}
// Allow people to add tags, with suggestions of existing tags as they type (js/tag-suggest.js).
$html_head .= '
		<script src="/js/tag-suggest.js?v=' . Page::asset_version() . '"></script>';
$page_sidebar .= '
			<form method="post" action="/process-tags.php">
				<div class="tag-input">
					<input type="text" id="tags" name="tags[tags]" aria-label="Add tags" size="25" maxlength="' . $maxlength . '"
						autocomplete="off" data-suggest-url="' . API_URL . '1.1/tag-suggest/" required />
				</div>
				<input type="hidden" name="tags[bill_id]" value="' . $bill['id'] . '" id="bill_id" />
				<input type="hidden" name="tags[return_to]" value="' . $_SERVER['REQUEST_URI'] . '" />
				' . $csrf_field . '
				<input type="submit" name="submit" value="Save" id="tags_submit" />';

$page_sidebar .=
<<<EOD
    <script>
        $(document).ready(function() {
            tagSuggest(document.getElementById("tags"));

            $("#tags_submit").click(function( event ) {

                // Stop the form from submitting normally.
                event.preventDefault();

                // The tags, each once, without spaces around them.
                var tagList = [];
                $("#tags").val().split(",").forEach(function(tag) {
                    tag = $.trim(tag);
                    if (tag !== "" && tagList.indexOf(tag) === -1) {
                        tagList.push(tag);
                    }
                });
                if (!tagList.length) {
                    return;
                }

                var posting = $.post( "/process-tags.php", {
                    tags: tagList.join(","),
                    bill_id: $("#bill_id").val(),
                    csrf_token: $('form[action="/process-tags.php"] input[name=csrf_token]').val() || ""
                } );

                // If the posting was successful.
                posting.done(function( data ) {

                    // Clear out the tags input field
                    $("#tags").val("");

                    // Append the tags to the list
                    tagList.forEach(function(tag) {
                        $("#tags_list").append($("<li>").append(
                            $("<a>").attr("href", "/bills/tags/" + encodeURIComponent(tag)).text(tag)
                        ));
                        $( "#tag_admonition" ).remove();
                    });

                });

                // If the posting failed.
                posting.fail(function( data ) {

                    var message = 'Saving tags failed.';
                    if (data && data.responseJSON && data.responseJSON.error) {
                        message = data.responseJSON.error;
                    }
                    alert(message);

                });

            });
        });
    </script>
EOD;

$page_sidebar .= '
				<p>Separate each tag with a comma: <em>crime, capital murder, jury</em>.</p>
			</form>
		</div>';

// Provide options to view the full bill text, etc.
$page_sidebar .= '
	<div class="box">
		<h3>More Information</h3>
		<ul>';

// Put together a URL for the PDF
if ($bill['year'] >= 2025) {
    if (isset($bill['text']) && count($bill['text']) > 0) {
        // Select the last (newest) entry in the text array that has 'pdf_url' defined
        for ($i = count($bill['text']) - 1; $i >= 0; $i--) {
            if (isset($bill['text'][$i]->pdf_url) && !empty($bill['text'][$i]->pdf_url)) {
                $pdf_url = $bill['text'][$i]->pdf_url;
                break;
            }
        }
    }
} elseif ($bill['year'] < 2025) {
    $pdf_url = 'https://legacylis.virginia.gov/cgi-bin/legp604.exe?'
        . $bill['session_lis_id'] . '+ful+' . mb_strtoupper($bill['number']) . '+pdf';
}

// If we've got a PDF URL, display it
if (isset($pdf_url)) {
    $page_sidebar .= '
			<li><a href="' . $pdf_url . '">View as PDF</a></li>';
}
$page_sidebar .= '
			<li><a href="https://lis.virginia.gov/bill-details/20' . $bill['session_lis_id']
            . '/' . mb_strtoupper($bill['number'])
            . '">View on the Legislature’s Site</a></li>
			<li><a href="' . API_URL . '1.1/bill/' . $bill['year'] . '/' . $bill['number']
            . '.json">View as JSON</a></li>';

// Display fiscal impact statements
if (isset($impact_statements)) {
    foreach ($impact_statements as $impact_statement) {
        if (!empty($impact_statement['pdf_url'])) {
            $url = $impact_statement['pdf_url'];
        } elseif (!empty($impact_statement['lis_id'])) {
            $url = 'https://lis.virginia.gov/cgi-bin/legp604.exe?'
                . $impact_statement['lis_id'] . '+oth+' . mb_strtoupper($bill['number'])
                . $impact_statement['lis_id'] . '+PDF';
        }
        $page_sidebar .= '<li><a href="' . htmlspecialchars($url) . '">'
            . htmlspecialchars($impact_statement['title']) . '</a></li>';
    }
}

$page_sidebar .= '</ul></div>';

// Only display this DIV if we actually have some data.
if (isset($bill['related']) && count($bill['related']) > 0) {
    $page_sidebar .= '
		<div class="box">
			<h3>Related Bills</h3>
			<ul>';
    foreach ($bill['related'] as $related_bill) {
        $related_bill = (array) $related_bill;
        $page_sidebar .= '
			<li><a href="/bill/' . $related_bill['year'] . '/' . $related_bill['number']
            . '/" class="balloon">' . mb_strtoupper($related_bill['number']) . balloon($related_bill, 'bill')
            . '</a>: ' . htmlspecialchars((string) $related_bill['catch_line'], ENT_QUOTES);
        // Why it's related (see RelatedBills), unless it's from the fallback on shared tags.
        if (!empty($related_bill['reason'])) {
            $page_sidebar .= ' <span class="related-reason">(' . htmlspecialchars($related_bill['reason']) . ')</span>';
        }
        $page_sidebar .= '</li>';
    }
    $page_sidebar .= '
			</ul>
		</div>';
}

// Bills like this one from past years, and what became of them (see SimilarBills). A bill cached
// before there were any has none.
if (!empty($bill['similar'])) {
    $page_sidebar .= '
		<div class="box" id="similar-bills">
			<h3>Similar Bills from Past Years</h3>
			<ul>';
    foreach ($bill['similar'] as $similar_bill) {
        $similar_bill = (array) $similar_bill;
        $page_sidebar .= '
			<li>' . $similar_bill['year'] . ': <a href="/bill/' . $similar_bill['year'] . '/'
            . $similar_bill['number'] . '/">' . mb_strtoupper((string) $similar_bill['number']) . '</a>: '
            . htmlspecialchars((string) $similar_bill['catch_line'], ENT_QUOTES)
            . ' <span class="related-reason">('
            . htmlspecialchars(explain_status($similar_bill['status']) ?: 'Did not become law', ENT_QUOTES)
            . ')</span></li>';
    }
    $page_sidebar .= '
			</ul>
		</div>';
}

// PAGE CONTENT
$page_body .= '

<div id="bill-metadata">
<h2>Introduced By</h2>
<p><a href="/legislator/' . $bill['patron_shortname'] . '/" class="legislator">' .
    $bill['patron_name_formatted'] . '</a>';

// If this bill has any copatrons, list them.
if (isset($bill['copatron']) && (count($bill['copatron']) > 0)) {
    // If there are a small number (5 or less) display them right on the screen.
    if (count($bill['copatron']) <= 5) {
        $page_body .= ' with support from co-patron';
        if (count($bill['copatron']) > 1) {
            $page_body .= 's';
        }
        $page_body .= ' ';
        $i = 1;
        foreach ($bill['copatron'] as $copatron) {
            $copatron = (array) $copatron;
            $page_body .= '<a href="/legislator/' . $copatron['shortname'] . '/" class="legislator">' . $copatron['name_formatted'] . '</a>';

            if ($i < count($bill['copatron'])) {
                if ($i == (count($bill['copatron']) - 1)) {
                    $page_body .= ', and ';
                } else {
                    $page_body .= ', ';
                }
            }
            $i++;
        }
    }
    // If there are more than five copatrons, we want to provide a link to reveal them,
    // rather than displaying them all on-screen.
    else {
        // Calculate the average partisanship rating.
        $partisanship = [];
        foreach ($bill['copatron'] as $copatron) {
            $partisanship[] = $copatron->partisanship;
        }
        $partisanship = array_sum($partisanship) / count($partisanship);

        // Display the partisanship ratings of the copatrons.
        $page_body .= ' with support from ' . count($bill['copatron']) . ' copatrons, whose
			average partisan position is:</p>
			<div id="partisanship-graph">
				<div style="width: ' . $partisanship . '%;"></div>
			</div>
			<p style="clear: left;">Those copatrons are ';

        foreach ($bill['copatron'] as $copatron) {
            $page_body .= '<a href="/legislator/' . $copatron->shortname . '/" class="legislator">'
                . $copatron->name_formatted . '</a>, ';
        }
        $page_body = mb_substr($page_body, 0, -2);
    }
}
$page_body .= '</p>';



// The status table.
if (isset($bill['status_history'])) {
    $bill['history'] = '';

    $statuses = [];

    // On phones, only the most recent actions are shown at first (see #status-history in
    // page-elements.css), when there are enough earlier ones to be worth hiding.
    $history_shown = 10;
    $history_earlier = count($bill['status_history']) - $history_shown;
    if ($history_earlier < 5) {
        $history_earlier = 0;
    }
    $history_count = 0;

    foreach ($bill['status_history'] as $status) {
        // Cast this object as an array.
        $status = (array) $status;

        // The date of an action that decided something links to that day's page, which every
        // such day has.
        $date_cell = $status['date'];
        if (!empty($status['date_raw']) && Day::is_decisive((string) $status['status'])) {
            $date_cell = '<a href="' . Day::page_path(substr((string) $status['date_raw'], 0, 10)) . '">' . $status['date'] . '</a>';
        }

        // Include a link to look at the vote, but only if there was a vote associated with this
        // action (obviously), and only if the LIS vote ID is 8 characters or less. That second
        // requirement is because longer IDs are for subcommittee votes, and subcommittee votes
        // aren't included in the vote data that's syndicated from the legislature in vote.csv.
        if (
            !empty($status['lis_vote_id']) && ($status['vote_count'] > 0)
            && mb_strlen($status['lis_vote_id']) <= 8
        ) {
            $tmp = $status['status'] . ' (<a href="/bill/' . $bill['year'] . '/'
                . mb_strtolower($bill['number']) . '/' . mb_strtolower($status['lis_vote_id']) . '/">'
                . 'see vote tally</a>)';
            $status['status'] = $tmp;
        }
        // (status_history is newest first, and the table oldest first.)
        $history_count++;
        $row_class = ($history_earlier && $history_count > $history_shown) ? ' class="earlier"' : '';
        $bill['history'] = '<tr' . $row_class . '><td>' . $date_cell . '</td><td>' . $status['status'] . '</td></tr>' . $bill['history'];

        // Build up an array of status translations to use to create our checkbox list.
        if (!empty($status['translation'])) {
            $statuses[] = $status['translation'];
        }

        // If the bill's status is blank, according to the bills table, take this
        // opportunity to give it a status, using the first non-blank status
        // translation available.
        if (empty($bill['status']) && !empty($status['translation'])) {
            $bill['status'] = $status['translation'];
        }
    }

    $bill['history'] = '<table>
                            <thead><th>Date</th><th>Action</th></thead>
                            <tbody>' . $bill['history'] . '</tbody>
                        </table>';

    if ($history_earlier) {
        $bill['history'] = '<button type="button" class="history-show-earlier">Show the '
            . $history_earlier . ' earlier actions</button>' . $bill['history']
            . '<script>
                $(".history-show-earlier").on("click", function() {
                    $("#status-history").addClass("show-earlier");
                    $(this).remove();
                });
            </script>';
    }

    $passed = '<div class="checkbox passed">✓</div>';
    $failed = '<div class="checkbox failed">✗</div>';
    $neither = '<div class="checkbox">☐</div>';
    $progress = Bill2::progress($bill['status_history']);
    $checkbox = fn(string $step): string => match ($progress[$step]) {
        'passed' => $passed,
        'failed' => $failed,
        default  => $neither,
    };
    $page_body .= '
	<div id="bill-progress">
		<h2>Progress</h2>
		<table>
			<tr class="alt">
				<td>' . $passed . '</td>
				<td class="text">Introduced</td>
			</tr>
			<tr>
				<td>' . $checkbox('committee') . '</td>
				<td class="text">Passed Committee</td>
			</tr>
			<tr class="alt">
				<td>';
    if (mb_substr($bill['number'], 0, 2) != 'SR') {
        $page_body .= $checkbox('house') . '</td>
					<td class="text">Passed House</td>
				</tr>
				<tr>
					<td>';
    }
    if (mb_substr($bill['number'], 0, 2) != 'HR') {
        $page_body .= $checkbox('senate') . '</td>
					<td class="text">Passed Senate</td>
                </tr>';
    }

    if ($bill['type'] != 'resolution') {
        $page_body .= '
            <tr class="alt">
            <td>';
        if (
            ((mb_substr($bill['number'], 0, 2) != 'HR') && (mb_substr($bill['number'], 0, 2) != 'SR'))
            && (mb_substr($bill['number'], 0, 2) != 'SJ') && (mb_substr($bill['number'], 0, 2) != 'HJ')
        ) {
            $page_body .= $checkbox('governor') . '</td>
                        <td class="text">Signed by Governor</td>
                    </tr>
                    <tr>
                        <td>' . $checkbox('law') . '</td>
                        <td class="text">Became Law</td>
                    </tr>';
        }
    }
    $page_body .= '
		</table>
		</div>';
}


// BILL SUMMARY
$page_body .= '<h2>Description</h2>
<p>' . $bill['summary'];

// Display a list of the sections of the Code of Virginia affected by this bill.
$code_sections = bill_sections($bill['id']);

if ($code_sections !== false) {
    // A section that isn't in the current Code (one the bill creates, or one since repealed or
    // renumbered) has nothing on vacode.org to link to.
    // Each link's tooltip (see the template's script) shows the section's catch line, and the
    // title, chapter, and so on, that it's in.
    $units = code_section_units(array_column($code_sections, 'section_number'));
    $cited = [];
    foreach ($code_sections as $section) {
        $number = '§&nbsp;' . htmlspecialchars($section['section_number']);
        if (!$section['in_code']) {
            $cited[] = '<span class="code" title="Not in the current Code of Virginia">' . $number . '</span>';
            continue;
        }
        $cited[] = code_section_link($section, $units[$section['section_number']] ?? [], $number);
    }
    $page_body .= ' <em>Amends ' . implode(', ', $cited)
        . ' of the <a href="https://vacode.org/">Code of Virginia</a>.';

    // A section that many others cite (often one that defines terms) changes them too.
    $most_cited = array_reduce($code_sections, static fn(?array $most, array $section): ?array
        => $section['cited_by'] > ($most['cited_by'] ?? 0) ? $section : $most);
    if ($most_cited !== null && $most_cited['cited_by'] >= RelatedBills::WIDELY_CITED) {
        $page_body .= ' Changes §&nbsp;' . htmlspecialchars($most_cited['section_number']) . ', which '
            . number_format($most_cited['cited_by']) . ' other sections cite.';
    }
    $page_body .= '</em>';
}

// Show a link to the view full text, but only if we *have* the full text.
if ($bill['word_count'] > 0) {
    $page_body .= ' <a href="/bill/' . $bill['year'] . '/' . mb_strtolower($bill['number']) . '/fulltext/">Read&nbsp;the&nbsp;Bill&nbsp;»</a></p>';
}

// If this became law, and established one new section of the Code, link to that law.
if (($bill['outcome'] ?? null) === 'passed') {
    $established = established_section((int) $bill['id']);
    if ($established !== null) {
        $number = $established['section_number'];
        $page_body .= '
        <p id="new-law">Read the law that this bill created: '
            . code_section_link(
                $established,
                code_section_units([$number])[$number] ?? [],
                '§&nbsp;' . htmlspecialchars($number) . ', '
                    . htmlspecialchars(html_entity_decode($established['catch_line'], ENT_QUOTES | ENT_HTML5, 'UTF-8'))
            ) . '</p>';
    }
}

/*
 * Show an anti-disinformation warning on vaccine bills.
 */
if (
        array_intersect(['vaccine', 'vaccines', 'COVID'], array_values((array)($bill['tags'] ?? [])))
        ||
        stripos($bill['summary'], ' vaccin') !== false
        ||
        stripos($bill['summary'], ' COVID') !== false
) {
    $page_body .= '<div id="disinformation">
        <h2>Looking for Vaccine Info?</h2>

        <p>When it comes to health, everyone wants reliable, up-to-date information. Immunize.org
        has information that can help answer questions you might have about vaccines.</p>

        <p><a href="https://www.vaccineinformation.org/>Go to VaccineInformation.org</a></p>

        <p>Richmond Sunlight prohibits comments that spread disinformation about COVID-19 or about
        vaccines. We will promptly delete any claims that COVID isn’t serious or spurious claims
        that vaccines are unsafe or ineffective.</p>
    </div>';
}

// If we have any notes about this bill.
if (!empty($bill['notes'])) {
    $page_body .= '
		<div id="notes">
		<h2>Notes</h2>
		' . $bill['notes'] . '
		</div>';
}

// If we have any fiscal impact statement summaries for this bill
// You're thinking "hey, what if there are notes AND fiscal impact summaries?" Well, that's not
// wrong, but there are currently no bills that have both of these things, so let's burn that
// bridge when we get to it.
elseif (!empty($impact_statements)) {
    $page_body .= '<div id="notes">
                    <h2>Notes</h2>';
    foreach ($impact_statements as $impact_statement) {
        if (isset($impact_statement['summary']) && $impact_statement['summary'] != '') {
            $page_body .= $impact_statement['summary'];
        }
    }
    $page_body .= '</div>';
}

/*
 * Include a placeholder for the legislator's statement about this bill. If they have one, we will
 * discover that while grabbing the Photosynthesis comments on the bill, and insert it then.
 */
$page_body .= '<!--legislator_statement-->';

// If this bill is no longer alive.
if (!empty($bill['outcome'])) {
    $page_body .= '
		<h2>Outcome</h2>';
    if ($bill['outcome'] == 'failed') {
        $page_body .= '
		<div class="bill-outcome failed">Bill Has Failed</div>';
    } elseif ($bill['outcome'] == 'passed') {
        $page_body .= '
		<div class="bill-outcome passed">Bill Has Passed</div>';
    }
}

// If this bill remains alive.
elseif (isset($statuses)) {
    $page_body .= '<h2>Status</h2>
	<p>';

    // If we have any status data, use that as the date of the last action. If not, just use
    // today's date, since that's better than nothing.
    if (!empty($bill['status_detail_date'])) {
        $page_body .= $bill['status_detail_date'] . ': ';
    } else {
        $page_body .= date('m/d/Y') . ': ';
    }

    // If this bill has become part of another bill, then that's its final status.
    if (!empty($bill['incorporated_into'])) {
        $page_body .= 'Merged into <a href="/bill/' . $bill['year'] . '/'
            . $bill['incorporated_into'] . '/">' . mb_strtoupper($bill['incorporated_into']) . '</a>';
    }

    // If it's assigned to a committee, but the committee has not yet acted on it, then we can
    // say that it's going to be voted on by that committee soon.
    elseif (
        !empty($bill['committee']) &&
        !in_array('passed senate', $statuses) &&
        !in_array('passed house', $statuses) &&
        !in_array('passed committee', $statuses) &&
        !in_array('failed committee', $statuses) &&
        !in_array('failed subcommittee', $statuses) &&
        !in_array('incorporated', $statuses)
    ) {
        $page_body .=
            'Awaiting a Vote in the <a href="/committee/' . $bill['committee_chamber'] . '/' . $bill['committee_shortname'] . '/">'
            . $bill['committee'] . '</a> Committee';
    } else {
        if (count($statuses) > 0) {
            $page_body .= explain_status(reset($statuses));
        } else {
            $page_body .= 'Introduced';
        }
    }
}

/*
 * List news articles about this bill, if there are any.
 */
if (!empty($bill['news'])) {
    $page_body .= '
        <h2 id="news">News Coverage</h2>' . NewsCards::html((array) $bill['news']);
}

/*
 * When a bill is brand-new, there's no history data. Only show the history section if we've got
 * history data.
 */
if (!empty($bill['history'])) {
    $page_body .= '
	<h2 id="history">History</h2>
	<div id="status-history">
		' . (!empty($bill['narrative']) ? '<div class="status-narrative">' . $bill['narrative'] . '
			<p class="status-narrative-note">Written automatically, by a language model, from the
			history below, which is the record. <a href="/about/site/#how-its-made">How this is
			made</a></p>
		</div>' : '') . '
		' . $bill['history'] . '
	</div>'
    // How current the history is: this session's bills are checked for changes often.
    . ($bill['session_id'] == SESSION_ID ? '
	<p class="status-narrative-note">Richmond Sunlight checks the
	<a href="https://lis.virginia.gov/">Legislative Information System</a> for changes to this history
	every ten minutes, from 6 a.m. to 11 p.m. <a href="/about/site/#data">More about the data</a></p>' : '');
}

/*
 * Upcoming hearings.
 */
$sql = 'SELECT DATE_FORMAT(dockets.date, "%m/%d/%Y") AS date, committees.name AS committee,
		committees.chamber, committees.meeting_time, committees_parent.name AS parent_committee,
		committees_parent.shortname AS parent_shortname, committees.shortname
		FROM dockets
		LEFT JOIN committees
			ON dockets.committee_id = committees.id
		LEFT JOIN committees AS committees_parent
			ON committees.parent_id = committees_parent.id
		WHERE
            dockets.bill_id=' . $bill['id'] . ' AND
            dockets.date > now() AND
            committees.date_ended IS NULL
		LIMIT 1';
$result = mysqli_query($GLOBALS['db'], $sql);
if (mysqli_num_rows($result) > 0) {
    $docket = mysqli_fetch_array($result);
    $docket = array_map(stripslashes_nullsafe(...), $docket);

    $page_body .= '
		<div class="docket">
			<h2>Hearing Scheduled</h2>
			This bill is scheduled to be heard in the ';
    if (!empty($docket['parent_committee'])) {
        $page_body .= '<a href="/committee/' . $docket['chamber'] . '/' . $docket['parent_shortname'] . '/">' . ucfirst($docket['chamber'])
                . ' ' . $docket['parent_committee'] . '</a>&rsquo;s ' . $docket['committee'] . ' subcommittee';
    } else {
        $page_body .= '<a href="/committee/' . $docket['chamber'] . '/' . $docket['shortname'] . '/">' . ucfirst($docket['chamber']) .
            ' ' . $docket['committee'] . '</a> committee';
    }
    $page_body .= ' on ' . $docket['date'] . '.';
    if (!empty($docket['meeting_time'])) {
        $page_body .= ' It meets on ' . $docket['meeting_time'] . '.';
    }
    $page_body .= '</div>';
}

$debug_timing['hearings retrieved'] = microtime(true);

/*
 * If places are mentioned in this bill, map them.
 */
if (isset($bill['places']) && (count($bill['places']) > 0)) {
    $page_body .= '
		<h2>Map</h2>
		<p>This bill mentions';

    $place_count = count($bill['places']);
    $i = 0;
    $localities = new Places();
    foreach ($bill['places'] as $place) {
        $place = (array) $place;
        $i++;

        // Link counties and cities to their pages.
        $locality = $localities->findByName($place['name']);
        $label = $locality === false ? htmlspecialchars($place['name'])
            : '<a href="/places/' . $locality['slug'] . '/">' . htmlspecialchars($locality['display_name']) . '</a>';

        if ($i == $place_count && $place_count > 1) {
            $page_body .= ' and ' . $label;
        } else {
            $page_body .= ' ' . $label;
            if ($i < $place_count && $place_count > 2) {
                $page_body .= ',';
            }
        }
    }
    $page_body .= '.</p>';

    // The map needs a Mapbox token, which development and testing may not have.
    if (MAPBOX_TOKEN !== '') {
        $markers = [];
        foreach ($bill['places'] as $place) {
            $markers[] = [(float) $place->longitude, (float) $place->latitude];
        }

        $html_head .= '<style>
            #map { height: 250px; width:100%; margin-bottom: 1.5em; }
        </style>
        <script>
            $(function() {
                whenMapNear("map", function() {
                    mapboxgl.accessToken = "' . MAPBOX_TOKEN . '";
                    var markers = ' . json_encode($markers) . ';

                    // Center the map between the places.
                    var lngs = markers.map(function(marker) { return marker[0]; });
                    var lats = markers.map(function(marker) { return marker[1]; });
                    var map = new mapboxgl.Map({
                        container: "map",
                        style: "mapbox://styles/mapbox/streets-v11",
                        center: [-78.57, 37.8],
                        zoom: 5
                    });

                    map.on("load", function() {
                        markers.forEach(function(marker) {
                            new mapboxgl.Marker().setLngLat(marker).addTo(map);
                        });
                        map.flyTo({
                            center: [
                                (Math.min.apply(null, lngs) + Math.max.apply(null, lngs)) / 2,
                                (Math.min.apply(null, lats) + Math.max.apply(null, lats)) / 2
                            ],
                            essential: true
                        });
                    });
                });
            });
        </script>';

        $page_body .= '<div id="map"></div>';
    }
}

if (($bill['video'] !== false) && (count($bill['video']) > 0)) {
    // Get the title of each video file, to say where each clip was recorded.
    $file_ids = array_unique(array_map(fn($clip) => (int) $clip->file_id, $bill['video']));
    $file_titles = [];
    $file_slugs = [];
    $result = mysqli_query($GLOBALS['db'], 'SELECT id, title, slug FROM files
        WHERE id IN (' . implode(',', $file_ids) . ')');
    if ($result) {
        while ($file = mysqli_fetch_assoc($result)) {
            $file_titles[$file['id']] = $file['title'];
            $file_slugs[$file['id']] = $file['slug'];
        }
    }

    $clips = [];
    $duration = 0;
    foreach ($bill['video'] as $clip) {
        $clip = (array) $clip;
        $clip['meeting'] = Video::meeting_label($file_titles[$clip['file_id']] ?? null, $clip['chamber']);
        $clip['slug'] = $file_slugs[$clip['file_id']] ?? null;
        $clip['transcript'] = Video::transcript_span((int) $clip['file_id'], $clip['start'], $clip['end']);
        $clips[] = $clip;
        $duration += $clip['duration'];
    }
    $clip_count = count($clips);

    $html_head .= '
		<script src="/js/clip-player.js?v=' . Page::asset_version() . '" defer></script>';

    // The clips are in order of date, but the one shown first is of the bill's patron, if any is.
    $default = Video::default_bill_clip($clips, (int) $bill['chief_patron_id']);
    $page_body .= '
	<section id="video" class="clip-player" aria-labelledby="video-heading">
		<h2 id="video-heading">Video</h2>
		<p>This bill was discussed in ' . ($clip_count === 1 ? 'one video clip' : $clip_count . ' video clips')
        . ', ' . str_replace(' ago', '', seconds_to_units($duration)) . ' in all.'
        . ($clip_count > 1 ? ' Choose a clip to watch it and follow along with its transcript.' : '')
        . '</p>

' . Video::player_html($clips[$default]) . '

		<ol class="clip-player-clips">';

    foreach ($clips as $i => $clip) {
        $number = $i + 1;
        $id = 'video-clip-' . $number;
        $page_body .= '
			<li class="clip-player-clip' . ($i === $default ? ' is-active' : '') . '" id="' . $id . '"
				data-src="' . htmlspecialchars($clip['path']) . '"
				data-start="' . $clip['start'] . '" data-end="' . $clip['end'] . '"
				data-poster="' . htmlspecialchars($clip['screenshot']) . '"
				data-captions="' . htmlspecialchars(Video::captions_url((int) $clip['file_id'], $clip['start'], $clip['end'])) . '"
				data-label="' . htmlspecialchars($clip['meeting'] . ', ' . date('F j, Y', strtotime($clip['date']))) . '">
				<h3>
					<button type="button" class="clip-player-select" aria-controls="' . $id . '-transcript"
						aria-expanded="' . ($i === $default ? 'true' : 'false') . '">
						' . ($clip_count > 1 ? '<span class="clip-player-number">Clip ' . $number . '</span>' : '') . '
						<span class="clip-player-meeting">' . htmlspecialchars($clip['meeting']) . '</span>
						<span class="clip-player-meta"><time datetime="' . htmlspecialchars($clip['date']) . '">'
                            . date('F j, Y', strtotime($clip['date'])) . '</time>
							· ' . Video::clock($clip['duration']) . '</span>
					</button>
				</h3>
				<div class="clip-player-transcript video-transcript" id="' . $id . '-transcript">';

        if (count($clip['transcript']) === 0) {
            $page_body .= '
					<p class="video-transcript-empty">There’s no transcript of this clip.</p>';
        } else {
            $page_body .= Video::transcript_html($clip['transcript'], $clip['start']);
        }

        if (!empty($clip['slug'])) {
            $page_body .= '
					<p class="video-transcript-source"><a href="'
                        . htmlspecialchars(Video::page_path($clip['slug'], max(0, $clip['start']))) . '">Watch the
					full recording of this meeting</a></p>';
        }
        $page_body .= '
				</div>
			</li>';
    }

    $page_body .= '
		</ol>
		<p class="clip-player-disclaimer">Transcripts are generated automatically from closed captions,
		and may contain errors.</p>
	</section>';
}


// DUPLICATES OF THIS BILL

if (isset($bill['duplicates'])) {
    $page_body .= '
	<div id="identical">
		<a name="identical"></a>
		<h2>Duplicate Bills</h2>
		<p>The following bills are identical to this one: ';

    // Iterate through the duplicates and display them as a list.
    $i = 0;
    foreach ($bill['duplicates'] as $duplicate) {
        $duplicate = (array) $duplicate;

        $page_body .= '<a href="/bill/' . $duplicate['year'] . '/' . $duplicate['number']
            . '/" class="bill">' . mb_strtoupper($duplicate['number']) . '</a> ('
            . $duplicate['year'] . ')';
        if ((count($bill['duplicates']) - 2) == $i) {
            $page_body .= ' and ';
        } elseif (count($bill['duplicates']) > ($i + 1)) {
            $page_body .= ', ';
        }
        $i++;
    }

    $page_body .= '.</p>
	</div>';
}

// Close the DIV that encloses bill metadata.
$page_body .= '
	</div>';

// BILL COMMENTS
$page_body .= '
    <div id="comments">
    <div id="comment-list">';

/*
 * Get any comments on this bill.
 */
if (MEMCACHED_SERVER != '') {
    $mc = new Memcached();
    $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
    $comments_raw = $mc->get('comments-' . $bill['id']);
    if ($mc->getResultCode() == Memcached::RES_SUCCESS) {
        $comments = unserialize($comments_raw);
    }
}

if (!isset($comments)) {
    $comm = new Comments();
    $comm->bill_id = $bill['id'];
    $comments = $comm->get();

    if (MEMCACHED_SERVER != '') {
        $mc->set('comments-' . $bill['id'], serialize($comments), (60 * 60 * 24 * 7));
    }
}

$debug_timing['comments retrieved'] = microtime(true);

/*
 * Make sure that we a) have comments, and b) that the variable doesn't equal FALSE. (We actually
 * store FALSE in Memcached, so that we can cache the fact that there are no comments.)
 */
if (isset($comments) && is_array($comments)) {
    $page_body .= '<h2>Comments</h2>';
    $i = 1;

    // Our two comments array keys are timestamps. Resort them and then reindex them.
    ksort($comments);
    $comments = array_values($comments);

    foreach ($comments as $comment) {
        // Provide an anchor tag for this comment.
        $page_body .= '<a name="comment-' . $i . '"></a>';

        // Start off the DIV that contains every comment.
        $page_body .= '<div class="comment';

        // If this is a comment posted by the legislator who introduced this bill, give it special
        // treatment
        if ($comment['representative_id'] === $bill['chief_patron_id']) {
            // If this is a comment, as opposed to a Photosynthesis bill note, then display it
            // inline with the other comments, but format it differently.
            if ($comment['type'] == 'comment') {
                $page_body .= ' legislator';

                // Replace the provided URL with the legislator's Richmond Sunlight page.
                $comment['url'] = 'https://www.richmondsunlight.com/legislator/'
                    . $bill['patron_shortname'] . '/';

                // Replace the provided name with the legislator's proper name.
                $comment['name'] = $bill['patron_name_formatted'];

                // Display the legislator's photograph.
                $badge = '<img src="/images/legislators/thumbnails/'
                    . $bill['patron_shortname'] . '.jpg" width="50" class="photo" />';
            }

            // If this is a Photosynthesis bill note, then display it on the page earlier, as a
            // statement by the legislator.
            if ($comment['type'] == 'photosynthesis') {
                $legislator_statement = '<h2>Legislator’s Statement</h2>';
                $legislator_statement .= $comment['comment'];

                $page_body = str_ireplace('<!--legislator_statement-->', $legislator_statement, $page_body);
            }
        }

        // If this comment is an editor's pick, apply a special style and add a note.
        elseif (($comment['editors_pick'] ?? '') == 'y') {
            $page_body .= ' editors-pick';
            $badge = '<div class="notice">Editor’s Pick</div>';
        }

        $page_body .= '">';

        // If we've got a badge to apply to this DIV (a photo, a label, whatever), now's the time.
        if (isset($badge)) {
            $page_body .= "\r\t\t\t" . $badge;
            // We don't want to retain this for subsequent comments.
            unset($badge);
        }

        // If this is a Photosynthesis comment, rather than a comment directly on the bill.
        if (isset($comment['type']) && ($comment['type'] == 'photosynthesis')) {
            $page_body .= '
			<a href="/portfolios/' . Portfolio::text($comment['hash']) . '/"><cite>' . Portfolio::text($comment['name']) . '</cite><strong>, tracking this bill in a portfolio</a>, notes</strong>:<br />';
        }

        // Otherwise, credit it as a comment.
        else {
            $page_body .= '
			<cite>' . (!empty($comment['url']) ? '<a href="' . $comment['url'] . '">' : '')
            . $comment['name'] . (!empty($comment['url']) ? '</a>' : '')
            . '</cite> <strong>writes</strong>:<br />';
        }

        // Include the comment itself, followed by the post time and the permalink.
        $page_body .= $comment['comment'] . '
			<div class="metadata">
				<span class="date">Posted ' . seconds_to_units(time() - $comment['timestamp']) . '.</span>
				<a href="#comment-' . $i . '" title="Permalink to this comment" class="permalink">#</a>
			</div>
		</div>';
        $i++;
    }
}

/*
 * End #comment-list
 */
$page_body .= '</div>';

$debug_timing['comments displayed'] = microtime(true);

// Only let the user add a new comment if this bill is from the current session and, if
// the session is over, if the bill has passed.
if (($bill['session_id'] == SESSION_ID)) {
    $page_body .= '
	<h2>Post a Public Comment About this Bill</h2>
	<form method="post" action="/process-comments.php" id="comment-form">
		<div class="comment-field"><input type="text" size="30" maxlength="50" name="comment[expiration_date]" id="expiration_date" value="' . (isset($user) ? $user['name'] : '') . '" required /> <label for="expiration_date"><strong>Name</strong> <small>required</small></label></div>
		<div class="comment-field"><input type="email" size="30" maxlength="50" name="comment[zip]" id="zip" value="' . (isset($user) ? $user['email'] : '') . '" required /> <label for="zip"><strong>Email</strong> <small>won’t be published, required</small></label></div>
		<div class="comment-field"><input type="url" size="30" maxlength="50" name="comment[age]" id="age" value="' . (isset($user) ? $user['url'] : '') . '" /> <label for="age"><strong>Website</strong> <small>if you have one</small></label></div>
		<div style="display: none;"><input type="text" size="2" maxlength="2" name="comment[state]" id="state" /> <label for="state">Leave this field empty</label><br /></div>
		<label for="comment"><strong>Comment</strong> <small>required</small></label><br />
		<textarea rows="16" cols="60" name="comment[comment]" id="comment" required></textarea><br />
		<small>(Limited HTML is OK: &lt;a&gt;, &lt;em&gt;, &lt;strong&gt;, &lt;s&gt)</small><br />';

    // Somebody logged in to an account they've registered can be emailed this bill's comments.
    // (process-comments.php subscribes nobody else: a commenter's email address could be anybody's.)
    if (isset($user) && logged_in('registered')) {
        $subscription = new CommentSubscription();
        $subscription->user_id = $user['id'];
        $subscription->bill_id = $bill['id'];

        // false, or the subscription's hash.
        $subscription_status = $subscription->is_subscribed();

        $debug_timing['subscription determined'] = microtime(true);

        if ($subscription_status === false) {
            $page_body .= '<input type="checkbox" value="y" name="comment[subscribe]"'
            . ' id="subscribe" /> <label for="subscribe"><strong>Subscribe</strong> <small>get future'
            . ' comments by email</small></label><br />';
        } else {
            $page_body .= '<strong>You are subscribed</strong> to be emailed future comments
                on this bill. <a href="/unsubscribe/' . $subscription_status . '/">Unsubscribe?</a><br />';
        }
    }

    $page_body .= '
            <input type="hidden" name="comment[bill_id]" id="bill_id" value="' . $bill['id'] . '" />
            ' . $csrf_field . '
            <input type="submit" name="submit" id="comment-submit" value="Submit" />
            <div id="comment-error" style="background-color: pink; border: 3px solid black; padding: 1em; display: none; margin: 2em 0;"></div>
        </form>
        <script>
            $(document).ready(function() {
                $("#comment-submit").click(function( event ) {

                    // Stop the form from submitting normally.
                    event.preventDefault();

                    // Disable the submit button to prevent double-posting.
                    var $submitBtn = $(this);
                    $submitBtn.prop("disabled", true);

                    // Get the form values.
                    var expiration_date = $("#expiration_date").val(),
                        zip = $("#zip").val(),
                        age = $("#age").val(),
                        comment = $("#comment").val(),
                        bill_id = $("#bill_id").val(),
                        subscribe = $("#subscribe").is(":checked") ? "y" : "";

                    var posting = $.post(
                        "/process-comments.php",
                        {
                            expiration_date: expiration_date, zip: zip, age: age, bill_id: bill_id, subscribe: subscribe, comment: comment,
                            csrf_token: $("#comment-form input[name=csrf_token]").val() || ""
                        },
                        null,
                        "json"
                    );

                    // If the posting was successful.
                    posting.done(function( data ) {

                        // Append the comment to the list
                        $( "#comment-list" ).append(
                            "<a name=comment-new></a><div class=comment id=newcomment><cite><a href=" + age + ">" + expiration_date + "</a></cite> <strong>writes</strong>:<br /><p>" + comment + "</p><div class=metadata><span class=date>Posted 1 second ago.</span></div></div>"
                        );

                        // Clear out the comment field
                        $("#comment").val("");

                        // Scroll to the new comment
                        var commentAnchor = $("a[name=\'comment-new\']");
                        $("html,body").animate({scrollTop: commentAnchor.offset().top},"slow");

                        // Flash and fade the comment
                        $("#newcomment").fadeIn(200).fadeOut(200).fadeIn(200).fadeOut(200).fadeIn(200);

                        // Re-enable the submit button.
                        $submitBtn.prop("disabled", false);

                    });

                    // If the posting failed.
                    posting.fail(function( data ) {
                        var response = data.responseJSON || {};
                        var errorMessage = response.error || data.responseText || "Comment failed.";

                        // Display the error in the error field.
                        $( "#comment-error" ).empty().append( errorMessage );
                        $( "#comment-error" ).show();

                        // Re-enable the submit button so they can try again.
                        $submitBtn.prop("disabled", false);

                    });

                });
            });
        </script>';
}

$page_body .= '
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
] as $prop) {
    if (isset(${$prop})) {
        $page->{$prop} = ${$prop};
    }
}
$page->description = $bill_description;
$debug_timing['contents prepped for output'] = microtime(true);
$page->process();

$debug_timing['contents sent for output'] = microtime(true);

/*
 * Show me debugging information.
 */
if (isset($user) && ($user['id'] == '5059')) {
    echo '<div style="background-color: white; width: 200px; border: 1px solid #000; padding: 5px;
			font-size: .75em; text-align: left; opacity: .8; position: absolute; right: 0; top: 0;">
		<table>';
    $start_time = reset($debug_timing);
    $cumulative_time = 0;

    foreach ($debug_timing as $description => $time) {
        if ($description == 'start') {
            continue;
        }

        $time = $time - $start_time;
        echo '
			<tr>
				<td>' . $description . '</td>
				<td>' . round(($time - $cumulative_time), 3) . '</td>
			</tr>';
        $cumulative_time = $time;
    }

    echo '<tr><td>Total</td><td>' . round(microtime(true) - $start_time, 3) . '</td></tr>';

    echo '</table></div>';
}

// Record the view count after output, so it doesn't block page rendering.
if (!$is_bot && filter_var($_SERVER['REMOTE_ADDR'], FILTER_VALIDATE_IP)) {
    $sql = 'INSERT INTO bills_views
            SET bill_id = ' . $bill['id'] . ', ip="' . $_SERVER['REMOTE_ADDR'] . '"';
    if (isset($user) && !empty($user['id'])) {
        $sql .= ', user_id = ' . $user['id'];
    }
    mysqli_query($GLOBALS['db'], $sql);
}
