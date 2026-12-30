<?php

###
# Bills' Full Text
# List the full text of individual bills.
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
$year = mysqli_real_escape_string($GLOBALS['db'], $_REQUEST['year']);
$bill = mysqli_real_escape_string($GLOBALS['db'], $_REQUEST['bill']);

# RETRIEVE THE BILL INFO FROM THE DATABASE

# Get the bill's content from the API.
# We append a query string, containing the current time, to avoid getting a cached copy.
$json_url = API_URL . '1.1/bill/' . $year . '/' . $bill . '.json';
$json = get_content($json_url);
$bill = ($json === false) ? null : json_decode($json);

# The API says that there's no such bill (or returned nothing we can use).
if (!is_object($bill) || isset($bill->error) || empty($bill->id)) {
    http_response_code(404);
    include '404.php';
    exit();
}

# Cast this bill as an array, rather than an object, in which the array is wrapped as a result of
# being stored in JSON.
$bill = (array) $bill;

if (
    str_contains($bill['number'], 'hr')
    ||
    str_contains($bill['number'], 'hjr')
    ||
    str_contains($bill['number'], 'sr')
    ||
    str_contains($bill['number'], 'sjr')
) {
    $bill['type'] = 'resolution';
} else {
    $bill['type'] = 'bill';
}

/*
 * Indicate whether this bill amends existing laws. (This affects styling.)
 */
if (
    $bill['type'] == 'bill'
    &&
        (
        mb_stripos($bill['full_text'], 'amend and reenact') !== false
        ||
        mb_stripos($bill['full_text'], 'Proposing an amendment') !== false
        ||
        mb_stripos($bill['full_text'], 'amended and reenacted') !== false
        )
) {
    $bill['amends'] = true;
} else {
    $bill['amends'] = false;
}

/*
 * If this bill isn't amending existing law, but instead is adding a new one, we don't want to
 * highlight every line of text, because that's annoying.
 */
$html_head = '';
if ($bill['amends'] == false) {
    $html_head = '
    <style>
        div.full-text ins {
            background-color: transparent;
        }
    </style>';
}

/*
 * Retrieve from Virginia Decoded all defined terms that apply to the text that this bill
 * proposes to amend (if, indeed, it is amending the Code).
 */
$bill_text = new Bill2();
$bill_text->id = $bill['id'];
if ($bill_text->get_terms() === true) {
    $html_head .= $bill_text->javascript;
    $term_pcres = $bill_text->term_pcres;
}

# Retrieve every version of this bill's text.
$sql = 'SELECT number, date_introduced, text
		FROM bills_full_text
		WHERE bill_id = ' . $bill['id'] . ' AND bills_full_text.text IS NOT NULL
		ORDER BY date_introduced DESC';
$result = mysqli_query($GLOBALS['db'], $sql);
if ($result == false) {
    die('Bill text not found.');
}

$versions = [];
while ($version = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
    $version = array_map(stripslashes_nullsafe(...), $version);

    # The HTML for amended versions of bills is beastly. Clean it up.
    $version['text'] = str_replace('<center><b><br><center><b>', '<center><b>', $version['text']);

    # Convert the <i> tags to <em> tags in the head of the bill, so that we can pretty
    # up the bill text without affecting the header text.  Those tags should be found
    # within the first 20 lines of the bill's text.
    $version['text'] = explode("\r", $version['text']);
    for ($i = 0; $i < 19; $i++) {
        $version['text'][$i] = str_replace('<i>', '<em>', $version['text'][$i]);
        $version['text'][$i] = str_replace('</i>', '</em>', $version['text'][$i]);
        if ($i < count($version['text'])) {
            break;
        }
    }

    /*
     * All subsequent <i> tags should become <ins> tags, and <s> tags should become
     * <del> tags, but only bother if this is a bill that amends existing laws. (Otherwise
     * the whole bill gets highlighted, because it's ALL being inserted.)
     */
    if ($bill['amends'] == true) {
        for ($i = 20; $i < count($version['text']); $i++) {
            $version['text'][$i] = str_replace('<i>', '<ins>', $version['text'][$i]);
            $version['text'][$i] = str_replace('</i>', '</ins>', $version['text'][$i]);
            $version['text'][$i] = str_replace('<s>', '<del>', $version['text'][$i]);
            $version['text'][$i] = str_replace('</s>', '</del>', $version['text'][$i]);
        }
    }
    $version['text'] = implode("\r", $version['text']);

    # If we have a list of terms (in regular expression form), then wrap every use of
    # that term with <span class="dictionary"></span>.
    if (isset($term_pcres)) {
        $version['text'] = preg_replace_callback($term_pcres, replace_terms(...), $version['text']);
    }

    # Link sections of the Code to vacode.org, not to LIS.
    $version['text'] = link_text_to_vacode($version['text']);

    # Every set of centered hyphens should become an HR.
    $version['text'] = str_replace('<center>----------</center>', '<hr>', $version['text']);

    # Indent different sections according to their level.
    // Track the section hierarchy as we process each section
    $section_stack = [];

    $version['text'] = preg_replace_callback(
        '/<p class=(["\']?)section\1>(\s*(?:<[^>]+>)*\s*)([A-Za-z0-9]+)\.\s*/m',
        function ($matches) use (&$section_stack) {
            $quote = $matches[1];
            $prefix_tags = $matches[2];
            $identifier = $matches[3];

            // Determine what type this identifier is
            if (preg_match('/^[A-Z]+$/', $identifier)) {
                $type = 'uppercase';
            } elseif (preg_match('/^[0-9]+$/', $identifier)) {
                $type = 'number';
            } elseif (preg_match('/^[a-z]+$/', $identifier)) {
                $type = 'lowercase';
            } else {
                $type = 'unknown';
            }

            // Find if this type already exists in our stack
            $found_index = array_search($type, $section_stack);

            if ($found_index !== false) {
                // We've seen this type before - return to that level
                $section_stack = array_slice($section_stack, 0, $found_index + 1);
            } else {
                // New type - add it to the stack
                $section_stack[] = $type;
            }

            // Indent based on depth (0-indexed position in stack)
            $indent_level = count($section_stack) - 1;
            $indent_px = $indent_level * 20;
            $outdent_px = 20; // How far to outdent the section identifier

            return '<p class=' . $quote . 'section' . $quote . ' style="margin-left: ' . ($indent_px + $outdent_px) . 'px; text-indent: -' . $outdent_px . 'px;">' . $prefix_tags . $matches[3] . '. ';
        },
        $version['text']
    );

    # Save all of this to an array.
    $versions[] = $version;
}

# There's nothing to show if we don't have the text of any version of this bill.
if (count($versions) === 0) {
    http_response_code(404);
    include '404.php';
    exit();
}
$session_year = $bill['year'];

# PAGE METADATA
$page_title = mb_strtoupper($bill['number']) . ': ' . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES);
$browser_title = 'Full Text of ' . mb_strtoupper($bill['number']) . ' (' . $bill['year'] . '): '
    . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES);
$description = 'The full text of ' . mb_strtoupper($bill['number']) . ', introduced in the ' . $bill['year']
    . ' General Assembly session: ' . html_entity_decode((string) $bill['catch_line'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
$site_section = 'bills';

# PAGE SIDEBAR
$page_sidebar = '
	<div class="box">
		<h3>Explanation</h3>
		<p>For a plain English description of this bill, comments, voting, tagging, etc.,
		<a href="/bill/' . $bill['year'] . '/' . $bill['number'] . '/">return to the main page for
		' . mb_strtoupper($bill['number']) . '</a>.</p>

		<p>This is the actual text of the bill—the legislation itself. Generally this is
		amending existing law, proposing the addition or removal of words from laws that are
		already on the books, but sometimes it’s proposing an entirely new law.</p>';

if ($bill['amends'] == true) {
    $page_sidebar .= '
		<p>Words that are <span style="background-color: #98fb98;">highlighted in green</span> are
		proposed additions to the existing law, and words that are <s style="color:
		#c00;">crossed out in red</s> are proposed to be removed from the existing law.</p>';
}

$page_sidebar .= '
		<p>The numbers with the § symbol before them are references to existing laws, and
		if you click on them they’ll take you to that section of the Code of Virginia. (Those that
		aren’t links aren’t in the current Code, often because the bill would create them.)</p>
	</div>';

# PAGE CONTENT
$page_body = '
<div class="full-text tabs">
	<ul class="tabs">';

# Iterate through to create the tabs.
foreach ($versions as $version) {
    $page_body .= '<li><a href="#' . $version['number'] . '">' . mb_strtoupper($version['number']) . '</a></li>';
}
$page_body .= '
	</ul>';

foreach ($versions as $version) {
    $page_body .= '
		<div id="' . $version['number'] . '" class="bill-text">
			<p style="clear: left;">' . $version['text'] . '</p>
		</div>';
}

$page_body .= '
</div>
<style>
	.bill-text {
		font-family: georgia, "times new roman", times, serif;
		font-size: 16px;
		line-height: 24px;
        padding: 1em;
	}
	.bill-text hr {
		width: 33%;
		border: 0;
    	height: 1px;
    	background-image: linear-gradient(to right, rgba(0, 0, 0, 0), rgba(0, 0, 0, 0.75), rgba(0, 0, 0, 0));
    }
</style>';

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
    'session_year',
    'description',
] as $prop) {
    if (isset(${$prop})) {
        $page->{$prop} = ${$prop};
    }
}
$page->process();
