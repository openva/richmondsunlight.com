<?php

// Figure out if this is running in Docker
if (file_exists('/.dockerenv')) {
    $url_prefix = 'http://rs_web';
} elseif (is_readable('/proc/1/cgroup') && str_contains(file_get_contents('/proc/1/cgroup'), '/docker/')) {
    $url_prefix = 'http://rs_web';
} else {
    $url_prefix = 'http://localhost:8000';
}

$failures = [];

// The admin pages' Basic Auth login in Docker (deploy/docker-setup-site.sh).
const ADMIN_AUTH = 'admin:password123';

echo 'Running front end tests...' . "\n";

// Each page: its URL, the HTTP status it should have, and any of: a string (or strings) its reply
// must contain; the content_type it must be; what its body starts_with; its min_bytes; and auth,
// the Basic Auth login to request it with.
$pages =
[
    [
        'url' => '/search/?q=learning&year=2025',
        'http_status' => '200',
        'string' => 'HB41',
    ],
    // With excerpts, though some of the bills found have no summary to excerpt, which would crash
    // searchd (and the next search with it) if it were asked to.
    [
        'url' => '/search/?q=tax&year=',
        'http_status' => '200',
        'strings' => ['results found', '<strong>tax'],
    ],
    [
        'url' => '/search/suggest/?q=deeds',
        'http_status' => '200',
        'string' => '/legislator/rcdeeds/',
    ],
    [
        'url' => '/search/?q=nosuchresult',
        'http_status' => '200',
        'string' => '0 results found',
    ],
    [
        'url' => '/',
        'http_status' => '200',
        'string' => 'Welcome to Richmond Sunlight',
    ],
    [
        'url' => '/bills/',
        'http_status' => '200',
        'strings' => ['bills found'],
    ],
    [
        'url' => '/bills/2025/',
        'http_status' => '200',
        'string' => 'SB305',
    ],
    [
        'url' => '/bills/2025/1/',
        'http_status' => '200',
        'string' => 'No bills',
    ],
    [
        'url' => '/bills/tags/civics/',
        'http_status' => '200',
        'string' => 'bills found',
    ],
    [
        'url' => '/bill/2025/hb0/',
        'http_status' => '404',
    ],
    [
        'url' => '/bill/2025/hb10223/',
        'http_status' => '404',
    ],
    [
        'url' => '/bill/2025/hb2049/',
        'http_status' => '200',
        'string' => 'Retail Sales and Use Tax',
    ],
    [
        'url' => '/bill/2025/hb2049/history/',
        'http_status' => '200',
        'string' => 'Placed on Finance Agenda',
    ],
    [
        'url' => '/bill/2026/hb217/',
        'http_status' => '200',
        'string' => 'Fiscal Impact Statement (Virginia Criminal Sentencing Commission)',
    ],
    [
        'url' => '/day/2026-01-26/',
        'http_status' => '200',
        'string' => 'State-facilitated IRA savings program',
    ],
    [
        'url' => '/bill/2025/sb738/',
        'http_status' => '200',
        'string' => 'cell phone usage policy',
    ],
    [
        'url' => '/bill/2025/sb738/s04v533/',
        'http_status' => '200',
        'string' => 'vote passed 9-6',
    ],
    [
        'url' => '/bills/introduced/1000/',
        'http_status' => '200',
        'string' => 'food allergy',
    ],
    [
        'url' => '/bills/activity/1000/',
        'http_status' => '200',
        'string' => 'Senate substitute rejected',
    ],
    [
        'url' => '/legislators/',
        'http_status' => '200',
        'strings' =>
            ['Charlottesville', 'Richmond', 'Virginia Beach', 'Norfolk'],
    ],
    [
        'url' => '/legislator/rcdeeds/',
        'http_status' => '200',
        'strings' =>
            ['Sen. Creigh Deeds', 'Democrat', 'District 11', 'Charlottesville'],
    ],
    [
        'url' => '/legislator/rlware/',
        'http_status' => '200',
        'strings' => ['Powhatan', 'January 1998', 'DelLWare&#064;house.virginia.gov']
    ],
    [
        'url' => '/legislator/jondoe/',
        'http_status' => '404',
    ],
    [
        'url' => '/portfolios/organizations/',
        'http_status' => '200',
        'string' => '',
    ],
    [
        'url' => '/downloads/',
        'http_status' => '200',
        'string' => 'Metadata',
    ],
    [
        'url' => '/day/2025-01-13/',
        'http_status' => '200',
        'strings' => ['Neurological Injury', 'Zoning'],
    ],
    [
        'url' => '/day/2025-01-32/',
        'http_status' => '404',
    ],
    // The schedule is now each day's page.
    [
        'url' => '/schedule/2025/01/13/',
        'http_status' => '301',
    ],
    [
        'url' => '/schedule/',
        'http_status' => '302',
    ],
    [
        'url' => '/day/next/',
        'http_status' => '302',
    ],
    [
        'url' => '/account/register/',
        'http_status' => '200',
        'strings' => ['Create Your Account', 'Password', 'E-Mail'],
    ],
    [
        'url' => '/search/',
        'http_status' => '200',
        'string' => '',
    ],
    [
        'url' => '/committees/',
        'http_status' => '200',
        'strings' => ['Appropriations', 'Education', 'Welfare', 'Courts of Justice'],
    ],
    [
        'url' => '/committee/house/appropriations/',
        'http_status' => '200',
        'strings' => ['House Appropriations Committee', 'Transportation', 'Higher Education'],
    ],
    [
        'url' => '/committee/house/nosuchcommittee/',
        'http_status' => '404',
    ],
    [
        'url' => '/statistics/',
        'http_status' => '200',
        'strings' => ['Bills Introduced Daily', 'Top 10 Bill Filers', 'Top 10 Most-Viewed Bills'],
    ],
    [
        'url' => '/bill/2025/hb2049/fulltext/',
        'http_status' => '200',
        'string' => 'Artificial or propane gas',
    ],
    [
        'url' => '/bill/2025/hb2049/history/',
        'http_status' => '200',
        'string' => 'Placed on Finance Agenda',
    ],
    [
        'url' => '/your-legislators/',
        'http_status' => '200',
        'string' => 'Your Legislators',
    ],
    [
        'url' => '/about/',
        'http_status' => '200',
        'string' => 'About the General Assembly',
    ],
    [
        'url' => '/about/site/',
        'http_status' => '200',
        'string' => 'About the Site',
    ],
    [
        'url' => '/about/api/',
        'http_status' => '200',
        'string' => 'API',
    ],
    [
        'url' => '/about/rss/',
        'http_status' => '200',
        'string' => 'About Subscriptions',
    ],
    [
        'url' => '/contact/',
        'http_status' => '200',
        'string' => 'Contact',
    ],
    [
        'url' => '/about/tos/',
        'http_status' => '200',
        'string' => 'Terms of Service',
    ],
    [
        'url' => '/nosuchpage/',
        'http_status' => '404',
    ],
    // A legislator's votes in a year. (The fixtures have none, so CI's page has only this, and not
    // the list, nor the link to its spreadsheet.)
    [
        'url' => '/legislator/rcdeeds/votes/2025/',
        'http_status' => '200',
        'string' => 'Sen. Creigh Deeds’s 2025 Voting Record',
    ],
    [
        'url' => '/legislator/jondoe/votes/2025/',
        'http_status' => '404',
    ],
    // A video's captions (deploy/mysql/video-minutes-fixtures.sql).
    [
        'url' => '/video/b334/captions.vtt',
        'http_status' => '200',
        'content_type' => 'text/vtt',
        'starts_with' => 'WEBVTT',
        'string' => 'Come to order.',
    ],
    [
        'url' => '/video/zzzz/captions.vtt',
        'http_status' => '404',
    ],
    // A bill's preview image, for links to it shared elsewhere (BillPreviewImage).
    [
        'url' => '/bill/2025/hb41/preview.png',
        'http_status' => '200',
        'content_type' => 'image/png',
        'starts_with' => "\x89PNG\r\n\x1a\n",
        'min_bytes' => 10000,
    ],
    [
        'url' => '/bill/2025/hb99999/preview.png',
        'http_status' => '404',
    ],
    // Bills recommended for somebody, which a visitor who isn't logged in is sent away from.
    [
        'url' => '/recommended-bills/',
        'http_status' => '302',
    ],
    // The admin pages, which need the login.
    [
        'url' => '/admin/',
        'http_status' => '401',
    ],
    [
        'url' => '/admin/',
        'http_status' => '200',
        'auth' => ADMIN_AUTH,
        'string' => 'Dashboard',
    ],
    [
        'url' => '/admin/day-highlights.php?date=2026-01-26',
        'http_status' => '401',
    ],
    [
        'url' => '/admin/day-highlights.php?date=2026-01-26',
        'http_status' => '200',
        'auth' => ADMIN_AUTH,
        'string' => 'Highlights of 2026-01-26',
    ],
    [
        'url' => '/admin/comments/',
        'http_status' => '401',
    ],
    [
        'url' => '/admin/comments/',
        'http_status' => '200',
        'auth' => ADMIN_AUTH,
        'string' => 'Edit Comments',
    ],
    [
        'url' => '/admin/tag.php',
        'http_status' => '401',
    ],
    // (Tagging needs a session, too.)
    [
        'url' => '/admin/tag.php',
        'http_status' => '200',
        'auth' => ADMIN_AUTH,
        'string' => 'Please log in before using this.',
    ],
];

/**
 * Iterate through the list of pages, testing each
 */
foreach ($pages as $page) {
    $ch = curl_init($url_prefix . $page['url']);
    curl_setopt($ch, CURLOPT_HEADER, 1);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    if (!empty($page['auth'])) {
        curl_setopt($ch, CURLOPT_USERPWD, $page['auth']);
    }
    $content = curl_exec($ch);

    // A page that can't be reached fails.
    if (curl_errno($ch)) {
        $failures[] = ['page' => $page, 'error' => ['request' => curl_error($ch)]];
        echo '❌ '  . $page['url'] . "\n";
        continue;
    }

    $http_status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $body = substr($content, curl_getinfo($ch, CURLINFO_HEADER_SIZE));
    $content_type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);

    if (!empty($page['http_status']) && $page['http_status'] != $http_status) {
        $failures[] = ['page' => $page, 'error' => ['http_status' => $http_status]];
        echo '❌ '  . $page['url'] . "\n";
        continue;
    }

    if (!empty($page['content_type']) && stripos($content_type, $page['content_type']) !== 0) {
        $failures[] = ['page' => $page, 'error' => ['content_type' => $content_type]];
        echo '❌ '  . $page['url'] . "\n";
        continue;
    }

    if (!empty($page['starts_with']) && !str_starts_with($body, $page['starts_with'])) {
        $failures[] = ['page' => $page, 'error' => ['starts_with' => json_encode(substr($body, 0, 20))]];
        echo '❌ '  . $page['url'] . "\n";
        continue;
    }

    if (!empty($page['min_bytes']) && strlen($body) < $page['min_bytes']) {
        $failures[] = ['page' => $page, 'error' => ['min_bytes' => strlen($body)]];
        echo '❌ '  . $page['url'] . "\n";
        continue;
    }

    if (!empty($page['string'])) {
        if (stristr($content, $page['string']) === false) {
            $failures[] = ['page' => $page, 'error' => ['string' => false]];
            echo '❌ '  . $page['url'] . "\n";
            continue;
        }
    }

    if (!empty($page['strings']) && is_array($page['strings'])) {
        $missing = [];
        foreach ($page['strings'] as $needle) {
            if (stristr($content, $needle) === false) {
                $missing[] = $needle;
            }
        }
        if (!empty($missing)) {
            $failures[] = ['page' => $page, 'error' => ['strings' => $missing]];
            echo '❌ '  . $page['url'] . "\n";
            continue;
        }
    }

    echo '✅ '  . $page['url'] . (!empty($page['auth']) ? ' (logged in)' : '') . "\n";
}

if (count($failures) > 0) {
    echo 'Page scan failed with ' . count($failures) . ' errors' . ":\n\n";

    foreach ($failures as $failure) {
        echo '* ' . $failure['page']['url'] . ' returned ';
        foreach ($failure['error'] as $key => $value) {
            if ($key == 'string') {
                $value = 'nothing that matched';
            }
            if ($key == 'strings' && is_array($value)) {
                $value = 'missing: ' . implode(', ', $value);
                $expected = 'expected all: ' . implode(', ', $failure['page']['strings']);
                echo $value . ' (' . $expected . ')';
                continue;
            }
            echo $value . ' for ' . $key . (isset($failure['page'][$key]) ? ' instead of ' . json_encode($failure['page'][$key]) : '');
        }
        echo "\n";
    }
    exit(1);
}

echo 'Tested ' . count($pages) . ' URLs, no errors found.' . "\n";
exit(0);
