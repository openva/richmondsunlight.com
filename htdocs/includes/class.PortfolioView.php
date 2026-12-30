<?php

/**
 * The HTML of the portfolio pages that the owner sees (/portfolios/ and /portfolios/edit/{hash}/):
 * the forms for creating and editing a portfolio, and the list of a portfolio's bills. The forms
 * for creating a portfolio post to process-actions.php, and those for editing one to
 * edit-portfolio.php, which Portfolio checks and saves.
 *
 * /portfolios/ has several forms at once (creating each type, and editing each portfolio, in its
 * dialog), so each form's IDs start with its own prefix.
 */
class PortfolioView
{
    /**
     * The form for creating or editing an ordinary portfolio: its name, description, visibility,
     * and email. With an id (and a hash), it edits that portfolio. In a dialog, it has a button to
     * close the dialog.
     */
    public static function form(array $form_data = [], string $prefix = '', bool $dialog = false): string
    {
        $form_data = array_merge([
            'name' => '',
            'notes' => '',
            'public' => 'y',
            'notify' => 'none',
        ], $form_data);
        $editing = isset($form_data['id']);
        $action = $editing ? '/portfolios/edit/' . $form_data['hash'] . '/' : '/photosynthesis/process-actions.php';
        $p = Portfolio::text($prefix);

        $content = '
		<form method="post" action="' . Portfolio::text($action) . '">
			' . Csrf::field() . '

			<fieldset class="portfolio-fields">
				<table class="form">
					<tr><td><label for="' . $p . 'name">Name</label></td></tr>
					<tr><td><input type="text" size="40" maxlength="120" id="' . $p . 'name" name="form_data[name]" value="' . Portfolio::text($form_data['name']) . '" required' . ($dialog ? ' autofocus' : '') . ' /></td></tr>
					<tr><td><label for="' . $p . 'notes">Description</label></td></tr>
					<tr><td><textarea name="form_data[notes]" id="' . $p . 'notes">' . Portfolio::text($form_data['notes']) . '</textarea></td></tr>
					<tr><td>' . self::visibility($form_data['public'], $p) . '</td></tr>
					<tr><td>' . self::email($form_data['notify'], $p) . '</td></tr>
					<tr><td class="buttons"><input type="submit" name="submit" class="submit" value="' . ($editing ? 'Save Changes' : 'Create') . '" />' . self::cancel($dialog) . '</td></tr>
				</table>
			</fieldset>';
        if ($editing) {
            $content .= '
			<input type="hidden" name="form_data[id]" value="' . (int) $form_data['id'] . '" />';
        } else {
            $content .= '
			<input type="hidden" name="add-portfolio" value="y" />';
        }
        return $content . '
		</form>';
    }

    /**
     * The form for creating or editing a smart portfolio: its name, description, visibility, and
     * email, and its criteria (keywords, tags, a patron, and a committee, any of which may be blank),
     * each showing what's saved. With an id, it edits that portfolio.
     */
    public static function smart_form(array $form_data = [], string $prefix = '', bool $dialog = false): string
    {
        $form_data = array_merge([
            'name' => '',
            'notes' => '',
            'keywords' => '',
            'tags' => [],
            'patron_id' => '',
            'committee_id' => '',
            'public' => 'y',
            'notify' => 'none',
        ], $form_data);
        $editing = isset($form_data['id']);
        $action = $editing ? '/portfolios/edit/' . $form_data['hash'] . '/' : '/photosynthesis/process-actions.php';
        $p = Portfolio::text($prefix);

        $content = '
			<form method="post" action="' . Portfolio::text($action) . '">
				' . Csrf::field() . '

				<fieldset class="portfolio-fields smart">
					<table>
						<tr><td><label for="' . $p . 'name">Name</label></td></tr>
						<tr><td><input type="text" size="20" maxlength="120" name="form_data[name]" id="' . $p . 'name" value="' . Portfolio::text($form_data['name']) . '" required' . ($dialog ? ' autofocus' : '') . ' /></td></tr>
						<tr><td><label for="' . $p . 'notes">Description</label></td></tr>
						<tr><td><textarea name="form_data[notes]" id="' . $p . 'notes">' . Portfolio::text($form_data['notes']) . '</textarea></td></tr>
						<tr><td><p class="criteria-help">Gather every bill of this session that matches
							all of these. Choose at least one.</p></td></tr>
						<tr><td><label for="' . $p . 'keywords">Keywords</label></td></tr>
						<tr><td><input type="text" size="20" maxlength="' . Portfolio::MAX_KEYWORDS_LENGTH . '" name="form_data[keywords]" id="' . $p . 'keywords" value="' . Portfolio::text($form_data['keywords']) . '" aria-describedby="' . $p . 'keywords-help" />
							<br /><small id="' . $p . 'keywords-help">Words that a bill’s title, summary, or tags must all have.
							Put a phrase in quotation marks: "data center". Words shorter than three
							letters are ignored.</small></td></tr>
						<tr><td><label for="' . $p . 'tag-1">Tags</label></td></tr>
						<tr><td class="tags">' . self::tag_inputs($form_data, $p) . '
							<br /><small>A bill must have every tag you enter. A tag that no bill has yet is
							fine: bills are tagged as the session goes.</small></td></tr>
						<tr><td><label for="' . $p . 'patron">Patron</label></td></tr>
						<tr><td><select name="form_data[patron_id]" id="' . $p . 'patron" size="1">' . self::options(self::patrons($form_data['patron_id']), $form_data['patron_id']) . '</select></td></tr>
						<tr><td><label for="' . $p . 'committee">Committee</label></td></tr>
						<tr><td><select name="form_data[committee_id]" id="' . $p . 'committee" size="1">' . self::options(self::committees($form_data['committee_id']), $form_data['committee_id']) . '</select>
							<br /><small>Bills referred to it this session, even after they’ve moved on.</small></td></tr>
						<tr><td>' . self::visibility($form_data['public'], $p) . '</td></tr>
						<tr><td>' . self::email($form_data['notify'], $p) . '</td></tr>
					</table>';
        if ($editing) {
            $content .= '
				<p class="warning">If you change what it gathers, the bills that no longer match will be
				taken out of it, except those you’ve written notes on.</p>
				<input type="hidden" name="edit-smart-portfolio" value="y">
				<input type="hidden" name="form_data[id]" value="' . (int) $form_data['id'] . '" />
				<input type="hidden" name="form_data[type]" value="smart">
				<p class="buttons"><input type="submit" name="submit" id="' . $p . 'submit" class="submit" value="Save Changes">' . self::cancel($dialog) . '</p>';
        } else {
            $content .= '
				<input type="hidden" name="add-smart-portfolio" value="y">
				<p class="buttons"><input type="submit" name="submit" id="' . $p . 'submit" class="submit" value="Create">' . self::cancel($dialog) . '</p>';
        }
        return $content . '
				</fieldset>
			</form>';
    }

    /**
     * A portfolio's "edit" link, which opens its dialog (edit_dialog()) over the page
     * (htdocs/js/portfolio-edit.js). Without JavaScript, it goes to the portfolio's edit page.
     */
    public static function edit_link(array $portfolio): string
    {
        $hash = Portfolio::text($portfolio['hash']);
        return '<a href="/portfolios/edit/' . $hash . '/" class="edit-portfolio" data-dialog="edit-' . $hash . '" title="Modify this portfolio">edit</a>';
    }

    /**
     * How to show a public portfolio on another website, with htdocs/js/portfolio-embed.js: the
     * line to paste into a page, and a button to copy it (which htdocs/js/portfolio-edit.js shows).
     * A private portfolio can't be shown, so it just says so, with a link to make it public.
     */
    public static function embed(array $portfolio): string
    {
        $hash = Portfolio::text($portfolio['hash']);
        if ($portfolio['public'] != 'y') {
            return ' To show it on your website, <a href="/portfolios/edit/' . $hash . '/" data-dialog="edit-' . $hash . '">make it public</a>.';
        }

        $script = '<script src="' . SITE_BASE_URL . '/js/portfolio-' . $portfolio['hash'] . '.js"></script>';
        return '
			<details class="embed">
				<summary>Show this on your website</summary>
				<label for="embed-' . $hash . '">Paste this into your web page where you want this portfolio to appear:</label>
				<div class="embed-code">
					<textarea id="embed-' . $hash . '" readonly rows="2" spellcheck="false">' . Portfolio::text($script) . '</textarea>
					<button type="button" class="copy" data-for="embed-' . $hash . '" hidden>Copy</button>
				</div>
				<p>It shows the portfolio’s name, its bills and their status, and your notes on them, in
				your site’s own fonts and colors. Changes here appear there within an hour. If you make
				this portfolio private, it will no longer appear on your site.</p>
			</details>';
    }

    /**
     * The dialog for editing a portfolio, with its form. It goes outside the portfolio's listing,
     * whose styles it would otherwise take.
     */
    public static function edit_dialog(array $portfolio): string
    {
        $hash = Portfolio::text($portfolio['hash']);
        $id = 'edit-' . $hash;

        // The form shows what's saved: the portfolio's fields, and a smart portfolio's criteria.
        $form_data = array_merge($portfolio['criteria'] ?? [], $portfolio);
        unset($form_data['criteria']);
        $form = $portfolio['type'] == 'smart'
            ? self::smart_form($form_data, $id . '-', true)
            : self::form($form_data, $id . '-', true);

        return '
	<dialog id="' . $id . '" class="portfolio-dialog" aria-labelledby="' . $id . '-title">
		<header>
			<h2 id="' . $id . '-title">Edit ' . Portfolio::text($portfolio['name']) . '</h2>
			<form method="dialog"><button type="submit" aria-label="Close">&#x2715;</button></form>
		</header>' . $form . '
	</dialog>';
    }

    /**
     * The "Create a portfolio" button, which opens the dialog for creating one (create_dialog())
     * over the page (htdocs/js/portfolio-edit.js). Without JavaScript, it goes to a page with the
     * same forms, /portfolios/create/.
     */
    public static function create_link(): string
    {
        return '<a href="/portfolios/create/" class="create-portfolio" data-dialog="create-portfolio">Create a portfolio</a>';
    }

    /**
     * The forms for creating a portfolio, normal and smart, each in a tab. In a dialog, each has a
     * button to close the dialog.
     */
    public static function create_forms(bool $dialog = false): string
    {
        return '
		<div id="create-portfolios" class="tabs">
			<ul>
				<li><a href="#create-normal-portfolio">Portfolio</a></li>
				<li><a href="#create-smart-portfolio">Smart Portfolio</a></li>
			</ul>

			<div id="create-normal-portfolio">
				<p>A list of bills that you choose.</p>
				' . self::form([], 'new-', $dialog) . '
			</div>

			<div id="create-smart-portfolio">
				<p>A list that fills itself, with every bill that matches what you choose here, as bills
				are filed, tagged, and referred.</p>
				' . self::smart_form([], 'new-smart-', $dialog) . '
			</div>
		</div>';
    }

    /**
     * The dialog for creating a portfolio, with its forms (create_forms()).
     */
    public static function create_dialog(): string
    {
        return '
	<dialog id="create-portfolio" class="portfolio-dialog" aria-labelledby="create-portfolio-title">
		<header>
			<h2 id="create-portfolio-title">Create a Portfolio</h2>
			<form method="dialog"><button type="submit" aria-label="Close">&#x2715;</button></form>
		</header>' . self::create_forms(true) . '
	</dialog>';
    }

    /**
     * A portfolio's bills, for its owner: each with its notes (editable in place) and a button to
     * remove it (or, from a smart portfolio, to hide it). A smart portfolio's hidden bills are
     * listed apart, each with a button to show it again.
     */
    public static function bills(array $portfolio, int $user_id): string
    {
        $hash = Portfolio::text($portfolio['hash']);

        $sql = 'SELECT dashboard_bills.id AS record_id, dashboard_bills.notes, dashboard_bills.excluded,
				bills.number, bills.catch_line,

					(SELECT translation
					FROM bills_status
					WHERE bill_id = bills.id AND translation IS NOT NULL
					ORDER BY date DESC, date_created DESC
					LIMIT 1) AS last_action,

					(SELECT DATE_FORMAT(date, "%m/%d/%y") AS date_formatted
					FROM bills_status
					WHERE bill_id = bills.id AND translation IS NOT NULL
					ORDER BY date DESC, date_created DESC
					LIMIT 1) AS last_date

				FROM bills LEFT JOIN dashboard_bills
				ON bills.id = dashboard_bills.bill_id
				WHERE dashboard_bills.user_id = ?
				AND dashboard_bills.portfolio_id = ?
				AND bills.session_id = ?
				ORDER BY STR_TO_DATE(last_date, "%m/%d/%y") DESC';
        $result = mysqli_execute_query($GLOBALS['db'], $sql, [$user_id, (int) $portfolio['id'], SESSION_ID]);

        $rows = '';
        $hidden = [];
        while ($result && ($bill = mysqli_fetch_array($result))) {
            $bill = array_map(stripslashes_nullsafe(...), $bill);
            $record = $hash . '-' . (int) $bill['record_id'];
            if ($bill['excluded'] == 'y') {
                $hidden[] = self::hidden_bill($bill, $record);
            } else {
                $rows .= self::bill_rows($bill, $record, $portfolio['type']);
            }
        }

        if ($rows !== '') {
            $content = '
		<table style="clear: both;" class="sortable" id="listing-' . $hash . '">
			<thead>
				<tr>
					<th class="bill">Bill</th>
					<th class="catch-line">Catch Line</th>
					<th class="last-action">Last Action</th>
					<th class="date">Date</th>
					<th class="options">&nbsp;</th>
				</tr>
			</thead>
			<tbody>' . $rows . '
			</tbody>
		</table>';
        } elseif ($portfolio['type'] == 'smart') {
            $content = '
			<div class="no-bills">No bills match this smart portfolio yet.</div>';
        } else {
            $content = '
			<div class="no-bills">
				<strong>Get started: Add some bills to your portfolio!</strong>
				<p>You can either enter a bill ID here, or you can add them directly from any
				<a href="/bills/">bill</a> page throughout the website.</p>
			</div>';
        }

        if (count($hidden) > 0) {
            $content .= '
		<div class="hidden-bills" id="hidden-' . $hash . '">
			<p>Hidden from this portfolio, though they match:</p>
			<ul>' . implode('', $hidden) . '</ul>
		</div>';
        }

        return $content;
    }

    /**
     * A bill's two rows in the list: the bill, with its button, and its notes.
     */
    private static function bill_rows(array $bill, string $record, string $type): string
    {
        $timestamp = strtotime((string) $bill['last_date']);
        $number = mb_strtoupper($bill['number']);
        $changed = isset($_SESSION['last_access']) && $_SESSION['last_access'] < $timestamp;

        if ($type == 'normal') {
            $button = '
						<form method="post" action="/photosynthesis/process-actions.php" class="delete-bill"
							onsubmit="return confirm(\'Are you sure you want to stop tracking ' . $number . '?\')">
							' . Csrf::field() . '
							<input type="hidden" name="delete-bill" value="' . $record . '" />
							<button type="submit" title="Stop tracking this bill">&#x2715; Remove</button>
						</form>';
        } else {
            $button = '
						<form method="post" action="/photosynthesis/process-actions.php" class="hide-bill">
							' . Csrf::field() . '
							<input type="hidden" name="hide-bill" value="' . $record . '" />
							<button type="submit" title="Leave this bill out of this portfolio, though it matches">&#x2715; Hide</button>
						</form>';
        }

        // The bill's notes, in a row of their own, which is hidden until there are some. The
        // button opens a form there (htdocs/js/portfolio-notes.js) or, without JavaScript, goes to
        // bill-notes.php.
        $has_notes = !empty($bill['notes']);
        $notes_url = '/portfolios/notes/' . $record . '/';
        $button .= '
						<a href="' . $notes_url . '" class="note-button" data-for="' . (int) $bill['record_id'] . '-notes">'
            . ($has_notes ? 'Edit note' : 'Add a note') . '</a>';

        return '
				<tr' . ($changed ? ' class="changed"' : '') . '>
					<td><a href="/bill/' . SESSION_YEAR . '/' . $bill['number'] . '/">' . $number . '</a></td>
					<td>' . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES) . '</td>
					<td>' . $bill['last_action'] . '</td>
					<td data-sort-value="' . $timestamp . '">' . $bill['last_date'] . '</td>
					<td class="options">' . $button . '
					</td>
				</tr>
			<tr id="' . (int) $bill['record_id'] . '-notes" class="notes"' . ($has_notes ? '' : ' hidden') . '>
				<td></td>
				<td colspan="4">
					<div class="note-text">' . ($has_notes ? Portfolio::notes_html($bill['notes']) : '') . '</div>
					<form method="post" action="' . $notes_url . '" class="note-form" data-id="' . (int) $bill['record_id'] . '" hidden>
						' . Csrf::field() . '
						<textarea name="notes" rows="4" aria-label="Your note on ' . $number . '">' . Portfolio::text($bill['notes'] ?? '') . '</textarea>
						<button type="submit" name="submit" value="Save">Save</button>
						<button type="button" class="cancel">Cancel</button>
						<span class="note-status" role="status"></span>
					</form>
				</td>
			</tr>';
    }

    /**
     * A bill hidden from a smart portfolio, with a button to show it again.
     */
    private static function hidden_bill(array $bill, string $record): string
    {
        return '<li><a href="/bill/' . SESSION_YEAR . '/' . $bill['number'] . '/">' . mb_strtoupper($bill['number']) . '</a>: '
            . htmlspecialchars((string) $bill['catch_line'], ENT_QUOTES) . '
				<form method="post" action="/photosynthesis/process-actions.php" class="show-bill">
					' . Csrf::field() . '
					<input type="hidden" name="show-bill" value="' . $record . '" />
					<button type="submit">Show again</button>
				</form></li>';
    }

    /**
     * Whether anybody can see the portfolio.
     */
    private static function visibility(string $public, string $p): string
    {
        return '
						<fieldset class="public">
							<legend>Public Visibility</legend>
							<input type="radio" name="form_data[public]" id="' . $p . 'public-y" value="y"' . ($public == 'y' ? ' checked="checked"' : '') . ' /><label for="' . $p . 'public-y">Anybody can see this portfolio</label>
							<input type="radio" name="form_data[public]" id="' . $p . 'public-n" value="n"' . ($public == 'n' ? ' checked="checked"' : '') . ' /><label for="' . $p . 'public-n">Only let me see this portfolio</label>
						</fieldset>';
    }

    /**
     * Whether the owner gets email about the portfolio.
     */
    private static function email(string $notify, string $p): string
    {
        return '
						<fieldset class="notify">
							<legend>Email</legend>
							<input type="radio" name="form_data[notify]" id="' . $p . 'none" value="none"' . ($notify == 'none' ? ' checked="checked"' : '') . ' /><label for="' . $p . 'none" class="label-radio">No email</label>
							<input type="radio" name="form_data[notify]" id="' . $p . 'daily" value="daily"' . ($notify == 'daily' ? ' checked="checked"' : '') . ' /><label for="' . $p . 'daily" class="label-radio">Email me each evening when its bills have news</label>
						</fieldset>';
    }

    /**
     * In a dialog, a button that closes it without saving (with no script: a dialog's form method
     * closes the dialog).
     */
    private static function cancel(bool $dialog): string
    {
        return $dialog ? ' <button type="submit" formmethod="dialog" formnovalidate class="cancel">Cancel</button>' : '';
    }

    /**
     * A box for each saved tag, and one more (three at first), up to the most there can be, each
     * suggesting the tags that bills have.
     */
    private static function tag_inputs(array $form_data, string $p): string
    {
        $list_id = $p . 'smart-tags-' . (isset($form_data['id']) ? (int) $form_data['id'] : 'new');
        $saved = array_values(array_filter((array) $form_data['tags'], is_string(...)));
        $boxes = min(Portfolio::MAX_TAGS, max(3, count($saved) + 1));

        $html = '';
        for ($i = 0; $i < $boxes; $i++) {
            $html .= '<input type="text" size="20" maxlength="30" name="form_data[tags][]" id="' . $p . 'tag-' . ($i + 1) . '"'
                . ' list="' . $list_id . '" autocomplete="off" aria-label="Tag ' . ($i + 1) . '"'
                . ' value="' . Portfolio::text($saved[$i] ?? '') . '" /> ';
        }

        $html .= '
							<datalist id="' . $list_id . '">';
        foreach (Portfolio::tag_suggestions() as $tag) {
            $html .= '<option value="' . Portfolio::text($tag) . '"></option>';
        }
        return $html . '</datalist>';
    }

    /**
     * The patrons to choose from, by chamber. A saved patron who's no longer serving is still
     * shown, and kept.
     */
    private static function patrons($saved): array
    {
        $patrons = Portfolio::patrons();
        if (!empty($saved) && !in_array((int) $saved, array_column(array_merge(...array_values($patrons)), 'id'), true)) {
            $result = mysqli_execute_query($GLOBALS['db'], 'SELECT name FROM people WHERE id = ?', [(int) $saved]);
            $person = $result ? mysqli_fetch_assoc($result) : null;
            if ($person) {
                $patrons['former'] = [['id' => (int) $saved, 'label' => $person['name'] . ' (no longer serving)']];
            }
        }
        return $patrons;
    }

    /**
     * The committees to choose from, by chamber. A saved committee that no longer exists is still
     * shown, and kept.
     */
    private static function committees($saved): array
    {
        $committees = Portfolio::committees();
        if (!empty($saved) && !in_array((int) $saved, array_column(array_merge(...array_values($committees)), 'id'), true)) {
            $result = mysqli_execute_query($GLOBALS['db'], 'SELECT name, chamber FROM committees WHERE id = ?', [(int) $saved]);
            $committee = $result ? mysqli_fetch_assoc($result) : null;
            if ($committee) {
                $committees['former'] = [['id' => (int) $saved, 'label' => ucfirst($committee['chamber']) . ' ' . $committee['name'] . ' (no longer exists)']];
            }
        }
        return $committees;
    }

    /**
     * A select's options: "Any," then the saved choice (if it's no longer current), then the
     * House's and the Senate's.
     */
    private static function options(array $groups, $selected): string
    {
        $html = '<option value="">Any</option>';
        foreach (['former' => 'Saved', 'house' => 'House', 'senate' => 'Senate'] as $chamber => $label) {
            if (count($groups[$chamber] ?? []) == 0) {
                continue;
            }
            $html .= '<optgroup label="' . $label . '">';
            foreach ($groups[$chamber] as $option) {
                $html .= '<option value="' . (int) $option['id'] . '"'
                    . ((string) $option['id'] === (string) $selected ? ' selected="selected"' : '') . '>'
                    . Portfolio::text($option['label']) . '</option>';
            }
            $html .= '</optgroup>';
        }
        return $html;
    }
}
