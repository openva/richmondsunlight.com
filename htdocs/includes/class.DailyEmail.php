<?php

/**
 * The daily email: each evening that the General Assembly did anything, what it did that day (the
 * day's page, /day/YYYY-MM-DD/, as the RSS feed of days has it: its brief or summary, and its
 * highlights), sent to everyone who's signed up for it. rs-machine's daily_email task calls run(),
 * at the same time as the portfolio email (see PortfolioDigest).
 *
 * People sign up with the form in the sidebar of the day pages (signup_form()), which posts to
 * /day/email/ (htdocs/daily-email.php). It's a double opt-in:
 *
 * - Somebody logged in to their account who signs up with its email address is signed up at once,
 *   and their address counts as confirmed (users.confirmed).
 * - Anybody else is sent a confirmation email, whose link (/day/email/confirm/{hash}/) they
 *   must follow within a week. Their address is that of an existing account, if there is one (the
 *   most recent, if there are several), and otherwise a new account, without a password.
 *
 * The email goes only to users who've signed up (users.daily_news) and whose addresses are
 * confirmed. Signing up again after unsubscribing, without being logged in, takes another
 * confirmation, even if the address was confirmed before, so that nobody can sign up somebody
 * else. Each email has a one-click unsubscribe link (/day/email/unsubscribe/{hash}/), which
 * unsubscribes them as soon as it's followed.
 *
 * The signup form is protected from being used to send confirmation emails to strangers by a
 * hidden field that people don't fill in and bots do (HONEYPOT), a limit on signups from each IP
 * address (IP_LIMIT, kept in Memcached), and by sending an address at most one confirmation every
 * RESEND_INTERVAL.
 *
 * render() and confirmation() are pure, and tested without a database; the rest query it.
 */
class DailyEmail
{
    /** How times are stored. */
    const DATETIME = 'Y-m-d H:i:s';

    /** Where links go. */
    const BASE_URL = 'https://www.richmondsunlight.com';

    /** Where the signup form posts, and the confirmation and unsubscribe links go. */
    const PATH = '/day/email/';

    /** How long a confirmation link works. */
    const CONFIRM_FOR = '+7 days';

    /** How soon an address can be sent another confirmation email. */
    const RESEND_INTERVAL = '-10 minutes';

    /** How many signups an IP address can make in IP_WINDOW seconds. */
    const IP_LIMIT = 5;
    const IP_WINDOW = 3600;

    /** The hidden field that people leave empty, and bots fill in. */
    const HONEYPOT = 'website';

    /** The longest address that users.email holds. */
    const MAX_EMAIL = 60;

    /**
     * The signup form, for the sidebar of the day pages. It has no CSRF token, since that would
     * start a session, and Cloudflare doesn't cache pages that do; daily-email.php instead
     * accepts only posts from this site (same_site_request()).
     */
    public static function signup_form(): string
    {
        return '
	<div class="box" id="daily-email">
		<h3>Get Each Day by Email</h3>
		<form method="post" action="' . self::PATH . '">
			<p><label for="daily-email-address">Each evening that the General Assembly meets, get an
			email about what it did that day: what mattered, and why.</label></p>
			<input type="email" name="email" id="daily-email-address" required maxlength="' . self::MAX_EMAIL . '"
				placeholder="you@example.com" autocomplete="email" />
			<div style="position: absolute; left: -10000px;" aria-hidden="true">
				<label for="daily-email-' . self::HONEYPOT . '">Leave this empty</label>
				<input type="text" name="' . self::HONEYPOT . '" id="daily-email-' . self::HONEYPOT . '" tabindex="-1" autocomplete="off" />
			</div>
			<input type="submit" value="Sign up" />
		</form>
	</div>';
    }

    /**
     * Sign up an address.
     *
     * @param string $email The address entered
     * @param array|null $user The logged-in user (get_user()), if there is one
     * @return string "invalid" (it isn't an email address), "subscribed" (they're signed up, and
     *     will get the next email), "confirm" (they need to confirm: a confirmation email was sent,
     *     or one was sent recently, or they're already signed up, which this doesn't reveal), or
     *     "failed" (the confirmation email couldn't be sent)
     */
    public static function subscribe(string $email, ?array $user, Mailer $mailer, DateTimeImmutable $now): string
    {
        $email = trim($email);
        if (mb_strlen($email) > self::MAX_EMAIL || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'invalid';
        }

        // Somebody logged in to their account, with its address, needn't confirm it.
        if ($user !== null && !empty($user['id']) && !empty($user['password'])
            && strcasecmp(trim((string) $user['email']), $email) === 0) {
            $row = self::account((int) $user['id']);
            self::update($row['id'], [
                'daily_news' => 'y',
                'confirmed' => 'y',
                'daily_hash' => $row['daily_hash'] ?? self::new_hash(),
                'daily_requested' => null,
            ]);
            return 'subscribed';
        }

        $row = self::account_for($email);
        if ($row === null) {
            $id = self::create($email, $now);
            if ($id === null) {
                return 'failed';
            }
            $row = self::account($id);
        }

        // Already getting it: say nothing more than for anybody else, and send nothing.
        if ($row['daily_news'] === 'y' && $row['confirmed'] === 'y') {
            return 'confirm';
        }

        // Asked within the past few minutes: the email they were sent will do.
        $recent = $now->modify(self::RESEND_INTERVAL)->format(self::DATETIME);
        if ($row['daily_requested'] !== null && $row['daily_requested'] > $recent) {
            return 'confirm';
        }

        // A confirmed address that has unsubscribed is signed up again only once it confirms again.
        $fields = ['daily_hash' => $row['daily_hash'] ?? self::new_hash(), 'daily_requested' => $now->format(self::DATETIME)];
        if ($row['confirmed'] !== 'y') {
            $fields['daily_news'] = 'y';
        }
        self::update($row['id'], $fields);

        $message = self::confirmation($fields['daily_hash']);
        $sent = $mailer->send($row['email'], (string) $row['name'], $message['subject'], $message['text'], $message['html']);
        if (!$sent) {
            // Let them try again at once.
            self::update($row['id'], ['daily_requested' => null]);
            return 'failed';
        }
        return 'confirm';
    }

    /**
     * Confirm an address, by the hash in its confirmation link.
     *
     * @return string "confirmed", "already" (it was already confirmed, and signed up), "expired"
     *     (the link is more than a week old, or has been used up by unsubscribing), or "invalid"
     *     (there's no such link)
     */
    public static function confirm(string $hash, DateTimeImmutable $now): string
    {
        $row = self::by_hash($hash);
        if ($row === null) {
            return 'invalid';
        }
        if ($row['daily_news'] === 'y' && $row['confirmed'] === 'y') {
            return 'already';
        }
        if ($row['daily_requested'] === null
            || new DateTimeImmutable($row['daily_requested'], $now->getTimezone())->modify(self::CONFIRM_FOR) < $now) {
            return 'expired';
        }
        self::update($row['id'], ['daily_news' => 'y', 'confirmed' => 'y', 'daily_requested' => null]);
        return 'confirmed';
    }

    /**
     * Whether the user whose link has this hash gets the daily email: true, false, or null if
     * there's no such link.
     */
    public static function subscribed(string $hash): ?bool
    {
        $row = self::by_hash($hash);
        if ($row === null) {
            return null;
        }
        return $row['daily_news'] === 'y' && $row['confirmed'] === 'y';
    }

    /**
     * Stop sending the daily email to the user whose link has this hash (and cancel any
     * confirmation they haven't followed). Returns whether there's such a user.
     */
    public static function unsubscribe(string $hash): bool
    {
        $row = self::by_hash($hash);
        if ($row === null) {
            return false;
        }
        self::update($row['id'], ['daily_news' => 'n', 'daily_requested' => null]);
        return true;
    }

    /**
     * Undo unsubscribing, for a user whose address is confirmed (as it is if they had the email
     * to unsubscribe from). Returns whether they're now signed up.
     */
    public static function resubscribe(string $hash): bool
    {
        $row = self::by_hash($hash);
        if ($row === null || $row['confirmed'] !== 'y') {
            return false;
        }
        self::update($row['id'], ['daily_news' => 'y']);
        return true;
    }

    /**
     * Whether an IP address may sign up again, counting this time. Without Memcached, it may.
     */
    public static function ip_allowed(string $ip): bool
    {
        if (!defined('MEMCACHED_SERVER') || MEMCACHED_SERVER == '' || !class_exists('Memcached')) {
            return true;
        }
        $mc = new Memcached();
        $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
        $key = 'daily-email-ip-' . md5($ip);
        if ($mc->add($key, 1, self::IP_WINDOW)) {
            return true;
        }
        $count = $mc->increment($key);
        return $count === false || $count <= self::IP_LIMIT;
    }

    /**
     * The confirmation email: subject, text, and html.
     */
    public static function confirmation(string $hash): array
    {
        $url = self::BASE_URL . self::PATH . 'confirm/' . $hash . '/';
        $intro = 'Somebody, probably you, asked for Richmond Sunlight’s daily email to be sent to this address: '
            . 'each evening that the General Assembly meets, an email about what it did that day.';
        $ask = 'To start getting it, confirm that this is your address. The link works for a week.';
        $ignore = 'If you didn’t ask for it, ignore this message, and you won’t get any more email from us about it.';

        return [
            'subject' => 'Confirm your daily email from Richmond Sunlight',
            'text' => $intro . "\n\n" . $ask . "\n\n" . $url . "\n\n" . $ignore . "\n",
            'html' => self::wrap('<p>' . self::html($intro) . '</p><p>' . self::html($ask) . '</p>'
                . '<p><a href="' . self::html($url) . '" style="font-weight: bold;">Confirm my address</a></p>'
                . '<p style="font-size: 13px; color: #666;">' . self::html($ignore) . '</p>'),
        ];
    }

    /**
     * Whether the General Assembly did anything on a day, by its record from Day::record_for_api():
     * it was in session, and a chamber met, a committee met, or a bill moved.
     */
    public static function eventful(?array $day): bool
    {
        return $day !== null && !empty($day['in_session']) && empty($day['upcoming']) && count(Day::summary($day)) > 0;
    }

    /**
     * A day's email: subject, text, html, and headers (List-Unsubscribe, for one-click
     * unsubscribing in mail programs).
     *
     * @param array $day From Day::record_for_api()
     * @param array $recipient With daily_hash
     */
    public static function render(array $day, array $recipient): array
    {
        $unsubscribe = self::BASE_URL . self::PATH . 'unsubscribe/' . $recipient['daily_hash'] . '/';
        $when = date('l, F j', strtotime($day['date']));
        $why = 'You’re getting this because you signed up for Richmond Sunlight’s daily email.';

        $html = self::wrap('<h1 style="font-size: 22px; margin: 0 0 .5em;">The General Assembly on ' . self::html($when) . '</h1>'
            . DayFeed::description($day)
            . '<p style="font-size: 13px; color: #666; margin-top: 2em;">' . self::html($why)
            . ' <a href="' . self::html($unsubscribe) . '">Unsubscribe</a>.</p>');

        return [
            'subject' => 'The General Assembly on ' . $when . ', from Richmond Sunlight',
            'text' => self::text($day, $when) . "\n" . $why . ' To unsubscribe: ' . $unsubscribe . "\n",
            'html' => $html,
            'headers' => [
                'List-Unsubscribe' => '<' . $unsubscribe . '>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ],
        ];
    }

    /**
     * A day, as plain text: as DayFeed::description() has it. Catch lines and briefs are stored as
     * plain text, so they go in as they are.
     */
    private static function text(array $day, string $when): string
    {
        $text = mb_strtoupper('The General Assembly on ' . $when) . "\n\n";

        $summary = Day::summary($day);
        if (!empty($day['brief'])) {
            $text .= wordwrap((string) $day['brief']['text'], 72) . "\n\n"
                . "(Written automatically, by a language model, from the day’s records.)\n\n";
        } elseif (count($summary) > 0) {
            $text .= wordwrap(implode(' ', $summary), 72) . "\n\n";
        }

        $highlights = $day['highlights'] ?? [];
        if (count($highlights) > 0) {
            $text .= "HIGHLIGHTS\n";
            foreach ($highlights as $i => $highlight) {
                $bill = $highlight['bill'];
                $action = $highlight['action'];
                $number = mb_strtoupper(preg_replace('/^([a-z]+)/', '$1 ', $bill['number']));
                $text .= "\n" . ($i + 1) . '. ' . $number . ': ' . $bill['catch_line']
                    . (!empty($bill['patron']) ? ' (' . $bill['patron']['name'] . ')' : '') . "\n";
                $line = $action['text'];
                if (!empty($action['vote']) && !$action['vote']['voice']) {
                    $line .= ', ' . (int) $action['vote']['yes'] . '–' . (int) $action['vote']['no'];
                } elseif (!empty($action['vote'])) {
                    $line .= ', by voice vote';
                }
                $text .= '   ' . $line . ".\n";
                if (count($highlight['reasons']) > 0) {
                    $text .= '   ' . implode(' · ', $highlight['reasons']) . "\n";
                }
                $text .= '   ' . $bill['url'] . "\n";
            }
            $text .= "\n";
        }

        return $text . 'Everything that happened that day: ' . $day['url'] . "\n";
    }

    /**
     * The users who get the email: those who've signed up, and whose addresses are confirmed and
     * valid. An address shared by more than one of them gets one email.
     *
     * @return array[] Each with user_id, name, email, daily_hash, and daily_sent
     */
    public static function recipients(): array
    {
        $result = mysqli_query(
            $GLOBALS['db'],
            'SELECT users.id AS user_id, users.name, users.email, daily_email.hash AS daily_hash,
                daily_email.sent AS daily_sent
            FROM users
            JOIN daily_email ON daily_email.user_id = users.id
            WHERE users.daily_news = "y" AND users.confirmed = "y"
            ORDER BY users.id DESC'
        );
        $recipients = [];
        while ($result && ($row = mysqli_fetch_assoc($result))) {
            $email = trim((string) $row['email']);
            $key = mb_strtolower($email);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || isset($recipients[$key])) {
                continue;
            }
            $row['user_id'] = (int) $row['user_id'];
            $row['email'] = $email;
            $recipients[$key] = $row;
        }
        return array_values($recipients);
    }

    /**
     * Send today's email to everybody who gets it, if the General Assembly did anything today.
     *
     * @param array $options dry_run (send through $mailer, but record nothing: pass a
     *     RecordingMailer, and read what it kept), only (the user IDs to send to, and no others;
     *     null for everybody), and day (the day's record, rather than Day::record_for_api()'s, for
     *     tests).
     * @return array The day (its date, or null if nothing happened), how many users get the email
     *     (recipients), and how many were sent it (sent), had already been sent it (already), or
     *     couldn't be sent it (failed)
     */
    public static function run(Mailer $mailer, DateTimeImmutable $now, array $options = []): array
    {
        $dry_run = !empty($options['dry_run']);
        $only = $options['only'] ?? null;
        $date = $now->format('Y-m-d');
        $counts = ['day' => null, 'recipients' => 0, 'sent' => 0, 'already' => 0, 'failed' => 0];

        $day = array_key_exists('day', $options) ? $options['day'] : Day::record_for_api($date);
        if (!self::eventful($day)) {
            return $counts;
        }
        $counts['day'] = $day['date'];

        $recipients = self::recipients();
        if ($only !== null) {
            $only = array_map(intval(...), $only);
            $recipients = array_values(array_filter($recipients, fn($r) => in_array($r['user_id'], $only, true)));
        }
        $counts['recipients'] = count($recipients);

        foreach ($recipients as $recipient) {
            if (!$dry_run && $recipient['daily_sent'] === $day['date']) {
                $counts['already']++;
                continue;
            }
            $message = self::render($day, $recipient);
            $sent = $mailer->send(
                $recipient['email'],
                (string) $recipient['name'],
                $message['subject'],
                $message['text'],
                $message['html'],
                $message['headers']
            );
            $counts[$sent ? 'sent' : 'failed']++;
            if ($sent && !$dry_run) {
                self::update($recipient['user_id'], ['daily_sent' => $day['date']]);
            }
        }
        return $counts;
    }

    /**
     * The most recent account with this address, or null if there's none.
     */
    private static function account_for(string $email): ?array
    {
        $result = mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT id FROM users WHERE email = ? ORDER BY id DESC LIMIT 1',
            [$email]
        );
        $row = $result ? mysqli_fetch_row($result) : null;
        return $row ? self::account((int) $row[0]) : null;
    }

    /**
     * The account with the link that has this hash, or null if there's none.
     */
    private static function by_hash(string $hash): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/', $hash) !== 1) {
            return null;
        }
        $result = mysqli_execute_query($GLOBALS['db'], 'SELECT user_id FROM daily_email WHERE hash = ?', [$hash]);
        $row = $result ? mysqli_fetch_row($result) : null;
        return $row ? self::account((int) $row[0]) : null;
    }

    /**
     * An account's daily-email fields, by its ID: from users, and from daily_email (daily_hash and
     * daily_requested, which are null if they've never signed up).
     */
    private static function account(int $id): array
    {
        $result = mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT users.id, users.name, users.email, users.daily_news, users.confirmed,
                daily_email.hash AS daily_hash, daily_email.requested AS daily_requested
            FROM users
            LEFT JOIN daily_email ON daily_email.user_id = users.id
            WHERE users.id = ?',
            [$id]
        );
        $row = mysqli_fetch_assoc($result);
        $row['id'] = (int) $row['id'];
        return $row;
    }

    /**
     * A new account, without a password, for an address that has none. It's nobody's session:
     * its cookie_hash (which can't be empty) is random, and isn't given to anybody. Returns its ID.
     */
    private static function create(string $email, DateTimeImmutable $now): ?int
    {
        try {
            mysqli_execute_query(
                $GLOBALS['db'],
                'INSERT INTO users SET cookie_hash = ?, email = ?, ip = ?, date_created = ?',
                [bin2hex(random_bytes(16)), $email, $_SERVER['REMOTE_ADDR'] ?? null, $now->format(self::DATETIME)]
            );
        } catch (mysqli_sql_exception $e) {
            new Log()->put('A daily email signup couldn’t create an account: ' . $e->getMessage(), 6);
            return null;
        }
        return (int) mysqli_insert_id($GLOBALS['db']);
    }

    /**
     * Change an account's fields, by the names account() gives them: daily_news and confirmed, in
     * users, and daily_hash, daily_requested, and daily_sent, in daily_email. Its daily_email row
     * is made when it's given its hash.
     */
    private static function update(int $id, array $fields): void
    {
        $columns = ['daily_hash' => 'hash', 'daily_requested' => 'requested', 'daily_sent' => 'sent'];
        $users = array_diff_key($fields, $columns);
        $daily = [];
        foreach (array_intersect_key($fields, $columns) as $field => $value) {
            $daily[$columns[$field]] = $value;
        }

        if (count($users) > 0) {
            mysqli_execute_query(
                $GLOBALS['db'],
                'UPDATE users SET ' . implode(', ', array_map(fn($c) => $c . ' = ?', array_keys($users))) . ' WHERE id = ?',
                [...array_values($users), $id]
            );
        }
        if (count($daily) == 0) {
            return;
        }
        $set = implode(', ', array_map(fn($c) => $c . ' = ?', array_keys($daily)));
        if (isset($daily['hash'])) {
            mysqli_execute_query(
                $GLOBALS['db'],
                'INSERT INTO daily_email SET user_id = ?, date_created = NOW(), ' . $set . ' ON DUPLICATE KEY UPDATE ' . $set,
                [$id, ...array_values($daily), ...array_values($daily)]
            );
        } else {
            mysqli_execute_query(
                $GLOBALS['db'],
                'UPDATE daily_email SET ' . $set . ' WHERE user_id = ?',
                [...array_values($daily), $id]
            );
        }
    }

    private static function new_hash(): string
    {
        return bin2hex(random_bytes(16));
    }

    private static function wrap(string $html): string
    {
        return '<div style="font-family: Georgia, serif; font-size: 16px; line-height: 1.4; max-width: 40em;">' . $html . '</div>';
    }

    private static function html($text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
