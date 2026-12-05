<?php

###
# Create a Portfolio
#
# PURPOSE
# The forms for creating a portfolio, normal or smart, on a page of their own, for browsers that
# can't show them in their dialog on /portfolios/ (see PortfolioView::create_link()). They post to
# process-actions.php, which goes to the new portfolio on /portfolios/, or comes back here to say
# what was wrong.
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
$page_title = 'Portfolios » Create a Portfolio';
$site_section = 'photosynthesis';

# ADDITIONAL HTML HEADERS
# The forms are checked before they're sent (and again when they're saved).
$html_head = '<link rel="stylesheet" href="/css/photosynthesis.css" />
<script src="/js/portfolio-form.js" defer></script>';

# INITIALIZE SESSION
resume_session();

# Anybody with an account can keep portfolios. Everybody else is asked to log in (or make one).
$user = @get_user();
if (@logged_in() === false || !Portfolio::can_use($user)) {
    header('Location: ' . SITE_BASE_URL . '/account/login/?return_uri=' . urlencode($_SERVER['REQUEST_URI']));
    exit;
}

# Why the last try failed, if it did (see process-actions.php), and the forms.
$page_body = '';
if (!empty($_SESSION['photosynthesis_error'])) {
    $page_body = '<div id="messages" class="errors">' . Portfolio::text($_SESSION['photosynthesis_error']) . '</div>';
    unset($_SESSION['photosynthesis_error']);
}
$page_body .= PortfolioView::create_forms();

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
