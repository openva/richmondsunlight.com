<?php

/*
 * Write bills' clauses (what each would do, in a few words, for posts on Bluesky; see
 * htdocs/includes/class.BillClause.php) and print them, with any problems, for reading what the
 * model writes. They aren't stored: in production, a bill's clause is written and stored when it's
 * about to be posted (BillPosts::describe()). It needs OPENAI_KEY.
 *
 *     php deploy/bill-clauses.php 2026 sb2 hb217 hj1
 */

set_include_path(__DIR__ . '/../htdocs/includes' . PATH_SEPARATOR . get_include_path());
require_once __DIR__ . '/../htdocs/includes/settings.inc.php';
require_once __DIR__ . '/../htdocs/includes/vendor/autoload.php';

$year = $argv[1] ?? '';
$numbers = array_map(strtolower(...), array_slice($argv, 2));
if (!preg_match('/^\d{4}$/', $year) || count($numbers) === 0) {
    fwrite(STDERR, "Usage: php deploy/bill-clauses.php YEAR NUMBER [NUMBER ...]\n");
    exit(1);
}

$database = new Database();
$database->connect_mysqli();
$complete = require_once __DIR__ . '/openai-completer.php';

// The regular session's bill, if a special session has one of the same number.
$stmt = mysqli_prepare($GLOBALS['db'], 'SELECT bills.number, bills.catch_line, bills.summary
    FROM bills
    LEFT JOIN sessions
        ON sessions.id = bills.session_id
    WHERE sessions.year = ? AND bills.number = ?
    ORDER BY sessions.suffix IS NULL DESC
    LIMIT 1');
foreach ($numbers as $number) {
    $stmt->bind_param('ss', $year, $number);
    $stmt->execute();
    $bill = $stmt->get_result()->fetch_assoc();
    if ($bill === null) {
        echo mb_strtoupper(preg_replace('/^([a-z]+)/', '$1 ', $number)) . ": no such bill in $year\n";
        continue;
    }
    $input = BillClause::input($bill);
    $written = BillClause::write($input, $complete);
    echo $input['number'] . ': ' . ($written['clause'] !== null
        ? 'a ' . $input['noun'] . ' to ' . $written['clause']
        : 'none (' . implode(' ', $written['problems']) . ' Draft: ' . ($written['draft'] ?? '') . ')') . "\n";
}
