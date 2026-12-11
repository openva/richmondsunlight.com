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
    public const CHAMBERS = array('house' => 1, 'senate' => 2);

    /** As the indexes' kind attribute has them. */
    public const KIND_VIDEO = 1;
    public const KIND_PASSAGE = 2;

    /** Said with transcripts' excerpts, as bill pages say it. */
    public const DISCLAIMER = 'Transcripts are generated automatically from closed captions, and may contain errors.';

    /**
     * The filters given in a request, validated: chamber ("house" or "senate"), from and to
     * (YYYY-MM-DD), committee (a committees.id), and speaker (a legislator's shortname). Anything
     * not valid is left out.
     *
     * @return array{chamber?: string, from?: string, to?: string, committee?: int, speaker?: string, speaker_id?: int}
     */
    public static function filters(array $request): array
    {
        $filters = array();
        if (isset($request['chamber']) && isset(self::CHAMBERS[$request['chamber']])) {
            $filters['chamber'] = $request['chamber'];
        }
        foreach (array('from', 'to') as $name) {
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
     * Narrow a search to the filters. (A speaker is a passage's, so filtering by one leaves out
     * the videos' own documents.)
     */
    public static function apply(SphinxClient $sphinx, array $filters): void
    {
        if (isset($filters['chamber'])) {
            $sphinx->SetFilter('chamber', array(self::CHAMBERS[$filters['chamber']]));
        }
        if (isset($filters['from']) || isset($filters['to'])) {
            $sphinx->SetFilterRange(
                'date',
                isset($filters['from']) ? strtotime($filters['from'] . ' 00:00:00 UTC') : 0,
                isset($filters['to']) ? strtotime($filters['to'] . ' 00:00:00 UTC') : 4294967295
            );
        }
        if (isset($filters['committee'])) {
            $sphinx->SetFilter('committee_id', array($filters['committee']));
        }
        if (isset($filters['speaker_id'])) {
            $sphinx->SetFilter('speaker', array($filters['speaker_id']));
        }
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
     * The results, from a search's matches (one for each video, grouped by file_id), in order, each
     * with its link, title, date, when it starts, its speaker, and an excerpt (only for a passage).
     *
     * @param array $matches The search's matches (its "matches"), keyed by document ID
     * @param array $options BuildExcerpts's options
     *
     * @return list<array{url: string, title: string, date: string, at: ?string, speaker: ?string, excerpt: string}>
     */
    public static function results(array $matches, SphinxClient $sphinx, string $excerpt_query, array $options): array
    {
        if (count($matches) == 0) {
            return array();
        }

        $file_ids = array();
        foreach ($matches as $match) {
            $file_ids[] = (int) $match['attrs']['file_id'];
        }
        $videos = array();
        $result = mysqli_query($GLOBALS['db'], 'SELECT id, slug, title, chamber, date
            FROM files WHERE id IN (' . implode(',', $file_ids) . ')');
        while ($result && $row = mysqli_fetch_assoc($result)) {
            $videos[$row['id']] = $row;
        }

        $results = array();
        $documents = array();
        foreach ($matches as $match) {
            $attrs = $match['attrs'];
            $video = $videos[$attrs['file_id']] ?? null;
            # A video without a slug has no page yet.
            if ($video === null || empty($video['slug'])) {
                continue;
            }
            $passage = $attrs['kind'] == self::KIND_PASSAGE;
            $results[] = array(
                'url'     => Video::page_path($video['slug'], $passage ? (float) $attrs['start'] : null),
                'title'   => Video::meeting_label($video['title'], $video['chamber']),
                'date'    => date('F j, Y', strtotime($video['date'])),
                'at'      => $passage ? Video::clock($attrs['start']) : null,
                'speaker' => $passage && $attrs['speaker'] > 0 ? self::speaker((int) $attrs['speaker'], $video['date']) : null,
                'excerpt' => '',
            );
            if ($passage) {
                $text = self::passage_text((int) $attrs['file_id'], (int) $attrs['start'], (int) $attrs['end']);
                # (An empty document would crash searchd; see search.php.)
                if ($text !== '') {
                    $documents[count($results) - 1] = $text;
                }
            }
        }

        if (count($documents) > 0) {
            $built = $sphinx->BuildExcerpts(array_values($documents), 'videos', $excerpt_query, $options);
            if (is_array($built)) {
                foreach (array_combine(array_keys($documents), $built) as $i => $excerpt) {
                    $results[$i]['excerpt'] = $excerpt;
                }
            }
        }
        return $results;
    }

    /**
     * A passage's text: its transcript's lines, from its start to its end (or, for a video's last
     * passage, which has none, a minute), joined again.
     */
    public static function passage_text(int $file_id, int $start, int $end): string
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
        $lines = array();
        while ($result && $row = mysqli_fetch_assoc($result)) {
            $lines[] = array(
                'id'          => (int) $row['id'],
                'start'       => (float) $row['start'],
                'new_speaker' => false,
                'speaker'     => null,
                'text'        => $row['text'],
            );
        }
        return implode(' ', array_column(VideoPassages::build($lines), 'text'));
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
            $note = array($result['date']);
            if ($result['at'] !== null) {
                $note[] = 'at ' . $result['at'];
            }
            if ($result['speaker'] !== null) {
                $note[] = $result['speaker'];
            }
            $html .= '<li><a href="' . htmlspecialchars($result['url']) . '">' . htmlspecialchars($result['title'])
                . '</a> <span class="note">' . htmlspecialchars(implode(', ', $note)) . '</span>'
                . ($result['excerpt'] !== '' ? '<p class="excerpt">' . $result['excerpt'] . '</p>' : '')
                . '</li>';
        }
        return $html . '</ul>';
    }

    /**
     * A form to narrow the results: by chamber, dates, committee (current ones), and speaker (current
     * legislators).
     */
    public static function form_html(string $q, array $filters): string
    {
        $selected = fn($value, $current) => (string) $value === (string) ($current ?? '') ? ' selected="selected"' : '';

        $chambers = '<option value="">Either</option>';
        foreach (array('house' => 'House', 'senate' => 'Senate') as $value => $label) {
            $chambers .= '<option value="' . $value . '"' . $selected($value, $filters['chamber'] ?? null) . '>' . $label . '</option>';
        }

        $committees = '<option value="">Any</option>';
        $result = mysqli_query($GLOBALS['db'], 'SELECT id, chamber, name FROM committees
            WHERE parent_id IS NULL AND date_ended IS NULL ORDER BY chamber, name');
        while ($result && $row = mysqli_fetch_assoc($result)) {
            $committees .= '<option value="' . (int) $row['id'] . '"' . $selected($row['id'], $filters['committee'] ?? null) . '>'
                . htmlspecialchars(ucfirst($row['chamber']) . ' ' . $row['name']) . '</option>';
        }

        $speakers = '<option value="">Anyone</option>';
        $result = mysqli_query($GLOBALS['db'], 'SELECT people.shortname, terms.name_formatted
            FROM people
            JOIN terms ON terms.person_id = people.id
            WHERE terms.date_started <= CURDATE() AND (terms.date_ended IS NULL OR terms.date_ended >= CURDATE())
            ORDER BY people.name COLLATE utf16_unicode_ci');
        while ($result && $row = mysqli_fetch_assoc($result)) {
            $speakers .= '<option value="' . htmlspecialchars($row['shortname']) . '"' . $selected($row['shortname'], $filters['speaker'] ?? null) . '>'
                . htmlspecialchars($row['name_formatted']) . '</option>';
        }

        return '
			<form method="get" action="/search/" class="video-filters">
				<input type="hidden" name="q" value="' . htmlspecialchars($q) . '" />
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
