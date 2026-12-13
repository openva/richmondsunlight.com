<?php

/**
 * How a bill becomes law in Virginia (/about/how-a-bill-becomes-law/): the stages of a bill's
 * path, and real bills, from the most recent session that's over, that went through each of them.
 * A stage is recognized by the wording of LIS's actions (bills_status.status), like "Reported
 * from Courts of Justice with substitute (12-Y 3-N)".
 */
class BillProcess
{
    /**
     * Each stage that's illustrated by bills, by its anchor on the page: the MySQL regular
     * expression that matches the LIS actions that mean it.
     */
    public const STAGES = [
        'filed'        => '^(Prefiled|Presented) and ordered printed',
        'subcommittee' => '^Subcommittee recommends (reporting|laying on the table|passing by indefinitely|continuing)',
        'reported'     => '^Reported from ',
        'killed'       => '^(Passed by indefinitely in|Left in|Failed to report|Tabled in|Continued to [0-9]{4} in) ',
        'stricken'     => '^(Stricken at request of Patron|Incorporated (by|into) )',
        'passed'       => '^Read third time and passed (House|Senate)',
        'amended'      => '^(House|Senate) (substitute|amendments?) agreed to by (House|Senate)',
        'conference'   => '^Conference report agreed to by (House|Senate)',
        'signed'       => '^Approved by Governor',
        'recommended'  => "^(House|Senate) concurred in Governor's recommendation",
        'vetoed'       => "^(House|Senate) sustained Governor's veto",
    ];

    /**
     * How long after a regular session's adjournment it's over: the reconvened session is on the
     * sixth (or seventh) Wednesday after it, and the governor has thirty days after that.
     */
    private const int DAYS_UNTIL_OVER = 80;

    private static ?PDO $db = null;

    private static function db(): PDO
    {
        return self::$db ??= $GLOBALS['dbh'] ?? new Database()->connect();
    }

    /**
     * The most recent regular session whose bills have all been decided, or null if there's none:
     * its id, its year, when it started and ended, its crossover (null if that's not recorded), and
     * when the previous regular session ended (null if there's no record of it). Bills continued
     * from that session have its actions too, under this one's id.
     *
     * @return array{id: int, year: int, started: string, ended: string, crossover: ?string, since: ?string}|null
     */
    public static function session(): ?array
    {
        $sql = 'SELECT sessions.id, sessions.year, sessions.date_started AS started,
                    sessions.date_ended AS ended, sessions.crossover, previous.date_ended AS since
                FROM sessions
                LEFT JOIN sessions AS previous
                    ON previous.year = sessions.year - 1 AND previous.suffix IS NULL
                WHERE sessions.suffix IS NULL
                    AND sessions.year <= ?
                    AND sessions.date_ended IS NOT NULL
                    AND sessions.date_ended <= CURDATE() - INTERVAL ' . self::DAYS_UNTIL_OVER . ' DAY
                ORDER BY sessions.year DESC
                LIMIT 1';
        $stmt = self::db()->prepare($sql);
        $stmt->execute([(int) SESSION_YEAR]);
        $session = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$session) {
            return null;
        }
        return ['id' => (int) $session['id'], 'year' => (int) $session['year']] + $session;
    }

    /**
     * Bills (not resolutions) of a session that went through a stage, the most interesting first,
     * each with the first action that shows it. LIS's actions sometimes begin with a space.
     *
     * Only actions of the session's year count, except for prefiling: a bill continued from the
     * previous year has that year's actions too, and those of the months between (like "Left in
     * Education," in November).
     *
     * @param array{id: int, year: int, since: ?string} $session From session()
     * @return array<int, array{number: string, catch_line: string, action: string, date: string}>
     */
    public static function examples(string $stage, array $session, int $limit = 10): array
    {
        if (!isset(self::STAGES[$stage])) {
            return [];
        }
        $sql = 'SELECT bills.number, bills.catch_line, TRIM(bills_status.status) AS action,
                    DATE(bills_status.date) AS date
                FROM bills
                INNER JOIN bills_status
                    ON bills_status.id = (
                        SELECT actions.id
                        FROM bills_status AS actions
                        WHERE actions.bill_id = bills.id
                            AND TRIM(actions.status) REGEXP ?
                            AND actions.date > ?
                        ORDER BY actions.date, actions.id
                        LIMIT 1
                    )
                WHERE bills.session_id = ?
                    AND bills.number REGEXP \'^[hs]b[0-9]\'
                ORDER BY bills.interestingness DESC, bills.id
                LIMIT ' . max(1, $limit);
        $stmt = self::db()->prepare($sql);
        $since = $stage === 'filed' ? ($session['since'] ?? '1000-01-01') : ($session['year'] - 1) . '-12-31';
        $stmt->execute([self::STAGES[$stage], $since, $session['id']]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * What became of a session's bills (not resolutions): how many were introduced, became law,
     * were vetoed, died in committee, and were incorporated into other bills.
     *
     * @return array{introduced: int, law: int, vetoed: int, failed_committee: int, incorporated: int}
     */
    public static function tally(int $session_id): array
    {
        $sql = 'SELECT COUNT(*) AS introduced,
                    SUM(status IN (\'signed by governor\', \'enacted\')) AS law,
                    SUM(status = \'vetoed by governor\') AS vetoed,
                    SUM(status = \'failed committee\') AS failed_committee,
                    SUM(status = \'incorporated\') AS incorporated
                FROM bills
                WHERE session_id = ?
                    AND number REGEXP \'^[hs]b[0-9]\'';
        $stmt = self::db()->prepare($sql);
        $stmt->execute([$session_id]);
        return array_map(intval(...), $stmt->fetch(PDO::FETCH_ASSOC) ?: []) + [
            'introduced' => 0, 'law' => 0, 'vetoed' => 0, 'failed_committee' => 0, 'incorporated' => 0,
        ];
    }

    /**
     * An LIS action, made readable: without the date it was offered and the number of its draft
     * ("Prefiled and ordered printed; Offered 01-08-2025 25102146D").
     */
    public static function action_text(string $action): string
    {
        $action = preg_replace(['/;\s*offered\b.*$/i', '/\s+[0-9]{8}D(-[HS][0-9]+)?$/'], '', trim($action));
        return preg_replace('/\s{2,}/', ' ', $action);
    }
}
