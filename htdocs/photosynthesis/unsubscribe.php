<?php

###
# Photosynthesis Unsubscribe
#
# PURPOSE
# Stops portfolio email, from the link at the bottom of each message
# (/portfolios/unsubscribe/{unsub_hash}/). Following the link asks; the button (a POST) stops
# it. Mail programs' one-click unsubscribing (the message's List-Unsubscribe-Post header) is a POST
# to the same address, so it stops it at once. It sets each of the user's portfolios to send no
# email; editing a portfolio turns it back on for that one.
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
$page_title = 'Portfolios » Unsubscribe';
$site_section = 'photosynthesis';

# The link's hash is the user's dashboard_user_data.unsub_hash. Nothing else is needed to stop
# their email: the link is in the messages sent to them.
$hash = (string) ($_GET['hash'] ?? '');
$subscribed = PortfolioDigest::subscribed($hash);

if ($subscribed === null) {
    http_response_code(404);
    $page_body = '<p>Sorry, but that unsubscribe link doesn’t work. To stop getting email about a
        portfolio, edit it on <a href="/portfolios/">your portfolios</a> page, and choose “No email.”</p>';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    PortfolioDigest::unsubscribe($hash);
    $page_body = '<div id="messages" class="updated">You won’t get any more email about your portfolios.</div>
        <p>If you change your mind, edit a portfolio on <a href="/portfolios/">your portfolios</a>
        page, and choose to get email about it.</p>';
} elseif ($subscribed === false) {
    $page_body = '<p>You’re already unsubscribed: you don’t get email about any of your portfolios.
        To get some, edit a portfolio on <a href="/portfolios/">your portfolios</a> page, and choose
        to get email about it.</p>';
} else {
    $page_body = '<form method="post" action="/portfolios/unsubscribe/' . htmlspecialchars($hash) . '/" id="unsubscribe">
            <p>Stop sending you email about your portfolios? (You can turn it back on for any of
            them, by editing it.)</p>
            <input type="submit" value="Stop sending me email" />
        </form>';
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
