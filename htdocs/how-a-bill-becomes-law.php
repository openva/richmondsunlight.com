<?php

###
# How a Bill Becomes Law
#
# PURPOSE
# /about/how-a-bill-becomes-law/: the path of a bill through the General Assembly and the
# governor, with real bills, from the most recent session that's over, at each stage (see
# class.BillProcess.php).
#
###

include_once 'includes/settings.inc.php';
include_once 'vendor/autoload.php';

$database = new Database();
$database->connect_mysqli();

resume_session();

$session = BillProcess::session();
$year = $session['year'] ?? null;

/*
 * Bills that went through a stage, as a list. Each bill is shown once on the page, where it
 * can be, so that the page shows as many bills as it can.
 */
$shown = [];
$examples = function (string $stage, string $introduction, int $count = 2) use ($session, &$shown): string {
    if ($session === null) {
        return '';
    }
    $bills = BillProcess::examples($stage, $session);
    $fresh = array_values(array_filter($bills, fn($bill) => !isset($shown[$bill['number']])));
    $bills = array_slice(array_merge($fresh, array_diff_key($bills, $fresh)), 0, $count);
    if ($bills === []) {
        return '';
    }
    $html = '
		<div class="process-examples">
			<p>' . $introduction . '</p>
			<ul>';
    foreach ($bills as $bill) {
        $shown[$bill['number']] = true;
        $html .= '
				<li><a href="/bill/' . $session['year'] . '/' . $bill['number'] . '/">'
            . mb_strtoupper($bill['number']) . '</a>, '
            // Catch lines are stored with their entities ("&amp;") already encoded.
            . htmlspecialchars(rtrim((string) $bill['catch_line'], '.'), ENT_QUOTES, 'UTF-8', false)
            . ': “' . htmlspecialchars(BillProcess::action_text($bill['action']), ENT_QUOTES, 'UTF-8', false) . '” ('
            . date(substr($bill['date'], 0, 4) == $session['year'] ? 'F j' : 'F j, Y', strtotime($bill['date'])) . ')</li>';
    }
    return $html . '
			</ul>
		</div>';
};

$tally = $session !== null ? BillProcess::tally($session['id']) : null;
$number = fn(int $n): string => number_format($n);

# PAGE METADATA
$page_title = 'How a Bill Becomes Law in Virginia';
$description = 'How a bill becomes law in Virginia, step by step: committees, votes in the House of Delegates and the '
    . 'Senate, the governor’s signature, amendments, and vetoes, with real bills from '
    . ($year ?? 'the General Assembly') . ' at each stage.';
$site_section = 'about';

# PAGE CONTENT
$page_body = '
	<p>To become law in Virginia, a bill has to get through a committee and then a vote of the
	whole chamber, first in the chamber where it was introduced and then in the other one. The
	House of Delegates and the Senate have to pass exactly the same words. Then the governor
	has to sign it, or at least not veto it.</p>';

if ($tally !== null && $tally['introduced'] > 0) {
    $page_body .= '
	<p class="process-tally">Most bills don’t make it. In ' . $year . ', legislators introduced '
        . $number($tally['introduced']) . ' bills. ' . $number($tally['law']) . ' became law, and '
        . $number($tally['vetoed']) . ' ' . ($tally['vetoed'] === 1 ? 'was' : 'were') . ' vetoed. '
        . $number($tally['failed_committee']) . ' died in committee'
        . ($tally['incorporated'] > 0 ? ', and ' . $number($tally['incorporated']) . ' were folded into other bills' : '')
        . '.</p>';
}

$page_body .= '

	<h2 id="introduced">1. A legislator introduces a bill</h2>
	<p>Only a member of the General Assembly can introduce a bill. A bill a governor or a group
	wants still has to be introduced by a delegate or senator, its chief patron, who can be
	joined by co-patrons. Most bills are drafted by the Division of Legislative Services, the
	legislature’s lawyers, and most change the Code of Virginia, by striking out words and
	adding new ones.</p>

	<p>The General Assembly meets every year, starting on the second Wednesday in January. In
	even-numbered years it meets for 60 days, and in odd-numbered years for 30, which it
	routinely extends, to 45 or 46. Bills can be filed in the weeks before the session starts,
	which is called “prefiling.” House bills are numbered HB 1, HB 2, and so on, and Senate
	bills SB 1, SB 2. Each is printed, with a summary.</p>'
    . $examples('filed', 'For example:') . '

	<h2 id="committee">2. A committee decides whether it gets a vote</h2>
	<p>Each bill is referred to one of the committees of the chamber where it was introduced,
	by its subject: education, courts, transportation, and so on. That’s where most bills
	die. Many committees, and most in the House, first send a bill to a subcommittee of a few of
	their members, which hears from the bill’s patron and the public and recommends what the
	committee should do.</p>'
    . $examples('subcommittee', 'Subcommittees’ recommendations:') . '

	<p>A committee can “report” a bill, sending it to the full chamber, as it is, with
	amendments, or as a “substitute,” a new version. A bill that costs money is then
	referred to a second committee, Appropriations in the House, or Finance and
	Appropriations in the Senate.</p>'
    . $examples('reported', 'Bills that committees reported:') . '

	<p>A committee kills a bill by voting to “pass by indefinitely” or to table it, by voting
	against reporting it, or by never voting on it, leaving it in committee when the deadline
	passes. In an even-numbered year, it can “continue” a bill to the next year’s session,
	when it can be taken up again (though that is often a way to kill a bill while pretending
	that it is still under consideration; these bills are largely killed en masse when the
	following year’s session begins).</p>'
    . $examples('killed', 'Bills that died in committee:') . '

	<p>A bill’s patron can also ask that it be “stricken” (withdrawn), or a committee can
	“incorporate” it into a similar bill, so that just one of the bills advances.</p>'
    . $examples('stricken', 'For example:', 1) . '

	<h2 id="floor">3. The whole chamber votes on it</h2>
	<p>Virginia’s constitution requires that a bill be read, by its title, on three different
	days in each chamber, unless four-fifths of the members voting agree to skip that. On
	its second reading, members can amend it, and then it’s “engrossed,” printed with its
	amendments. On its third reading, the chamber votes on passing it, and each member’s
	vote is recorded. Dozens of bills that nobody objects to are often passed together, in a
	single “block” vote.</p>

	<p>About halfway through the session is “crossover,” the deadline for each chamber to
	finish its own bills. After it, each takes up only the other chamber’s bills.'
    . ($session !== null && !empty($session['crossover'])
        ? ' In ' . $year . ', the session ran from ' . date('F j', strtotime($session['started'])) . ' to '
            . date('F j', strtotime($session['ended'])) . ', and crossover was on '
            . date('F j', strtotime($session['crossover'])) . '.'
        : '') . '</p>'
    . $examples('passed', 'Bills that passed the chamber where they were introduced:') . '

	<h2 id="other-chamber">4. The other chamber does it all again</h2>
	<p>A bill that passes one chamber goes through the same steps in the other one: a
	committee, perhaps a subcommittee, and three readings. If the second chamber changes the
	bill, it goes back to the first, which has to agree to the changes.</p>'
    . $examples('amended', 'Bills whose changes were agreed to:') . '

	<p>If the first chamber won’t agree, and the second won’t back down, a few members of each
	form a “conference committee” to write a version they can both pass. Both chambers then
	have to vote to pass that agreed-upon version.</p>'
    . $examples('conference', 'Bills that went to conference committees:') . '

	<h2 id="governor">5. The governor signs it, amends it, or vetoes it</h2>
	<p>A bill that both chambers have passed is “enrolled,” printed in its final form, signed
	by the Speaker of the House and the President of the Senate, and sent to the governor. The
	governor can sign it, veto it, or send it back with amendments. A bill the governor does
	nothing about becomes law anyway, without a signature.</p>

	<p>The governor has seven days to act on a bill, or, for one that arrives in the last week
	of the session, thirty days from the end of the session, so most bills are decided in
	March and April. A bill the governor signs gets a chapter number in that year’s Acts of
	Assembly.</p>'
    . $examples('signed', 'Bills the governor signed:') . '

	<h2 id="reconvened">6. The General Assembly returns, to decide on amendments and vetoes</h2>
	<p>On the sixth Wednesday after the session ends, the General Assembly meets again, for a
	day or so, in its “reconvened session,” to take up the bills the governor amended or
	vetoed, and nothing else. If both chambers agree to the governor’s amendments, by a majority
	of the members present, the bill goes back to the governor as amended; if either doesn’t,
	it goes back as it was. Either way, the governor then signs it or vetoes it.</p>'
    . $examples('recommended', 'Bills whose amendments from the governor were agreed to:') . '

	<p>A veto can be overridden by two-thirds of the members present in each chamber, if
	they’re also a majority of all its members. That’s rare—almost every veto is upheld.</p>'
    . $examples('vetoed', 'Bills whose vetoes were upheld:') . '

	<h2 id="law">7. It takes effect, usually on July 1</h2>
	<p>A new law from a regular session takes effect on the first of July after the session,
	unless the bill names a later date or is an emergency. An emergency bill (which has to say
	why it is one and be passed by four-fifths of the members voting in each chamber) takes
	effect as soon as the governor signs it.</p>

	<h2 id="other-kinds">Resolutions, constitutional amendments, and the budget</h2>
	<p>Not everything the General Assembly passes is a bill. Resolutions (HR and SR, for one
	chamber, and HJ and SJ, “joint” resolutions, for both) commend people, request studies,
	and set the legislature’s own rules, and they don’t require the governor’s approval. A joint
	resolution is also how the constitution is amended: it has to pass in two sessions, with an
	election of the House of Delegates between them, and then be approved by Virginia’s
	voters.</p>

	<p>The state budget is a bill too, but the governor writes it. In December, before an
	even-numbered year’s session, the governor proposes a budget for the next two years, which
	is introduced as HB 30 and SB 30, and in odd-numbered years, changes to it, as HB 1600 and
	SB 800. Unlike other bills, the governor can veto parts of it, without vetoing the rest.</p>';

if ($year !== null) {
    $page_body .= '

	<p>To follow bills as they make their way, see <a href="/bills/">this session’s bills</a>,
	<a href="/bills/subject/">bills by subject</a>, and what the General Assembly did on
	<a href="/day/latest/">its most recent day</a>.</p>';
}

# SIDEBAR
$page_sidebar = '
	<div class="box">
		<h3>The Steps</h3>
		<ol class="process-steps">
			<li><a href="#introduced">Introduction</a></li>
			<li><a href="#committee">Committee</a></li>
			<li><a href="#floor">The full chamber</a></li>
			<li><a href="#other-chamber">The other chamber</a></li>
			<li><a href="#governor">The governor</a></li>
			<li><a href="#reconvened">The reconvened session</a></li>
			<li><a href="#law">Taking effect</a></li>
		</ol>
	</div>';

if ($year !== null) {
    $page_sidebar .= '
	<div class="box">
		<h3>The Examples</h3>
		<p>The bills on this page are from the ' . $year . ' session, the most recent whose
		bills have all been decided. They’re those that drew the most attention on Richmond
		Sunlight, and the words in quotation marks are the legislature’s own record of what
		happened to them.</p>
	</div>';
}

$page_sidebar .= '
	<div class="box">
		<h3>Sources</h3>
		<p>The rules are in the Constitution of Virginia: when the General Assembly meets
		(<a href="https://law.lis.virginia.gov/constitution/article4/section6/">Article IV,
		Section 6</a>), how it passes bills
		(<a href="https://law.lis.virginia.gov/constitution/article4/section11/">Section
		11</a>), when laws take effect
		(<a href="https://law.lis.virginia.gov/constitution/article4/section13/">Section
		13</a>), and what the governor can do with them
		(<a href="https://law.lis.virginia.gov/constitution/article5/section6/">Article V,
		Section 6</a>).</p>
	</div>';

# OUTPUT THE PAGE
$page = new Page();
foreach ([
    'page_title',
    'page_body',
    'page_sidebar',
    'site_section',
    'browser_title',
    'html_head',
    'description',
] as $prop) {
    if (isset(${$prop})) {
        $page->{$prop} = ${$prop};
    }
}
$page->process();
