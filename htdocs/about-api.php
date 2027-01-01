<?php

    ###
    # About the API
    #
    # PURPOSE
    # Describes the APIs that are available
    #
    ###

    # INCLUDES
    # Include any files or libraries that are necessary for this specific
    # page to function.
    include_once 'settings.inc.php';
    include_once 'vendor/autoload.php';

    # PAGE METADATA
    $page_title = 'API v1.1';
    $browser_title = 'Richmond Sunlight API v1.1';
    $description = 'Richmond Sunlight’s free API: JSON about the Virginia General Assembly’s bills, legislators, and votes, '
        . 'and about video by section of the Code of Virginia.';
    $site_section = 'about';

    # SIDEBAR CONTENT
    $page_sidebar = <<<EOD

	<h3>What is "JSON"?</h3>
	<div class="box">
		<p>JSON is a lightweight format for exchanging data. It's supported by every
		programming language and is ideal for retrieving structured data from a server.
		For more information, <a href="https://en.wikipedia.org/wiki/JSON">read the JSON
		entry on Wikipedia</a>.</p>
	</div>

	<h3>How can I put this API to work?</h3>
	<div class="box">
		<p>In PHP, use <a href="https://www.php.net/json_decode">json_decode</a>. In Python,
		use the built-in <a href="https://docs.python.org/3/library/json.html">json</a>
		module. In JavaScript, use <a href="https://developer.mozilla.org/en-US/docs/Web/API/Fetch_API">fetch</a>
		or any HTTP library.</p>
	</div>

	<h3>I Still Don't Understand</h3>
	<div class="box">
		<p>Try our <a href="/downloads/">downloads section</a>, which offers much of the
		same data as single-file downloads in common formats.</p>
	</div>

	<h3>Please Cache!</h3>
	<div class="box">
		<p>Please cache the data you retrieve from Richmond Sunlight rather than serving it
		live to your visitors. When our servers come under strain, we will begin cutting off
		access from high-volume third-party consumers.</p>
	</div>

	<h3>Machine-Readable Spec</h3>
	<div class="box">
		<p>A full <a href="https://api.richmondsunlight.com/openapi.yaml">OpenAPI 3.0
		specification</a> is available for programmatic use.</p>
	</div>

EOD;

    # PAGE CONTENT
    $page_body = <<<EOD

	<p>The Richmond Sunlight API v1.1 provides JSON access to Virginia legislative data.
	All endpoints are served from <code>https://api.richmondsunlight.com/1.1/</code>.
	All responses are JSON. The following endpoints are available:</p>

	<ul class="link-list">
		<li><a href="#bills">List of bills</a></li>
		<li><a href="#bill">Bill detail</a></li>
		<li><a href="#legislators">List of legislators</a></li>
		<li><a href="#legislator">Legislator detail</a></li>
		<li><a href="#vote">Vote detail</a></li>
		<li><a href="#bysection">Bills by code section</a></li>
		<li><a href="#section-video">Video clips by code section</a></li>
		<li><a href="#videos">List of videos</a></li>
		<li><a href="#video">Video detail</a></li>
		<li><a href="#days">List of days</a></li>
		<li><a href="#day">Day detail</a></li>
		<li><a href="#tag-suggest">Tag suggestions</a></li>
	</ul>


	<h2 id="bills">List of bills</h2>

	<h3>Example URI</h3>
	<p><code>https://api.richmondsunlight.com/1.1/bills/2025.json</code></p>

	<h3>Instructions</h3>
	<p>Replace the year with the four-digit session year for which you want a listing of
	all bills.</p>

	<h3>Returns</h3>
	<ul>
		<li>number</li>
		<li>chamber</li>
		<li>date introduced</li>
		<li>status</li>
		<li>outcome</li>
		<li>title</li>
		<li>patron (name and ID)</li>
	</ul>


	<h2 id="bill">Bill detail</h2>

	<h3>Example URI</h3>
	<p><code>https://api.richmondsunlight.com/1.1/bill/2025/hb1.json</code></p>

	<h3>Instructions</h3>
	<p>Replace the year and bill number with the bill you want. Bill numbers must be
	lowercase (e.g., <code>hb41</code>, <code>sb100</code>). Supported prefixes are
	<code>hb</code> (House Bill), <code>sb</code> (Senate Bill), <code>hj</code>
	(House Joint Resolution), <code>sj</code> (Senate Joint Resolution),
	<code>hr</code> (House Resolution), and <code>sr</code> (Senate Resolution).</p>

	<h3>Returns</h3>
	<ul>
		<li>number, year, chamber, type (<code>bill</code> or <code>resolution</code>), and url (the
		bill’s page on Richmond Sunlight)</li>
		<li>catch_line, summary, and notes</li>
		<li>full_text (the bill’s text, as HTML), and text (each version of it, with its date, number,
		and maybe a PDF’s URL)</li>
		<li>changes (the additions to and deletions from the law that the bill would make, as found by
		a program, which misses the additions in most bills from before 2013)</li>
		<li>date_introduced, status, and outcome (<code>passed</code>, <code>failed</code>, or null)</li>
		<li>status_history (everything that has happened to the bill, latest first), and narrative (an
		account of it, written by a language model)</li>
		<li>committee (the last one that the bill was in)</li>
		<li>patron (the chief patron’s name), and their patron_shortname, patron_party,
		patron_district, and so on</li>
		<li>copatron (each copatron’s name and shortname)</li>
		<li>tags</li>
		<li>places (those that the bill names, with their latitude and longitude)</li>
		<li>duplicates (bills with the same summary, but not the same bill carried over to another
		session), related (other bills like it from the same session), and similar (bills like it from
		past years that didn’t become law)</li>
		<li>news (articles about the bill)</li>
		<li>video (clips of the bill being discussed, each with its date, chamber, screenshot, and path,
		and its start, end, and duration in seconds)</li>
	</ul>

	<p>Some of these are left out if the bill doesn’t have them. There are a few other fields, too,
	such as IDs.</p>

	<p>Returns 404 if no bill is found.</p>


	<h2 id="legislators">List of legislators</h2>

	<h3>Example URI</h3>
	<p><code>https://api.richmondsunlight.com/1.1/legislators.json</code></p>
	<p><code>https://api.richmondsunlight.com/1.1/legislators.json?year=2025</code></p>

	<h3>Instructions</h3>
	<p>Returns all current legislators. Optionally filter by session year using the
	<code>year</code> query parameter.</p>

	<h3>Returns</h3>
	<ul>
		<li>id</li>
		<li>name</li>
		<li>chamber (<code>house</code> or <code>senate</code>)</li>
		<li>party</li>
		<li>district</li>
	</ul>


	<h2 id="legislator">Legislator detail</h2>

	<h3>Example URI</h3>
	<p><code>https://api.richmondsunlight.com/1.1/legislator/rcdeeds.json</code></p>

	<h3>Instructions</h3>
	<p>Replace the shortname with the legislator's Richmond Sunlight identifier, which
	appears in the URL on their page (e.g., <code>/legislator/rcdeeds/</code>).
	Shortnames are lowercase and may contain hyphens.</p>

	<h3>Returns</h3>
	<ul>
		<li>id</li>
		<li>name</li>
		<li>chamber</li>
		<li>party</li>
		<li>district</li>
		<li>State Board of Elections ID (<code>sbe_id</code>)</li>
		<li>all bills sponsored, with number, title, date introduced, outcome, and URL</li>
	</ul>

	<p>Returns 404 if no legislator is found.</p>


	<h2 id="vote">Vote detail</h2>

	<h3>Example URI</h3>
	<p><code>https://api.richmondsunlight.com/1.1/vote/2025/1.json</code></p>

	<h3>Instructions</h3>
	<p>Replace the year and LIS vote ID number with the vote you want. The LIS ID is a
	numeric identifier (1–6 digits) found in the vote URL on this site.</p>

	<h3>Returns</h3>
	<ul>
		<li>chamber</li>
		<li>outcome</li>
		<li>tally</li>
		<li>per-legislator record: name, shortname, vote, party, chamber, district, address, date started</li>
	</ul>

	<p>Returns 404 if no vote is found.</p>


	<h2 id="bysection">Bills by code section</h2>

	<h3>Example URI</h3>
	<p><code>https://api.richmondsunlight.com/1.1/bysection/18.2-174.json</code></p>

	<h3>Instructions</h3>
	<p>Replace the section number (URL-encoded if it contains special characters) with
	the Virginia Code section you want. Returns all bills from 2006 forward that cite
	that section in their text.</p>

	<h3>Returns</h3>
	<ul>
		<li>year</li>
		<li>number</li>
		<li>catch line</li>
		<li>summary</li>
		<li>outcome</li>
		<li>chamber</li>
		<li>legislator</li>
	</ul>

	<p>Returns 404 if no bills are found.</p>


	<h2 id="section-video">Video clips by code section</h2>

	<h3>Example URI</h3>
	<p><code>https://api.richmondsunlight.com/1.1/section-video/18.2-174.json</code></p>

	<h3>Instructions</h3>
	<p>Replace the section number with the Virginia Code section you want. Returns video
	clips from legislative proceedings that discuss that section.</p>

	<h3>Returns</h3>
	<ul>
		<li>bill number</li>
		<li>year</li>
		<li>date</li>
		<li>chamber</li>
		<li>time start/end</li>
		<li>screenshot URL</li>
		<li>video URL</li>
	</ul>

	<p>Returns 404 if no clips are found.</p>


	<h2 id="videos">List of videos</h2>

	<h3>Example URI</h3>
	<p><code>https://api.richmondsunlight.com/1.1/videos.json</code></p>
	<p><code>https://api.richmondsunlight.com/1.1/videos.json?year=2025</code></p>
	<p><code>https://api.richmondsunlight.com/1.1/videos.json?chamber=house&amp;committee=appropriations</code></p>

	<h3>Instructions</h3>
	<p>Returns legislative videos, oldest first. Filter them with any of these query parameters:
	<code>year</code>; <code>date</code> (YYYY-MM-DD); <code>chamber</code> (<code>house</code> or
	<code>senate</code>); and <code>committee</code>, a committee’s shortname, which includes its
	subcommittees, and requires <code>chamber</code>. Filters that match no videos return an empty
	list.</p>

	<h3>Returns</h3>
	<ul>
		<li>slug (the video’s permanent ID)</li>
		<li>url (the video’s page on Richmond Sunlight)</li>
		<li>status (<code>available</code>, or <code>processing</code> if there’s nothing to play
		yet)</li>
		<li>meeting (its type—<code>floor</code>, <code>committee</code>, <code>subcommittee</code>,
		or <code>unknown</code>—a label, and its committee and parent committee)</li>
		<li>length (in seconds)</li>
		<li>poster (a picture of the video)</li>
		<li>id</li>
		<li>date</li>
		<li>chamber</li>
		<li>committee</li>
		<li>title</li>
		<li>path</li>
		<li>description</li>
		<li>width/height</li>
		<li>sponsor</li>
		<li>has_transcript</li>
		<li>is_indexed</li>
	</ul>


	<h2 id="video">Video detail</h2>

	<h3>Example URI</h3>
	<p><code>https://api.richmondsunlight.com/1.1/video/k7qm.json</code></p>
	<p><code>https://api.richmondsunlight.com/1.1/video/k7qm.vtt</code> (captions)</p>

	<h3>Instructions</h3>
	<p>Replace <code>k7qm</code> with the slug of the video you want: four characters, found in
	the video list or in the video’s URL on Richmond Sunlight. The <code>.vtt</code> version is the
	video’s transcript as WebVTT captions.</p>

	<h3>Returns</h3>
	<ul>
		<li>slug, url, status, meeting, date, chamber, title, and length, as in the videos list</li>
		<li>pending (parts of the guide still being prepared: <code>transcript</code>,
		<code>bills</code>, or <code>speakers</code>)</li>
		<li>description, width/height, license, and sponsor</li>
		<li>media (the MP4 address, a YouTube ID, and a poster image)</li>
		<li>bills (each bill taken up, with when it was taken up)</li>
		<li>speakers (each legislator who spoke, with when)</li>
		<li>transcript (in turns, each with its speaker and timed lines)</li>
		<li>captions (the WebVTT captions’ URL)</li>
		<li>day (the page about everything that happened that day)</li>
		<li>minutes (the chamber’s minutes for that day, on the day’s page, if there are any)</li>
		<li>same_day (the other videos recorded that day)</li>
	</ul>

	<p>Returns 404 if no video is found.</p>

	<h3>Deprecated: video by ID</h3>
	<p><code>https://api.richmondsunlight.com/1.1/video/123.json</code> still returns a video by its
	numeric ID, with its slug and URL, but video IDs may change, so use the slug instead.</p>


	<h2 id="days">List of days</h2>

	<h3>Example URI</h3>
	<p><code>https://api.richmondsunlight.com/1.1/days.json?year=2026</code></p>

	<h3>Instructions</h3>
	<p>Replace <code>2026</code> with the year you want. Lists every day of that year that has
	anything recorded (video, minutes, a meeting, or a vote or other decision on a bill), or, for a
	day yet to happen, anything scheduled (a meeting or a docket), oldest first.</p>

	<h3>Returns</h3>
	<ul>
		<li>date</li>
		<li>url (the day’s page on Richmond Sunlight)</li>
		<li>upcoming (whether the day is yet to happen)</li>
		<li>floor (the chambers that met on the floor: <code>house</code>, <code>senate</code>)</li>
		<li>videos, meetings, and actions (how many of each there were)</li>
	</ul>

	<p>Returns 400 if the year is missing or malformed.</p>


	<h2 id="day">Day detail</h2>

	<h3>Example URI</h3>
	<p><code>https://api.richmondsunlight.com/1.1/day/2026-01-26.json</code></p>
	<p><code>https://api.richmondsunlight.com/1.1/day/latest.json</code> (the most recent day)</p>
	<p><code>https://api.richmondsunlight.com/1.1/day/next.json</code> (the next day with anything
	scheduled: today, or, after 4 p.m., from tomorrow on)</p>

	<h3>Instructions</h3>
	<p>Replace <code>2026-01-26</code> with the date you want. A day that hasn’t happened yet has
	only what’s scheduled for it: each chamber’s floor session, and each meeting and its docket. A
	day’s record fills in over a day or two, as its votes, video, and minutes arrive.</p>

	<h3>Returns</h3>
	<ul>
		<li>date, url, upcoming (whether the day is yet to happen), and in_session (outside of a
		session, a day has only meetings)</li>
		<li>previous and next (the nearest days before and after with records, or with anything
		scheduled)</li>
		<li>chambers (each chamber’s floor session: its videos, its minutes, and its actions on
		bills that weren’t in a committee, and whether it’s scheduled but hasn’t yet met, and when)</li>
		<li>meetings (each committee, subcommittee, or other meeting: its time and place, its
		videos, its actions on bills, and the rest of its docket)</li>
		<li>highlights (up to ten of the day’s bills that are most likely to interest a reader, best
		first, chosen automatically: each one’s bill, the most important thing done to it, the
		reasons it was chosen, such as “Close vote, 45–52” or “2 news stories,” and a clip of its
		discussion, if there is one: where it is in the video, the video’s file and captions, and
		the parts of it that the day’s highlight reel plays), and highlights_updated (when they
		were chosen; a day’s highlights can change for two weeks)</li>
		<li>news (news stories about the day’s bills, from two days before to three days after)</li>
		<li>brief (a few sentences about the day, written by a language model from the day’s
		record alone, and checked against it, with the model that wrote it and when; null if there’s
		none)</li>
		<li>site_activity (comments posted that day on the day’s bills, how those bills are doing
		in our polls, and the year’s bills that the most people looked at that day)</li>
		<li>coming_up (on the most recent day only: the next day with anything scheduled, its page’s
		url, and its meetings and dockets; schedule_url is deprecated, and is the same as url)</li>
	</ul>
	<p>Each action has its bill, its text, its type (e.g., <code>passed</code>,
	<code>committee</code>, <code>subcommittee</code>, <code>reading</code>), its outcome
	(<code>advanced</code>, <code>stopped</code>, or <code>incorporated</code>), and its vote (the
	tally, or that it was a voice vote, whether it was close, and the roll call’s URL).</p>

	<p>Returns 404 if nothing is recorded or scheduled for that date.</p>


	<h2 id="tag-suggest">Tag suggestions</h2>

	<h3>Example URI</h3>
	<p><code>https://api.richmondsunlight.com/1.1/tag-suggest?term=crime</code></p>

	<h3>Instructions</h3>
	<p>Provide a partial tag string via the <code>term</code> query parameter. Returns
	matching tag names for use in autocomplete or tag lookup.</p>

	<h3>Returns</h3>
	<p>Array of matching tag name strings (e.g., <code>["crime", "firearm",
	"weapon"]</code>).</p>

	<p>Returns 404 if no tags match.</p>

EOD;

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
