<?php

###
# Accept Tag Additions via Ajax
#
# PURPOSE
# Receives submitted tags, adds them, and returns the user back to the
# bill page.
#
###

/*
 * Set up JSON-based error handling
 */
ini_set('display_errors', '0');
error_reporting(E_ALL);

// Convert any warning/notice/fatal into a clean JSON error and exit (emit only once)
$tags_error_emitted = false;
set_error_handler(function ($errno, $errstr, $errfile, $errline) use (&$tags_error_emitted) {
    if (!(error_reporting() & $errno)) {
        return false;
    }
    if ($tags_error_emitted) {
        return true;
    }
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Server error.']);
    $tags_error_emitted = true;
    return true;
});

register_shutdown_function(function () use (&$tags_error_emitted) {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        if ($tags_error_emitted) {
            return;
        }
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Server error.']);
        $tags_error_emitted = true;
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

# Tags are added (and deleted) by posting: a link mustn't be able to change them.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit();
}

# INITIALIZE SESSION
session_start();

# Grab the user data.
$user = get_user();

# Tags from somebody with an account have to come with their session's token (see
# class.Csrf.php), which the bill page gives them, so that another site can't tag as them. (Anybody
# without one gets a new account, below, and so can't be tagged as.)
if (logged_in() && !Csrf::valid()) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Your tags could not be saved. Please reload the page and try again.']);
    exit();
}

# LOCALIZE VARIABLES
# (A request without them, or with them in the wrong form, gets a 400: it's the request that's
# wrong, not the server.)
$tags = $_POST['tags'] ?? '';
if (!is_string($tags)) {
    $tags = '';
}
if (isset($_GET['delete']) && is_numeric($_GET['delete']) && strlen($_GET['delete']) < 10) {
    $delete = (int) $_GET['delete'];
} elseif (!isset($_POST['bill_id'])) {
    header('HTTP/1.0 400 Bad Request');
    $message = array('error' => 'No tags provided.');
    echo json_encode($message);
    exit();
}
if (isset($_POST['bill_id']) && is_numeric($_POST['bill_id']) && strlen($_POST['bill_id']) < 10) {
    $bill_id = (int) $_POST['bill_id'];
} else {
    die();
}

# REJECT MISSING TAGS
if (empty($tags)) {
    # But if the tags are missing because a trusted user is deleting one, that's fine.
    if (!empty($delete) && ($user['trusted'] == 'y')) {
        # Delete the tag.
        $sql = 'DELETE FROM tags
				WHERE id = ?';
        mysqli_execute_query($GLOBALS['db'], $sql, [$delete]);

        # Delete the bill from Memcached.
        if (MEMCACHED_SERVER != '') {
            $mc = new Memcached();
            $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
            $result = $mc->delete('bill-' . $bill_id);
        }
        Cloudflare::purge_bills([$bill_id]);

        header('HTTP/1.0 201 Created');
        exit();
    }

    header('HTTP/1.0 400 Bad Request');
    $message = array('error' => 'No tags provided.');
    echo json_encode($message);
    exit();
}

# BAR SPAMMERS
if (mb_strlen($_SERVER['HTTP_USER_AGENT']) <= 1) {
    exit();
}
if (mb_stristr($_SERVER['HTTP_USER_AGENT'], 'curl') === true) {
    exit();
}
if (mb_stristr($_SERVER['HTTP_USER_AGENT'], 'Wget') === true) {
    exit();
}

# Create a user record.
if (!logged_in()) {
    create_user();
}

if (!empty($_SESSION['id'])) {// && !blacklisted())
    # Explode the tags into an array to be inserted individually.
    $tag = explode(',', $tags);

    /*
     * Permit no more than 10 tags in total.
     */
    if (count($tag) > 10) {
        $tag = array_slice($tag, 0, 10);
    }

    for ($i = 0; $i < count($tag); $i++) {
        $tag[$i] = mb_strtolower(trim($tag[$i]));

        # Check the tag against the dirty words.
        if (in_array(str_rot13($tag[$i]), $GLOBALS['banned_words'])) {
            header('HTTP/1.0 403 Forbidden');
            $message = array('error' => 'Tag prohibited.');
            echo json_encode($message);
            exit();
        }

        # Drop useless tags.
        if ($tag[$i] === '1') {
            continue;
        }

        # Don't proceed if it's blank.
        if (!empty($tag[$i])) {
            # Make sure it's safe.
            $tag[$i] = preg_replace("/[[:punct:]]/D", '', $tag[$i]);

            # The tags.tag column holds 30 characters.
            $tag[$i] = trim(mb_substr($tag[$i], 0, 30));

            # Check one more time to make sure it's not empty.
            if (!empty($tag[$i])) {
                # Assemble the insertion SQL
                $sql = 'INSERT INTO tags
						SET bill_id = ?, tag = ?, ip = ?,
						user_id =
							(SELECT id
							FROM users
							WHERE cookie_hash = ?),
						date_created = now()';
                $result = mysqli_execute_query($GLOBALS['db'], $sql, [
                    $bill_id,
                    $tag[$i],
                    $_SERVER['REMOTE_ADDR'],
                    $_SESSION['id'],
                ]);

                /*
                 * If there was a database-insertion error.
                 */
                if (!$result) {
                    header('HTTP/1.0 500 Internal Server Error');
                    $message = array('error' => 'Tags could not be saved.');
                    echo json_encode($message);
                    exit();
                }
            }
        }
    }


    # Delete the bill from Memcached.
    if (MEMCACHED_SERVER != '') {
        $mc = new Memcached();
        $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
        $result = $mc->delete('bill-' . $bill_id);
    }
    Cloudflare::purge_bills([$bill_id]);

    $log = new Log();
    $referer = isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '';
    $result = $log->put('New tags added: ' . implode(', ', $tag) . ' ' . $referer, 3);

    /*
     * Send a 201 Created HTTP header, to indicate success.
     */
    header('HTTP/1.0 201 Created');
    exit();
}

# If the user didn't accept a cookie or is blacklisted.
else {
    header('HTTP/1.0 403 Forbidden');
    $message = array('error' => 'You do not have permission to add tags.');
    echo json_encode($message);
    exit();
}
