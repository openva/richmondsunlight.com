<?php

###
# Contact
#
# PURPOSE
# Let people provide feedback.
#
###

# INCLUDES
# Include any files or libraries that are necessary for this specific
# page to function.
include_once 'includes/settings.inc.php';
include_once 'vendor/autoload.php';

# DECLARATIVE FUNCTIONS
# Run those functions that are necessary prior to loading this specific
# page.
$database = new Database();
$database->connect_mysqli();

# INITIALIZE SESSION
resume_session();

# LOCALIZE AND CLEAN UP VARIABLES
if (isset($_POST['form_data'])) {
    $form_data = $_POST['form_data'];
}

# PAGE METADATA
$page_title = 'Contact';
$description = 'How to get in touch with Richmond Sunlight.';
$site_section = '';

# PAGE CONTENT

function show_form($form_data)
{
    $returned_data = '
    <style>
        fieldset {
            padding: 0.5em;
        }
        label {
            display: block;
            font-weight:bold;
        }
    </style>
    <form name="comments" method="post" action="/contact/">
    
        <fieldset>
            <label for="message-name">Your name</label>
            <input type="text" name="form_data[name]" id="message-name" size="30" value="' . $form_data['name'] . '" />
        </fieldset>

        <fieldset>
            <label for="message-email">Your e-mail address</label>
            <input type="text" name="form_data[email]"  id="message-email" size="30" value="' . $form_data['email'] . '" />
        </fieldset>

        <fieldset>
            <label for="message-subject">Subject</label>
            <input type="text" name="form_data[subject]" id="message-subject" size="30" value="' . $form_data['subject'] . '" />
        </fieldset>

        <fieldset>
            <label for="message-comments">Message</label>
            <textarea name="form_data[comments]" id="message-comments" cols="50" rows="10">' . $form_data['comments'] . '</textarea>
        </fieldset>

		<div style="display: none;">
			<input type="text" size="2" maxlength="2" name="form_data[zip]" id="message-zip" />
			<label for="message-zip">Leave this field empty</label><br />
            <input type="text" size="10" maxlength="10" name="form_data[secret]" id="message-secret" value="' . time() * 2 . '" />
			<label for="message-secret">Leave this field set to its default value</label><br />
		</div>

		<p><input type="submit" name="submit" value="Send Mail"></p>
	</form>';
    return $returned_data;
}

# If the form has been submitted
if (isset($_POST['form_data'])) {
    /*
     * Block non-US IPs (production only). This is where most spam comes from.
     */
    if (!defined('IS_PRODUCTION') || IS_PRODUCTION) {
        $url = 'http://ip-api.com/json/' . $_SERVER['REMOTE_ADDR'];
        $json = get_content($url);
        if ($json !== false) {
            $ip_data = json_decode($json);
            if ($ip_data !== false) {
                if ($ip_data->countryCode != 'US') {
                    die();
                }
            }
        }
    }

    # Give spammers the boot.
    if (!empty($form_data['zip'])) {
        die();
    }

    # Prohibit any emails sent suspiciously quickly. (We double the timestamp value because
    # spammers will plug in a timestamp value.)
    if (empty($form_data['secret'])) {
        die();
    }
    $time_elapsed = time() - ($form_data['secret'] / 2);
    if ($time_elapsed <= 10 || $time_elapsed > 604800) {
        die();
    }
    # Filter out newlines to block injection attacks.
    $form_data['email'] = preg_replace("/\r/", "", $form_data['email']);
    $form_data['email'] = preg_replace("/\n/", "", $form_data['email']);
    $form_data['name'] = preg_replace("/\r/", "", $form_data['name']);
    $form_data['name'] = preg_replace("/\n/", "", $form_data['name']);

    # Limit the string length and strip slashes; the former being to, again, block injection attacks.
    $form_data = array_map(stripslashes_nullsafe(...), $form_data);
    $form_data = array_map(trim(...), $form_data);
    $form_data['subject'] = mb_substr($form_data['subject'], 0, 80);
    $form_data['name'] = mb_substr($form_data['name'], 0, 80);
    $form_data['email'] = mb_substr($form_data['email'], 0, 50);

    # Make sure it's all good.
    if (empty($form_data['name'])) {
        $errors[] = 'your name is missing';
    }
    if (empty($form_data['email'])) {
        $errors[] = 'your email address is missing';
    } elseif (!validate_email($form_data['email'])) {
        $errors[] = 'your email address is not a valid email address';
    }
    if (empty($form_data['subject'])) {
        $errors[] = 'the subject of your message is missing';
    }
    if (empty($form_data['comments'])) {
        $errors[] = 'the contents of your message are missing';
    }

    preg_match_all('/https?:/', $form_data['comments'], $matches);
    if (count($matches[0]) >= 3) {
        $errors[] = 'there are ' . count($matches[0])  . ' website addresses in your email — ' .
            'that’s a hallmark of spam, so please drop it down to no more than 2';
    }


    if (isset($errors)) {
        $page_body = '
		<div class="error">
			<p>All is not well with your e-mail — please correct the following:</p>
			<ul>';
        foreach ($errors as $error) {
            $page_body .= '<li>' . $error . '</li>';
        }
        $page_body .= '
			</ul>
		</div>';
        $page_body .= show_form($form_data);
    } else {
        /*
         * In which we reinvent Bayesian filtering but, like...badly.
         */
        $spam_strings = [
            'explainer video' => 3,
            'click here' => 5,
            'guest post' => 5,
            'affiliate account' => 5,
            'affiliate sales' => 5,
            'content syndication' => 5,
            'growth hacking' => 5,
            'LinkedIn' => 3,
            'lead prospecting' => 5,
            ' SEO ' => 5,
            'low pricing' => 3,
            'copyright' => 3,
            'under penalty of perjury' => 5,
            'bitcoin' => 3,
            'blockchain' => 3,
            ' keto ' => 5,
            'financial assistance' => 3,
            'from home' => 3,
            'social media' => 3,
            'financing' => 3,
            'http' => 1,
            'bit.y' => 2,
            'discount' => 2,
            '$' => 2,
            'hacking' => 2,
            'opt out' => 3,
            'marketing' => 3,
            'marketing plan' => 5,
            'marketing messages' => 5,
            'manifestation' => 4,
        ];

        /*
         * Tally the message's spam score, to see if it exceeds the threshold of 5 points.
         */
        $score = 0;
        foreach ($spam_strings as $spam_string => $points) {
            $present = substr_count(strtolower($form_data['comments']), strtolower($spam_string));
            if ($present != false) {
                $score = $score + ($present * $points);
                if ($score >= 5) {
                    $is_spam = true;
                    break;
                }
            }
        }

        /*
         * This is spam. End silently.
         */
        if ($is_spam) {
            http_response_code(404);
            die();
        }

        $form_data['comments'] = 'From: "' . $form_data['name'] . '" <' . $form_data['email'] . '>'
            . "\n\n" . $form_data['comments'];

        mail(
            'waldo@jaquith.org',
            $form_data['subject'],
            $form_data['comments'],
            'From: waldo@jaquith.org' . "\n" .
            'Reply-To: ' . $form_data['name'] . ' <' . $form_data['email'] . ">\n" .
            'X-Originating-IP: ' . $_SERVER['REMOTE_ADDR'] . "\n" .
            'X-Originating-URL: ' . $_SERVER['REQUEST_URI'] . "\n" .
            'X-Time-Elapsed: ' . $time_elapsed . "\n" .
            'X-Spam-Score: ' . $score
        );
        $page_body .= '<p>Email sent. Thanks for writing!</p>';
    }
} else {
    /*
     * Spammers have no referrer -- block them (production only).
     */
    if ((!defined('IS_PRODUCTION') || IS_PRODUCTION) && (!isset($_SERVER['HTTP_REFERER']) || $_SERVER['HTTP_REFERER'] == '')) {
        die();
    }

    # Retrieve the user data to populate the comment form.
    # Grab the user data.
    if (logged_in() === true) {
        $user = get_user();
        if (!empty($user['name'])) {
            $form_data['name'] = $user['name'];
        }
        if (!empty($user['email'])) {
            $form_data['email'] = $user['email'];
        }
    }

    $page_body = '<p>Found a mistake? Have some extra information? Just want to call to say “I love
		you”? Bring it on. <em>Completing this form will send an email to Richmond Sunlight,
		not to any member of the General Assembly.</em></p>';
    $page_body .= @show_form($form_data);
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
    'description',
] as $prop) {
    if (isset(${$prop})) {
        $page->{$prop} = ${$prop};
    }
}
$page->process();
