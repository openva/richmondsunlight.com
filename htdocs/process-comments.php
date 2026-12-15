<?php

###
# Accept Comments via Ajax
#
# PURPOSE
# Receives POSTed comments and adds them to the database, determining
# whether they're likely to be spam or require authentication.
#
# NOTES
# The elements of the array are deliberately given misleading names
# in order to catch spammers.  These are renamed promptly, but incoming
# data will be named oddly.
#
###

/*
 * Set up JSON-based error handling
 */
ini_set('display_errors', '0');
error_reporting(E_ALL);

// Convert any warning/notice/fatal into a clean JSON error and exit
set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    // Respect @-suppression
    if (!(error_reporting() & $errno)) {
        return false;
    }
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Server error.']);
    exit();
});

register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Server error.']);
    }
});

# INCLUDES
# Include any files or libraries that are necessary for this specific
# page to function.
include_once 'settings.inc.php';
include_once 'vendor/autoload.php';

# DECLARATIVE FUNCTIONS
# Run those functions that are necessary prior to loading this specific
# page.
$database = new Database();
$database->connect_mysqli();

# INITIALIZE SESSION
session_start();

# LOCALIZE VARIABLES
$comment = [];
$comment['comment']     = $_POST['comment'] ?? '';
$comment['bill_id']     = $_POST['bill_id'] ?? '';
$comment['subscribe']   = $_POST['subscribe'] ?? '';

# RENAME VARIABLES
# These had faux names to deter spammers.  Give them proper names.
$comment['name']    = $_POST['expiration_date'] ?? '';
$comment['email']   = $_POST['zip'] ?? '';
$comment['url']     = $_POST['age'] ?? '';

# CHECK FOR SPAMMERS
# If any of these form fields have obviously been filled out based on the
# field name, rather than the label, reject them as spam.  If the bait
# field (state) has been filled out, reject the comment as spam.
if (preg_match("#([0-9]{2})/([0-9]{2})#D", $comment['name'])) {
    exit();
}
if (preg_match("/([0-9]{6})/", $comment['name'])) {
    exit();
}
if ((mb_strlen($comment['email']) == 5) && (preg_match("/([0-9]{5})/D", $comment['email']))) {
    exit();
}
if ((mb_strlen($comment['email']) == 5) && (preg_match("/([0-9]{5})-([0-9]{4})/D", $comment['email']))) {
    exit();
}
if (isset($comment['age']) && preg_match("/([0-9]{2})/D", $comment['age'])) {
    exit();
}
if (!empty($_POST['state'] ?? '')) {
    exit();
}
$user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
if (mb_strlen($user_agent) <= 1) {
    exit();
}
if (mb_stristr($user_agent, 'curl') === true) {
    exit();
}
if (mb_stristr($user_agent, 'Wget') === true) {
    exit();
}

# It's spam if there are spammy strings in the body, and also any links.
$spam_strings = ['ciprofloxacin', 'viagra', 'cialis', ' topiramate', 'propecia',
    'levitra', 'priligy', 'clomid', 'zithromax', 'azithromycin', 'kamagra', 'celebrex',
    'prednizone', ' sildenafil', 'tadalafil', 'accutane', 'tadalafil', 'topamax', 'amoxicillin',
    '[/URL]', 'stolen bitcoin', 'bitcoin wallet', 'cryptocurrency scam', 'bitcoin recovery',
    'telegram', 'whatsapp' ,'recover', 'Craker'];
foreach ($spam_strings as $spam_string) {
    if (mb_stristr($comment['comment'], $spam_string) !== false) {
        exit();
    }
}

# We don't allow comments from Fairfax County Public Schools, because 99% of the comments from
# there are garbage, and 75% of garbage comments come from there.
$remote_addr = $_SERVER['REMOTE_ADDR'] ?? '';
if ($remote_addr == '151.188.97.205') {
    echo '<p>We do not allow comments from Fairfax County Public Schools, because it means that
    every time a teacher has a class go to the website on their computers, the site is temporarily
    drowned in garbage comments. Maybe <em>you</em> just tried to post a reasonable comment, but
    I assure you that your classmates are attempting nothing of the sort.</p>';
    exit();
}

# See if the user is logged in and, if so, save their user data.
$user = @get_user();

# CLEAN UP THE DATA
$comment = array_map(trim(...), $comment);
// What's left is made safe wherever it's shown (Comments::html()), since strip_tags() keeps attributes.
$comment['comment'] = strip_tags($comment['comment'], '<a><em><strong><i><b><s><blockquote>');

$comment['bill_id'] = filter_var($comment['bill_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($comment['bill_id'] === false) {
    header('HTTP/1.0 400 Bad Request');
    $message = ['error' => 'No bill provided.'];
    echo json_encode($message);
    exit();
}

if (empty($comment['comment'])) {
    header('HTTP/1.0 500 Internal Server Error');
    $message = ['error' => 'No comment provided.'];
    echo json_encode($message);
    exit();
}

if (empty($comment['name'])) {
    header('HTTP/1.0 500 Internal Server Error');
    $message = ['error' => 'No name provided.'];
    echo json_encode($message);
    exit();
}

if (empty($comment['email'])) {
    header('HTTP/1.0 500 Internal Server Error');
    $message = ['error' => 'No email address provided.'];
    echo json_encode($message);
    exit();
}

if (filter_var($comment['email'], FILTER_VALIDATE_EMAIL) === false) {
    header('HTTP/1.0 500 Internal Server Error');
    $message = ['error' => 'Invalid email address.'];
    echo json_encode($message);
    exit();
}

# Validate any provided URL, and silently drop it if it's invalid.
if (!empty($comment['url'])) {
    # If we've got content, but no schema, prepend that.
    if (!mb_stristr($comment['url'], 'http://') && !mb_stristr($comment['url'], 'https://')) {
        # If there's an at sign in there, then somebody has entered their e-mail address as
        # their URL.
        if (mb_strstr($comment['url'], '@')) {
            $comment['email'] = $comment['url'];
            $comment['url'] = '';
        }

        # Otherwise, just figure somebody neglected the prefix.
        else {
            $comment['url'] = 'http://' . $comment['url'];
        }
    }

    # If the URL still isn't valid, drop it.
    if (filter_var($comment['url'], FILTER_VALIDATE_URL) === false) {
        $comment['url'] = '';
    }
}

# See if they're logged in and deal with them accordingly.
# (The comment has its own name and email. An account's email is how its owner logs in, so a
# comment doesn't change it.)
if (logged_in() === true) {
    # Their comment has to come with their session's token (see class.Csrf.php), which the bill
    # page gives them, so that another site can't comment as them. (Anybody without an account gets
    # a new one, and so can't be commented as.)
    if (!Csrf::valid()) {
        http_response_code(403);
        echo json_encode(['error' => 'Your comment could not be posted. Please reload the page and try again.']);
        exit();
    }
    update_user(['name' => $comment['name'], 'url' => $comment['url']]);
} else {
    # Somebody who has commented before under this name and email gets their comment put with
    # their earlier ones, but isn't logged in to that account: anybody could type that name and
    # email. (So they stay logged out.) Anybody else gets a new account, and is logged in to it.
    $commenter_id = commenter_id($comment['name'], $comment['email']);
    if ($commenter_id !== null) {
        $user = ['id' => $commenter_id];
    } else {
        create_user(['name' => $comment['name'], 'email' => $comment['email'], 'url' => $comment['url']]);
        $user = @get_user();
    }
}

# If this user is blacklisted, don't let them post.
/*if (@blacklisted() === TRUE)
{
    die();
}*/

# Check the comments against the dirty words.
/*$comment_words = explode(' ', $comment['comment']);
foreach ($comment_words AS $word)
{
    $word = ereg_replace('[[:punct:]]', '', $word);
    $word = strip_tags($word);
    if (in_array($word, $GLOBALS['banned_words']))
    {
        @blacklist($word);
        die();
    }
}*/

# Make sure that this person hasn't posted in the past 5 seconds.
$sql = 'SELECT id
		FROM comments
		WHERE (email = ? OR ip = ?)
		AND (TIMESTAMPDIFF(SECOND, date_created, now()) < 5)';
$result = mysqli_execute_query($GLOBALS['db'], $sql, [$comment['email'], $remote_addr]);
if (mysqli_num_rows($result) > 0) {
    header('HTTP/1.0 409 Conflict');
    $message = ['error' => 'Slow down, cowboy: Only one comment is allowed every five seconds. That’s pretty reasonable.'];
    echo json_encode($message);
    exit();
}

# Make sure that this person hasn't posted too many times recently: more than ten comments in five
# minutes, unless the settings allow more (as Docker's do, for the browser tests, which all comment
# from one address).
$comments_per_five_minutes = defined('COMMENTS_PER_FIVE_MINUTES') ? (int) COMMENTS_PER_FIVE_MINUTES : 10;
$sql = 'SELECT id
		FROM comments
		WHERE (email = ? OR ip = ?)
		AND (TIMESTAMPDIFF(MINUTE, date_created, now()) < 5)';
$result = mysqli_execute_query($GLOBALS['db'], $sql, [$comment['email'], $remote_addr]);
if (mysqli_num_rows($result) > $comments_per_five_minutes) {
    header('HTTP/1.0 409 Conflict');
    $message = ['error' => 'Slow down, cowboy: You’re posting way too many comments too fast. Relax, think, then write.'];
    echo json_encode($message);
    exit();
}

# Make sure that this person hasn't posted this precise same comment within the past hour.
$sql = 'SELECT id
		FROM comments
		WHERE (email = ? OR ip = ?)
		AND (TIMESTAMPDIFF(MINUTE, date_created, now()) < 60)
		AND comment = ?';
$result = mysqli_execute_query($GLOBALS['db'], $sql, [$comment['email'], $remote_addr, $comment['comment']]);
if (mysqli_num_rows($result) > 0) {
    header('HTTP/1.0 409 Conflict');
    $message = ['error' => 'You’ve already posted that exact comment. You may not post it again. And, no, don’t '
        . 'just change it a little bit and repost it—a moderator will just delete it. If you’re '
        . 'trying to post the same comment on identical bills, we’ve saved you the trouble. Within '
        . 'an hour, your prior comment will show up on every identical bill, automatically. (You’re '
        . 'welcome!)'];
    echo json_encode($message);
    exit();
}

# ASSEMBLE THE INSERTION SQL
$sql = 'INSERT INTO comments
		SET bill_id = ?, name = ?, email = ?, ip = ?, comment = ?, status = "published",
		date_created = now()';
$params = [$comment['bill_id'], $comment['name'], $comment['email'], $remote_addr, $comment['comment']];
if (!empty($comment['url'])) {
    $sql .= ', url = ?';
    $params[] = $comment['url'];
}
if (!empty($user['id'])) {
    $sql .= ', user_id = ?';
    $params[] = (int) $user['id'];
}
$result = mysqli_execute_query($GLOBALS['db'], $sql, $params);
if (!$result) {
    header('HTTP/1.0 500 Internal Server Error');
    $message = ['error' => 'Your comment could not be added, though for no good reason. Richmond Sunlight has
		been alerted to the problem, and somebody will fix this and get back to you. Sorry
		for the trouble!'];
    echo json_encode($message);
    mail(
        'waldo@jaquith.org',
        'RS: Comment Submission Failed',
        'A comment submission failed in a way that left the user with an ugly error '
        . 'message. These are the contents of the comment array:' . "\n\n"
        . print_r($comment, true)
        . $sql
    );
    exit();
}

/*
 * Get the comment ID.
 */
$comment['id'] = mysqli_insert_id($GLOBALS['db']);

# Email this comment to the bill's subscribers (but not to its author).
$subscription = new CommentSubscription();
$subscription->bill_id = $comment['bill_id'];
$subscriptions = $subscription->listing();
if ($subscriptions !== false) {
    $subscription->subscriptions = $subscriptions;
    $subscription->comment = [
        'name' => $comment['name'],
        'comment' => $comment['comment'],
        'user_id' => $user['id'] ?? null,
    ];
    $subscription->send_email(new PhpMailerMailer());
}

# If they've asked to be emailed this bill's comments, subscribe them. Only somebody logged in to
# an account they've registered can: a commenter's email address could be anybody's.
if ($comment['subscribe'] === 'y' && !empty($user['id']) && logged_in('registered')) {
    $subscription = new CommentSubscription();
    $subscription->user_id = $user['id'];
    $subscription->bill_id = $comment['bill_id'];
    $subscription->save();
}

/*
 * Clear the Memcached cache for comments on this bill, and Cloudflare's copies of its page and the
 * home page.
 */
if (MEMCACHED_SERVER != '') {
    $mc = new Memcached();
    $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
    $comments = $mc->delete('comments-' . $comment['bill_id']);
}
Cloudflare::purge_bills([$comment['bill_id']]);

$log = new Log();
$http_host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$log->put('New comment posted, by ' . $comment['name'] . ':'
    . "\n\n" . str_replace("\r\n", ' ¶ ', $comment['comment'])
    . ' https://' . $http_host . '/admin/comments/#comment-' . $comment['id'], 3);

/*
 * Send a 201 Created HTTP header, to indicate success.
 */
http_response_code(201);
header('Content-Type: application/json; charset=utf-8');
$message = ['success' => 'Comment posted.'];
echo json_encode($message);
