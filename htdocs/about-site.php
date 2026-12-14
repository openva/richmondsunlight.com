<?php

    ###
    # About the Site
    #
    # PURPOSE
    # Basic information about this website.
    #
    ###

    # INCLUDES
    # Include any files or libraries that are necessary for this specific
    # page to function.
    include_once 'includes/settings.inc.php';
    include_once 'vendor/autoload.php';

    # PAGE METADATA
    $page_title = 'About the Site';
    $description = 'Who runs Richmond Sunlight, where its information about the Virginia General Assembly comes from, '
        . 'how often it’s updated, and which parts are made by software.';
    $site_section = 'about';

    # PAGE CONTENT
    $page_body = <<<EOD
		<h2>Overview</h2>
		<p>Richmond Sunlight is a free, non-partisan record of the Virginia General Assembly: every
		bill since 2006, with its text, its history, and its votes; how each legislator voted; video
		of the floor sessions and committee meetings, with transcripts; and what the legislature did
		each day. It is independent, and in no way affiliated with the General Assembly or the state
		government.</p>

		<h2>Who Runs It</h2>
		<p>Richmond Sunlight is a program of <a href="http://www.openva.com/">Open Virginia</a>, a
		not-for-profit organization. It was created, and is run, by
		<a href="https://waldo.jaquith.org/">Waldo Jaquith</a>, as a volunteer, and he pays for it
		out of his own pocket. It has no advertising, allows no third-party trackers, and
		aggressively protects visitors’ privacy. Several years of legislative video were sponsored
		by dozens of individual donors, back when video was only available by buying DVDs from the
		General Assembly, and they are credited on the individual videos that they sponsored.
		<a href="https://github.com/openva/richmondsunlight.com">The site’s source code is
		public</a>.</p>

		<h2 id="data">The Data</h2>
		<p>All data about bills—titles, numbers, patrons, text, status, votes, and so on—comes from
		the <a href="https://lis.virginia.gov/">General Assembly’s Legislative Information
		System</a> (LIS), the legislature’s own service, through its
		<a href="https://lis.virginia.gov/data-files">data files</a> and
		<a href="https://lis.virginia.gov/developers">its API</a>. Between 6 a.m. and 11 p.m., the
		site checks LIS for:</p>
		<ul class="classic">
			<li>bills’ histories (each action and vote), every ten minutes;</li>
			<li>bills’ text, every twenty minutes;</li>
			<li>new bills, their patrons, and their summaries, every hour;</li>
			<li>committee meetings and dockets, several times a day;</li>
			<li>votes, legislator by legislator, five times a day, after floor sessions are likely to
			have ended; and</li>
			<li>legislators and committees, once a day.</li>
		</ul>
		<p>Video, and everything made from it, arrives each evening. The clerks’ minutes of each
		floor session arrive a day or so after it.</p>

		<p>Election history comes from <a href="https://www.elections.virginia.gov/">the
		Department of Elections</a>, and news coverage of bills from Virginia news sites, such as the
		Virginia Mercury and Cardinal News.</p>

		<h2 id="how-its-made">What’s Made by Software</h2>
		<p>Some of what’s on the site isn’t from the legislature’s records as such, but is made from
		them by software. All of it is made automatically, so any of it can be wrong. Please
		<a href="/contact/">say so</a> when it is.</p>

		<ul class="classic">
			<li><strong>Transcripts</strong> of video come from the closed captions, which are
			transcribed in real time, and so are far from perfect. A video without captions is
			transcribed from its sound by speech recognition software (OpenAI’s Whisper). Each
			transcript says which it is.</li>
			<li><strong>Which bill is being taken up</strong> in a video, and <strong>who is
			speaking</strong>, are read from the names and bill numbers shown on the screen, and
			matched to the legislature’s records.</li>
			<li><strong>A day’s highlights</strong> are chosen by a formula: from what was done to
			each bill, how close and how partisan its votes were, how long it was debated, whether it
			was in the news, and how many people looked at it here. Each says why it was
			chosen.</li>
			<li><strong>The account of each day</strong>, at the top of its page, is written by a
			language model (from OpenAI), from that day’s records alone. Before it’s shown, every
			bill and every number in it is checked against those records, and if anything doesn’t
			match, it isn’t shown.</li>
			<li><strong>The summary of a bill’s progress</strong>, above some bills’ histories, is
			written by a language model (from OpenAI), from the bill’s history. It isn’t checked the
			same way, so the history below it is the record.</li>
		</ul>

		<h2>Thanks To</h2>
		<ul class="classic">
			<li>Frosty Landon of the <a href="http://www.opengovva.org/">Virginia Coalition for
			Open Government</a>, for inspiration</li>
			<li>Bill Wilson and Bert Morton, of
			<a href="https://dlas.virginia.gov">Division of Legislative Automated Systems</a>, for
			going above and beyond traditional expectations of government responsiveness when this
			site was being built</li>
			<li>David Poole, of <a href="http://www.vpap.org/">Virginia Public Access
			Project</a>, for setting a good example, and</li>
			<li>the nearly 100 people who alpha and beta tested the website, providing
			invaluable ideas, advice, and support.</li>
		</ul>

EOD;

    $page_sidebar = <<<EOD
		<div class="box">
			<h3>Words of Praise</h3>

			<p>The go-to site for tracking bills, minutes and votes...[i]t <strong>puts the General
			Assembly’s official site to shame</strong>.<br />
			–<a href="http://www.roanoke.com/editorials/wb/273845"><em>Roanoke Times</em> editorial
			board</a></p>

			<p>“...the most <strong>wonderful</strong> tool any state government could ever
			wish for... quickly becoming the semi-official guide to Virginia lawmaking...”<br
			/>
			—<a href="http://blog.washingtonpost.com/rawfisher/2008/01/blogger_of_the_month_richmond.html">Marc
			Fisher, <em>The Washington Post</em></a></p>

			<p>“...an <strong>outstanding</strong> Web site...[that] deserves credit for
			making the legislative process more public, more accessible, and more
			accountable.”<br />
			—<a href="http://hamptonroads.com/2008/01/web-removes-mystery-general-assembly-maze"><em>The
			Virginian-Pilot</em> editorial board</a></p>

			<p>“[Richmond Sunlight] has done the state <strong>a signal
			service</strong>...”<br />
			—Barton Hinkle, <em>Richmond Times-Dispatch</em></p>

			<p>“Richmond Sunlight is <strong>a great resource</strong>...”<br />
			—<a href="http://delegatekeam.org/?p=339">Del. Mark Keam (D-Vienna)</a></p>

		</div>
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
