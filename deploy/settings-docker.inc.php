<?php

###
# Site Settings
#
# PURPOSE
# All the constants intended to be accessible throughout the site.
#
###

if (!function_exists('rs_define')) {
    /**
     * Define a constant unless it was already provided (e.g., via local overrides).
     */
    function rs_define(string $name, $value): void
    {
        if (!defined($name)) {
            define($name, $value);
        }
    }
}

$rs_local_settings_file = __DIR__ . '/settings.local.inc.php';
if (is_readable($rs_local_settings_file)) {
    require $rs_local_settings_file;
}

# THE CURRENT SESSION
# As defined by Richmond Sunlight's database
rs_define('SESSION_ID', 31);

# Is this the main session or a special session? As defined by Richmond Sunlight's database.
rs_define('SESSION_SUFFIX', '');

# As defined by the GA LIS' database.
rs_define('SESSION_LIS_ID', '251');

# As defined by the GA LIS' database, based on an internal ID.
rs_define('SESSION_LIS_API_ID', '59');

# As defined by the year.
rs_define('SESSION_YEAR', 2025);

# Start and end of this session.
rs_define('SESSION_START', '2025-01-10');
rs_define('SESSION_END', '2025-02-25');

# ENVIRONMENT
# Set to false for Docker/development, true for production
rs_define('IS_PRODUCTION', false);

# Base URL for this site (used in redirects, canonical links, etc.)
if (php_sapi_name() !== 'cli' && isset($_SERVER['HTTP_HOST'])) {
    $rs_scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    rs_define('SITE_BASE_URL', $rs_scheme . '://' . $_SERVER['HTTP_HOST']);
    unset($rs_scheme);
} else {
    rs_define('SITE_BASE_URL', 'https://www.richmondsunlight.com');
}

# Set the FTP auth pair for legislative data.
rs_define('LIS_FTP_USERNAME', '');
rs_define('LIS_FTP_PASSWORD', '');

# The DSN to connect to MySQL.
rs_define('PDO_DSN', 'mysql:host=db;dbname=richmondsunlight');
rs_define('PDO_SERVER', 'db');
rs_define('PDO_USERNAME', 'ricsun');
rs_define('PDO_PASSWORD', 'password');
rs_define('MYSQL_DATABASE', 'richmondsunlight');

# The API URL.
rs_define('API_URL', 'http://api/');

# How many comments somebody may post in five minutes (process-comments.php), from one address. The
# site allows 10, but the browser tests all comment from one address, and can post more than that
# in a run, or in two runs in a row.
rs_define('COMMENTS_PER_FIVE_MINUTES', 1000);

# Specify how to connect to Memcached.
rs_define('MEMCACHED_SERVER', 'memcached');
rs_define('MEMCACHED_PORT', '11211');

# The server that Manticore, the search engine, is on, for SearchServer. If it's empty, it's this one.
# (rs-machine's deployment sets it.)
rs_define('MANTICORE_SERVER', '');

# Keep visitors' sessions in a SQLite database, as production does (see settings-default.inc.php).
# The tests, run by root, start sessions too, and get a database of their own: one that root made
# would be one that Apache couldn't write to. docker-setup-site.sh makes /var/lib/rs-sessions/.
rs_define('PHP_SESSIONS_DB', PHP_SAPI === 'cli'
    ? sys_get_temp_dir() . '/rs-sessions-cli.sqlite'
    : '/var/lib/rs-sessions/sessions.sqlite');
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/class.SqliteSessionHandler.php';
    session_set_save_handler(new SqliteSessionHandler(PHP_SESSIONS_DB), true);
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '1000');
}

# Log PHP errors to a file in the repository's (ignored) logs/ directory, instead of to Apache's
# error log, so that tests can find any warnings that pages raise.
rs_define('PHP_ERROR_LOG', dirname(__DIR__, 2) . '/logs/php-errors.log');
if (is_writable(dirname(PHP_ERROR_LOG))) {
    ini_set('error_log', PHP_ERROR_LOG);
}

# The House Speaker's IDs. This is used in update_vote.php to translate votes credited to
# "H0000," which bizarrely indicates the speaker, to that legislator's ID, and in
# Video::identify_speakers to match the speaker to her identity. Here, H322 and 455 indicate
# Don Scott.
rs_define('HOUSE_SPEAKER_LIS_ID', 'H322');
rs_define('HOUSE_SPEAKER_ID', '455');

# Set the directory to look to for cache data.
rs_define('CACHE_DIR', sys_get_temp_dir());

# ESTABLISH API KEYS

# Open States (Sunlight Foundation) API Key
rs_define('OPENSTATES_KEY', '');

# Open Virginia / Virginia Decoded API Key
# (We're inconsistent in our nomenclature.)
rs_define('OPENVA_KEY', '');
rs_define('VA_DECODED_KEY', '');

# Mapbox API access token
rs_define('MAPBOX_TOKEN', '');

# LIS API token
rs_define('LIS_KEY', '');

# Logging verbosity, on a scale of 1–8
rs_define('LOG_VERBOSITY', 3);

# Slack API URL
rs_define('SLACK_WEBHOOK', '');

# OpenAI API key
rs_define('OPENAI_KEY', '');

# Portfolio email (rs-machine's portfolio_email task; see docs/portfolios.md). PORTFOLIO_EMAIL is
# "off," "dry-run" (log who would get what, and send nothing), "allowlist" (send only to the user
# IDs in PORTFOLIO_EMAIL_ALLOWLIST, separated by commas), or "on" (send to everybody).
rs_define('PORTFOLIO_EMAIL', 'dry-run');
rs_define('PORTFOLIO_EMAIL_ALLOWLIST', '');

# The daily email (rs-machine's daily_email task; see includes/class.DailyEmail.php). DAILY_EMAIL is
# "off," "dry-run" (log who would get it, and send nothing), "allowlist" (send only to the user IDs
# in DAILY_EMAIL_ALLOWLIST, separated by commas), or "on" (send to everybody who's signed up and
# confirmed). It doesn't affect confirmation emails, which the website sends when people sign up.
rs_define('DAILY_EMAIL', 'dry-run');
rs_define('DAILY_EMAIL_ALLOWLIST', '');

# Each evening's post to Bluesky about the day (rs-machine's day_post task; see
# includes/class.DayPost.php). BLUESKY_POST is "off," "dry-run" (write the post and record it in
# bluesky_posts, but don't post it), or "on." It posts as BLUESKY_HANDLE, with an app password
# (Settings > Privacy and security > App passwords, on Bluesky), not the account's own password.
rs_define('BLUESKY_POST', 'dry-run');
rs_define('BLUESKY_HANDLE', 'richmondsunlight.com');
rs_define('BLUESKY_APP_PASSWORD', '');

# The SMTP server that email is sent through, or '' to send with PHP's mail(). (In Docker, it's
# Mailpit, which keeps what it's sent, for tests.)
rs_define('SMTP_HOST', 'mailpit');
rs_define('SMTP_PORT', 1025);
rs_define('AWS_SES_SMTP_USERNAME', '');
rs_define('AWS_SES_SMTP_PASSWORD', '');

# AWS auth info
# This is only used in some RS instances.
rs_define('AWS_ACCESS_KEY', '');
rs_define('AWS_SECRET_KEY', '');

# The list of words that, when used, will lead to instant blacklisting. They're rot 13ed here.
$GLOBALS['banned_words'] = ['fuvg','shpx','nffubyr','chffl','phag','shpxre','zbgureshpxre',
    'shpxvat','pbpxfhpxre','gjng','qvpxurnq'];
foreach ($GLOBALS['banned_words'] as &$word) {
    $word = str_rot13($word);
}

# Format money for the U.S.
setlocale(LC_MONETARY, 'en_US');

# Set the timezone.
date_default_timezone_set('America/New_York');

/*
 * Dynamically determine whether the legislature is in session and whether it's legislative season.
 */
if (
    time() >= strtotime(SESSION_START)
    &&
    time() <= strtotime(SESSION_END)
) {
    define('IN_SESSION', true);
} else {
    define('IN_SESSION', false);
}
if (date('n') >= 11 || date('n') <= 4) {
    define('LEGISLATIVE_SEASON', true);
} else {
    define('LEGISLATIVE_SEASON', false);
}
