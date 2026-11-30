<?php

use PHPUnit\Framework\TestCase;

/**
 * Subscriptions to a bill's comments, and the email about each new one, sent through a
 * RecordingMailer. The bill is 2025's HB2049; the users and subscriptions are the test's own,
 * deleted afterward.
 */
class CommentSubscriptionTest extends TestCase
{
    private const BILL = 77600;

    /** Users made by a test. */
    private array $users = [];

    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
        $result = mysqli_execute_query($GLOBALS['db'], 'SELECT COUNT(*) FROM bills WHERE id = ?', [self::BILL]);
        if ((int) mysqli_fetch_row($result)[0] !== 1) {
            $this->markTestSkipped('HB2049 isn’t loaded.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->users as $user_id) {
            mysqli_execute_query($GLOBALS['db'], 'DELETE FROM comments_subscriptions WHERE user_id = ?', [$user_id]);
            mysqli_execute_query($GLOBALS['db'], 'DELETE FROM users WHERE id = ?', [$user_id]);
        }
    }

    private function user(string $name, string $email): int
    {
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO users SET cookie_hash = ?, name = ?, email = ?, date_created = NOW()',
            [create_session_id(), $name, $email]
        );
        $user_id = (int) mysqli_insert_id($GLOBALS['db']);
        $this->users[] = $user_id;
        return $user_id;
    }

    private function subscribe(int $user_id): string
    {
        $subscription = new CommentSubscription();
        $subscription->user_id = $user_id;
        $subscription->bill_id = self::BILL;
        $this->assertTrue($subscription->save());
        return $subscription->is_subscribed();
    }

    /** Email a comment by $author to the bill's subscribers. */
    private function send(?int $author, string $comment = 'I support this bill.'): RecordingMailer
    {
        $subscription = new CommentSubscription();
        $subscription->bill_id = self::BILL;
        $subscription->subscriptions = $subscription->listing();
        $subscription->comment = ['name' => 'Pat Doe', 'comment' => $comment, 'user_id' => $author];
        $mailer = new RecordingMailer();
        $subscription->send_email($mailer);
        return $mailer;
    }

    public function testSubscribing(): void
    {
        $user_id = $this->user('Jo Smith', 'jo@example.com');

        $hash = $this->subscribe($user_id);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $hash);
        $found = CommentSubscription::find($hash);
        $this->assertSame('hb2049', $found['number']);
        $this->assertSame(2025, (int) $found['year']);
    }

    public function testSubscribingAgainChangesNothing(): void
    {
        $user_id = $this->user('Jo Smith', 'jo@example.com');
        $hash = $this->subscribe($user_id);

        $this->assertSame($hash, $this->subscribe($user_id));

        $result = mysqli_execute_query($GLOBALS['db'], 'SELECT COUNT(*) FROM comments_subscriptions WHERE user_id = ?', [$user_id]);
        $this->assertSame(1, (int) mysqli_fetch_row($result)[0]);
    }

    public function testNotSubscribed(): void
    {
        $subscription = new CommentSubscription();
        $subscription->user_id = $this->user('Jo Smith', 'jo@example.com');
        $subscription->bill_id = self::BILL;

        $this->assertFalse($subscription->is_subscribed());
        $this->assertNull(CommentSubscription::find('00000000'));
        $this->assertNull(CommentSubscription::find('not-hash'));
    }

    public function testUnsubscribing(): void
    {
        $hash = $this->subscribe($this->user('Jo Smith', 'jo@example.com'));

        $subscription = new CommentSubscription();
        $subscription->hash = $hash;
        $this->assertTrue($subscription->delete());

        $this->assertNull(CommentSubscription::find($hash));
    }

    /**
     * Each subscriber gets the comment, with a link to the discussion and to unsubscribe.
     */
    public function testSubscribersAreEmailedTheComment(): void
    {
        $jo = $this->subscribe($this->user('Jo Smith', 'jo@example.com'));
        $this->subscribe($this->user('Sam Lee', 'sam@example.com'));

        $mailer = $this->send(null);

        $this->assertSame(['jo@example.com', 'sam@example.com'], array_column($mailer->messages, 'to'));
        $message = $mailer->messages[0];
        $this->assertSame('Jo Smith', $message['to_name']);
        $this->assertStringStartsWith('Comment on HB2049: ', $message['subject']);
        $this->assertStringContainsString("Pat Doe commented on HB2049", $message['text']);
        $this->assertStringContainsString('I support this bill.', $message['text']);
        $this->assertStringContainsString('https://www.richmondsunlight.com/bill/2025/hb2049/#comments', $message['text']);
        $unsubscribe = 'https://www.richmondsunlight.com/unsubscribe/' . $jo . '/';
        $this->assertStringContainsString($unsubscribe, $message['text']);
        $this->assertStringContainsString($unsubscribe, $message['html']);
        $this->assertSame(['List-Unsubscribe' => '<' . $unsubscribe . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'], $message['headers']);
    }

    public function testTheAuthorIsntEmailedTheirOwnComment(): void
    {
        $author = $this->user('Pat Doe', 'pat@example.com');
        $this->subscribe($author);
        $this->subscribe($this->user('Jo Smith', 'jo@example.com'));

        $mailer = $this->send($author);

        $this->assertSame(['jo@example.com'], array_column($mailer->messages, 'to'));
    }

    /**
     * A comment's HTML (some is allowed) isn't the email's: it's text, and in the HTML, escaped.
     */
    public function testTheCommentIsText(): void
    {
        $this->subscribe($this->user('Jo Smith', 'jo@example.com'));

        $mailer = $this->send(null, 'See <a href="https://example.com/">this</a> & <script>alert(1)</script>that.');

        $message = $mailer->messages[0];
        $this->assertStringContainsString('See this & alert(1)that.', $message['text']);
        $this->assertStringContainsString('See this &amp; alert(1)that.', $message['html']);
        $this->assertStringNotContainsString('<script', $message['html']);
        $this->assertStringNotContainsString('example.com/"', $message['html']);
    }

    public function testNoSubscribersNoEmail(): void
    {
        $subscription = new CommentSubscription();
        $subscription->bill_id = self::BILL;

        $this->assertFalse($subscription->listing());
        $this->assertSame([], $this->send(null)->messages);
    }

    /**
     * Somebody without an email address can't be emailed.
     */
    public function testASubscriberWithoutAnEmailAddressIsLeftOut(): void
    {
        $this->subscribe($this->user('Jo Smith', ''));

        $subscription = new CommentSubscription();
        $subscription->bill_id = self::BILL;
        $this->assertFalse($subscription->listing());
    }
}
