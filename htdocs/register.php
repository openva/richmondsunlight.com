<?php

###
# Register
#
# PURPOSE
# Allows the user to establish an account.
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

$log = new Log();

# PAGE METADATA
$page_title = 'Register';
$site_section = '';

# INITIALIZE SESSION
session_start();

$html_head = '<script src="/js/vendor/@zxcvbn-ts/core/dist/zxcvbn-ts.js"></script>
			<script src="/js/vendor/@zxcvbn-ts/language-common/dist/zxcvbn-ts.js"></script>
			<script src="/js/vendor/@zxcvbn-ts/language-en/dist/zxcvbn-ts.js"></script>
			<script src="/js/password-test.js?v=' . Page::asset_version() . '"></script>';

# CUSTOM FUNCTIONS
function display_form($form_data)
{
    # Escape what people typed before putting it back into the form.
    $value = function ($field) use ($form_data) {
        return htmlspecialchars((string) ($form_data[$field] ?? ''), ENT_QUOTES, 'UTF-8');
    };

    $returned_data = '
		<form method="post" action="/account/register/" id="registration">
			<fieldset>
				<legend>Create Your Account</legend>
				<table>
					<tr>
						<th><label for="name">Name</label></th>
						<td>
							<input type="text" id="name" name="form_data[name]" size="30" maxlength="60" value="' . $value('name') . '" required /><br />
							<small>Only your first name and last initial will be shown publicly.</small>
						</td>
					</tr>
					<tr>
						<th><label for="organization">Organization/Company</label></th>
						<td>
							<input type="text" id="organization" name="form_data[organization]" size="30" maxlength="128" value="' . $value('organization') . '" /><br />
							<small>If you do this stuff professionally and want that known publicly.</small>
						</td>
					</tr>
					<tr>
						<th><label for="email">E-Mail</label></th>
						<td>
							<input type="email" id="email" name="form_data[email]" size="30" maxlength="60" value="' . $value('email') . '" required /><br />
							<small>It’s our secret. No spam, ever. We promise.</small>
						</td>
					</tr>
					<tr>
						<th><label for="password">Password</label></th>
						<td>
							<input type="password" id="password" name="form_data[password]" id="password" size="30" maxlength="255" required />
							<meter min="0" max="4" optimum="4" low="1" high="2" value="0" id="password-strength-meter" class="meter"></meter>
							<p id="password-strength-text"></p>
						</td>
					</tr>
					<tr>
						<th><label for="password2">Password Again</label></th>
						<td>
							<input type="password" id="password2" name="form_data[password_2]" size="30" maxlength="255" required /><br />
							<small>Enter it one more time so we can check for typos.</small>
						</td>
					</tr>
					<tr>
						<th><label for="url">Website Address</label></th>
						<td>
							<input type="url" id="url" name="form_data[url]" size="30" maxlength="60" value="' . $value('url') . '" /><br />
							<small>Only, of course, if you have a website.</small>
						</td>
					</tr>
					<tr>
						<th><label for="zip">ZIP</label></th>
						<td>
							<input type="text" id="zip" name="form_data[zip]" size="30" maxlength="5" value="' . $value('zip') . '" pattern="[0-9]{5}" /><br />
							<small>So we can ID your legislators, for site customization.</small>
						</td>
					</tr>
					<tr>
						<th><label for="mailing_list">Mailing List</label></th>
						<td>
							<input type="checkbox" id="mailing_list" name="form_data[mailing_list]" value="y" ' . ((($form_data['mailing_list'] ?? '') == 'y') ? 'checked="checked"' : '') . ' />
							<small>May we e-mail you (very rarely)?</small>
						</td>
					</tr>
					<tr>
						<th></th>
						<td><input type="submit" name="submit" value="Create My Account" class="submit" /></td>
					</tr>
				</table>
			</fieldset>
			<div style="display: none;">
				<p>Please leave this blank.</p>
				<input type="text" name="form_data[age]" size="3" tabindex="-1" autocomplete="off" />
			</div>
			<input type="hidden" name="form_data[time]" value="' . time() . '" />
		</form>
	';

    return $returned_data;
}

$page_body = '';

if (isset($_POST['submit'])) {
    $form_data = $_POST['form_data'] ?? [];
    if (!is_array($form_data)) {
        $form_data = [];
    }
    $form_data = array_map(fn ($field) => is_string($field) ? $field : '', $form_data);
    $form_data += array_fill_keys(
        ['name', 'organization', 'email', 'password', 'password_2', 'url', 'zip', 'mailing_list', 'time', 'age'],
        ''
    );

    # Trim everything but the passwords, which are kept exactly as typed.
    foreach ($form_data as $field => $content) {
        if ($field !== 'password' && $field !== 'password_2') {
            $form_data[$field] = trim($content);
        }
    }

    # If somebody filled out this form in an implausibly short time (five seconds), or sent it
    # without the time that the form gives (it's a Unix timestamp), then it's a spammer.
    if (!ctype_digit((string) ($form_data['time'] ?? '')) || (time() - (int) $form_data['time']) <= 5) {
        die();
    }

    # Spammers tend to overload the ZIP field with an extra character.
    if (mb_strlen($form_data['zip']) == 6) {
        die();
    }

    # Spammers also tend to provide a ZIP of "12345," "10001," and "30332."
    if (($form_data['zip'] == '12345') || ($form_data['zip'] == '10001')  || ($form_data['zip'] == '30332')) {
        die();
    }

    # This is a spammer if this request is coming from outside of the U.S., there are no spaces
    # in their name, a URL has been provided, and the ZIP is outside of Virginia.
    $url = 'https://ipapi.co/' . $_SERVER['REMOTE_ADDR'] . '/country/';
    if (
        get_content($url) != 'US'
        &&
        strpos($form_data['name'], ' ') == false
        &&
        !empty($form_data['url'])
        &&
        ($form_data['zip'] < 20101 || $form_data['zip'] > 24700)
    ) {
            die();
    }

    # If the email address ends with ".ru", this is a spammer.
    if (mb_substr($form_data['email'], -3) == '.ru') {
        die();
    }

    # Spammers tend to give URLs that start with "www." and claim to be with one of three tech
    # companies as their organization. Bar anybody registering in this manner.
    if (
        (mb_substr($form_data['url'], 0, 4) == 'www.')
        &&
        in_array($form_data['organization'], array('Apple', 'AT&T', 'microsoft'))
    ) {
        die();
    }

    # Spammers would also fill out the (hidden) age field.
    if (!empty($form_data['age'])) {
        die();
    }

    if (empty($form_data['name'])) {
        $errors[] = 'your name';
    }
    if (empty($form_data['password'])) {
        $errors[] = 'your choice of password';
    } elseif ($form_data['password'] != $form_data['password_2']) {
        $errors[] = 'the <em>same</em> password twice';
    } elseif (mb_strlen($form_data['password']) < 8) {
        $errors[] = 'a password that’s at least 8 characters long';
    }
    if (empty($form_data['email'])) {
        $errors[] = 'your e-mail address';
    } elseif (filter_var($form_data['email'], FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'a valid e-mail address';
    } else {
        # Make sure that this isn't a duplicate user account.
        $sql = 'SELECT id
				FROM users
				WHERE email = ?
				AND password IS NOT NULL';
        $result = mysqli_execute_query($GLOBALS['db'], $sql, [$form_data['email']]);
        if (mysqli_num_rows($result) > 0) {
            $errors[] = 'an e-mail address that’s not already in use; better yet,
				<a href="/account/reset-password/">reset your password</a> and use your existing
				account!';
        }
    }

    if (isset($errors)) {
        $error_text = implode('</li><li>', $errors);
        $page_body = '
			<div id="messages" class="errors">
				<p>Please provide:</p>
				<ul>
					<li>' . $error_text . '</li>
				</ul>
			</div>';

        # Display the registration form again.
        $page_body .= display_form($form_data);
    } else {
        # Validate any provided URL, and silently drop it if it's invalid.
        if (!empty($form_data['url'])) {
            # If there's an at sign in this URL, then it's probably somebody entering an e-mail
            # address, thinking it's a URL.
            if (mb_strstr($form_data['url'], '@') !== false) {
                $form_data['url'] = '';
            } else {
                # Make URLs lowercase.
                $form_data['url'] = mb_strtolower($form_data['url']);

                # If we've got content, but no schema, prepend a schema.
                if (!mb_stristr($form_data['url'], '://')) {
                    $form_data['url'] = 'http://' . $form_data['url'];
                }

                # Validate the URL.
                if (filter_var($form_data['url'], FILTER_VALIDATE_URL) === false) {
                    $form_data['url'] = '';
                }
            }
        }

        # Generate a random eight-digit hash in case this user has to recover his password.
        $chars = 'bcdfghjklmnpqrstvxyz0123456789';
        $hash = mb_substr(str_shuffle($chars), 0, 8);

        # The account's fields. (create_user() leaves out the empty ones.)
        $new_user = [
            'dashboard' => 'y',
            'name' => $form_data['name'],
            'email' => $form_data['email'],
            'password' => $form_data['password'],
            'private_hash' => $hash,
            'organization' => $form_data['organization'] ?? '',
            'url' => $form_data['url'] ?? '',
            'zip' => $form_data['zip'] ?? '',
            'mailing_list' => $form_data['mailing_list'] ?? '',
        ];
        if (!empty($form_data['zip'])) {
            # Get this user's coordinates.
            $location = new Location();
            $location->zip = $form_data['zip'];
            $coordinates = $location->get_coordinates();
            if (is_array($coordinates) && is_numeric($coordinates['latitude'] ?? null) && is_numeric($coordinates['longitude'] ?? null)) {
                $new_user['latitude'] = $coordinates['latitude'];
                $new_user['longitude'] = $coordinates['longitude'];
            }
        }

        # Create a brand-new account. Though it's tempting to merge this new account with
        # any existing account data, it's really just more trouble than it's worth.
        $result = create_user($new_user);

        if ($result === false) {
            # (Not what they entered, which includes their password. create_user() logs why.)
            $log->put('Somebody tried to create an account, and it failed entirely. They are '
                . 'frustrated now.', 6);
            $page_body = '<p>Your registration has failed mysteriously, in a way that indicates
				that some sort of a bug is at work. Please do us a favor and <a
				href="/contact/">contact us</a> to report that you got this error. We’ll figure
				out what went wrong and get you set up with an account in no time.</p>';
        } else {
            # Grab the user data.
            $user = get_user();

            # Generate a random five-digit hash to ID this portfolio. It's in base 30,
            # allowing for a namespace of 24,300,000.
            $chars = 'bcdfghjklmnpqrstvxyz0123456789';
            $hash = mb_substr(str_shuffle($chars), 0, 5);
            $sql = 'INSERT INTO dashboard_portfolios
					SET name = "Bills", public="y", user_id = ' . $user['id'] . ',
					hash = "' . $hash . '", date_created = now()';
            mysqli_query($GLOBALS['db'], $sql);

            # Acknowledge the registration.
            $page_body = '
                <h2>Thanks for Registering!</h2>
                
				<p>Now that you’re set up, you can start tracking legislation.</p>

				<p style="font-family: Georgia, Palatino, \'Times New Roman\', Times, sans-serif;
					font-size: 2em; text-align: center; margin: 2em 0;">
					<a href="/portfolios/">Get Started &gt;&gt;</a>
				</p>

				<p>(Or, if you prefer, you can just <a href="/">go back to the home page</a>.)';

            $log_message = 'New user registration: ' . $user['name'] . ' (' . $user['email'] . ')';
            if (!empty($user['url'])) {
                $log_message .= ' with website: ' . $user['url'];
            }
            $log->put($log_message, 3);
        }
    }
}

# If we're just loading the page.
else {
    # Display the login form, checking off the "y" for the mailing list by default.
    $form_data['mailing_list'] = 'y';
    $page_body .= display_form($form_data);
}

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
] as $prop) {
    if (isset(${$prop})) {
        $page->{$prop} = ${$prop};
    }
}
$page->process();
