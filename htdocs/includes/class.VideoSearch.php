<?php

/**
 * Search's video results (see docs/search.md, Phase 3): the filters that narrow them, and each
 * result's link, description, and excerpt. The index (videos, in deploy/manticore.conf) stores no
 * text, so a passage's excerpt is made from its transcript's lines, read from the database and
 * joined again by VideoPassages.
 */
class VideoSearch
{
    /** As the indexes' chamber attribute has them. */
    public const CHAMBERS = ['house' => 1, 'senate' => 2];

    /** As the indexes' kind attribute has them. */
    public const KIND_VIDEO = 1;
    public const KIND_PASSAGE = 2;

    /** Said with transcripts' excerpts, as bill pages say it. */
    public const DISCLAIMER = 'Transcripts are generated automatically from closed captions, and may contain errors.';

    /**
     * How many seconds before a moment (a word's being said, or a chyron's appearing) a result
     * starts playing, as DayHighlights' clips start before the bill's first chyron.
     */
    public const LEAD = 3;

    /**
     * How a search for a speaker without any words orders its results: the newest videos first,
     * each represented by the first passage the speaker is credited with, or, in a video without a
     * transcript, by the video itself.
     */
    public const SPEAKER_SORT = 'date DESC, kind DESC, start ASC';

    /** How many legislators a search lists as having said its words. */
    public const SPEAKERS_LISTED = 10;

    /**
     * The filters given in a request, validated: chamber ("house" or "senate"), from and to
     * (YYYY-MM-DD), committee (a committees.id), and speaker (a legislator's shortname). Anything
     * not valid is left out.
     *
     * @return array{chamber?: string, from?: string, to?: string, committee?: int, speaker?: string, speaker_id?: int}
     */
    public static function filters(array $request): array
    {
        $filters = [];
        if (isset($request['chamber']) && isset(self::CHAMBERS[$request['chamber']])) {
            $filters['chamber'] = $request['chamber'];
        }
        foreach (['from', 'to'] as $name) {
            if (isset($request[$name]) && is_string($request[$name]) && self::is_date($request[$name])) {
                $filters[$name] = $request[$name];
            }
        }
        if (isset($request['committee']) && ctype_digit((string) $request['committee'])) {
            $filters['committee'] = (int) $request['committee'];
        }
        if (isset($request['speaker']) && is_string($request['speaker']) && preg_match('/^[a-z0-9-]{1,32}$/', $request['speaker'])) {
            $result = mysqli_query($GLOBALS['db'], 'SELECT id FROM people WHERE shortname = "'
                . mysqli_real_escape_string($GLOBALS['db'], $request['speaker']) . '"');
            if ($result && $row = mysqli_fetch_assoc($result)) {
                $filters['speaker'] = $request['speaker'];
                $filters['speaker_id'] = (int) $row['id'];
            }
        }
        return $filters;
    }

    private static function is_date(string $date): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * Narrow a search to the filters. A search for words with a speaker finds the passages in which
     * that speaker said them (a speaker is a passage's), leaving out the videos' own documents. A
     * search for a speaker alone also finds the videos they speak in (their "speakers"), since many
     * videos have no transcript, and so no passages.
     */
    public static function apply(SphinxClient $manticore, array $filters, bool $words = true): void
    {
        $manticore->SetSelect('*');
        if (isset($filters['chamber'])) {
            $manticore->SetFilter('chamber', [self::CHAMBERS[$filters['chamber']]]);
        }
        if (isset($filters['from']) || isset($filters['to'])) {
            $manticore->SetFilterRange(
                'date',
                isset($filters['from']) ? strtotime($filters['from'] . ' 00:00:00 UTC') : 0,
                isset($filters['to']) ? strtotime($filters['to'] . ' 00:00:00 UTC') : 4294967295
            );
        }
        if (isset($filters['committee'])) {
            $manticore->SetFilter('committee_id', [$filters['committee']]);
        }
        if (isset($filters['speaker_id']) && $words) {
            $manticore->SetFilter('speaker', [$filters['speaker_id']]);
        } elseif (isset($filters['speaker_id'])) {
            $id = (int) $filters['speaker_id'];
            $manticore->SetSelect('*, speaker = ' . $id . ' OR IN(speakers, ' . $id . ') AS by_speaker');
            $manticore->SetFilter('by_speaker', [1]);
        }
    }

    /**
     * Set up a search for who said a query's words, in the videos that the filters (but for any
     * speaker) leave: each legislator credited with a passage that has them, with the number of
     * videos (@distinct) and of passages (@count), the most videos first.
     */
    public static function apply_speakers(SphinxClient $manticore, array $filters): void
    {
        $manticore->ResetFilters();
        $manticore->ResetGroupBy();
        $manticore->SetLimits(0, self::SPEAKERS_LISTED);
        $manticore->SetSortMode(SPH_SORT_RELEVANCE);
        unset($filters['speaker'], $filters['speaker_id']);
        self::apply($manticore, $filters);
        $manticore->SetFilter('speaker', [0], true);
        $manticore->SetGroupBy('speaker', SPH_GROUPBY_ATTR, '@distinct DESC, @count DESC');
        $manticore->SetGroupDistinct('file_id');
    }

    /**
     * The legislators who said a query's words, from apply_speakers()'s matches, as a list, each
     * named as in their latest term and linked to the search narrowed to them.
     */
    public static function speakers_html(array $matches, string $q, array $filters): string
    {
        $videos = [];
        foreach ($matches as $match) {
            $videos[(int) $match['attrs']['speaker']] = (int) $match['attrs']['@distinct'];
        }
        if (count($videos) == 0) {
            return '';
        }

        # Each legislator's shortname and name, in their latest term (overwriting their earlier ones).
        $people = [];
        $result = mysqli_query($GLOBALS['db'], 'SELECT people.id, people.shortname, terms.name_formatted
            FROM people
            JOIN terms ON terms.person_id = people.id
            WHERE people.id IN (' . implode(',', array_keys($videos)) . ')
            ORDER BY terms.date_started');
        while ($result && $row = mysqli_fetch_assoc($result)) {
            $people[(int) $row['id']] = $row;
        }

        unset($filters['speaker'], $filters['speaker_id']);
        $html = '';
        foreach ($videos as $id => $count) {
            if (!isset($people[$id])) {
                continue;
            }
            $url = '/search/?q=' . urlencode($q) . '&amp;type=video'
                . self::query_string($filters + ['speaker' => $people[$id]['shortname']]);
            $html .= '
					<li><a href="' . $url . '">' . htmlspecialchars($people[$id]['name_formatted']) . '</a>
						<span class="note">in ' . $count . ' ' . ($count == 1 ? 'video' : 'videos') . '</span></li>';
        }
        return $html === '' ? '' : '
			<div class="video-speakers">
				<h3>Who said it</h3>
				<ul>' . $html . '
				</ul>
			</div>';
    }

    /**
     * The filters, as a query string to add to a URL ("&amp;chamber=house..."), or "".
     */
    public static function query_string(array $filters): string
    {
        unset($filters['speaker_id']);
        return count($filters) > 0 ? '&amp;' . htmlspecialchars(http_build_query($filters)) : '';
    }

    /**
     * The words of a query that a result can be found by, lowercased: not those it excludes
     * ("-word"), nor those shorter than the video indexes' min_word_len (3).
     *
     * @return list<string>
     */
    public static function query_words(string $q): array
    {
        $words = [];
        preg_match_all('/(-?)("[^"]*"?|[^\s"]+)/u', $q, $terms, PREG_SET_ORDER);
        foreach ($terms as $term) {
            if ($term[1] === '-') {
                continue;
            }
            foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($term[2]), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                if (mb_strlen($word) >= 3) {
                    $words[$word] = true;
                }
            }
        }
        return array_keys($words);
    }

    /**
     * How many of the words are in the text, each at the start of a word (since the indexes'
     * expand_keywords finds "Surov" in "Surovell").
     */
    public static function words_in(string $text, array $words): int
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $found = 0;
        foreach ($words as $word) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '/iu', $text)) {
                $found++;
            }
        }
        return $found;
    }

    /**
     * The results, from a search's matches (one for each video, grouped by file_id), in order, each
     * with its link, title, date, the moment it links to, its speaker, a picture of that moment, and
     * an excerpt.
     *
     * A passage links to the line in which one of the query's words is first said, or to the
     * passage's start. A video found by a bill or legislator that its chyrons name links to that
     * chyron's first appearance, with the chyron as its excerpt. Either starts LEAD seconds early.
     * A video found only by its title, committee, or description links to its start. A video
     * found by a speaker alone (with no words) links to where the speaker is first named, and its
     * passages, which have nothing to highlight, are excerpted from their start.
     *
     * @param array $matches The search's matches (its "matches"), keyed by document ID
     * @param string $q The query
     * @param array $options BuildExcerpts's options
     * @param ?int $speaker_id The speaker searched for, if searched for without any words
     *
     * @return list<array{url: string, title: string, date: string, at: ?string, speaker: ?string, image: ?string, excerpt: string}>
     */
    public static function results(array $matches, SphinxClient $manticore, string $q, string $excerpt_query, array $options, ?int $speaker_id = null): array
    {
        if (count($matches) == 0) {
            return [];
        }
        $words = self::query_words($q);

        $file_ids = [];
        foreach ($matches as $match) {
            $file_ids[] = (int) $match['attrs']['file_id'];
        }
        $videos = [];
        $result = mysqli_query($GLOBALS['db'], 'SELECT id, slug, title, chamber, date, capture_directory
            FROM files WHERE id IN (' . implode(',', $file_ids) . ')');
        while ($result && $row = mysqli_fetch_assoc($result)) {
            $videos[$row['id']] = $row;
        }

        $results = [];
        $documents = [];
        foreach ($matches as $match) {
            $attrs = $match['attrs'];
            $file_id = (int) $attrs['file_id'];
            $video = $videos[$file_id] ?? null;
            # A video without a slug has no page yet.
            if ($video === null || empty($video['slug'])) {
                continue;
            }

            $moment = null;
            $image = null;
            $text = '';
            if ($attrs['kind'] == self::KIND_PASSAGE) {
                $start = (int) $attrs['start'];
                $lines = self::passage_lines($file_id, $start, (int) $attrs['end']);
                $text = implode(' ', array_column(VideoPassages::build($lines), 'text'));
                $moment = $start;
                foreach ($lines as $line) {
                    if (self::words_in($line['text'], $words) > 0) {
                        $moment = max($start, $line['start'] - self::LEAD);
                        break;
                    }
                }
                $image = self::frame_near($file_id, $video['capture_directory'], $moment);
            } elseif ($speaker_id !== null && count($words) == 0) {
                $moment = self::first_named($file_id, $speaker_id);
                $image = self::frame_near($file_id, $video['capture_directory'], $moment ?? 0);
            } else {
                $chyron = self::chyron($file_id, $words, $video['date']);
                if ($chyron !== null) {
                    $moment = max(0, $chyron['time'] - self::LEAD);
                    $image = Video::frame_url($video['capture_directory'], $chyron['screenshot']);
                    $text = $chyron['label'];
                } else {
                    $image = self::frame_near($file_id, $video['capture_directory'], 0);
                }
            }

            $results[] = [
                'url'     => Video::page_path($video['slug'], $moment),
                'title'   => Video::meeting_label($video['title'], $video['chamber']),
                'date'    => date('F j, Y', strtotime($video['date'])),
                'at'      => $moment !== null ? Video::clock($moment) : null,
                'speaker' => match (true) {
                    $attrs['kind'] == self::KIND_PASSAGE && $attrs['speaker'] > 0 => self::speaker((int) $attrs['speaker'], $video['date']),
                    $speaker_id !== null && count($words) == 0                     => self::speaker($speaker_id, $video['date']),
                    default                                                        => null,
                },
                'image'   => $image,
                'excerpt' => '',
            ];
            # (An empty document would crash searchd; see search.php.)
            if ($text !== '') {
                $documents[count($results) - 1] = $text;
            }
        }

        if ($excerpt_query === '') {
            foreach ($documents as $i => $text) {
                $results[$i]['excerpt'] = htmlspecialchars(mb_strimwidth($text, 0, 250, '…'));
            }
        } elseif (count($documents) > 0) {
            $built = $manticore->BuildExcerpts(array_values($documents), 'videos', $excerpt_query, $options);
            if (is_array($built)) {
                foreach (array_combine(array_keys($documents), $built) as $i => $excerpt) {
                    $results[$i]['excerpt'] = $excerpt;
                }
            }
        }
        return $results;
    }

    /**
     * A passage's lines of transcript, from its start to its end (or, for a video's last passage,
     * which has none, a minute), as VideoPassages::build() takes them.
     *
     * @return list<array{id: int, start: float, new_speaker: bool, speaker: null, text: string}>
     */
    public static function passage_lines(int $file_id, int $start, int $end): array
    {
        if ($end <= $start) {
            $end = $start + VideoPassages::MAX_SECONDS;
        }
        $result = mysqli_query($GLOBALS['db'], 'SELECT video_transcript.id,
                TIME_TO_SEC(video_transcript.time_start) AS start,
                video_transcript.new_speaker = "y" AS new_speaker,
                terms.person_id AS speaker, video_transcript.text
            FROM video_transcript
            LEFT JOIN terms ON terms.id = video_transcript.legislator_id
            WHERE video_transcript.file_id = ' . $file_id . '
                AND video_transcript.time_start >= SEC_TO_TIME(' . $start . ')
                AND video_transcript.time_start < SEC_TO_TIME(' . $end . ')
            ORDER BY video_transcript.time_start, video_transcript.id');
        $lines = [];
        while ($result && $row = mysqli_fetch_assoc($result)) {
            $lines[] = [
                'id'          => (int) $row['id'],
                'start'       => (float) $row['start'],
                'new_speaker' => false,
                'speaker'     => null,
                'text'        => $row['text'],
            ];
        }
        return $lines;
    }

    /**
     * Of the bills and legislators that a video's chyrons name, the one that the most of the words
     * are in (the earliest, of those equally good), with the time of its first chyron, that
     * chyron's screenshot, and a label: the bill's number and catch line, or the legislator's name
     * as of the video's date. Null if the words are in none of them.
     *
     * @return array{time: int, screenshot: string, label: string}|null
     */
    private static function chyron(int $file_id, array $words, string $date): ?array
    {
        if (count($words) == 0) {
            return null;
        }
        $result = mysqli_query($GLOBALS['db'], 'SELECT type, linked_id, MIN(time) AS time
            FROM video_index
            WHERE file_id = ' . $file_id . ' AND ignored = "n" AND linked_id IS NOT NULL
                AND type IN ("bill", "legislator")
            GROUP BY type, linked_id
            ORDER BY MIN(time)');
        $named = ['bill' => [], 'legislator' => []];
        while ($result && $row = mysqli_fetch_assoc($result)) {
            $named[$row['type']][(int) $row['linked_id']] = $row['time'];
        }

        # Each bill's and legislator's text, as the index has it (see deploy/video-documents.php),
        # and its label.
        $candidates = [];
        if (count($named['bill']) > 0) {
            $result = mysqli_query($GLOBALS['db'], 'SELECT id, number, catch_line FROM bills
                WHERE id IN (' . implode(',', array_keys($named['bill'])) . ')');
            while ($result && $row = mysqli_fetch_assoc($result)) {
                $candidates[] = [
                    'type'  => 'bill',
                    'id'    => (int) $row['id'],
                    'time'  => $named['bill'][$row['id']],
                    'text'  => $row['number'] . ' ' . $row['catch_line'],
                    'label' => mb_strtoupper($row['number']) . ': ' . $row['catch_line'],
                ];
            }
        }
        if (count($named['legislator']) > 0) {
            $result = mysqli_query($GLOBALS['db'], 'SELECT people.id, people.name, terms.name_formatted
                FROM people'
                . Legislator::termJoin('people.id', '"' . mysqli_real_escape_string($GLOBALS['db'], $date) . '"') . '
                WHERE people.id IN (' . implode(',', array_keys($named['legislator'])) . ')');
            while ($result && $row = mysqli_fetch_assoc($result)) {
                $candidates[] = [
                    'type'  => 'legislator',
                    'id'    => (int) $row['id'],
                    'time'  => $named['legislator'][$row['id']],
                    'text'  => $row['name'],
                    'label' => $row['name_formatted'] ?? $row['name'],
                ];
            }
        }

        $best = null;
        foreach ($candidates as $candidate) {
            $candidate['found'] = self::words_in($candidate['text'], $words);
            if ($candidate['found'] > 0 && ($best === null || $candidate['found'] > $best['found']
                || ($candidate['found'] == $best['found'] && $candidate['time'] < $best['time']))) {
                $best = $candidate;
            }
        }
        if ($best === null) {
            return null;
        }

        $result = mysqli_query($GLOBALS['db'], 'SELECT screenshot FROM video_index
            WHERE file_id = ' . $file_id . ' AND type = "' . $best['type'] . '"
                AND linked_id = ' . $best['id'] . ' AND time = "' . $best['time'] . '"
                AND ignored = "n" AND screenshot != ""
            LIMIT 1');
        $row = $result ? mysqli_fetch_assoc($result) : null;
        return [
            'time'       => time_to_seconds($best['time']),
            'screenshot' => $row['screenshot'] ?? '',
            'label'      => $best['label'],
        ];
    }

    /**
     * When a legislator is first named in a video (by its speaker list or a name plate), LEAD
     * seconds early, or null if they never are.
     */
    private static function first_named(int $file_id, int $person_id): ?int
    {
        $result = mysqli_query($GLOBALS['db'], 'SELECT MIN(TIME_TO_SEC(time)) AS seconds
            FROM video_index
            WHERE file_id = ' . $file_id . ' AND type = "legislator" AND linked_id = ' . $person_id . '
                AND ignored = "n"');
        $row = $result ? mysqli_fetch_assoc($result) : null;
        return isset($row['seconds']) ? max(0, (int) $row['seconds'] - self::LEAD) : null;
    }

    /**
     * A picture of a moment in a video: the screenshot that the video processor indexed nearest to
     * it (the indexed ones are known to exist, unlike others; see Video::summary()), or null if
     * there is none.
     */
    private static function frame_near(int $file_id, ?string $capture_directory, int $seconds): ?string
    {
        if (empty($capture_directory)) {
            return null;
        }
        $nearest = null;
        foreach (['<= SEC_TO_TIME(%d) ORDER BY time DESC', '> SEC_TO_TIME(%d) ORDER BY time ASC'] as $condition) {
            $result = mysqli_query($GLOBALS['db'], 'SELECT TIME_TO_SEC(time) AS seconds, screenshot
                FROM video_index
                WHERE file_id = ' . $file_id . ' AND ignored = "n" AND screenshot != ""
                    AND time ' . sprintf($condition, $seconds) . '
                LIMIT 1');
            $row = $result ? mysqli_fetch_assoc($result) : null;
            if ($row && ($nearest === null || abs($row['seconds'] - $seconds) < abs($nearest['seconds'] - $seconds))) {
                $nearest = $row;
            }
        }
        return $nearest !== null ? Video::frame_url($capture_directory, $nearest['screenshot']) : null;
    }

    /**
     * A legislator's name as of a video's date (from the term they were serving then).
     */
    private static function speaker(int $person_id, string $date): ?string
    {
        $result = mysqli_query($GLOBALS['db'], 'SELECT terms.name_formatted
            FROM people'
            . Legislator::termJoin('people.id', '"' . mysqli_real_escape_string($GLOBALS['db'], $date) . '"') . '
            WHERE people.id = ' . $person_id);
        $row = $result ? mysqli_fetch_assoc($result) : null;
        return $row['name_formatted'] ?? null;
    }

    /**
     * The results, as a list.
     */
    public static function list_html(array $results): string
    {
        $html = '<ul class="video-results">';
        foreach ($results as $result) {
            $note = [$result['date']];
            if ($result['at'] !== null) {
                $note[] = 'at ' . $result['at'];
            }
            if ($result['speaker'] !== null) {
                $note[] = $result['speaker'];
            }
            $url = htmlspecialchars($result['url']);
            # The picture is a second link to the same place, so it's hidden from screen readers and
            # skipped by the keyboard. A picture that won't load (some videos' indexed frames are
            # missing) is removed, leaving the dark box and its play button.
            $picture = $result['image'] !== null
                ? '<img src="' . htmlspecialchars($result['image']) . '" alt="" width="160" height="90" loading="lazy" onerror="this.remove()">'
                : '';
            $html .= '
				<li>
					<a class="video-result-picture" href="' . $url . '" tabindex="-1" aria-hidden="true">' . $picture . '</a>
					<div class="video-result-text">
						<a class="video-result-title" href="' . $url . '">' . htmlspecialchars($result['title']) . '</a>
						<span class="note">' . htmlspecialchars(implode(', ', $note)) . '</span>'
                . ($result['excerpt'] !== '' ? '
						<p class="excerpt">' . $result['excerpt'] . '</p>' : '') . '
					</div>
				</li>';
        }
        return $html . '
			</ul>';
    }

    /**
     * A form to search video: for words, narrowed by chamber, dates, committee (current ones), and
     * speaker (anybody who has ever served, by chamber), or for everything a speaker said.
     */
    public static function form_html(string $q, array $filters): string
    {
        $selected = fn($value, $current) => (string) $value === (string) ($current ?? '') ? ' selected="selected"' : '';

        $chambers = '<option value="">Either</option>';
        foreach (['house' => 'House', 'senate' => 'Senate'] as $value => $label) {
            $chambers .= '<option value="' . $value . '"' . $selected($value, $filters['chamber'] ?? null) . '>' . $label . '</option>';
        }

        $committees = '<option value="">Any</option>';
        $result = mysqli_query($GLOBALS['db'], 'SELECT id, chamber, name FROM committees
            WHERE parent_id IS NULL AND date_ended IS NULL ORDER BY chamber, name');
        while ($result && $row = mysqli_fetch_assoc($result)) {
            $committees .= '<option value="' . (int) $row['id'] . '"' . $selected($row['id'], $filters['committee'] ?? null) . '>'
                . htmlspecialchars(ucfirst($row['chamber']) . ' ' . $row['name']) . '</option>';
        }

        # Everybody who has ever served, so that older videos can be searched: the House's members
        # and then the Senate's, each alphabetically by last name (people.name is "Last, First"),
        # and each named as in their latest term in that chamber. Somebody who served in both is
        # in both, but selected only in the first.
        $speakers = '<option value="">Anyone</option>';
        $result = mysqli_query($GLOBALS['db'], 'SELECT shortname, name_formatted, chamber
            FROM (
                SELECT people.shortname, people.name, terms.name_formatted, terms.chamber,
                    ROW_NUMBER() OVER (PARTITION BY people.id, terms.chamber ORDER BY terms.date_started DESC) AS latest
                FROM people
                JOIN terms ON terms.person_id = people.id
            ) AS served
            WHERE latest = 1
            ORDER BY chamber = \'senate\', name COLLATE utf16_unicode_ci');
        $chamber = null;
        $was_selected = false;
        while ($result && $row = mysqli_fetch_assoc($result)) {
            if ($row['chamber'] !== $chamber) {
                $speakers .= ($chamber !== null ? '</optgroup>' : '')
                    . '<optgroup label="' . ($row['chamber'] === 'senate' ? 'Senate' : 'House') . '">';
                $chamber = $row['chamber'];
            }
            $is_selected = !$was_selected && $selected($row['shortname'], $filters['speaker'] ?? null) !== '';
            $was_selected = $was_selected || $is_selected;
            $speakers .= '<option value="' . htmlspecialchars($row['shortname']) . '"' . ($is_selected ? ' selected="selected"' : '') . '>'
                . htmlspecialchars($row['name_formatted']) . '</option>';
        }
        if ($chamber !== null) {
            $speakers .= '</optgroup>';
        }

        return '
			<form method="get" action="/search/" class="video-filters">
				<label>Words <input type="search" name="q" value="' . htmlspecialchars($q) . '" /></label>
				<input type="hidden" name="type" value="video" />
				<label>Chamber <select name="chamber">' . $chambers . '</select></label>
				<label>From <input type="date" name="from" value="' . htmlspecialchars($filters['from'] ?? '') . '" /></label>
				<label>To <input type="date" name="to" value="' . htmlspecialchars($filters['to'] ?? '') . '" /></label>
				<label>Committee <select name="committee">' . $committees . '</select></label>
				<label>Speaker <select name="speaker">' . $speakers . '</select></label>
				<input type="submit" value="Narrow" />
			</form>';
    }
}
