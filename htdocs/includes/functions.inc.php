<?php

###
# Functions Library
#
# PURPOSE
# All of the non-class-based functions that may be used on any page on the site. Class-based
# functions are autoloaded.
#
###

# Any function that isn't included here will be included if it is requested.
function __autoload_libraries($name)
{
    if (php_sapi_name() == 'cli') {
        $includes_dir = __DIR__ . '/';
    } else {
        $includes_dir = realpath($_SERVER['DOCUMENT_ROOT']) . '/includes/';
    }

    if (file_exists($includes_dir . 'class.' . $name . '.php') === true) {
        include 'class.' . $name . '.php';
        return true;
    }
}

spl_autoload_register(__autoload_libraries(...));

# Connect to the database
function connect_to_db()
{
    $database = new Database();
    $database->connect();

    return false;
}



# Makes sure that an e-mail address has a valid format.
function validate_email($email)
{
    if (empty($email)) {
        return false;
    }

    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return true;
    }
    return false;
}



# Pivots text around a comma.  God knows what it would do if there was more than one comma. Good
# for lastname, firstname type things.  If there is no comma, it just spits the text back out, happy
# as can be.  If there's no text, then it returns false.
function pivot($text)
{
    if (empty($text)) {
        return false;
    }
    if (str_contains($text, ', ')) {
        $str = explode(",", $text);
        $text = $str[1] . ' ' . $str[0];
        return trim($text);
    }
    return $text;
}

/**
 * stripslashes(), but a NULL (an empty database column, say) stays NULL instead of triggering a
 * deprecation warning. Meant for array_map() over database rows.
 */
function stripslashes_nullsafe($value)
{
    return is_string($value) ? stripslashes($value) : $value;
}

function array_map_multi($func, $arr)
{
    $newArr = [];
    foreach ($arr as $key => $value) {
        $newArr[$key] = (is_array($value) ? array_map_multi($func, $value) : $func($value));
    }
    return $newArr;
}

# Displays the search form. This is really only meant for use on the search page.
function search_form($q = '')
{
    $q = trim($q);
    $returned_data = '
		<form method="get" action="/search/">
		<input type="text" name="q" class="search" aria-label="Search" size="50" data-suggest ';
    if (!empty($q)) {
        $q = htmlspecialchars($q);
        $returned_data .= 'value="' . $q . '" ';
    }
    $returned_data .= '/> <input type="submit" value="Search" class="submit" />
		</form>';
    return $returned_data;
}

# Spam-proof an e-mail address.
function spam_proof($email)
{
    if (empty($email)) {
        return false;
    }
    $email = str_replace('@', '&#064;', $email);
    return $email;
}

# Convert a number of seconds to a more reasonable unit.  This is for use as the datestamp on
# comments, which uses a Flickr-style time-elapsed-since-posting datestamp.
function seconds_to_units($seconds)
{
    if ($seconds == 0) {
        $returned_data = 'just now';
    } else {
        if ($seconds < 60) {
            $returned_data = $seconds . ' second';
        } elseif ($seconds < 3600) {
            $returned_data = round($seconds / 60) . ' minute';
        } elseif ($seconds < 86400) {
            $returned_data = round($seconds / 60 / 60) . ' hour';
        } elseif ($seconds < 2592000) {
            $returned_data = round($seconds / 60 / 60 / 24) . ' day';
        } elseif ($seconds >= 2592000) {
            $returned_data = round($seconds / 60 / 60 / 24 / 30) . ' month';
        }

        if (mb_substr($returned_data, 0, 2) != '1 ') {
            $returned_data .= 's';
        }
        $returned_data .= ' ago';
    }

    return $returned_data;
}

# Convert a HH:MM:SS timestamp to the total number of seconds represented by that elapsed time.
function time_to_seconds($time = '00:00:00')
{
    [$h, $m, $s] = explode(':', $time);
    return ($h * 3600) + ($m * 60) + $s;
}

# Convert a number of seconds to a HH:MM:SS timestamp.
function seconds_to_time($seconds, $lpad = false)
{
    return gmdate('H:i:s', $seconds);
}


# Create a new user, and start their session (their session ID is their account's cookie_hash).
# $options are the account's fields, by name; a field it can't have is left out, and so is an empty
# one. With 'dashboard' => 'y' (register.php), they also get a Photosynthesis record, which holds
# 'organization'. We wrap the function in function_exists() because WordPress
# 2.6 turns out to use exactly the same function name, thus preventing the Richmond Sunlight blog
# from working. So here's the solution. We don't need create_user() on the blog, anyway.
if (!function_exists('create_user')) {
    function create_user(array $options = [])
    {
        $users_fields = [
            'name', 'email', 'password', 'private_hash', 'url', 'zip', 'mailing_list', 'latitude',
            'longitude',
        ];
        $dashboard_fields = ['organization'];

        # Store a hash of the password, never the password. (A blank one is no password at all.)
        if (isset($options['password'])) {
            $options['password'] = trim($options['password']) === '' ? '' : Password::hash($options['password']);
        }
        $options = array_filter($options, static fn($value) => $value !== null && $value !== '');

        $user = array_intersect_key($options, array_flip($users_fields));
        $dashboard = array_intersect_key($options, array_flip($dashboard_fields));

        # Generate a session ID -- the cookie hash.
        $_SESSION['id'] = create_session_id();

        $sql = 'INSERT INTO users SET cookie_hash = ?, ip = ?, date_created = NOW()';
        $params = [$_SESSION['id'], $_SERVER['REMOTE_ADDR'] ?? null];
        foreach ($user as $field => $value) {
            $sql .= ', ' . $field . ' = ?';
            $params[] = $value;
        }
        try {
            $result = mysqli_execute_query($GLOBALS['db'], $sql, $params);
        } catch (mysqli_sql_exception) {
            $result = false;
        }
        if ($result === false) {
            $log = new Log();
            $log->put('A user registration failed: ' . mysqli_error($GLOBALS['db']), 6);
            return false;
        }

        if (($options['dashboard'] ?? '') === 'y') {
            # A random eight-character hash to send out in e-mails for unsubscribing instantly.
            $hash = mb_substr(str_shuffle('bcdfghjklmnpqrstvxyz0123456789'), 0, 8);

            $sql = 'INSERT INTO dashboard_user_data
                SET user_id = ?, last_access = NOW(), date_created = NOW(),
                unsub_hash = ?';
            $params = [mysqli_insert_id($GLOBALS['db']), $hash];
            foreach ($dashboard as $field => $value) {
                $sql .= ', ' . $field . ' = ?';
                $params[] = $value;
            }
            mysqli_execute_query($GLOBALS['db'], $sql, $params);
        }

        return true;
    }
}

# The account of somebody who has commented before without logging in, found by the name and email
# they've given (case ignored), so that a comment from them goes with their earlier ones instead of
# with a new account each time. It's an account with no password that is only a commenter's: not
# trusted, not a legislator's, and without Photosynthesis or the daily email. Returns its ID (the
# newest, if there are several), or null.
#
# A name and email are whatever somebody typed, so they don't show that the commenter owns the
# account: never log anybody in to the account this finds, or let them change it.
function commenter_id(string $name, string $email): ?int
{
    $name = trim($name);
    $email = trim($email);
    if ($name === '' || $email === '') {
        return null;
    }

    # (The name and email columns' collation ignores case.)
    $sql = 'SELECT u.id
            FROM users u
            WHERE u.email = ? AND u.name = ?
            AND (u.password IS NULL OR u.password = "")
            AND u.trusted = "n" AND u.representative_id IS NULL
            AND NOT EXISTS (SELECT 1 FROM dashboard_user_data d WHERE d.user_id = u.id)
            AND NOT EXISTS (SELECT 1 FROM dashboard_portfolios p WHERE p.user_id = u.id)
            AND NOT EXISTS (SELECT 1 FROM daily_email de WHERE de.user_id = u.id)
            ORDER BY u.id DESC
            LIMIT 1';
    try {
        $result = mysqli_execute_query($GLOBALS['db'], $sql, [$email, $name]);
    } catch (mysqli_sql_exception) {
        return null;
    }
    $row = $result === false ? null : mysqli_fetch_row($result);

    return $row === null ? null : (int) $row[0];
}

# Retrieve a user's data, returning an array.
function get_user()
{
    if (!isset($_SESSION['id'])) {
        return false;
    }


    # If we have a record of this user cached in Memcached, use that instead.
    if (MEMCACHED_SERVER != '') {
        $mc = new Memcached();
        $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
        $result = $mc->get('user-' . $_SESSION['id']);
        if ($mc->getResultCode() == Memcached::RES_SUCCESS) {
            if ($result != false) {
                return $result;
            }
        }
    }

    $sql = 'SELECT users.id, users.name, users.password, users.email, users.url,
			users.zip, users.city, users.state, users.house_district_id, users.senate_district_id,
			users.latitude, users.longitude, users.trusted, users.ip, users.date_modified,
			users.date_created, users.private_hash, dashboard_user_data.organization,
			dashboard_user_data.last_access
			FROM users
			LEFT JOIN dashboard_user_data
				ON users.id=dashboard_user_data.user_id
			WHERE users.cookie_hash="' . mysqli_real_escape_string($GLOBALS['db'], $_SESSION['id']) . '"';
    $result = mysqli_query($GLOBALS['db'], $sql);
    if (mysqli_num_rows($result) == 0) {
        return false;
    }
    $user = mysqli_fetch_array($result, MYSQLI_ASSOC);
    $user = array_map(stripslashes_nullsafe(...), $user);

    # Cache this user's data, and save it for one hour. (User sessions are unlikely to last longer.)
    if (MEMCACHED_SERVER != '') {
        $mc->set('user-' . $_SESSION['id'], $user, (60 * 60));
    }

    return $user;
}

# Update the current user's account. $options are the fields to change, by name; a field it can't
# have is left out, and an empty one is emptied (but a blank password is no new password). Returns
# whether it was updated.
function update_user(array $options)
{
    $allowed_keys = [
        'name', 'email', 'password', 'url', 'zip', 'city', 'mailing_list', 'latitude', 'longitude',
        'house_district_id', 'senate_district_id',
    ];
    $options = array_intersect_key($options, array_flip($allowed_keys));

    # Store a hash of the password, never the password.
    if (isset($options['password'])) {
        if (trim($options['password']) === '') {
            unset($options['password']);
        } else {
            $options['password'] = Password::hash($options['password']);
        }
    }

    if (count($options) < 1 || empty($_SESSION['id'])) {
        return false;
    }

    $sql = 'UPDATE users SET ';
    $params = [];
    foreach ($options as $field => $value) {
        $sql .= ($params === [] ? '' : ', ') . $field . ' = ?';
        $params[] = $value === '' ? null : $value;
    }
    $sql .= ' WHERE cookie_hash = ?';
    $params[] = $_SESSION['id'];
    try {
        $result = mysqli_execute_query($GLOBALS['db'], $sql, $params);
    } catch (mysqli_sql_exception) {
        $result = false;
    }
    if ($result === false) {
        return false;
    }

    # get_user() keeps a copy of the user's record for an hour.
    if (MEMCACHED_SERVER != '') {
        $mc = new Memcached();
        $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
        $mc->delete('user-' . $_SESSION['id']);
    }

    return true;
}

# Whether this request came from a page on this site: its Origin, or failing that its Referer, is
# this site. The admin pages change things only then, since a page elsewhere could otherwise have an
# administrator's browser (which sends their Basic Auth login along) make the change.
function same_site_request(): bool
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '');
    $host = parse_url($origin, PHP_URL_HOST);
    $site = parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);

    return is_string($host) && $host !== '' && is_string($site) && strcasecmp($host, $site) === 0;
}

# Resume the visitor's session, if they have one, without starting one for anybody who doesn't.
# Starting a session sets a cookie, and Cloudflare won't cache a page that sets one. Only logging
# in, registering, and commenting, tagging, or voting in a poll start a session (by calling
# session_start() themselves), because those are the only things that store anything in one.
function resume_session()
{
    if (session_status() === PHP_SESSION_NONE && !empty($_COOKIE[session_name()])) {
        session_start();
    }
}

# Generate a random session ID.
function create_session_id()
{
    return bin2hex(random_bytes(16));
}


# Whether the visitor has an account: they're logged in, or they've commented, voted, etc., which
# gives them one. With "registered", whether they've actually signed up (their account has a
# password). User::logged_in() does the work, and caches which it is.
function logged_in($registered = '')
{
    $user = new User();
    if ($user->logged_in() !== true) {
        return false;
    }

    return $registered === 'registered' ? $user->registered === true : true;
}

# Determine whether the current user is blacklisted from participating, by looking at his cumulative
# score and, if it's 20 or greater, prevent him from participating.
function blacklisted()
{
    $sql = 'SELECT SUM(score) AS score
			FROM blacklist
			WHERE ip="' . $_SERVER['REMOTE_ADDR'] . '" OR user_id =
				(SELECT id
				FROM users
				WHERE cookie_hash = "' . $_SESSION['id'] . '")';
    $result = mysqli_query($GLOBALS['db'], $sql);
    $data = mysqli_fetch_array($result);
    $score = $data['score'];
    if ($score >= 20) {
        return true;
    } else {
        return false;
    }
}

# Add the current user to the blacklist.
function blacklist($word)
{
    $sql = 'INSERT INTO blacklist
			SET ip="' . $_SERVER['REMOTE_ADDR'] . '", user_id =
				(SELECT id
				FROM users
				WHERE cookie_hash = "' . $_SESSION['id'] . '"),
			date_created=now(),
			score=20';
    if (isset($word)) {
        $sql .= ', reason="dirty word - ' . $word . '"';
    }

    mysqli_query($GLOBALS['db'], $sql);
}

# Display the CSS balloon providing a tooltip-type interface for bills and legislators.
function balloon($bill, $type)
{
    // We don't use this anymore, but there are still calls to it.
    // DON'T return true. Due to an evaluation problem, it will insert a "1"!
    return false;
}


# Convert the abbreviated, database-stored description of a bill's status (bills.status, which
# rs-machine's RsMachine\StatusTranslation sets) into a meaningful description. A status it doesn't
# know is returned as it is.
function explain_status($status)
{
    if (empty($status)) {
        return false;
    }

    $descriptions = [
        'introduced' => 'Introduced',
        'committee' => 'In Committee',
        'in committee' => 'In Committee',
        'in subcommittee' => 'In Subcommittee',
        'failed subcommittee' => 'Subcommittee Recommends Killing the Bill',
        'passed subcommittee' => 'Subcommittee Recommends Passing the Bill',
        'failed committee' => 'Failed to Pass in Committee',
        'passed committee' => 'Passed Committee',
        'continued' => 'Continued to Next Session',
        'stricken' => 'Bill Killed at Sponsor’s Request',
        'incorporated' => 'Incorporated into Another Bill',
        'passed house' => 'Passed the House',
        'failed house' => 'Failed in the House',
        'passed senate' => 'Passed the Senate',
        'failed senate' => 'Failed in the Senate',
        'passed' => 'Passed the General Assembly',
        'failed' => 'Failed to Advance',
        'approved' => 'Signed into Law',
        'signed by governor' => 'Signed into Law',
        'vetoed' => 'Vetoed by the Governor',
        'vetoed by governor' => 'Vetoed by the Governor',
        // Without the governor's signature, or over a veto.
        'enacted' => 'Became Law',
    ];

    return $descriptions[$status] ?? $status;
}

# A simple wrapper for CURL. It gives up after $timeout seconds: much of what it fetches is the
# API, on the same server, from a page that holds an Apache worker while it waits, so a slow API
# shouldn't keep the page waiting long.
function get_content($url, $timeout = 10)
{
    $ch = curl_init();

    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_HEADER, 0);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(5, $timeout));
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 10);
    curl_setopt($ch, CURLOPT_AUTOREFERER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_ENCODING, 'gzip,deflate');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_USERAGENT, 'rs-bot');

    $string = curl_exec($ch);

    if (empty($string)) {
        return false;
    }

    return $string;
}

# Given a district number and a chamber, returns its database ID.
function district_to_id($number, $chamber)
{
    if (!isset($number) || !isset($chamber)) {
        return false;
    }

    # Select the information from the database. (The number comes from Open States, by way of
    # Location::coords_to_districts().)
    $sql = 'SELECT id
			FROM districts
			WHERE number = ? AND chamber = ?
			AND date_ended IS NULL';
    $result = mysqli_execute_query($GLOBALS['db'], $sql, [(string) $number, (string) $chamber]);

    # Continue if we've got a match.
    if ($result !== false && mysqli_num_rows($result) > 0) {
        # Return the database ID.
        $district = mysqli_fetch_array($result);
        return $district['id'];
    }

    return false;
}

/**
 * Reduce HTML or text to plain text of no more than a given number of sentences, ending with an
 * ellipsis if it's been shortened. Tags become spaces (so that paragraphs don't run together),
 * and entities are decoded, so escape the result before displaying it.
 *
 * A sentence ends with ".", "!", or "?" (and any closing quotes or brackets), followed by a space
 * and then anything but a lowercase letter -- except after common abbreviations (e.g., "Del.",
 * "Sen.", "Va."), initials, and words with periods inside them (e.g., "U.S.", "p.m."). When in
 * doubt, it errs toward keeping text together.
 *
 * @param string $html
 * @param int $count The most sentences to keep
 * @return string
 */
function first_sentences($html, $count = 4)
{
    $abbreviations = ['del', 'sen', 'gov', 'lt', 'rep', 'reps', 'mr', 'mrs', 'ms', 'dr', 'st', 'jr',
        'sr', 'va', 'no', 'vs', 'inc', 'co', 'corp', 'dept', 'hon', 'gen', 'sgt', 'capt', 'ave', 'rd',
        'jan', 'feb', 'mar', 'apr', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec'];

    $text = preg_replace('/<[^>]*>/', ' ', (string) $html);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text));

    $sentences = 0;
    preg_match_all('/[.!?]+["\'”’)\]]*(?= [^\p{Ll}]| ?$)/u', $text, $ends, PREG_OFFSET_CAPTURE);
    foreach ($ends[0] as [$punctuation, $offset]) {
        // The word that the punctuation ends.
        preg_match('/(\S*)$/u', mb_strcut($text, 0, $offset), $word);
        $word = $word[1];
        if (
            $punctuation[0] === '.'
            && (
                in_array(mb_strtolower(ltrim($word, '("“\'‘')), $abbreviations, true)
                || preg_match('/^["“(]?\p{Lu}$/u', $word)
                || str_contains($word, '.')
            )
        ) {
            continue;
        }

        $sentences++;
        $end = $offset + strlen($punctuation);
        if ($sentences === $count && $end < strlen($text)) {
            return mb_strcut($text, 0, $end) . ' …';
        }
    }

    return $text;
}

/**
 * The path of a cached RSS feed, by the feed's name (e.g. "tag-education"). basename() keeps the
 * file directly inside the cache directory, whatever the name was built from.
 */
function rss_cache_file(string $name): string
{
    return rtrim(CACHE_DIR, '/') . '/' . basename($name) . '.xml';
}

/**
 * Send a cached RSS feed, with Last-Modified and ETag headers, if it's newer than $max_age
 * seconds. Returns whether it was sent.
 */
function send_cached_rss(string $name, int $max_age, string $content_type = 'application/rss+xml'): bool
{
    $cache_file = rss_cache_file($name);
    if (!is_file($cache_file) || (filemtime($cache_file) + $max_age) <= time()) {
        return false;
    }

    header('Content-Type: ' . $content_type);
    header('Last-Modified: ' . date('r', filemtime($cache_file)));
    header('ETag: ' . hash_file('xxh128', $cache_file));
    readfile($cache_file);
    return true;
}

/**
 * Write an RSS feed to the cache, by the feed's name (see rss_cache_file()), and send it, with
 * Last-Modified and ETag headers. If the cache can't be written to, the feed is still sent, with
 * headers based on the current time.
 */
function send_rss_and_cache(string $name, string $rss, string $content_type = 'application/rss+xml'): void
{
    $cache_file = rss_cache_file($name);
    if (@file_put_contents($cache_file, $rss) !== false) {
        $last_modified = date('r', filemtime($cache_file));
        $etag = hash_file('xxh128', $cache_file);
    } else {
        $last_modified = date('r');
        $etag = hash('xxh128', $rss);
    }

    header('Content-Type: ' . $content_type);
    header('Last-Modified: ' . $last_modified);
    header('ETag: ' . $etag);
    echo $rss;
}

# nl2p is WordPress' wpautop(), renamed
function nl2p($pee, $br = true)
{

    $pre_tags = [];

    if (trim($pee) === '') {
        return '';
    }

    // Just to make things a little easier, pad the end.
    $pee = $pee . "\n";

    /*
     * Pre tags shouldn't be touched by autop.
     * Replace pre tags with placeholders and bring them back after autop.
     */
    if (str_contains($pee, '<pre')) {
        $pee_parts = explode('</pre>', $pee);
        $last_pee  = array_pop($pee_parts);
        $pee       = '';
        $i         = 0;

        foreach ($pee_parts as $pee_part) {
            $start = strpos($pee_part, '<pre');

            // Malformed html?
            if ($start === false) {
                $pee .= $pee_part;
                continue;
            }

            $name              = "<pre wp-pre-tag-$i></pre>";
            $pre_tags[ $name ] = substr($pee_part, $start) . '</pre>';

            $pee .= substr($pee_part, 0, $start) . $name;
            $i++;
        }

        $pee .= $last_pee;
    }
    // Change multiple <br>s into two line breaks, which will turn into paragraphs.
    $pee = preg_replace('|<br\s*/?>\s*<br\s*/?>|', "\n\n", $pee);

    $allblocks = '(?:table|thead|tfoot|caption|col|colgroup|tbody|tr|td|th|div|dl|dd|dt|ul|ol|li|pre|form|map|area|blockquote|address|math|style|p|h[1-6]|hr|fieldset|legend|section|article|aside|hgroup|header|footer|nav|figure|figcaption|details|menu|summary)';

    // Add a double line break above block-level opening tags.
    $pee = preg_replace('!(<' . $allblocks . '[\s/>])!', "\n\n$1", $pee);

    // Add a double line break below block-level closing tags.
    $pee = preg_replace('!(</' . $allblocks . '>)!', "$1\n\n", $pee);

    // Standardize newline characters to "\n".
    $pee = str_replace([ "\r\n", "\r" ], "\n", $pee);

    // Find newlines in all elements and add placeholders.
    $pee = wp_replace_in_html_tags($pee, [ "\n" => ' <!-- wpnl --> ' ]);

    // Collapse line breaks before and after <option> elements so they don't get autop'd.
    if (str_contains($pee, '<option')) {
        $pee = preg_replace('|\s*<option|', '<option', $pee);
        $pee = preg_replace('|</option>\s*|', '</option>', $pee);
    }

    /*
     * Collapse line breaks inside <object> elements, before <param> and <embed> elements
     * so they don't get autop'd.
     */
    if (str_contains($pee, '</object>')) {
        $pee = preg_replace('|(<object[^>]*>)\s*|', '$1', $pee);
        $pee = preg_replace('|\s*</object>|', '</object>', $pee);
        $pee = preg_replace('%\s*(</?(?:param|embed)[^>]*>)\s*%', '$1', $pee);
    }

    /*
     * Collapse line breaks inside <audio> and <video> elements,
     * before and after <source> and <track> elements.
     */
    if (str_contains($pee, '<source') || str_contains($pee, '<track')) {
        $pee = preg_replace('%([<\[](?:audio|video)[^>\]]*[>\]])\s*%', '$1', $pee);
        $pee = preg_replace('%\s*([<\[]/(?:audio|video)[>\]])%', '$1', $pee);
        $pee = preg_replace('%\s*(<(?:source|track)[^>]*>)\s*%', '$1', $pee);
    }

    // Collapse line breaks before and after <figcaption> elements.
    if (str_contains($pee, '<figcaption')) {
        $pee = preg_replace('|\s*(<figcaption[^>]*>)|', '$1', $pee);
        $pee = preg_replace('|</figcaption>\s*|', '</figcaption>', $pee);
    }

    // Remove more than two contiguous line breaks.
    $pee = preg_replace("/\n\n+/", "\n\n", $pee);

    // Split up the contents into an array of strings, separated by double line breaks.
    $pees = preg_split('/\n\s*\n/', $pee, -1, PREG_SPLIT_NO_EMPTY);

    // Reset $pee prior to rebuilding.
    $pee = '';

    // Rebuild the content as a string, wrapping every bit with a <p>.
    foreach ($pees as $tinkle) {
        $pee .= '<p>' . trim($tinkle, "\n") . "</p>\n";
    }

    // Under certain strange conditions it could create a P of entirely whitespace.
    $pee = preg_replace('|<p>\s*</p>|', '', $pee);

    // Add a closing <p> inside <div>, <address>, or <form> tag if missing.
    $pee = preg_replace('!<p>([^<]+)</(div|address|form)>!', '<p>$1</p></$2>', $pee);

    // If an opening or closing block element tag is wrapped in a <p>, unwrap it.
    $pee = preg_replace('!<p>\s*(</?' . $allblocks . '[^>]*>)\s*</p>!', '$1', $pee);

    // In some cases <li> may get wrapped in <p>, fix them.
    $pee = preg_replace('|<p>(<li.+?)</p>|', '$1', $pee);

    // If a <blockquote> is wrapped with a <p>, move it inside the <blockquote>.
    $pee = preg_replace('|<p><blockquote([^>]*)>|i', '<blockquote$1><p>', $pee);
    $pee = str_replace('</blockquote></p>', '</p></blockquote>', $pee);

    // If an opening or closing block element tag is preceded by an opening <p> tag, remove it.
    $pee = preg_replace('!<p>\s*(</?' . $allblocks . '[^>]*>)!', '$1', $pee);

    // If an opening or closing block element tag is followed by a closing <p> tag, remove it.
    $pee = preg_replace('!(</?' . $allblocks . '[^>]*>)\s*</p>!', '$1', $pee);

    // Optionally insert line breaks.
    if ($br) {
        // Replace newlines that shouldn't be touched with a placeholder.
        $pee = preg_replace_callback('/<(script|style).*?<\/\\1>/s', _autop_newline_preservation_helper(...), $pee);

        // Normalize <br>
        $pee = str_replace([ '<br>', '<br/>' ], '<br />', $pee);

        // Replace any new line characters that aren't preceded by a <br /> with a <br />.
        $pee = preg_replace('|(?<!<br />)\s*\n|', "<br />\n", $pee);

        // Replace newline placeholders with newlines.
        $pee = str_replace('<WPPreserveNewline />', "\n", $pee);
    }

    // If a <br /> tag is after an opening or closing block tag, remove it.
    $pee = preg_replace('!(</?' . $allblocks . '[^>]*>)\s*<br />!', '$1', $pee);

    // If a <br /> tag is before a subset of opening or closing block tags, remove it.
    $pee = preg_replace('!<br />(\s*</?(?:p|li|div|dl|dd|dt|th|pre|td|ul|ol)[^>]*>)!', '$1', $pee);
    $pee = preg_replace("|\n</p>$|", '</p>', $pee);

    // Replace placeholder <pre> tags with their original content.
    if (! empty($pre_tags)) {
        $pee = str_replace(array_keys($pre_tags), array_values($pre_tags), $pee);
    }

    // Restore newlines in all elements.
    if (str_contains($pee, '<!-- wpnl -->')) {
        $pee = str_replace([ ' <!-- wpnl --> ', '<!-- wpnl -->' ], "\n", $pee);
    }

    return $pee;
}

/*
 * A helper function for nl2p.
 */
function wp_replace_in_html_tags($haystack, $replace_pairs)
{
    // Find all elements.
    $textarr = wp_html_split($haystack);
    $changed = false;

    // Optimize when searching for one item.
    if (1 === count($replace_pairs)) {
        // Extract $needle and $replace.
        foreach ($replace_pairs as $needle => $replace) {
        }

        // Loop through delimiters (elements) only.
        for ($i = 1, $c = count($textarr); $i < $c; $i += 2) {
            if (str_contains($textarr[ $i ], $needle)) {
                $textarr[ $i ] = str_replace($needle, $replace, $textarr[ $i ]);
                $changed       = true;
            }
        }
    } else {
        // Extract all $needles.
        $needles = array_keys($replace_pairs);

        // Loop through delimiters (elements) only.
        for ($i = 1, $c = count($textarr); $i < $c; $i += 2) {
            foreach ($needles as $needle) {
                if (str_contains($textarr[ $i ], $needle)) {
                    $textarr[ $i ] = strtr($textarr[ $i ], $replace_pairs);
                    $changed       = true;
                    // After one strtr() break out of the foreach loop and look at next element.
                    break;
                }
            }
        }
    }

    if ($changed) {
        $haystack = implode('', $textarr);
    }

    return $haystack;
}

/*
 * A helper function for nl2p.
 */
function wp_html_split($input)
{
    return preg_split(get_html_split_regex(), $input, -1, PREG_SPLIT_DELIM_CAPTURE);
}

/*
 * A helper function for nl2p.
 */
function _autop_newline_preservation_helper($matches)
{
    return str_replace("\n", '<WPPreserveNewline />', $matches[0]);
}

/*
 * A helper function for nl2p.
 */
function get_html_split_regex()
{
    static $regex;

    if (! isset($regex)) {
		// phpcs:disable Squiz.Strings.ConcatenationSpacing.PaddingFound -- don't remove regex indentation
        $comments =
            '!'             // Start of comment, after the <.
            . '(?:'         // Unroll the loop: Consume everything until --> is found.
            .     '-(?!->)' // Dash not followed by end of comment.
            .     '[^\-]*+' // Consume non-dashes.
            . ')*+'         // Loop possessively.
            . '(?:-->)?';   // End of comment. If not found, match all input.

        $cdata =
            '!\[CDATA\['    // Start of comment, after the <.
            . '[^\]]*+'     // Consume non-].
            . '(?:'         // Unroll the loop: Consume everything until ]]> is found.
            .     '](?!]>)' // One ] not followed by end of comment.
            .     '[^\]]*+' // Consume non-].
            . ')*+'         // Loop possessively.
            . '(?:]]>)?';   // End of comment. If not found, match all input.

        $escaped =
            '(?='             // Is the element escaped?
            .    '!--'
            . '|'
            .    '!\[CDATA\['
            . ')'
            . '(?(?=!-)'      // If yes, which type?
            .     $comments
            . '|'
            .     $cdata
            . ')';

        $regex =
            '/('                // Capture the entire match.
            .     '<'           // Find start of element.
            .     '(?'          // Conditional expression follows.
            .         $escaped  // Find end of escaped element.
            .     '|'           // ... else ...
            .         '[^>]*>?' // Find end of normal element.
            .     ')'
            . ')/';
		// phpcs:enable
    }

    return $regex;
}

function login_form()
{
    if (isset($_GET['return_uri']) && is_string($_GET['return_uri'])) {
        $return_uri = htmlspecialchars($_GET['return_uri'], ENT_QUOTES, 'UTF-8');
    }
    // If the port of the requested URL is anything other than 80 or 443, we need to include in
    // the form's post action value.
    if ($_SERVER['SERVER_PORT'] != '80' && $_SERVER['SERVER_PORT'] != '443') {
        $action_prefix = $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['SERVER_NAME'] . ':'
            . $_SERVER['SERVER_PORT'];
    } else {
        $action_prefix = '';
    }
    

    $returned_data = '
		<form method="post" action="' . $action_prefix . '/account/login/">
  
            <fieldset class="login">
                <label for="email">E-Mail Address</label><br>
                <input type="email" size="20" maxlength="60" id="email" name="form_data[email]"><br>
                <label for="password">Password</label><br>
                <input type="password" size="20" maxlength="255" id="password" name="form_data[password]"><br>
                <input type="submit" name="submit" value="Log In" />
            </fieldset>';
    if (isset($return_uri)) {
        $returned_data .= '
			<input type="hidden" name="form_data[return_uri]" value="' . $return_uri . '" />';
    }
    $returned_data .= '
		</form>';
    return $returned_data;
}


function login_redirect(): never
{
    header('Location: http://' . $_SERVER['SERVER_NAME'] . '/login/?return_uri=' . $_SERVER['REQUEST_URI']);
    exit();
}


# Create a random string of lowercased letters and numbers of a given length.
function generate_hash($length)
{
    if (empty($length)) {
        $length = 5;
    }
    // define a corpus of letters and numbers
    $corpus = 'abcdefghijklmnopqrstuvwxyz1234567890';
    $hash = '';

    for ($i = 0; $i < $length; $i++) {
        $corpus = str_shuffle($corpus);
        $hash .= mb_substr($corpus, 0, 1);
    }
    return $hash;
}

/**
 * The most common tags, for a tag cloud, most common first.
 *
 * @param array<int|string, int|string> $tags How many bills have each tag, keyed by tag
 *
 * @return array<int|string, int>
 */
function top_tags(array $tags, int $limit): array
{
    $tags = array_map(intval(...), $tags);
    arsort($tags);

    return array_slice($tags, 0, $limit, true);
}

/**
 * The HTML of a tag cloud: the most common tags, alphabetically, each sized by how many bills have
 * it. Every tag cloud is made here, so that they're all sized alike.
 *
 * Sizes run from .85em, for the least common tag shown, to 2.5em, for the most common, on a
 * logarithmic scale. A few tags are on hundreds of bills and most are on a handful, so on a linear
 * scale nearly every tag would be the smallest size.
 *
 * @param array<int|string, int|string> $tags  How many bills have each tag, keyed by tag
 * @param int                           $limit The most tags to show
 * @param string                        $path  The start of each tag's link
 * @param int[]                         $range The counts that get the smallest and largest sizes, if
 *                                             not this cloud's own, for clouds to be compared
 */
function tag_cloud(array $tags, int $limit = 40, string $path = '/bills/tags/', array $range = []): string
{
    $tags = top_tags($tags, $limit);
    if ($tags === []) {
        return '';
    }

    $smallest_size = .85;
    $largest_size = 2.5;
    $range = $range ?: $tags;
    $least = log(max(1, min($range)));
    $spread = log(max(1, max($range))) - $least;

    ksort($tags, SORT_STRING | SORT_FLAG_CASE);

    $html = '';
    foreach ($tags as $tag => $count) {
        # If every tag is equally common, they're all an ordinary size.
        $size = 1;
        if ($spread > 0) {
            $position = (log(max(1, $count)) - $least) / $spread;
            $size = $smallest_size + ($largest_size - $smallest_size) * max(0, min(1, $position));
        }

        $html .= '<span style="font-size: ' . round($size, 2) . 'em;"><a href="' . $path
            . urlencode((string) $tag) . '/">' . htmlspecialchars((string) $tag, ENT_QUOTES) . '</a></span> ';
    }

    return $html;
}

/**
 * The shape of a section number of the Code of Virginia: a title (such as 2.2, or 8.9A), then the
 * section (such as 2.2-3705.7, or 19.2-83.6:1, or 16.1-69.48:1.01).
 */
const SECTION_NUMBER_PATTERN = '/^\d+(\.\d+[A-Z]?)?-\d+(\.\d+)*(:\d+(\.\d+)*)?$/';

/**
 * The sections of the Code of Virginia that a bill names, in numeric order (§ 58.1-609.2 before
 * § 58.1-609.13), or false if it names none.
 *
 * Each has its `section_number`; and, if it's in the current Code (code_sections, loaded from
 * vacode.org by rs-machine), its `catch_line` and a `url` on vacode.org, with `in_code` true; and
 * `cited_by`, how many other sections of the Code cite it (code_references).
 * A section that isn't in the Code has `in_code` false, and null for the others: the bill may
 * create it, or it may have been repealed or renumbered since. One that isn't even shaped like a
 * section number (which every section in the Code is) was misread from the bill's text, as
 * "60-day" or "59.1-364of" have been, and is left out.
 */
function bill_sections($bill_id)
{
    $bill_id = (int) $bill_id;
    if ($bill_id <= 0) {
        return false;
    }

    $result = mysqli_execute_query(
        $GLOBALS['db'],
        'SELECT DISTINCT bills_section_numbers.section_number, code_sections.catch_line,
            code_sections.section_number IS NOT NULL AS in_code,
            (SELECT COUNT(*) FROM code_references
                WHERE code_references.cites = bills_section_numbers.section_number) AS cited_by
        FROM bills_section_numbers
        LEFT JOIN code_sections
            ON bills_section_numbers.section_number = code_sections.section_number
        WHERE bills_section_numbers.bill_id = ?',
        [$bill_id]
    );
    if ($result === false) {
        return false;
    }

    $sections = [];
    while ($section = mysqli_fetch_assoc($result)) {
        $section['in_code'] = (bool) $section['in_code'];
        $section['cited_by'] = (int) $section['cited_by'];
        if (!$section['in_code'] && !preg_match(SECTION_NUMBER_PATTERN, $section['section_number'])) {
            continue;
        }
        $section['url'] = $section['in_code'] ? 'https://vacode.org/' . $section['section_number'] . '/' : null;
        $sections[] = $section;
    }
    if (count($sections) === 0) {
        return false;
    }

    usort($sections, static fn(array $a, array $b): int => strnatcmp($a['section_number'], $b['section_number']));

    return $sections;
}

/**
 * The number of the section that a bill adds to the Code of Virginia, if it adds exactly one, or
 * null if it adds none, or several, or its text doesn't say which.
 *
 * That's from its enacting clauses, such as "That the Code of Virginia is amended by adding in
 * Chapter 28 of Title 2.2 a section numbered 2.2-2833 as follows:", of which it may have several.
 * The bill may amend existing sections, too.
 *
 * @param string|null $text The bill's text, as HTML (bills_full_text.text).
 */
function new_section_number(?string $text): ?string
{
    // Not the bill's title, which has the same wording but isn't always changed when the bill is.
    $start = stripos((string) $text, 'Be it enacted');
    if ($start === false) {
        return null;
    }
    $text = html_entity_decode(strip_tags(substr((string) $text, $start)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/(?:\s|\\\\n)+/u', ' ', $text) ?? '';

    if (!preg_match_all('/\bamended by adding\b.*?(?:\bas follows\b|\.(?= )|$)/iu', $text, $clauses)) {
        return null;
    }

    $added = [];
    foreach ($clauses[0] as $clause) {
        // Each addition in the clause: "by adding in Title 2.2 a chapter numbered 57, consisting of
        // a section numbered 2.2-5700, and by adding sections numbered 3.2-100 and 3.2-101".
        foreach (preg_split('/\bby adding\b/iu', $clause, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $addition) {
            $number = '\d[\d.A-Z]*-\d+(?:[.:]\d+)*';
            preg_match_all(
                '/\bsections? numbered (' . $number . '(?:(?:,? and |, | through )' . $number . ')*)/iu',
                $addition,
                $lists
            );
            // A chapter or article whose sections aren't listed.
            if ($lists[1] === [] && preg_match('/\b(?:titles?|chapters?|articles?) numbered\b/iu', $addition)) {
                return null;
            }
            foreach ($lists[1] as $list) {
                // However many sections a range has, it's more than one.
                if (stripos($list, ' through ') !== false) {
                    return null;
                }
                preg_match_all('/' . $number . '/iu', $list, $numbers);
                array_push($added, ...$numbers[0]);
            }
        }
    }
    $added = array_values(array_unique($added));

    return count($added) === 1 ? $added[0] : null;
}

/**
 * Whether a section of the Code is the one that a bill added with that number, going by its catch
 * line. The Code Commission may give a bill's section another number, and the bill's to another
 * law, and a section may be repealed, and its number used again.
 *
 * Catch lines are often edited on their way into the Code, so they needn't be identical. (Of the
 * laws of 2011, 2020, 2024, and 2025, the same section's were at least 62% alike, and different
 * sections' at most 50%.)
 *
 * @param string $text The bill's text, as HTML.
 * @param string $catch_line The section's, in the Code (code_sections.catch_line).
 */
function is_section_in_bill(string $text, string $number, string $catch_line): bool
{
    // Without a note of when it's in effect, such as "(Expires July 1, 2029)".
    $catch_line = html_entity_decode($catch_line, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $catch_line = trim(preg_replace('/^\([^)]*\b(?:effective|expires)\b[^)]*\)\s*/iu', '', $catch_line) ?? '');
    if ($catch_line === '' || preg_match('/^(?:repealed|reserved|expired|not set out)\b/i', $catch_line) === 1) {
        return false;
    }

    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/(?:\s|\\\\n)+/u', ' ', $text) ?? '';

    // Some bills' text has the number twice: "§ 9.1-601. § 9.1-601. Law-enforcement…".
    $heading = '/(?:§ ?' . preg_quote($number, '/') . '\. ?)+(.{1,' . mb_strlen($catch_line) . '})/iu';
    preg_match_all($heading, $text, $headings);
    foreach ($headings[1] as $heading) {
        similar_text(mb_strtolower($catch_line), mb_strtolower($heading), $percent);
        if ($percent >= 60) {
            return true;
        }
    }

    return false;
}

/**
 * The section of the Code of Virginia that a bill that became law established, if it established
 * exactly one, and it's in the current Code (which new laws aren't until vacode.org is updated).
 *
 * @return array{section_number: string, catch_line: string, cited_by: int|string}|null
 */
function established_section(int $bill_id): ?array
{
    // The text as enacted: the chapter of the Acts of Assembly, or else the latest version.
    // (bills.full_text is, for older bills, the text as introduced.)
    $result = mysqli_execute_query(
        $GLOBALS['db'],
        'SELECT text
        FROM bills_full_text
        WHERE bill_id = ? AND text IS NOT NULL AND text != ""
        ORDER BY number LIKE "CHAP%" DESC, date_introduced DESC, id DESC
        LIMIT 1',
        [$bill_id]
    );
    $text = $result === false ? null : (mysqli_fetch_assoc($result)['text'] ?? null);
    $number = new_section_number($text);
    if ($number === null) {
        return null;
    }

    $result = mysqli_execute_query(
        $GLOBALS['db'],
        'SELECT section_number, catch_line,
            (SELECT COUNT(*) FROM code_references
                WHERE code_references.cites = code_sections.section_number) AS cited_by
        FROM code_sections
        WHERE section_number = ?',
        [$number]
    );
    $section = $result === false ? null : mysqli_fetch_assoc($result);
    if (!is_array($section) || !is_section_in_bill($text, $number, $section['catch_line'])) {
        return null;
    }

    return $section;
}

/**
 * A link to a section of the Code of Virginia on vacode.org. Its tooltip (see the template's script)
 * shows the section's catch line, the title, chapter, and so on, that it's in, and how many other
 * sections cite it.
 *
 * @param array{section_number: string, catch_line: ?string, cited_by: int|string} $section
 * @param list<array{label: string, identifier: string, name: ?string}> $units Those that it's in, as
 *     code_section_units() has them.
 * @param string $html What to link, as HTML.
 */
function code_section_link(array $section, array $units, string $html): string
{
    $location = array_map(
        static fn(array $unit): string => ucfirst($unit['label']) . ' ' . $unit['identifier']
            . ($unit['name'] !== null && $unit['name'] !== '' ? ', ' . $unit['name'] : ''),
        $units
    );
    $number = htmlspecialchars($section['section_number']);

    return '<a href="https://vacode.org/' . $number . '/" class="code"'
        . ' data-section="' . $number . '"'
        . ' data-catch-line="' . htmlspecialchars((string) $section['catch_line']) . '"'
        . ' data-location="' . htmlspecialchars(json_encode($location)) . '"'
        . ' data-cited-by="' . (int) $section['cited_by'] . '">' . $html . '</a>';
}

/**
 * The HTML of a bill's text with its links to sections of the Code of Virginia, which LIS writes to
 * its own site (law.lis.virginia.gov/vacode/), going to vacode.org instead, with tooltips (see
 * code_section_link()). As on bill pages, a section that isn't in the current Code (see bill_sections()) has no page there, so it isn't linked.
 */
function link_text_to_vacode(string $html): string
{
    $pattern = '~<a\s[^>]*?href=(["\'])https?://law\.lis\.virginia\.gov/vacode/(\d[^/"\'\s]*)/?\1[^>]*>(.*?)</a>~is';
    if (!preg_match_all($pattern, $html, $matches)) {
        return $html;
    }

    $numbers = array_values(array_unique(array_map(rawurldecode(...), $matches[2])));
    $result = mysqli_execute_query(
        $GLOBALS['db'],
        'SELECT section_number, catch_line,
            (SELECT COUNT(*) FROM code_references
                WHERE code_references.cites = code_sections.section_number) AS cited_by
        FROM code_sections
        WHERE section_number IN (' . implode(',', array_fill(0, count($numbers), '?')) . ')',
        $numbers
    );
    if ($result === false) {
        return $html;
    }
    $sections = array_column(mysqli_fetch_all($result, MYSQLI_ASSOC), null, 'section_number');
    $units = code_section_units(array_keys($sections));

    return preg_replace_callback($pattern, static function (array $link) use ($sections, $units): string {
        $number = rawurldecode($link[2]);
        if (!isset($sections[$number])) {
            return '<span title="Not in the current Code of Virginia">' . $link[3] . '</span>';
        }
        return code_section_link($sections[$number], $units[$number] ?? [], $link[3]);
    }, $html) ?? $html;
}

/**
 * The units of the Code of Virginia that each of these sections is in, from its title down to the
 * smallest (code_sections.structure_token, and code_structure), for those that are in the Code.
 *
 * @param list<string> $section_numbers
 * @return array<string, list<array{label: string, identifier: string, name: ?string}>> Section
 *     number => its units, title first. A section that isn't in the Code isn't included.
 */
function code_section_units(array $section_numbers): array
{
    if ($section_numbers === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($section_numbers), '?'));
    $result = mysqli_execute_query(
        $GLOBALS['db'],
        'SELECT section_number, structure_token FROM code_sections
        WHERE section_number IN (' . $placeholders . ') AND structure_token IS NOT NULL',
        array_values($section_numbers)
    );
    if ($result === false) {
        return [];
    }
    $tokens = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $tokens[$row['section_number']] = $row['structure_token'];
    }
    if ($tokens === []) {
        return [];
    }

    // The units, and those above them, which are at most five deep.
    $units = [];
    $wanted = array_unique(array_values($tokens));
    for ($depth = 0; $wanted !== [] && $depth < 8; $depth++) {
        $result = mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT token, parent_token, label, identifier, name FROM code_structure
            WHERE token IN (' . implode(',', array_fill(0, count($wanted), '?')) . ')',
            array_values($wanted)
        );
        if ($result === false) {
            break;
        }
        $wanted = [];
        while ($unit = mysqli_fetch_assoc($result)) {
            $units[$unit['token']] = $unit;
            if ($unit['parent_token'] !== null && !isset($units[$unit['parent_token']])) {
                $wanted[] = $unit['parent_token'];
            }
        }
        $wanted = array_values(array_unique($wanted));
    }

    $ancestry = [];
    foreach ($tokens as $number => $token) {
        $chain = [];
        while ($token !== null && isset($units[$token]) && count($chain) < 8) {
            $unit = $units[$token];
            array_unshift($chain, [
                'label' => $unit['label'],
                'identifier' => $unit['identifier'],
                'name' => $unit['name'],
            ]);
            $token = $unit['parent_token'];
        }
        if ($chain !== []) {
            $ancestry[$number] = $chain;
        }
    }

    return $ancestry;
}

# This is relied on by usort() in bill-full-text.php.
function sort_by_length($a, $b)
{
    return mb_strlen($b) - mb_strlen($a);
}

# The preg_replace_callback() function that marks a defined term in a bill's text (with the pattern
# that Bill2::get_terms() makes), for its definition to be shown. The term is the whole match.
function replace_terms($term)
{
    if (!isset($term)) {
        return false;
    }

    if (is_array($term)) {
        $term = $term[0];
    }

    return '<span class="dictionary">' . $term . '</span>';
}

/**
 * Send an error message formatted as JSON. This requires the text of an error message.
 */
function json_error($text, $status_code = '400 OK')
{
    if (!isset($text)) {
        return false;
    }

    $error = ['error',
        [
            'message' => 'An Error Occurred',
            'details' => $text
        ]
    ];
    $error = json_encode($error);

    /*
     * Return a 400 "Bad Request" error. This indicates that the request was invalid. Whether this
     * is the best HTTP header is subject to debate.
     */
    header('HTTP/1.0 ' . $status_code);

    /*
     * Send an HTTP header defining the content as JSON.
     */
    header('Content-type: application/json');
    echo $error;
}
