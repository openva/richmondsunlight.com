<?php

/**
 * Subscriptions to a bill's comments: somebody with an account who has asked, when commenting, to be
 * emailed the comments posted after theirs. Each subscription's hash is in the link that stops it
 * (/unsubscribe/{hash}/, unsubscribe.php).
 */
class CommentSubscription
{
    public $user_id;
    public $bill_id;
    public $hash;

    /** The bill's subscribers, from listing(), for send_email(). */
    public $subscriptions;

    /** The comment to send, for send_email(): its name, comment, and user_id (its author's). */
    public $comment;

    /**
     * Subscribe the user to the bill's comments. Subscribing again changes nothing.
     */
    public function save(): bool
    {
        if (empty($this->user_id) || empty($this->bill_id)) {
            return false;
        }
        if ($this->is_subscribed() !== false) {
            return true;
        }

        $database = new Database();
        $database->connect_mysqli();

        // Eight hex characters, as the unsubscribe link's address requires.
        $result = mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO comments_subscriptions SET user_id = ?, bill_id = ?, hash = ?, date_created = NOW()',
            [(int) $this->user_id, (int) $this->bill_id, bin2hex(random_bytes(4))]
        );

        return $result !== false;
    }

    /**
     * End the subscription whose hash this is.
     */
    public function delete(): bool
    {
        if (empty($this->hash)) {
            return false;
        }

        $database = new Database();
        $database->connect_mysqli();

        $result = mysqli_execute_query($GLOBALS['db'], 'DELETE FROM comments_subscriptions WHERE hash = ?', [(string) $this->hash]);

        return $result !== false;
    }

    /**
     * The subscription whose hash this is, with its bill (number, year, and catch_line), or null if
     * there's none.
     */
    public static function find(string $hash): ?array
    {
        if (preg_match('/^[0-9a-z]{8}$/', $hash) !== 1) {
            return null;
        }

        $database = new Database();
        $database->connect_mysqli();

        $result = mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT comments_subscriptions.hash, comments_subscriptions.user_id,
                    comments_subscriptions.bill_id, bills.number, bills.catch_line, sessions.year
                FROM comments_subscriptions
                LEFT JOIN bills
                    ON comments_subscriptions.bill_id = bills.id
                LEFT JOIN sessions
                    ON bills.session_id = sessions.id
                WHERE comments_subscriptions.hash = ?',
            [$hash]
        );

        return ($result !== false ? mysqli_fetch_assoc($result) : null) ?: null;
    }

    /**
     * The bill's subscribers (those with an email address): each one's user_id, name, email, and
     * hash. (It's "listing" because list() is PHP's.)
     *
     * @return array|false False if there are none.
     */
    public function listing()
    {
        if (empty($this->bill_id)) {
            return false;
        }

        $database = new Database();
        $database->connect_mysqli();

        $result = mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT users.id AS user_id, users.name, users.email, comments_subscriptions.hash
                FROM comments_subscriptions
                JOIN users
                    ON comments_subscriptions.user_id = users.id
                WHERE comments_subscriptions.bill_id = ? AND users.email IS NOT NULL AND users.email != ""
                ORDER BY comments_subscriptions.id',
            [(int) $this->bill_id]
        );
        if ($result === false || mysqli_num_rows($result) < 1) {
            return false;
        }

        $subscriptions = [];
        while ($subscriber = mysqli_fetch_assoc($result)) {
            $subscriptions[] = array_map('stripslashes_nullsafe', $subscriber);
        }

        return $subscriptions;
    }

    /**
     * Whether the user is subscribed to the bill's comments.
     *
     * @return string|false The subscription's hash, or false if they're not subscribed.
     */
    public function is_subscribed()
    {
        if (empty($this->user_id) || empty($this->bill_id)) {
            return false;
        }

        $database = new Database();
        $database->connect_mysqli();

        $result = mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT hash FROM comments_subscriptions WHERE user_id = ? AND bill_id = ? LIMIT 1',
            [(int) $this->user_id, (int) $this->bill_id]
        );
        $subscription = $result !== false ? mysqli_fetch_assoc($result) : null;

        return $subscription['hash'] ?? false;
    }

    /**
     * Email the comment to the bill's subscribers, but not to its author.
     *
     * @return int|false How many were sent, or false without subscribers, a comment, or the bill.
     */
    public function send_email(Mailer $mailer)
    {
        if (empty($this->subscriptions) || !is_array($this->subscriptions)) {
            return false;
        }
        if (empty($this->comment) || !is_array($this->comment) || !isset($this->comment['comment'])) {
            return false;
        }

        $tmp = new Bill2();
        $tmp->id = $this->bill_id;
        $bill = $tmp->info();
        if (empty($bill)) {
            return false;
        }

        $sent = 0;
        foreach ($this->subscriptions as $subscriber) {
            if (isset($this->comment['user_id']) && (int) $subscriber['user_id'] === (int) $this->comment['user_id']) {
                continue;
            }
            $message = self::message($bill, $this->comment, $subscriber['hash']);
            if ($mailer->send($subscriber['email'], (string) $subscriber['name'], $message['subject'], $message['text'], $message['html'], $message['headers'])) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * The email about a comment: subject, text, html, and headers (List-Unsubscribe, for one-click
     * unsubscribing).
     */
    private static function message(array $bill, array $comment, string $hash): array
    {
        $number = mb_strtoupper($bill['number']);
        $catch_line = html_entity_decode(strip_tags((string) $bill['catch_line']), ENT_QUOTES);
        $name = trim(strip_tags((string) ($comment['name'] ?? '')));
        $text = trim(html_entity_decode(strip_tags((string) $comment['comment']), ENT_QUOTES));
        $discussion = $bill['url'] . '#comments';
        $unsubscribe = 'https://www.richmondsunlight.com/unsubscribe/' . $hash . '/';
        $html = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return [
            'subject' => 'Comment on ' . $number . ': ' . $catch_line,
            'text' => $name . ' commented on ' . $number . ' (' . $catch_line . "):\n\n" . $text . "\n\n"
                . 'Read the discussion: ' . $discussion . "\n\n"
                . 'You get these because you asked to, when you commented on ' . $number . '. To stop '
                . 'them, unsubscribe: ' . $unsubscribe . "\n",
            'html' => '<div style="font-family: Georgia, serif; max-width: 40em;">'
                . '<p><strong>' . $html($name) . '</strong> commented on <a href="' . $html($discussion) . '">'
                . $html($number) . '</a> (' . $html($catch_line) . '):</p>'
                . '<blockquote>' . nl2br($html($text)) . '</blockquote>'
                . '<p><a href="' . $html($discussion) . '">Read the discussion</a>.</p>'
                . '<p style="font-size: small;">You get these because you asked to, when you commented on '
                . $html($number) . '. To stop them, <a href="' . $html($unsubscribe) . '">unsubscribe</a>.</p></div>',
            'headers' => [
                'List-Unsubscribe' => '<' . $unsubscribe . '>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ],
        ];
    }
}
