<?php

###
# Daily Email
#
# PURPOSE
# Signing up for the daily email (see includes/class.DailyEmail.php), confirming it, and
# unsubscribing from it:
#
# /day/email/                          The signup form (also in the day pages' sidebar), which posts
#                                      here.
# /day/email/confirm/{hash}/     The link in the confirmation email.
# /day/email/unsubscribe/{hash}/ The link in each daily email, which unsubscribes at once. Its
#                                      page offers to undo that. Mail programs' one-click
#                                      unsubscribing (the List-Unsubscribe-Post header) is a POST to
#                                      the same address, which unsubscribes too.
#
###

# INCLUDES
include_once 'includes/settings.inc.php';
include_once 'vendor/autoload.php';

$database = new Database();
$database->connect_mysqli();

# INITIALIZE SESSION
# Only to see whether the visitor is logged in; this doesn't start a session for anybody else.
resume_session();

# PAGE METADATA
$page_title = 'Get Each Day by Email';
$site_section = '';

$now = new DateTimeImmutable();
$confirm = (string) ($_GET['confirm'] ?? '');
$unsubscribe = (string) ($_GET['unsubscribe'] ?? '');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';

$latest = '<p><a href="/day/latest/">See the most recent day</a>.</p>';

if ($confirm !== '') {
    $result = DailyEmail::confirm($confirm, $now);
    if ($result === 'confirmed' || $result === 'already') {
        $page_body = '<div id="messages" class="updated">Your email address has been confirmed.</div>
            <p>You’ll now get the daily email: each evening that the General Assembly meets, an email
            about what it did that day. Each one has a link to unsubscribe.</p>' . $latest;
    } else {
        if ($result === 'invalid') {
            http_response_code(404);
        }
        $page_body = '<p>Sorry, but that confirmation link ' . ($result === 'expired' ? 'has expired' : 'doesn’t work')
            . '. To get the daily email, sign up again, and we’ll send you a new one.</p>'
            . DailyEmail::signup_form();
    }
} elseif ($unsubscribe !== '') {
    $subscribed = DailyEmail::subscribed($unsubscribe);
    if ($subscribed === null) {
        http_response_code(404);
        $page_body = '<p>Sorry, but that unsubscribe link doesn’t work.</p>';
    } elseif ($post && isset($_POST['resubscribe'])) {
        DailyEmail::resubscribe($unsubscribe);
        $page_body = '<div id="messages" class="updated">You’re signed up again.</div>
            <p>You’ll get the daily email each evening that the General Assembly meets.</p>' . $latest;
    } else {
        DailyEmail::unsubscribe($unsubscribe);
        $page_body = '<div id="messages" class="updated">You’ve been unsubscribed, and won’t get the daily email any more.</div>
            <form method="post" action="' . DailyEmail::PATH . 'unsubscribe/' . htmlspecialchars($unsubscribe) . '/">
                <p>Did you mean to? If not, you can keep getting it.</p>
                <input type="hidden" name="resubscribe" value="1" />
                <input type="submit" value="Keep sending me the daily email" />
            </form>';
    }
} elseif ($post) {
    $email = trim((string) ($_POST['email'] ?? ''));
    $user = null;
    if (logged_in('registered')) {
        $user = get_user() ?: null;
    }

    if (!empty($_POST[DailyEmail::HONEYPOT])) {
        // A bot: tell it what it wants to hear, and do nothing.
        $result = 'confirm';
    } elseif (!same_site_request()) {
        $result = 'resubmit';
    } elseif (!DailyEmail::ip_allowed((string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
        $result = 'limited';
    } else {
        $result = DailyEmail::subscribe($email, $user, new PhpMailerMailer(), $now);
    }

    if ($result === 'subscribed') {
        $page_body = '<div id="messages" class="updated">You’re signed up.</div>
            <p>You’ll get the daily email, at ' . htmlspecialchars($email) . ', each evening that the
            General Assembly meets. Each one has a link to unsubscribe.</p>' . $latest;
    } elseif ($result === 'confirm') {
        $page_body = '<div id="messages" class="updated">Check your email.</div>
            <p>We’ve sent a message to ' . htmlspecialchars($email) . '. Follow the link in it to confirm
            your address, and you’ll start getting the daily email. (If it isn’t there in a few
            minutes, check your spam folder.)</p>' . $latest;
    } else {
        $messages = [
            'invalid' => 'That doesn’t look like an email address. Please try again.',
            'failed' => 'Sorry, but we couldn’t send you a confirmation email just now. Please try again in a little while.',
            'limited' => 'Sorry, but too many signups have come from your network in the past hour. Please try again later.',
            'resubmit' => 'Sorry, something went wrong. Please try again.',
        ];
        $page_body = '<div id="messages" class="errors">' . $messages[$result] . '</div>' . DailyEmail::signup_form();
    }
} else {
    $page_body = '<p>Each evening that the General Assembly meets, get an email about what it did that
        day: an account of what mattered, and the day’s highlights, with links to everything else.
        It’s what’s on each <a href="/day/latest/">day’s page</a>.</p>' . DailyEmail::signup_form();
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
    'body_tag',
] as $prop) {
    if (isset(${$prop})) {
        $page->{$prop} = ${$prop};
    }
}
$page->process();
