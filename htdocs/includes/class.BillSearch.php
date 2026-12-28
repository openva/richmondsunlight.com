<?php

/**
 * The filters that narrow search's bills (see docs/search.md), by outcome, chamber, subject, patron,
 * and committee, and how many of the bills found each choice would leave.
 *
 * The filters use attributes of the bills index (deploy/manticore.conf). An index built before it
 * had them can't count by them, so then no filters are offered, but search works as it did.
 */
class BillSearch
{
    /** As the index's chamber attribute has them. */
    public const CHAMBERS = ['house' => 1, 'senate' => 2];

    /** As the index's standing attribute has them. */
    public const OUTCOMES = ['passed' => 1, 'failed' => 2, 'pending' => 3];

    /** Each filter's label, by its name in the URL. */
    private const array FILTERS = [
        'outcome' => 'Outcome',
        'chamber' => 'Introduced in',
        'subject' => 'Subject',
        'patron' => 'Patron',
        'committee' => 'Last committee',
    ];

    /** The attribute that each of these is counted by. (Subjects are counted by subject_select().) */
    private const array ATTRIBUTES = [
        'outcome' => 'standing',
        'chamber' => 'chamber',
        'patron' => 'patron_id',
        'committee' => 'committee_id',
        'year' => 'year',
    ];

    /** The most patrons (or years, or committees) counted: Manticore's own limit (max_matches). */
    private const int MOST_COUNTED = 1000;

    /**
     * The filters given in a request, validated: outcome, chamber, subject (its slug), patron (a
     * legislator's shortname, with their people.id as patron_id), and committee (a committees.id).
     * Anything not valid is left out.
     *
     * @return array{outcome?: string, chamber?: string, subject?: string, patron?: string, patron_id?: int, committee?: int}
     */
    public static function filters(array $request): array
    {
        $given = array_filter($request, is_string(...));
        $filters = [];
        if (isset(self::OUTCOMES[$given['outcome'] ?? ''])) {
            $filters['outcome'] = $given['outcome'];
        }
        if (isset(self::CHAMBERS[$given['chamber'] ?? ''])) {
            $filters['chamber'] = $given['chamber'];
        }
        if (Subjects::get($given['subject'] ?? '') !== null) {
            $filters['subject'] = $given['subject'];
        }
        if (preg_match('/^[a-z0-9-]{1,32}$/D', $given['patron'] ?? '')) {
            $result = mysqli_execute_query($GLOBALS['db'], 'SELECT id FROM people WHERE shortname = ?', [$given['patron']]);
            if ($result && $row = mysqli_fetch_assoc($result)) {
                $filters['patron'] = $given['patron'];
                $filters['patron_id'] = (int) $row['id'];
            }
        }
        if (preg_match('/^[1-9][0-9]{0,4}$/D', $given['committee'] ?? '')) {
            $filters['committee'] = (int) $given['committee'];
        }
        return $filters;
    }

    /**
     * Narrow a search to the filters, and to a year, if there is one.
     */
    public static function apply(SphinxClient $manticore, array $filters, int $year = 0): void
    {
        if ($year !== 0) {
            $manticore->SetFilter('year', [$year]);
        }
        if (isset($filters['outcome'])) {
            $manticore->SetFilter('standing', [self::OUTCOMES[$filters['outcome']]]);
        }
        if (isset($filters['chamber'])) {
            $manticore->SetFilter('chamber', [self::CHAMBERS[$filters['chamber']]]);
        }
        if (isset($filters['subject'])) {
            $manticore->SetFilter('tag_ids', self::tag_ids($filters['subject']));
        }
        if (isset($filters['patron_id'])) {
            $manticore->SetFilter('patron_id', [$filters['patron_id']]);
        }
        if (isset($filters['committee'])) {
            $manticore->SetFilter('committee_id', [$filters['committee']]);
        }
    }

    /**
     * What's counted, each by a search of its own: the filters, and years.
     *
     * @return list<string>
     */
    public static function counted(): array
    {
        return [...array_keys(self::FILTERS), 'year'];
    }

    /**
     * Set up a search that counts the bills found by one of counted(). They're narrowed by every
     * other filter, but not by that one, so that each count is of what choosing it would find.
     */
    public static function apply_count(SphinxClient $manticore, string $name, array $filters, int $year): void
    {
        $manticore->ResetFilters();
        $manticore->ResetGroupBy();
        $manticore->SetLimits(0, self::MOST_COUNTED);
        $manticore->SetSortMode(SPH_SORT_RELEVANCE);
        unset($filters[$name]);
        if ($name === 'patron') {
            unset($filters['patron_id']);
        }
        self::apply($manticore, $filters, $name === 'year' ? 0 : $year);

        if ($name === 'subject') {
            $manticore->SetSelect(self::subject_select());
            $manticore->SetGroupBy('everything', SPH_GROUPBY_ATTR);
        } else {
            $manticore->SetSelect('*');
            $manticore->SetGroupBy(self::ATTRIBUTES[$name], SPH_GROUPBY_ATTR, '@count DESC');
        }
    }

    /**
     * The counts from one of apply_count()'s searches, by the attribute's value (or, for subjects,
     * by slug), without any that are 0. Null if the search failed, or only some of the indexes
     * could be counted (as when bills hasn't been rebuilt with a new attribute, but its delta has).
     *
     * @return array<int|string, int>|null
     */
    public static function counts(string $name, array|false $result): ?array
    {
        if ($result === false || $result['status'] != SEARCHD_OK) {
            return null;
        }
        $counts = [];
        foreach ($result['matches'] ?? [] as $match) {
            if ($name === 'subject') {
                foreach (array_keys(Subjects::SUBJECTS) as $i => $slug) {
                    $counts[$slug] = (int) $match['attrs']['count_' . $i];
                }
            } else {
                $counts[(int) $match['attrs']['@groupby']] = (int) $match['attrs']['@count'];
            }
        }
        return array_filter($counts);
    }

    /**
     * The filters, as a query string to add to a URL ("&amp;outcome=passed..."), or "".
     */
    public static function query_string(array $filters): string
    {
        unset($filters['patron_id']);
        return count($filters) > 0 ? '&amp;' . htmlspecialchars(http_build_query($filters)) : '';
    }

    /**
     * The filters' menus, for the sidebar's form, each listing the choices that would find anything
     * (and the one chosen, even if it finds nothing), and how many bills each would find. A menu
     * without choices is left out.
     *
     * @param array<string, array<int|string, int>|null> $counts counts(), by filter
     */
    public static function fields_html(array $filters, array $counts): string
    {
        $html = '';
        foreach (self::FILTERS as $name => $label) {
            $found = $counts[$name] ?? [];
            $options = '';
            foreach (self::choices($name, $filters, $found) as $value => [$title, $count]) {
                $options .= '
						<option value="' . htmlspecialchars((string) $value) . '"'
                    . ((string) $value === (string) ($filters[$name] ?? '') ? ' selected="selected"' : '') . '>'
                    . htmlspecialchars($title) . (isset($counts[$name]) ? ' (' . number_format($count) . ')' : '') . '</option>';
            }
            if ($options !== '') {
                $html .= '
				<label for="filter-' . $name . '">' . $label . '</label>
				<select name="' . $name . '" id="filter-' . $name . '">
					<option value="">Any</option>' . $options . '
				</select>';
            }
        }
        return $html;
    }

    /**
     * A filter's choices, in the order they're listed: each one's value in the URL => its title,
     * and how many bills it would find.
     *
     * @param array<int|string, int> $found The filter's counts()
     *
     * @return array<int|string, array{0: string, 1: int}>
     */
    private static function choices(string $name, array $filters, array $found): array
    {
        $chosen = $filters[$name] ?? null;
        $choices = [];
        switch ($name) {
            case 'outcome':
            case 'chamber':
                $titles = $name === 'outcome'
                    ? ['passed' => 'Passed', 'failed' => 'Failed', 'pending' => 'No final outcome']
                    : ['house' => 'House', 'senate' => 'Senate'];
                $ids = $name === 'outcome' ? self::OUTCOMES : self::CHAMBERS;
                foreach ($titles as $value => $title) {
                    if (isset($found[$ids[$value]]) || $value === $chosen) {
                        $choices[$value] = [$title, $found[$ids[$value]] ?? 0];
                    }
                }
                break;

            case 'subject':
                foreach (Subjects::SUBJECTS as $slug => $subject) {
                    if (isset($found[$slug]) || $slug === $chosen) {
                        $choices[$slug] = [$subject['name'], $found[$slug] ?? 0];
                    }
                }
                uasort($choices, fn($a, $b) => strcmp($a[0], $b[0]));
                break;

            case 'patron':
                # Each named as in their latest term (which overwrites their earlier ones), and in
                # order of their last names (people.name is "Last, First").
                foreach (self::rows('SELECT people.id, people.shortname, terms.name_formatted
                    FROM people
                    JOIN terms ON terms.person_id = people.id
                    WHERE people.id IN (%s)
                    ORDER BY people.name COLLATE utf16_unicode_ci, people.id, terms.date_started', $found, $filters['patron_id'] ?? null) as $row) {
                    $choices[$row['shortname']] = [$row['name_formatted'], $found[(int) $row['id']] ?? 0];
                }
                break;

            case 'committee':
                # One that has ended says when, since another may have its name.
                foreach (self::rows('SELECT id, chamber, name, YEAR(date_ended) AS ended
                    FROM committees
                    WHERE id IN (%s)
                    ORDER BY chamber, name, date_ended IS NOT NULL, date_ended DESC', $found, $chosen) as $row) {
                    $choices[(int) $row['id']] = [ucfirst((string) $row['chamber']) . ' ' . $row['name']
                        . ($row['ended'] !== null ? ', until ' . $row['ended'] : ''), $found[(int) $row['id']] ?? 0];
                }
                break;
        }
        return $choices;
    }

    /**
     * The rows of a query for the IDs that were found, and the one chosen, which replace its %s.
     *
     * @param array<int, int> $found
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(string $sql, array $found, ?int $chosen): array
    {
        $ids = array_filter(array_unique([...array_keys($found), (int) $chosen]));
        if ($ids === []) {
            return [];
        }
        $result = mysqli_query($GLOBALS['db'], sprintf($sql, implode(',', array_map(intval(...), $ids))));
        return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    }

    /**
     * What to select to count each subject's bills in one search, as count_0, count_1, and so on, in
     * the order of Subjects::SUBJECTS. (Adding up its tags' counts would count a bill with two of
     * them twice.)
     */
    private static function subject_select(): string
    {
        $select = ['1 AS everything'];
        foreach (array_keys(Subjects::SUBJECTS) as $i => $slug) {
            $select[] = 'IN(tag_ids,' . implode(',', self::tag_ids($slug)) . ') AS subject_' . $i;
            $select[] = 'SUM(subject_' . $i . ') AS count_' . $i;
        }
        return implode(', ', $select);
    }

    /**
     * A subject's tags, as the index's tag_ids attribute has them.
     *
     * @return list<int>
     */
    private static function tag_ids(string $slug): array
    {
        return array_map(crc32(...), array_values(Subjects::SUBJECTS[$slug]['tags']));
    }
}
