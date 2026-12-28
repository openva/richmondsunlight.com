<?php

###
# Search suggestions
#
# PURPOSE
# What to suggest as somebody types in a search box (?q=), as JSON: a list of what
# SearchSuggestions::find() returns. (See docs/search.md.)
#
###

include_once 'settings.inc.php';
include_once 'vendor/autoload.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

$q = $_GET['q'] ?? '';
$suggestions = is_string($q) ? SearchSuggestions::find($q) : [];

# They're the same for everybody, and change only nightly, so they may be cached for an hour, or, if
# there are none, a minute, in case that's because the search engine can't be reached. (Without
# Expires, Apache would add a month's: see .htaccess.)
$lifetime = $suggestions === [] ? 60 : 3600;
header('Cache-Control: public, max-age=' . $lifetime);
header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $lifetime) . ' GMT');

echo json_encode(
    $suggestions,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
);
