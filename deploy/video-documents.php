<?php

/*
 * The documents of search's index of videos (see docs/search.md, Phase 3), as xmlpipe2, for the
 * indexer (the videos and videos_delta sources in deploy/manticore.conf):
 *
 * - each video: its title, description, and committee, and the bills and legislators named in
 *   its chyrons (video_index), whether or not it has a transcript;
 * - each passage of each transcript (htdocs/includes/class.VideoPassages.php).
 *
 * A document's ID is its video's files.id times ID_SPAN, plus 0 for the video, or the passage's
 * number (1, 2, ...). So all of a video's documents are in one range, which a delta's kill-list
 * names, to hide the main index's copies when a video changes, however many passages it had.
 *
 * Attributes: kind (1 a video, 2 a passage), file_id, date (the video's, a Unix time at midnight
 * UTC), chamber (1 the House, 2 the Senate, 0 neither), committee_id (0 for none), start and end
 * (seconds; a passage's, or 0), speaker (a passage's legislator, as a people.id, or 0), and
 * speakers (a video's legislators, as people.ids: everybody named as speaking in it; a passage has
 * none).
 *
 * Who says a passage is known from its transcript's lines, where Video::identify_speakers() has
 * named them (which it hasn't since 2018), or, in a transcript that names nobody, from the
 * video_index rows that name each legislator as they begin to speak: a House floor session's
 * speaker list, or else OCR of the name plates shown on screen (VideoPassages::turns(), which
 * treats each differently), and, where it was recognized, from their voice (voice_turns), which
 * says when somebody so named starts and stops, but names nobody itself. A transcript divides into passages wherever the speaker changes, so each passage's speaker is that of all of it. So a legislator's passages are
 * found by filtering on speaker (with or without words to match), the videos they speak in by
 * filtering videos (kind 1) on speakers, whether or not they have transcripts, and who said
 * something by faceting on speaker.
 *
 *     php video-documents.php [--config=/etc/manticoresearch/manticore.conf] [--since=UNIX_TIME]
 *
 * --since gives only the videos whose transcripts, chyrons, or voices have changed since then (or that
 * were added since), for a delta, with a kill-list of their ranges.
 *
 * The indexer runs this as the user searchd runs as, which can't read settings.inc.php (it's
 * readable only by the web server), so it's given manticore.conf, and connects to the database as
 * the bills source does. Run by hand, it uses settings.inc.php. postdeploy.sh installs it, and
 * class.VideoPassages.php, in /usr/local/lib/rs-search/, since staging and production share one
 * searchd.
 */

const ID_SPAN = 10000;

/**
 * Passages after this many in one video aren't indexed: their IDs would leave its range. (The
 * longest floor session has about 1,300.)
 */
const MAX_PASSAGES = ID_SPAN - 1;

$config = null;
$since = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--since=(\d+)$/', $arg, $match)) {
        $since = (int) $match[1];
    } elseif (preg_match('/^--config=(.+)$/', $arg, $match)) {
        $config = $match[1];
    } else {
        fwrite(STDERR, "Usage: php video-documents.php [--config=FILE] [--since=UNIX_TIME]\n");
        exit(2);
    }
}

# Installed, the class is beside this; in the repository, it's in htdocs/includes.
require_once file_exists(__DIR__ . '/class.VideoPassages.php')
    ? __DIR__ . '/class.VideoPassages.php'
    : __DIR__ . '/../htdocs/includes/class.VideoPassages.php';

/**
 * The bills source's database settings, from a Manticore config.
 *
 * @return array{host: string, user: string, pass: string, db: string, port: int}
 */
function database_settings(string $file): array
{
    $text = @file_get_contents($file);
    if ($text === false || !preg_match('/^source\s+bills\s*\{(.*?)^\}/ms', $text, $block)) {
        fwrite(STDERR, "Can't read the bills source from " . $file . "\n");
        exit(1);
    }
    $settings = [];
    foreach (['host', 'user', 'pass', 'db', 'port'] as $name) {
        if (!preg_match('/^\s*sql_' . $name . '\s*=\s*(.*?)\s*$/m', $block[1], $match)) {
            fwrite(STDERR, "No sql_" . $name . " in " . $file . "\n");
            exit(1);
        }
        $settings[$name] = $match[1];
    }
    $settings['port'] = (int) $settings['port'];
    return $settings;
}

if ($config !== null) {
    $settings = database_settings($config);
    $db = mysqli_connect($settings['host'], $settings['user'], $settings['pass'], $settings['db'], $settings['port']);
} else {
    set_include_path(__DIR__ . '/../htdocs/includes' . PATH_SEPARATOR . get_include_path());
    require_once __DIR__ . '/../htdocs/includes/settings.inc.php';
    require_once __DIR__ . '/../htdocs/includes/vendor/autoload.php';
    $database = new Database();
    $db = $database->connect_mysqli();
}
if (!$db) {
    fwrite(STDERR, "Can't connect to the database\n");
    exit(1);
}
mysqli_set_charset($db, 'utf8mb4');

function query(mysqli $db, string $sql, int $mode = MYSQLI_STORE_RESULT): mysqli_result
{
    $result = mysqli_query($db, $sql, $mode);
    if ($result === false) {
        fwrite(STDERR, mysqli_error($db) . "\n");
        exit(1);
    }
    return $result;
}

/** Text as XML, without what XML can't hold (control characters, invalid UTF-8). */
function xml(?string $text): string
{
    $text = (string) $text;
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
    $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', ' ', $text);
    return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function document(int $id, array $fields, array $attributes): void
{
    $xml = '<sphinx:document id="' . $id . '">';
    foreach ($fields as $name => $value) {
        $xml .= '<' . $name . '>' . xml($value) . '</' . $name . '>';
    }
    foreach ($attributes as $name => $value) {
        $value = is_array($value) ? implode(',', array_map(intval(...), $value)) : (int) $value;
        $xml .= '<' . $name . '>' . $value . '</' . $name . '>';
    }
    echo $xml, "</sphinx:document>\n";
}

$fields = ['title', 'description', 'committee', 'bills', 'legislators', 'text'];
$attributes = ['kind', 'file_id', 'date', 'chamber', 'committee_id', 'start', 'end', 'speaker'];
# Manticore's xmlpipe2 format, whose elements keep Sphinx's namespace.
echo '<?xml version="1.0" encoding="utf-8"?>', "\n", '<sphinx:docset><sphinx:schema>';
foreach ($fields as $name) {
    echo '<sphinx:field name="', $name, '"/>';
}
foreach ($attributes as $name) {
    echo '<sphinx:attr name="', $name, '" type="int" bits="32"/>';
}
echo '<sphinx:attr name="speakers" type="multi"/>';
echo "</sphinx:schema>\n";

# The videos to include: all, or those changed since --since.
$where = "files.type = 'video'";
if ($since !== null) {
    $since_sql = 'FROM_UNIXTIME(' . $since . ')';
    $where .= ' AND files.id IN (
            SELECT file_id FROM video_transcript WHERE date_modified >= ' . $since_sql . '
            UNION SELECT file_id FROM video_index WHERE date_modified >= ' . $since_sql . '
            UNION SELECT file_id FROM voice_turns WHERE date_created >= ' . $since_sql . '
            UNION SELECT id FROM files WHERE date_created >= ' . $since_sql . ')';
}

# When each person's voice was recognized, by video.
$voices = [];
$result = query($db, '
    SELECT voice_turns.file_id, voice_turns.person_id, voice_turns.start_seconds, voice_turns.end_seconds
    FROM voice_turns
    JOIN files ON files.id = voice_turns.file_id
    WHERE voice_turns.person_id > 0 AND ' . $where . '
    ORDER BY voice_turns.file_id, voice_turns.start_seconds', MYSQLI_USE_RESULT);
while ($row = mysqli_fetch_assoc($result)) {
    $voices[(int) $row['file_id']][] = [
        'start'   => (int) $row['start_seconds'],
        'end'     => (int) $row['end_seconds'],
        'speaker' => (int) $row['person_id'],
    ];
}
mysqli_free_result($result);

# Who speaks when in each video (VideoPassages::turns()), from its rows that name legislators,
# and everybody they name. They're read as they're sent (MYSQLI_USE_RESULT), since there are
# hundreds of thousands.
$turns = [];
$speakers = [];
$result = query($db, '
    SELECT video_index.file_id, TIME_TO_SEC(video_index.time) AS time, video_index.linked_id,
        video_index.raw_text, files.chamber, files.committee_id
    FROM video_index
    JOIN files ON files.id = video_index.file_id
    WHERE video_index.type = "legislator" AND video_index.ignored = "n" AND ' . $where . '
    ORDER BY video_index.file_id, video_index.time, video_index.id', MYSQLI_USE_RESULT);
$file = null;
$add_turns = function (array $file) use (&$turns, &$speakers, &$voices) {
    $list = VideoPassages::is_speaker_list($file['chamber'], $file['committee_id'], $file['texts']);
    $turns[$file['id']] = VideoPassages::turns($file['rows'], $list, $voices[$file['id']] ?? []);
    unset($voices[$file['id']]);
    $speakers[$file['id']] = array_values(array_unique(array_filter(array_column($file['rows'], 1))));
};
while ($row = mysqli_fetch_assoc($result)) {
    if ($file === null || (int) $row['file_id'] !== $file['id']) {
        if ($file !== null) {
            $add_turns($file);
        }
        $file = [
            'id'           => (int) $row['file_id'],
            'chamber'      => (string) $row['chamber'],
            'committee_id' => $row['committee_id'] === null ? null : (int) $row['committee_id'],
            'rows'         => [],
            'texts'        => [],
        ];
    }
    $file['rows'][] = [(int) $row['time'], $row['linked_id'] === null ? null : (int) $row['linked_id']];
    $file['texts'][] = $row['raw_text'];
}
if ($file !== null) {
    $add_turns($file);
}
mysqli_free_result($result);

# Each video, with what it's about, from its chyrons. Kept, by ID, for its passages' attributes.
$videos = [];
$result = query($db, '
    SELECT files.id, files.title, files.description, files.chamber, files.committee_id,
        UNIX_TIMESTAMP(CONVERT_TZ(files.date, @@session.time_zone, "+00:00")) AS date,
        committees.name AS committee,
        (SELECT GROUP_CONCAT(DISTINCT CONCAT(bills.number, " ", bills.catch_line) SEPARATOR " ")
            FROM video_index
            JOIN bills ON bills.id = video_index.linked_id
            WHERE video_index.file_id = files.id AND video_index.type = "bill"
                AND video_index.ignored = "n") AS bills,
        (SELECT GROUP_CONCAT(DISTINCT people.name SEPARATOR " ")
            FROM video_index
            JOIN people ON people.id = video_index.linked_id
            WHERE video_index.file_id = files.id AND video_index.type = "legislator"
                AND video_index.ignored = "n") AS legislators
    FROM files
    LEFT JOIN committees ON committees.id = files.committee_id
    WHERE ' . $where);
while ($video = mysqli_fetch_assoc($result)) {
    $attributes = [
        'kind'         => 1,
        'file_id'      => $video['id'],
        'date'         => $video['date'],
        'chamber'      => ['house' => 1, 'senate' => 2][$video['chamber']] ?? 0,
        'committee_id' => $video['committee_id'],
        'start'        => 0,
        'end'          => 0,
        'speaker'      => 0,
        'speakers'     => [],
    ];
    $videos[$video['id']] = $attributes;
    document($video['id'] * ID_SPAN, [
        'title'       => $video['title'],
        'description' => $video['description'],
        'committee'   => $video['committee'],
        'bills'       => $video['bills'],
        'legislators' => $video['legislators'],
        'text'        => '',
    ], ['speakers' => $speakers[$video['id']] ?? []] + $attributes);
}
mysqli_free_result($result);

/**
 * A video's passages, as documents. If its transcript names nobody as speaking, its lines are
 * said by whoever its turns say is speaking then.
 */
function passages(array $lines, array $video, array $turns): void
{
    if (!in_array(true, array_map(fn($line) => $line['speaker'] !== null, $lines), true)) {
        foreach ($lines as &$line) {
            $line['speaker'] = VideoPassages::speaker_at($turns, $line['start']);
        }
        unset($line);
    }
    foreach (VideoPassages::build($lines) as $number => $passage) {
        if ($number >= MAX_PASSAGES) {
            fwrite(STDERR, 'Video ' . $video['file_id'] . ' has more than ' . MAX_PASSAGES
                . " passages; the rest aren't indexed.\n");
            break;
        }
        document($video['file_id'] * ID_SPAN + $number + 1, ['text' => $passage['text']], [
            'kind'    => 2,
            'start'   => (int) $passage['start'],
            'end'     => (int) ceil($passage['end']),
            'speaker' => (int) $passage['speaker'],
        ] + $video);
    }
}

# Each passage of each of those videos' transcripts, a video at a time. The lines are read as
# they're sent (MYSQLI_USE_RESULT), not all at once, since there are millions. A line's
# legislator_id is a terms.id (see CLAUDE.md), so it's turned into the person's people.id.
if (count($videos) > 0) {
    $result = query($db, '
        SELECT video_transcript.id, video_transcript.file_id,
            TIME_TO_SEC(video_transcript.time_start) AS start,
            video_transcript.new_speaker = "y" AS new_speaker,
            terms.person_id AS speaker, video_transcript.text
        FROM video_transcript
        LEFT JOIN terms ON terms.id = video_transcript.legislator_id
        WHERE video_transcript.file_id IN (' . implode(',', array_keys($videos)) . ')
        ORDER BY video_transcript.file_id, video_transcript.time_start, video_transcript.id',
        MYSQLI_USE_RESULT);
    $file_id = null;
    $lines = [];
    while ($line = mysqli_fetch_assoc($result)) {
        if ($line['file_id'] !== $file_id) {
            if ($file_id !== null) {
                passages($lines, $videos[$file_id], $turns[$file_id] ?? []);
            }
            $file_id = $line['file_id'];
            $lines = [];
        }
        $lines[] = [
            'id'          => (int) $line['id'],
            'start'       => (float) $line['start'],
            'new_speaker' => (bool) $line['new_speaker'],
            'speaker'     => $line['speaker'] === null ? null : (int) $line['speaker'],
            'text'        => $line['text'],
        ];
    }
    if ($file_id !== null) {
        passages($lines, $videos[$file_id], $turns[$file_id] ?? []);
    }
    mysqli_free_result($result);
}

# For a delta, hide the main index's copies of every document of these videos.
if ($since !== null && count($videos) > 0) {
    echo '<sphinx:killlist>';
    foreach (array_keys($videos) as $file_id) {
        for ($number = 0; $number <= MAX_PASSAGES; $number++) {
            echo '<id>', $file_id * ID_SPAN + $number, '</id>';
        }
    }
    echo "</sphinx:killlist>\n";
}

echo "</sphinx:docset>\n";
