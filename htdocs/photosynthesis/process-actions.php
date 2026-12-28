<?php

###
# Process Actions
#
# PURPOSE
# Adds bills to portfolios and removes them, and creates and deletes portfolios, for the
# logged-in user, then sends them back to the page they came from (or, for a script, responds
# with JSON). Each is a POST, with the session's CSRF token (see class.Csrf.php), and changes
# only the user's own portfolios (see class.Portfolio.php).
#
###

# INCLUDES
# Include any files or libraries that are necessary for this specific
# page to function.
include_once '../includes/settings.inc.php';
include_once '../includes/functions.inc.php';

# DECLARATIVE FUNCTIONS
# Run those functions that are necessary prior to loading this specific
# page.
$database = new Database();
$database->connect_mysqli();

# INITIALIZE SESSION
resume_session();

$is_ajax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');

/*
 * Send the user back to the page they came from, if it was on this site, or else to their
 * portfolios (or to $to, if it worked). A script gets JSON instead: whether it worked, and anything
 * else to tell it.
 */
function finish($success, $status = 200, $data = [], $to = null)
{
    if ($GLOBALS['is_ajax']) {
        http_response_code($success ? 200 : $status);
        header('Content-Type: application/json');
        echo json_encode(['success' => (bool) $success] + $data);
        exit;
    }
    if (!$success && $status == 403) {
        http_response_code(403);
        echo 'Sorry: That couldn’t be done. Please go back, reload the page, and try again.';
        exit;
    }
    # Why it failed is shown on the next page (see index.php).
    if (!$success && isset($data['error'])) {
        $_SESSION['photosynthesis_error'] = $data['error'];
    }
    if ($success && $to !== null) {
        header('Location: ' . $to);
        exit;
    }
    $back = '/portfolios/';
    $referer = parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''));
    if (
        isset($referer['path']) && str_starts_with($referer['path'], '/')
        && (!isset($referer['host']) || $referer['host'] == ($_SERVER['HTTP_HOST'] ?? ''))
    ) {
        $back = $referer['path'] . (isset($referer['query']) ? '?' . $referer['query'] : '');
    }
    header('Location: ' . $back);
    exit;
}

$user = @get_user();
if (@logged_in() === false || $user === false) {
    finish(false, 401, ['error' => 'You’re not logged in.']);
}
$user_id = (int) $user['id'];

# Everything here changes something, so it has to be posted, from one of this site's pages.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
if (!Csrf::valid()) {
    finish(false, 403, ['error' => 'This page is out of date. Please reload it and try again.']);
}

# Portfolios are for people with accounts (see Portfolio::can_use()).
if (!Portfolio::can_use($user)) {
    finish(false, 403, ['error' => 'You need an account to keep portfolios.']);
}

# Add a bill to a portfolio.
if (isset($_POST['add-bill'])) {
    $hash = (string) ($_POST['portfolio'] ?? '');

    # A user without a portfolio yet gets one, "Bills," when they first add a bill (as from a bill's
    # page, which offers it before it exists).
    if ($hash === 'new') {
        $normal = Portfolio::for_user($user_id, true);
        $portfolio = count($normal) > 0 ? $normal[0] : Portfolio::create($user_id, ['name' => 'Bills', 'public' => 'y']);
        $hash = $portfolio['hash'] ?? '';
    }

    $record = Portfolio::add_bill($hash, $user_id, (string) $_POST['add-bill']);
    if ($record === null) {
        finish(false, 422, ['error' => 'Bill could not be added.']);
    }
    Portfolio::expire_bills([$record['bill_id']]);
    finish(true, 200, ['record_id' => $record['record_id'], 'portfolio' => $hash]);
}

# Remove a bill from a portfolio. It's named by the portfolio's hash and the record's ID, like
# "abcde-123".
if (isset($_POST['delete-bill'])) {
    $parts = explode('-', (string) $_POST['delete-bill'], 2);
    $bill_id = Portfolio::remove_bill($parts[0], $user_id, (int) ($parts[1] ?? 0));
    if ($bill_id === null) {
        finish(false, 404, ['error' => 'That bill isn’t in that portfolio.']);
    }
    Portfolio::expire_bills([$bill_id]);
    finish(true);
}

# Delete a portfolio.
if (isset($_POST['delete-portfolio'])) {
    $bill_ids = Portfolio::delete((string) $_POST['delete-portfolio'], $user_id);
    if ($bill_ids === null) {
        finish(false, 404, ['error' => 'No such portfolio.']);
    }
    Portfolio::expire_bills($bill_ids);
    finish(true);
}

# Hide a bill from a smart portfolio, or show it again. Named like a bill to remove ("abcde-123").
foreach (['hide-bill' => true, 'show-bill' => false] as $action => $excluded) {
    if (isset($_POST[$action])) {
        $parts = explode('-', (string) $_POST[$action], 2);
        $bill_id = Portfolio::exclude($parts[0], $user_id, (int) ($parts[1] ?? 0), $excluded);
        if ($bill_id === null) {
            finish(false, 404, ['error' => 'That bill isn’t in that smart portfolio.']);
        }
        Portfolio::expire_bills([$bill_id]);
        finish(true);
    }
}

$form_data = (isset($_POST['form_data']) && is_array($_POST['form_data'])) ? $_POST['form_data'] : [];

# Create a portfolio, or a smart portfolio (which Portfolio::create() fills), and go to it on the
# user's portfolios page (from its dialog there, or from /portfolios/create/).
if (isset($_POST['add-portfolio'])) {
    $portfolio = Portfolio::create($user_id, $form_data);
    finish($portfolio !== null, 422, ['error' => 'A portfolio needs a name.'], '/portfolios/#' . ($portfolio['hash'] ?? ''));
}
if (isset($_POST['add-smart-portfolio'])) {
    $criteria = Portfolio::criteria($form_data);
    $portfolio = Portfolio::create($user_id, $form_data, $criteria);
    finish($portfolio !== null, 422, ['error' => Portfolio::criteria_problem($criteria) ?? 'A smart portfolio needs a name.'],
        '/portfolios/#' . ($portfolio['hash'] ?? ''));
}

finish(false, 400, ['error' => 'Nothing to do.']);
