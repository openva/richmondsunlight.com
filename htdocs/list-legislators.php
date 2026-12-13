<?php

###
# Representatives Listing Page
#
# PURPOSE
# Lists all current representatives.
#
###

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
resume_session();

# PAGE METADATA
$page_title = 'Legislators';
$browser_title = 'Members of the Virginia General Assembly';
$description = 'The 140 members of the Virginia General Assembly, its 100 delegates and 40 senators, with their parties, '
    . 'districts, and a map of their districts.';
$site_section = 'legislators';
$html_head = '';

# PAGE SIDEBAR
$page_sidebar = '

	<div class="box">
		<h3>Explanation</h3>
		<p>There are 100 members of the House of Delegates and 40 members of the Senate. Each
		represents the people within a single district, and those districts are numbered
		sequentially. Every Virginian is in one House district and in one Senate district, and so is
		represented by one delegate and one senator.</p>

		<p><a href="/your-legislators/">Find out who represents you in the General Assembly!</a></p>

		<p>House members serve just two-year terms, and are reelected every November in odd-numbered
		years—2025, 2027, etc. Senate members serve four-year terms, reelected in 2023, 2027,
		etc.</p>
	</div>
';

# PAGE CONTENT

# Present the tab options.
$page_body = '
<div class="tabs" id="tab_group_one">
    <ul class="tabs">
        <li><a href="#names">Names</a></li>
        <li><a href="#districts">Districts</a></li>
    </ul>';

$page_body .= '<div id="names">';

# Fetch all legislators from the API (cached in Memcached for 1 hour).
$all_legislators = null;
if (MEMCACHED_SERVER != '') {
    $mc = new Memcached();
    $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
    $cached = $mc->get('legislators-list-json');
    if ($mc->getResultCode() == Memcached::RES_SUCCESS) {
        $all_legislators = unserialize($cached);
    }
}
if ($all_legislators === null) {
    $legislators_json = get_content(API_URL . '1.1/legislators.json');
    $all_legislators = ($legislators_json !== false) ? json_decode($legislators_json, true) : array();
    if (MEMCACHED_SERVER != '' && !empty($all_legislators)) {
        $mc->set('legislators-list-json', serialize($all_legislators), 3600);
    }
}
$now = date('Y-m-d');
$current_legislators = array_filter($all_legislators, function ($leg) use ($now) {
    return empty($leg['date_ended']) || $leg['date_ended'] > $now;
});

# Split into chambers.
$house = array_filter($current_legislators, function ($leg) {
    return $leg['chamber'] === 'house';
});
$senate = array_filter($current_legislators, function ($leg) {
    return $leg['chamber'] === 'senate';
});

# Sort each chamber by name.
usort($house, function ($a, $b) {
    return strcmp($a['name'], $b['name']);
});
usort($senate, function ($a, $b) {
    return strcmp($a['name'], $b['name']);
});

if (count($house) > 0) {
    $page_body .= '
	<div class="left_side">
		<h2>House of Delegates</h2>
		<ul>';
    foreach ($house as $legislator) {
        $page_body .= '<li><a href="/legislator/' . $legislator['id'] . '/">' . $legislator['name'] .
            ' (' . $legislator['party'] . '-' . $legislator['place'] . ')</a></li>';
    }
    $page_body .= '</ul>
		</div>';
}

if (count($senate) > 0) {
    $page_body .= '<div class="right_side">
		<h2>Senate</h2>
		<ul>';
    foreach ($senate as $legislator) {
        $page_body .= '<li><a href="/legislator/' . $legislator['id'] . '/">' . $legislator['name'] .
            ' (' . $legislator['party'] . '-' . $legislator['place'] . ')</a></li>';
    }
    $page_body .= '</ul>
	</div>';
}

$page_body .= '</div>';

$page_body .= '<div id="districts">';

// List all districts and their boundaries
$sql = 'SELECT
            terms.name_formatted,
            people.shortname,
            terms.party,
            districts.boundaries,
            districts.chamber,
            districts.number
        FROM terms
        LEFT JOIN people
            ON terms.person_id=people.id
        LEFT JOIN districts
            ON terms.district_id=districts.id
        WHERE
            terms.date_ended IS NULL OR
            terms.date_ended > NOW()
        ORDER BY
            districts.chamber,
            districts.number';
$result = mysqli_query($GLOBALS['db'], $sql);
$districts = array(
    'house' => array(
        'type' => 'FeatureCollection',
        'features' => array()
    ),
    'senate' => array(
        'type' => 'FeatureCollection',
        'features' => array()
    )
);
// The map needs a Mapbox token, which development and testing may not have.
if (MAPBOX_TOKEN === '') {
    $page_body .= '<p>The map of districts isn’t available.</p>';
} elseif (mysqli_num_rows($result) > 0) {
    while ($row = mysqli_fetch_assoc($result)) {
        if (empty($row['boundaries']) || !isset($districts[$row['chamber']])) {
            continue;
        }

        $boundary = json_decode($row['boundaries'], true);
        if (!isset($boundary['features'][0])) {
            continue;
        }

        $feature = $boundary['features'][0];
        // Replace any existing properties with simpler identifying data.
        $feature['properties'] = array(
            'name' => $row['name_formatted'],
            'chamber' => $row['chamber'],
            'number' => $row['number'],
            'shortname' => $row['shortname'],
            'party' => $row['party']
        );

        $districts[$row['chamber']]['features'][] = $feature;
    }

    $html_head .= '<script src="/js/vendor/mapbox-gl/dist/mapbox-gl.js"></script>
    <link href="/js/vendor/mapbox-gl/dist/mapbox-gl.css" rel="stylesheet" />
    <script src="/js/vendor/@turf/turf/turf.min.js"></script>
    <style>
        #district_map { height: 300px; margin-top: 1em; }
        .map-toggle { margin-top: .5em; }
        .map-toggle button { margin-right: .25em; }
        .map-toggle button.active { background-color: #dccbaf; }
    </style>';

    $page_body .= '
    <div class="map-toggle">
        <button type="button" class="active" data-chamber="house">House</button>
        <button type="button" data-chamber="senate">Senate</button>
    </div>
    <div id="district_map"></div>
    <script type="text/javascript">
        $(function() {
            var districtData = ' . json_encode($districts) . ';
            var current = "house";
            var map;

            mapboxgl.accessToken = "' . MAPBOX_TOKEN . '";
            if (mapboxgl.config && typeof mapboxgl.config === "object") {
                mapboxgl.config.EVENTS_URL = null;
            }
            if (typeof mapboxgl.setTelemetryEnabled === "function") {
                mapboxgl.setTelemetryEnabled(false);
            }
            map = new mapboxgl.Map({
                container: "district_map",
                style: "mapbox://styles/mapbox/streets-v11",
                center: [-78.57,37.48],
                zoom: 7
            });
            map.addControl(new mapboxgl.NavigationControl());

            function fitToData() {
                var features = districtData[current].features;
                if (!features.length) {
                    return;
                }
                var bounds = new mapboxgl.LngLatBounds();
                features.forEach(function(feature) {
                    var bbox = turf.bbox(feature);
                    bounds.extend([bbox[0], bbox[1]]);
                    bounds.extend([bbox[2], bbox[3]]);
                });
                map.fitBounds(bounds, { padding: 20 });
            }

            map.on("load", function() {
                map.addSource("boundaries", {
                    "type": "geojson",
                    "data": districtData[current]
                });
                map.addLayer({
                    "id": "boundaries-fill",
                    "type": "fill",
                    "source": "boundaries",
                    "paint": {
                        "fill-color": [
                            "case",
                            ["==", ["get", "party"], "D"], "#0000ff",
                            ["==", ["get", "party"], "R"], "#ff0000",
                            "#00ff00"
                        ],
                        "fill-opacity": 0.2
                    }
                });
                map.addLayer({
                    "id": "boundaries",
                    "type": "line",
                    "source": "boundaries",
                    "layout": {
                        "line-join": "round",
                        "line-cap": "round"
                    },
                    "paint": {
                        "line-color": "#888",
                        "line-width": 3
                    }
                });

                fitToData();
            });

            $(".map-toggle button").on("click", function() {
                var chamber = $(this).data("chamber");
                if (chamber === current) {
                    return;
                }

                current = chamber;
                $(".map-toggle button").removeClass("active");
                $(this).addClass("active");

                var source = map.getSource("boundaries");
                if (source) {
                    source.setData(districtData[current]);
                    fitToData();
                }
            });

            $("#tab_group_one").on("tabchange", function(event, ui) {
                if (ui.newPanel.attr("id") === "districts" && map) {
                    map.resize();
                    fitToData();
                }
            });
                var clickHandler = function(e) {
                    if (!e.features || !e.features.length) {
                        return;
                    }
                    var props = e.features[0].properties || {};
                    if (props.shortname) {
                        window.location = "/legislator/" + props.shortname + "/";
                    }
                };
                map.on("click", "boundaries", clickHandler);
                map.on("click", "boundaries-fill", clickHandler);
                var popup = new mapboxgl.Popup({ closeButton: false, closeOnClick: false, maxWidth: "300px" });
                var popupShortname = null;

                map.on("mouseenter", "boundaries-fill", function(e) {
                    map.getCanvas().style.cursor = "pointer";
                    if (!e.features || !e.features.length) return;
                    var props = e.features[0].properties || {};
                    if (!props.shortname) return;

                    popupShortname = props.shortname;
                    var label = (props.chamber === "house" ? "House" : "Senate") + " District " + props.number;
                    popup.setLngLat(e.lngLat)
                        .setHTML("<strong>" + (props.name || label) + "</strong><br>" + label + "<br><em>Loading…</em>")
                        .addTo(map);

                    $.ajax({ url: "' . API_URL . '1.1/legislator/" + props.shortname + ".json" })
                        .then(function(data) {
                            if (popupShortname !== props.shortname) return;
                            var html = "<img src=\"/images/legislators/thumbnails/" + props.shortname + ".jpg\" height=\"50\" style=\"float:left;margin:0 .5em .5em 0\" />"
                                + "<strong>" + data.name_formatted + "</strong><br>"
                                + label + "<br>"
                                + "Represents: " + data.district_description + "<br>"
                                + "Took Office: " + data.date_started;
                            popup.setHTML(html);
                        });
                });

                map.on("mousemove", "boundaries-fill", function(e) {
                    if (e.features && e.features.length) {
                        var props = e.features[0].properties || {};
                        if (props.shortname !== popupShortname) {
                            // Moved to a different district; trigger fresh popup
                            map.fire("mouseenter", { features: e.features, lngLat: e.lngLat, point: e.point });
                        } else {
                            popup.setLngLat(e.lngLat);
                        }
                    }
                });

                map.on("mouseleave", "boundaries-fill", function() {
                    map.getCanvas().style.cursor = "";
                    popup.remove();
                    popupShortname = null;
                });

                map.on("mousemove", function(e) {
                    var features = map.queryRenderedFeatures(e.point, { layers: ["boundaries", "boundaries-fill"] });
                    map.getCanvas().style.cursor = features.length ? "pointer" : "";
                });
            });
    </script>';
}
$page_body .= '</div>'; // end #districts
$page_body .= '</div>'; // end #tab_group_one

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
    'description',
] as $prop) {
    if (isset(${$prop})) {
        $page->{$prop} = ${$prop};
    }
}
$page->process();
