<?php

###
# Map Data
#
# PURPOSE
# The shapes for the maps of districts and localities, as GeoJSON, at /map/{set}.json. See
# class.MapData.php.
#
###

include_once 'settings.inc.php';
include_once 'vendor/autoload.php';

$set = (string) ($_GET['set'] ?? '');
$json = in_array($set, MapData::SETS, true) ? new MapData()->get($set) : null;

if ($json === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'No such map.';
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=' . MapData::CACHE[$set]);
// With an Expires header of its own, the response is left alone by mod_expires, which would
// otherwise add a month to it.
header('Expires: ' . gmdate('D, d M Y H:i:s', time() + MapData::CACHE[$set]) . ' GMT');
echo $json;
