<?php

/**
 * The picture on a post to Bluesky about a bill (see includes/class.BillPostImage.php), drawn from
 * what the post stored in bluesky_posts when it was chosen. rs-machine's bill_posts task fetches it
 * to upload with the post, and /admin/bluesky.php shows it. Candidates passed over have none.
 *
 * URL: /bluesky/{bluesky_posts.id}.png
 */

include_once 'includes/settings.inc.php';
include_once 'includes/functions.inc.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!is_int($id)) {
    http_response_code(404);
    exit();
}

// A post's picture never changes, so it's drawn once.
$cache_dir = defined('CACHE_DIR') && is_dir(CACHE_DIR) && is_writable(CACHE_DIR) ? rtrim(CACHE_DIR, '/') : sys_get_temp_dir();
// (basename() and the cast change nothing, $id being a positive integer, but tell static analysis so.)
$cache_path = $cache_dir . '/' . basename('bluesky-' . (int) $id . '.png');

if (!is_readable($cache_path)) {
    $database = new Database();
    $database->connect_mysqli();
    $stmt = mysqli_prepare($GLOBALS['db'], 'SELECT candidate FROM bluesky_posts
        WHERE id = ? AND kind = "bill" AND status <> "skipped"');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $candidate = $row !== null ? json_decode((string) $row['candidate'], true) : null;
    if (!is_array($candidate) || !isset($candidate['bill'], $candidate['action'])) {
        http_response_code(404);
        exit();
    }
    $png = new BillPostImage($candidate)->png();
    if (@file_put_contents($cache_path . '.tmp', $png) !== false) {
        rename($cache_path . '.tmp', $cache_path);
    }
} else {
    $png = (string) file_get_contents($cache_path);
}

header('Content-Type: image/png');
header('Content-Length: ' . strlen($png));
header('Cache-Control: max-age=2592000, public');
echo $png;
