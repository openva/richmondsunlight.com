<?php

###
# Your Legislators
#
# PURPOSE
# /your-legislators/: who represents an address (or the browser's location) in the General
# Assembly, by way of Open States (see class.Location.php), and what delegates and senators are.
#
###

# INCLUDES
# Include any files or libraries that are necessary for this specific page to function.
include_once 'includes/settings.inc.php';
include_once 'vendor/autoload.php';

# DECLARATIVE FUNCTIONS
# Run those functions that are necessary prior to loading this specific page.
$database = new Database();
$database->connect_mysqli();

# INITIALIZE SESSION
resume_session();

/**
 * The date of the next general election (the Tuesday after the first Monday in November) of a
 * chamber's members, from today on. The House is elected every odd-numbered year, and the Senate
 * every four years, in the years after a presidential election (2023, 2027).
 */
function next_legislative_election(string $chamber): string
{
    $year = (int) date('Y');
    while (true) {
        if ($year % 2 === 1 && ($chamber === 'house' || $year % 4 === 3)) {
            $election = date('Y-m-d', strtotime('first monday of november ' . $year . ' +1 day'));
            if ($election >= date('Y-m-d')) {
                return $election;
            }
        }
        $year++;
    }
}

# PAGE METADATA
$page_title = 'Your Legislators';
$browser_title = 'Who Are My Virginia Legislators? Find Your Delegate and Senator';
$description = 'Who represents you in the Virginia General Assembly? Find your delegate and your state senator by '
    . 'your address or your location.';
$site_section = 'legislators';

# PAGE CONTENT

$page_body = '';

# Determine whether we have enough information to perform a lookup.
$has_address = !empty($_GET['street']) && !empty($_GET['city']) && !empty($_GET['zip']);
$has_coordinates = isset($_GET['latitude'], $_GET['longitude'])
    && $_GET['latitude'] !== '' && $_GET['longitude'] !== '';

# If the form is being submitted with an address or coordinates.
if ($has_address || $has_coordinates) {
    $location = new Location();
    $coordinates = false;

    if ($has_address) {
        $location->street = $_GET['street'];
        $location->city = $_GET['city'];
        $location->zip = $_GET['zip'];
    }

    if ($has_coordinates && is_numeric($_GET['latitude']) && is_numeric($_GET['longitude'])) {
        $location->latitude = (float)$_GET['latitude'];
        $location->longitude = (float)$_GET['longitude'];
        $coordinates = [
            'latitude' => $location->latitude,
            'longitude' => $location->longitude,
        ];
    } elseif ($has_address) {
        $coordinates = $location->get_coordinates();
    }

    if ($coordinates != false) {
        $districts = $location->coords_to_districts();

        if ($districts != false) {
            $district_ids = [];
            if (isset($districts->house)) {
                $house_district_id = (int)$districts->house;
                $district_ids[] = $house_district_id;
            }
            if (isset($districts->senate)) {
                $senate_district_id = (int)$districts->senate;
                $district_ids[] = $senate_district_id;
            }

            if (empty($district_ids)) {
                $page_body .= '<p>Your legislators could not be identified. Try the General Assembly’s
					<a href="https://whosmy.vga.virginia.gov/">official lookup</a>.</p>';
            } else {
                $sql = 'SELECT people.shortname, terms.name_formatted AS name,
					districts.number, districts.id AS district_id, terms.chamber
					FROM terms
					INNER JOIN people
						ON terms.person_id=people.id
					LEFT JOIN districts
						ON terms.district_id=districts.id
					WHERE terms.district_id IN (' . implode(',', $district_ids) . ')
						AND terms.date_started <= CURDATE()
						AND (terms.date_ended IS NULL OR terms.date_ended >= CURDATE())
					ORDER BY terms.chamber = \'senate\'';
                $result = mysqli_query($GLOBALS['db'], $sql);
                if (mysqli_num_rows($result) == 0) {
                    $page_body .= '<p>Your legislators could not be identified. Try the General Assembly’s
					<a href="https://whosmy.vga.virginia.gov/">official lookup</a>.</p>';
                } else {
                    $page_body .= '
					<p>These are the legislators who represent that location in the General Assembly:</p>
					<ul class="your-legislators">';
                    while ($legislator = mysqli_fetch_assoc($result)) {
                        $legislator = array_map(stripslashes_nullsafe(...), $legislator);
                        $page_body .= '
						<li><strong>' . ($legislator['chamber'] === 'house' ? 'Your delegate' : 'Your state senator')
                            . ':</strong> <a href="/legislator/' . htmlspecialchars($legislator['shortname']) . '/">'
                            . htmlspecialchars($legislator['name']) . '</a>, of '
                            . ($legislator['chamber'] === 'house' ? 'House' : 'Senate') . ' District '
                            . htmlspecialchars((string) $legislator['number']) . '</li>';

                        # Save this for updating the user's account.
                        if ($legislator['chamber'] == 'house') {
                            $house_district_id = $legislator['district_id'];
                        } elseif ($legislator['chamber'] == 'senate') {
                            $senate_district_id = $legislator['district_id'];
                        }
                    }
                    $page_body .= '
					</ul>
					<p>Each one’s page has their bills, their votes, video of them speaking, and how to
					contact them. To double-check, or to find your members of Congress, use the General
					Assembly’s <a href="https://whosmy.vga.virginia.gov/">official lookup</a>.
					<a href="/your-legislators/">Look up another address</a>.</p>';

                    # If this is a registered user, update his record to store his location and
                    # districts.
                    if (
                        logged_in() === true
                        && !empty($_GET['zip'])
                        && !empty($_GET['city'])
                    ) {
                        update_user([
                            'zip' => (string) $_GET['zip'],
                            'city' => (string) $_GET['city'],
                            'latitude' => $coordinates['latitude'],
                            'longitude' => $coordinates['longitude'],
                            'house_district_id' => $house_district_id ?? null,
                            'senate_district_id' => $senate_district_id ?? null,
                        ]);
                    }
                }
            }
        } else {
            $page_body .= '<p>Your location could be identified, but we do not have a record of a Virginia
				legislator for that location. If it’s in Virginia, try the General Assembly’s
				<a href="https://whosmy.vga.virginia.gov/">official lookup</a>.</p>';
        }
    } else {
        $page_body .= '<p>Your location could not be identified. If you entered an address, please make sure it
			is correct, or try again with your browser’s location, or use the General Assembly’s
			<a href="https://whosmy.vga.virginia.gov/">official lookup</a>.</p>';
    }
} else {
    $page_body = '
		<p>Everybody in Virginia is represented in the General Assembly by two legislators: a
		delegate, in the House of Delegates, and a senator, in the Senate of Virginia. Enter your
		address, or let your browser share your location, to find out who yours are.</p>
		<style>
			form.address label {
				position: absolute;
				width: 1px;
				height: 1px;
				overflow: hidden;
				clip: rect(0 0 0 0);
				white-space: nowrap;
			}
			form.address fieldset {
				width: 300px;
				margin: 2em auto;
			}
			form input#form-street {
				width: 100%;
			}
			form input#form-city {
				clear: left;
				width: 65%;
			}
			form input#form-zip {
				float: right;
				width: 25%;
			}
			form input[type="submit"] {
				float: right;
			}
			form button#form-use-location {
				float: left;
				margin-top: 0.5em;
			}
			form p#geolocation-error {
				clear: both;
				color: #a00;
				display: none;
				margin-top: 1em;
			}
		</style>
		<form method="get" action="/your-legislators/" class="address">
			<fieldset>

				<label for="form-street">Street Address</label>
				<input type="text" size="39" name="street" id="form-street" placeholder="Street Address" /><br />

				<label for="form-city">City</label>
				<input type="text" size="30" maxlength="30" name="city" id="form-city" placeholder="City" />

				<label for="form-zip">ZIP</label>
				<input type="text" size="5" maxlength="5" name="zip" id="form-zip" placeholder="ZIP" /><br />

				<input type="hidden" name="latitude" id="form-latitude" />
				<input type="hidden" name="longitude" id="form-longitude" />

				<button type="button" id="form-use-location">Use My Location</button>
				<input type="submit" value="Submit" />

				<p id="geolocation-error"></p>
			</fieldset>
		</form>
		<script>
			(function () {
				var button = document.getElementById(\'form-use-location\');
				if (!button) {
					return;
				}

				if (!navigator.geolocation) {
					button.style.display = \'none\';
					return;
				}

				var latitudeInput = document.getElementById(\'form-latitude\');
				var longitudeInput = document.getElementById(\'form-longitude\');
				var addressForm = document.querySelector(\'form.address\');
				var errorMessage = document.getElementById(\'geolocation-error\');

				button.addEventListener(\'click\', function () {
					if (errorMessage) {
						errorMessage.style.display = \'none\';
						errorMessage.textContent = \'\';
					}
					button.disabled = true;
					button.textContent = \'Locating...\';

					navigator.geolocation.getCurrentPosition(function (position) {
						latitudeInput.value = position.coords.latitude;
						longitudeInput.value = position.coords.longitude;

						button.disabled = false;
						button.textContent = \'Use My Location\';

						if (
							!document.getElementById(\'form-street\').value
							&& !document.getElementById(\'form-city\').value
							&& !document.getElementById(\'form-zip\').value
						) {
							addressForm.submit();
						}
					}, function (error) {
						button.disabled = false;
						button.textContent = \'Use My Location\';
						if (errorMessage) {
							errorMessage.style.display = \'block\';
							errorMessage.textContent = \'Unable to retrieve your location: \' + error.message;
						}
					}, {
						enableHighAccuracy: true
					});
				});
			})();
		</script>

		<h2>Your delegate</h2>
		<p>The House of Delegates has 100 members, each elected from a district of about 86,000
		people, for a two-year term. All of them are elected at once, every odd-numbered year; the
		next election is on ' . date('F j, Y', strtotime(next_legislative_election('house'))) . '.</p>

		<h2>Your state senator</h2>
		<p>The Senate has 40 members, each elected from a district of about 216,000 people, for a
		four-year term. All of them are elected at once, too, in the year after each presidential
		election; the next election is on ' . date('F j, Y', strtotime(next_legislative_election('senate'))) . '.</p>

		<p>The districts were drawn by the Supreme Court of Virginia, after the 2020 census, and were
		first used in the 2023 elections. A delegate’s district and a senator’s don’t line up,
		so neighbors can have the same senator but different delegates.</p>

		<h2>Not your member of Congress</h2>
		<p>Delegates and state senators make Virginia’s laws, in Richmond. Your members of the U.S.
		House and Senate, in Washington, are different people, and aren’t listed here. The General
		Assembly’s <a href="https://whosmy.vga.virginia.gov/">official lookup</a> lists them, too.</p>
	';
}

# A lookup's page is about one address, which is in its URL.
if ($has_address || $has_coordinates) {
    $html_head = '
	<meta name="robots" content="noindex">';
}

$page_sidebar = '
	<div class="box">
		<h3>The Official Lookup</h3>
		<p>The General Assembly’s <a href="https://whosmy.vga.virginia.gov/">Who’s My
		Legislator</a> finds your delegate, state senator, and members of Congress, by your
		address or on a map.</p>
	</div>
	<div class="box">
		<h3>All Legislators</h3>
		<p>See <a href="/legislators/">all 140 legislators</a>: 100 delegates and 40 senators.</p>
	</div>';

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
