<?php

###
# Unsubscribe
#
# PURPOSE
# Stops email about a bill's comments, from the link in each message (/unsubscribe/{hash}/), or
# from the bill's page. Following the link asks; the button (a POST) stops it. (A mail program's
# link checker could follow the link; it won't press the button.) Mail programs' one-click
# unsubscribing (the message's List-Unsubscribe-Post header) is a POST to the same address, so it
# stops it at once. It stops email about that bill only.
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

# PAGE METADATA
$page_title = 'Unsubscribe';
$site_section = '';

# The link's hash is the subscription's. Nothing else is needed to end it: the link is in the
# messages sent to its subscriber.
$hash = (string) ($_GET['hash'] ?? '');
$subscription = CommentSubscription::find($hash);

if ($subscription === null) {
    http_response_code(404);
    $page_body = '<p>Sorry, but that unsubscribe link doesn’t work. Perhaps you’ve already unsubscribed.</p>';
} else {
    $bill = mb_strtoupper((string) $subscription['number']);
    $link = '<a href="/bill/' . (int) $subscription['year'] . '/' . htmlspecialchars(mb_strtolower((string) $subscription['number'])) . '/">'
        . htmlspecialchars($bill) . '</a>';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $unsubscribe = new CommentSubscription();
        $unsubscribe->hash = $subscription['hash'];
        $unsubscribe->delete();

        $page_body = '<div id="messages" class="updated">You won’t get any more email about comments on '
            . htmlspecialchars($bill) . '.</div>
            <p>To get them again, check “Subscribe” when you next comment on ' . $link . '.</p>';
    } else {
        $page_body = '<form method="post" action="/unsubscribe/' . htmlspecialchars($subscription['hash']) . '/" id="unsubscribe">
                <p>Stop emailing you the comments on ' . $link . '?</p>
                <input type="submit" value="Stop emailing me" />
            </form>';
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
