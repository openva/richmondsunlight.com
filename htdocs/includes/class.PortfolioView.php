<?php

/**
 * The HTML of the portfolio pages that the owner sees (/portfolios/ and /portfolios/edit/{hash}/):
 * the forms for creating and editing a portfolio, and the list of a portfolio's bills. The forms
 * post to process-actions.php, which Portfolio checks and saves.
 */
class PortfolioView
{
    /**
     * The form for creating or editing an ordinary portfolio: its name, description, visibility,
     * and email. With an id, it edits that portfolio.
     */
    public static function form(array $form_data = []): string
    {
        $form_data = array_merge([
            'name' => '',
            'notes' => '',
            'public' => 'y',
            'notify' => 'none',
        ], $form_data);
        $editing = isset($form_data['id']);
        $action = $editing ? $_SERVER['REQUEST_URI'] : '/photosynthesis/process-actions.php';

        $content = '
		<form method="post" action="' . Portfolio::text($action) . '">
			' . Csrf::field() . '

			<fieldset id="create-portfolio">
				<table class="form">
					<tr><td><label for="name">Name</label></td></tr>
					<tr><td><input type="text" size="40" maxlength="120" id="name" name="form_data[name]" value="' . Portfolio::text($form_data['name']) . '" /></td></tr>
					<tr><td><label for="notes">Description</label></td></tr>
					<tr><td><textarea name="form_data[notes]" id="notes">' . Portfolio::text($form_data['notes']) . '</textarea></td></tr>
					<tr><td>' . self::visibility($form_data['public']) . '</td></tr>
					<tr><td>' . self::email($form_data['notify']) . '</td></tr>
					<tr><td><input type="submit" name="submit" value="' . ($editing ? 'Save Changes' : 'Create') . '" /></td></tr>
				</table>
			</fieldset>';
        if ($editing) {
            $content .= '
			<input type="hidden" name="form_data[id]" id="portfolio-id" value="' . (int) $form_data['id'] . '" />';
        } else {
            $content .= '
			<input type="hidden" name="add-portfolio" value="y" />';
        }
        return $content . '
		</form>';
    }

    /**
     * The form for creating or editing a smart portfolio: its name, description, visibility, and
     * email, and its criteria (tags, a patron, and a committee, any of which may be left blank),
     * each showing what's saved. With an id, it edits that portfolio.
     */
    public static function smart_form(array $form_data = []): string
    {
        $form_data = array_merge([
            'name' => '',
            'notes' => '',
            'tags' => [],
            'patron_id' => '',
            'committee_id' => '',
            'public' => 'y',
            'notify' => 'none',
        ], $form_data);
        $editing = isset($form_data['id']);
        $action = $editing ? $_SERVER['REQUEST_URI'] : '/photosynthesis/process-actions.php';

        $content = '
			<form method="post" action="' . Portfolio::text($action) . '">
				' . Csrf::field() . '

				<fieldset id="create-smart-portfolio">
					<table>
						<tr><td><label for="name">Name</label></td></tr>
						<tr><td><input type="text" size="20" maxlength="120" name="form_data[name]" id="name" value="' . Portfolio::text($form_data['name']) . '" /></td></tr>
						<tr><td><label for="notes">Description</label></td></tr>
						<tr><td><textarea name="form_data[notes]" id="notes">' . Portfolio::text($form_data['notes']) . '</textarea></td></tr>
						<tr><td><p class="criteria-help">Gather every bill of this session that matches
							all of these. Choose at least one.</p></td></tr>
						<tr><td><label for="tag-1">Tags</label></td></tr>
						<tr><td class="tags">' . self::tag_inputs($form_data) . '
							<br /><small>A bill must have every tag you enter. A tag that no bill has yet is
							fine: bills are tagged as the session goes.</small></td></tr>
						<tr><td><label for="patron">Patron</label></td></tr>
						<tr><td><select name="form_data[patron_id]" id="patron" size="1">' . self::options(self::patrons($form_data['patron_id']), $form_data['patron_id']) . '</select></td></tr>
						<tr><td><label for="committee">Committee</label></td></tr>
						<tr><td><select name="form_data[committee_id]" id="committee" size="1">' . self::options(self::committees($form_data['committee_id']), $form_data['committee_id']) . '</select>
							<br /><small>Bills referred to it this session, even after they’ve moved on.</small></td></tr>
						<tr><td>' . self::visibility($form_data['public']) . '</td></tr>
						<tr><td>' . self::email($form_data['notify']) . '</td></tr>
					</table>';
        if ($editing) {
            $content .= '
				<p class="warning">If you change what it gathers, the bills that no longer match will be
				taken out of it, except those you’ve written notes on.</p>
				<input type="hidden" name="edit-smart-portfolio" value="y">
				<input type="hidden" name="form_data[id]" id="portfolio-id" value="' . (int) $form_data['id'] . '" />
				<input type="hidden" name="form_data[type]" value="smart">
				<input type="submit" name="submit" id="submit" value="Save Changes">';
        } else {
            $content .= '
				<input type="hidden" name="add-smart-portfolio" value="y">
				<input type="submit" name="submit" id="submit" value="Create">';
        }
        return $content . '
				</fieldset>
			</form>';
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
				ORDER BY last_date DESC';
        $result = mysqli_execute_query($GLOBALS['db'], $sql, [$user_id, (int) $portfolio['id'], SESSION_ID]);

        $rows = '';
        $hidden = [];
        while ($result && ($bill = mysqli_fetch_array($result))) {
            $bill = array_map('stripslashes_nullsafe', $bill);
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
					<th id="bill">Bill</th>
					<th id="catch-line">Catch Line</th>
					<th id="last-action">Last Action</th>
					<th id="date">Date</th>
					<th id="options">&nbsp;</th>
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

        if (empty($bill['notes'])) {
            $notes = 'Add your comments about this bill '
                . 'here—they’ll be listed on your public portfolio and on the bill’s page. '
                . 'Should this pass or fail? Why?';
        } else {
            $notes = Portfolio::notes_html($bill['notes']);
        }

        return '
				<tr' . ($changed ? ' class="changed"' : '') . '>
					<td><a href="/bill/' . SESSION_YEAR . '/' . $bill['number'] . '/">' . $number . '</a></td>
					<td>' . $bill['catch_line'] . '</td>
					<td>' . $bill['last_action'] . '</td>
					<td sorttable_customkey="' . $timestamp . '">' . $bill['last_date'] . '</td>
					<td class="options">' . $button . '
					</td>
				</tr>
			<tr id="' . (int) $bill['record_id'] . '-notes" class="notes">
				<td></td>
				<td colspan="4">
					<div class="edit" id="' . (int) $bill['record_id'] . '">' . $notes . '</div>
				</td>
			</tr>';
    }

    /**
     * A bill hidden from a smart portfolio, with a button to show it again.
     */
    private static function hidden_bill(array $bill, string $record): string
    {
        return '<li><a href="/bill/' . SESSION_YEAR . '/' . $bill['number'] . '/">' . mb_strtoupper($bill['number']) . '</a>: '
            . $bill['catch_line'] . '
				<form method="post" action="/photosynthesis/process-actions.php" class="show-bill">
					' . Csrf::field() . '
					<input type="hidden" name="show-bill" value="' . $record . '" />
					<button type="submit">Show again</button>
				</form></li>';
    }

    /**
     * Whether anybody can see the portfolio.
     */
    private static function visibility(string $public): string
    {
        return '
						<fieldset id="public">
							<legend>Public Visibility</legend>
							<input type="radio" name="form_data[public]" id="public-y" value="y"' . ($public == 'y' ? ' checked="checked"' : '') . ' /><label for="public-y">Anybody can see this portfolio</label>
							<input type="radio" name="form_data[public]" id="public-n" value="n"' . ($public == 'n' ? ' checked="checked"' : '') . ' /><label for="public-n">Only let me see this portfolio</label>
						</fieldset>';
    }

    /**
     * Whether the owner gets email about the portfolio.
     */
    private static function email(string $notify): string
    {
        return '
						<fieldset id="notify">
							<legend>Email</legend>
							<input type="radio" name="form_data[notify]" id="none" value="none"' . ($notify == 'none' ? ' checked="checked"' : '') . ' /><label for="none" class="label-radio">No email</label>
							<input type="radio" name="form_data[notify]" id="daily" value="daily"' . ($notify == 'daily' ? ' checked="checked"' : '') . ' /><label for="daily" class="label-radio">Email me each morning when its bills have news</label>
						</fieldset>';
    }

    /**
     * A box for each saved tag, and one more (three at first), up to the most there can be, each
     * suggesting the tags that bills have.
     */
    private static function tag_inputs(array $form_data): string
    {
        $list_id = 'smart-tags-' . (isset($form_data['id']) ? (int) $form_data['id'] : 'new');
        $saved = array_values(array_filter((array) $form_data['tags'], 'is_string'));
        $boxes = min(Portfolio::MAX_TAGS, max(3, count($saved) + 1));

        $html = '';
        for ($i = 0; $i < $boxes; $i++) {
            $html .= '<input type="text" size="20" maxlength="30" name="form_data[tags][]" id="tag-' . ($i + 1) . '"'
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
