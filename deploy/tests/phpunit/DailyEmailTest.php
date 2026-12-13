<?php

use PHPUnit\Framework\TestCase;

/**
 * The daily email (DailyEmail): signing up, confirming, unsubscribing, the email, and sending it,
 * against the database, through a RecordingMailer.
 *
 * Every account it makes has an address at daily-email-test.example.com, and is deleted afterward.
 */
class DailyEmailTest extends TestCase
{
    private const string DOMAIN = '@daily-email-test.example.com';
    private const string NOW = '2026-01-15 19:30:00';

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
        $result = mysqli_query($GLOBALS['db'], 'SHOW TABLES LIKE "daily_email"');
        if (mysqli_num_rows($result) == 0) {
            $this->markTestSkipped('deploy/migrate-daily-email.sql hasn’t been run.');
        }
        $this->now = new DateTimeImmutable(self::NOW);
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        if (isset($GLOBALS['db'])) {
            $this->cleanUp();
        }
    }

    private function cleanUp(): void
    {
        // Their daily_email rows go with them (ON DELETE CASCADE).
        mysqli_query($GLOBALS['db'], 'DELETE FROM users WHERE email LIKE "%' . self::DOMAIN . '"');
    }

    /**
     * An account, with these fields (daily_hash and daily_sent go in its daily_email row). Returns
     * its ID.
     */
    private function account(string $name, array $fields = []): int
    {
        $daily = array_intersect_key($fields, ['daily_hash' => 1, 'daily_sent' => 1]);
        $fields = ['cookie_hash' => bin2hex(random_bytes(16)), 'email' => $name . self::DOMAIN, 'date_created' => self::NOW]
            + array_diff_key($fields, $daily);
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO users SET ' . implode(', ', array_map(fn($f) => $f . ' = ?', array_keys($fields))),
            array_values($fields)
        );
        $id = (int) mysqli_insert_id($GLOBALS['db']);
        if (isset($daily['daily_hash'])) {
            mysqli_execute_query(
                $GLOBALS['db'],
                'INSERT INTO daily_email SET user_id = ?, hash = ?, sent = ?, date_created = ?',
                [$id, $daily['daily_hash'], $daily['daily_sent'] ?? null, self::NOW]
            );
        }
        return $id;
    }

    private function row(int $id): array
    {
        return mysqli_fetch_assoc(mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT users.password, users.daily_news, users.confirmed, daily_email.hash AS daily_hash,
                daily_email.requested AS daily_requested, daily_email.sent AS daily_sent
            FROM users
            LEFT JOIN daily_email ON daily_email.user_id = users.id
            WHERE users.id = ?',
            [$id]
        ));
    }

    private function idFor(string $name): ?int
    {
        $row = mysqli_fetch_row(mysqli_execute_query($GLOBALS['db'], 'SELECT id FROM users WHERE email = ?', [$name . self::DOMAIN]));
        return $row ? (int) $row[0] : null;
    }

    /**
     * The hash in a confirmation email's link.
     */
    private function linkHash(array $message): string
    {
        $this->assertMatchesRegularExpression('#/day/email/confirm/([0-9a-f]{32})/#', $message['text']);
        preg_match('#/day/email/confirm/([0-9a-f]{32})/#', $message['text'], $m);
        return $m[1];
    }

    /**
     * A day that the General Assembly met, with a brief and one highlight.
     */
    private function day(array $changes = []): array
    {
        $bill = [
            'number' => 'hb341',
            'year' => 2026,
            'catch_line' => 'Plastic bag tax; distribution to towns & counties.',
            'url' => 'https://www.richmondsunlight.com/bill/2026/hb341/',
            'patron' => ['name' => 'Del. Jane Doe (D-Leesburg)', 'shortname' => 'jdoe'],
        ];
        return $changes + [
            'date' => '2026-01-15',
            'url' => 'https://www.richmondsunlight.com/day/2026-01-15/',
            'upcoming' => false,
            'in_session' => true,
            'chambers' => [
                ['chamber' => 'house', 'floor' => true, 'actions' => []],
                ['chamber' => 'senate', 'floor' => false, 'actions' => []],
            ],
            'meetings' => [],
            'highlights' => [[
                'bill' => $bill,
                'action' => ['text' => 'Read third time and defeated by House', 'vote' => ['yes' => 45, 'no' => 52, 'voice' => false]],
                'reasons' => ['Close vote, 45–52'],
                'clip' => null,
            ]],
            'news' => [],
            'brief' => ['text' => 'The House narrowly defeated Del. Jane Doe’s plastic bag tax bill (HB 341), 45–52.', 'model' => 'test'],
        ];
    }

    public function testSigningUpANewAddressMakesAnAccountAndSendsAConfirmation(): void
    {
        $mailer = new RecordingMailer();
        $this->assertSame('confirm', DailyEmail::subscribe('  New' . self::DOMAIN . ' ', null, $mailer, $this->now));

        $id = $this->idFor('new');
        $this->assertNotNull($id, 'It made an account.');
        $row = $this->row($id);
        $this->assertEmpty($row['password'], 'The account has no password.');
        $this->assertSame('y', $row['daily_news']);
        $this->assertSame('n', $row['confirmed']);
        $this->assertSame(self::NOW, $row['daily_requested']);

        $this->assertCount(1, $mailer->messages);
        $this->assertSame('New' . self::DOMAIN, $mailer->messages[0]['to']);
        $this->assertSame($row['daily_hash'], $this->linkHash($mailer->messages[0]));
        $this->assertStringContainsString('/day/email/confirm/' . $row['daily_hash'] . '/', $mailer->messages[0]['html']);

        // Not confirmed, so not a recipient.
        $this->assertNotContains($id, array_column(DailyEmail::recipients(), 'user_id'));
    }

    public function testAnAddressIsSentOneConfirmationEvery10Minutes(): void
    {
        $mailer = new RecordingMailer();
        DailyEmail::subscribe('again' . self::DOMAIN, null, $mailer, $this->now);
        DailyEmail::subscribe('again' . self::DOMAIN, null, $mailer, $this->now->modify('+5 minutes'));
        $this->assertCount(1, $mailer->messages);

        DailyEmail::subscribe('again' . self::DOMAIN, null, $mailer, $this->now->modify('+11 minutes'));
        $this->assertCount(2, $mailer->messages);
        $this->assertSame($this->linkHash($mailer->messages[0]), $this->linkHash($mailer->messages[1]), 'The link stays the same.');
    }

    public function testConfirmingSignsThemUp(): void
    {
        $mailer = new RecordingMailer();
        DailyEmail::subscribe('confirm' . self::DOMAIN, null, $mailer, $this->now);
        $hash = $this->linkHash($mailer->messages[0]);

        $this->assertSame('confirmed', DailyEmail::confirm($hash, $this->now->modify('+1 hour')));
        $id = $this->idFor('confirm');
        $row = $this->row($id);
        $this->assertSame('y', $row['daily_news']);
        $this->assertSame('y', $row['confirmed']);
        $this->assertContains($id, array_column(DailyEmail::recipients(), 'user_id'));

        // Following the link again says so.
        $this->assertSame('already', DailyEmail::confirm($hash, $this->now->modify('+2 hours')));
    }

    public function testAConfirmationLinkExpiresAfterAWeek(): void
    {
        $mailer = new RecordingMailer();
        DailyEmail::subscribe('late' . self::DOMAIN, null, $mailer, $this->now);
        $hash = $this->linkHash($mailer->messages[0]);

        $this->assertSame('expired', DailyEmail::confirm($hash, $this->now->modify('+8 days')));
        $this->assertSame('n', $this->row($this->idFor('late'))['confirmed']);

        $this->assertSame('invalid', DailyEmail::confirm(str_repeat('0', 32), $this->now));
        $this->assertSame('invalid', DailyEmail::confirm('not a hash', $this->now));
    }

    public function testAnInvalidAddressIsRefused(): void
    {
        $mailer = new RecordingMailer();
        $this->assertSame('invalid', DailyEmail::subscribe('not an address', null, $mailer, $this->now));
        $this->assertSame('invalid', DailyEmail::subscribe(str_repeat('a', 60) . self::DOMAIN, null, $mailer, $this->now));
        $this->assertCount(0, $mailer->messages);
    }

    public function testAnAccountHolderLoggedInIsSignedUpWithoutConfirming(): void
    {
        $id = $this->account('holder', ['password' => Password::hash('secret')]);
        $user = ['id' => $id, 'password' => 'x', 'email' => 'Holder' . self::DOMAIN];
        $mailer = new RecordingMailer();

        $this->assertSame('subscribed', DailyEmail::subscribe('holder' . self::DOMAIN, $user, $mailer, $this->now));
        $this->assertCount(0, $mailer->messages);
        $row = $this->row($id);
        $this->assertSame('y', $row['daily_news']);
        $this->assertSame('y', $row['confirmed']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $row['daily_hash'], 'It has a hash, for unsubscribing.');
    }

    public function testAnAccountHolderLoggedInWithAnotherAddressMustConfirmIt(): void
    {
        $id = $this->account('holder2', ['password' => Password::hash('secret')]);
        $user = ['id' => $id, 'password' => 'x', 'email' => 'holder2' . self::DOMAIN];
        $mailer = new RecordingMailer();

        $this->assertSame('confirm', DailyEmail::subscribe('other' . self::DOMAIN, $user, $mailer, $this->now));
        $this->assertCount(1, $mailer->messages);
        $this->assertSame('n', $this->row($id)['daily_news'], 'Their account isn’t signed up.');
        $this->assertNotNull($this->idFor('other'));
    }

    public function testAnExistingAddressIsSignedUpOnItsMostRecentAccount(): void
    {
        $older = $this->account('shared', ['password' => Password::hash('secret')]);
        $newer = $this->account('shared');
        $mailer = new RecordingMailer();

        // Not logged in, so even an account with a password must confirm.
        $this->assertSame('confirm', DailyEmail::subscribe('shared' . self::DOMAIN, null, $mailer, $this->now));
        $this->assertCount(1, $mailer->messages);
        $this->assertSame('y', $this->row($newer)['daily_news']);
        $this->assertSame($this->row($newer)['daily_hash'], $this->linkHash($mailer->messages[0]));
        $this->assertSame('n', $this->row($older)['daily_news']);
        $this->assertSame(2, (int) mysqli_fetch_row(mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT COUNT(*) FROM users WHERE email = ?',
            ['shared' . self::DOMAIN]
        ))[0], 'It made no new account.');
    }

    public function testSigningUpAnAddressAlreadyGettingItSendsNothing(): void
    {
        $this->account('getting', ['daily_news' => 'y', 'confirmed' => 'y', 'daily_hash' => bin2hex(random_bytes(16))]);
        $mailer = new RecordingMailer();
        $this->assertSame('confirm', DailyEmail::subscribe('getting' . self::DOMAIN, null, $mailer, $this->now));
        $this->assertCount(0, $mailer->messages);
    }

    public function testUnsubscribingAndUndoingIt(): void
    {
        $hash = bin2hex(random_bytes(16));
        $id = $this->account('unsub', ['daily_news' => 'y', 'confirmed' => 'y', 'daily_hash' => $hash]);

        $this->assertTrue(DailyEmail::subscribed($hash));
        $this->assertTrue(DailyEmail::unsubscribe($hash));
        $this->assertFalse(DailyEmail::subscribed($hash));
        $this->assertNotContains($id, array_column(DailyEmail::recipients(), 'user_id'));

        $this->assertTrue(DailyEmail::resubscribe($hash));
        $this->assertTrue(DailyEmail::subscribed($hash));

        $this->assertNull(DailyEmail::subscribed(str_repeat('0', 32)));
        $this->assertFalse(DailyEmail::unsubscribe(str_repeat('0', 32)));
    }

    public function testAnUnconfirmedAddressCantBeResubscribed(): void
    {
        $hash = bin2hex(random_bytes(16));
        $this->account('unconfirmed', ['daily_news' => 'n', 'confirmed' => 'n', 'daily_hash' => $hash]);
        $this->assertFalse(DailyEmail::resubscribe($hash));
        $this->assertFalse(DailyEmail::subscribed($hash));
    }

    public function testSigningUpAgainAfterUnsubscribingTakesAnotherConfirmation(): void
    {
        $hash = bin2hex(random_bytes(16));
        $id = $this->account('returning', ['daily_news' => 'n', 'confirmed' => 'y', 'daily_hash' => $hash]);
        $mailer = new RecordingMailer();

        $this->assertSame('confirm', DailyEmail::subscribe('returning' . self::DOMAIN, null, $mailer, $this->now));
        $this->assertCount(1, $mailer->messages);
        $this->assertSame('n', $this->row($id)['daily_news'], 'Not until they confirm.');

        $this->assertSame('confirmed', DailyEmail::confirm($hash, $this->now->modify('+1 minute')));
        $this->assertSame('y', $this->row($id)['daily_news']);

        // An old confirmation link doesn't sign them up again after they unsubscribe.
        DailyEmail::unsubscribe($hash);
        $this->assertSame('expired', DailyEmail::confirm($hash, $this->now->modify('+2 minutes')));
    }

    public function testTheEmail(): void
    {
        $hash = str_repeat('a', 32);
        $message = DailyEmail::render($this->day(), ['daily_hash' => $hash]);

        $this->assertSame('The General Assembly on Thursday, January 15, from Richmond Sunlight', $message['subject']);
        $unsubscribe = 'https://www.richmondsunlight.com/day/email/unsubscribe/' . $hash . '/';
        $this->assertSame('<' . $unsubscribe . '>', $message['headers']['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $message['headers']['List-Unsubscribe-Post']);

        // HTML: the brief, with its bill linked (absolutely), the highlight, and the links.
        $this->assertStringContainsString('<a href="https://www.richmondsunlight.com/bill/2026/hb341/">HB 341</a>', $message['html']);
        $this->assertStringContainsString('HB 341</a>: Plastic bag tax; distribution to towns &amp; counties.', $message['html']);
        $this->assertStringNotContainsString('&amp;amp;', $message['html'], 'Catch lines are plain text, escaped once.');
        $this->assertStringContainsString('45–52', $message['html']);
        $this->assertStringContainsString('https://www.richmondsunlight.com/day/2026-01-15/', $message['html']);
        $this->assertStringContainsString($unsubscribe, $message['html']);

        // Text: the same, without markup or entities (catch lines are plain text, as they are).
        $this->assertStringContainsString('The House narrowly defeated', $message['text']);
        $this->assertStringContainsString('1. HB 341: Plastic bag tax; distribution to towns & counties. (Del. Jane Doe (D-Leesburg))', $message['text']);
        $this->assertStringContainsString('Read third time and defeated by House, 45–52.', $message['text']);
        $this->assertStringContainsString('Close vote, 45–52', $message['text']);
        $this->assertStringContainsString($unsubscribe, $message['text']);
        $this->assertStringNotContainsString('<', $message['text']);
        $this->assertStringNotContainsString('&amp;', $message['text']);

        // Without a brief, the day's summary.
        $message = DailyEmail::render($this->day(['brief' => null]), ['daily_hash' => $hash]);
        $this->assertStringContainsString('The House met in a floor session.', $message['text']);
    }

    public function testOnlyADayWhenSomethingHappenedIsSent(): void
    {
        $this->assertTrue(DailyEmail::eventful($this->day()));
        $this->assertFalse(DailyEmail::eventful(null));
        $this->assertFalse(DailyEmail::eventful($this->day(['in_session' => false])));
        $nothing = $this->day([
            'chambers' => [['chamber' => 'house', 'floor' => false, 'actions' => []]],
            'meetings' => [],
        ]);
        $this->assertFalse(DailyEmail::eventful($nothing));

        $id = $this->account('quiet', ['daily_news' => 'y', 'confirmed' => 'y', 'daily_hash' => bin2hex(random_bytes(16))]);
        $mailer = new RecordingMailer();
        $counts = DailyEmail::run($mailer, $this->now, ['day' => $nothing, 'only' => [$id]]);
        $this->assertNull($counts['day']);
        $this->assertCount(0, $mailer->messages);
    }

    public function testRunningSendsToConfirmedSubscribersOnceADay(): void
    {
        $getting = $this->account('getting', ['daily_news' => 'y', 'confirmed' => 'y', 'daily_hash' => bin2hex(random_bytes(16))]);
        $unconfirmed = $this->account('unconfirmed', ['daily_news' => 'y', 'confirmed' => 'n', 'daily_hash' => bin2hex(random_bytes(16))]);
        $unsubscribed = $this->account('unsubscribed', ['daily_news' => 'n', 'confirmed' => 'y', 'daily_hash' => bin2hex(random_bytes(16))]);
        $only = ['only' => [$getting, $unconfirmed, $unsubscribed], 'day' => $this->day()];

        // A dry run sends, but records nothing.
        $mailer = new RecordingMailer();
        $counts = DailyEmail::run($mailer, $this->now, $only + ['dry_run' => true]);
        $this->assertSame(1, $counts['sent']);
        $this->assertNull($this->row($getting)['daily_sent']);

        $mailer = new RecordingMailer();
        $counts = DailyEmail::run($mailer, $this->now, $only);
        $this->assertSame(['day' => '2026-01-15', 'recipients' => 1, 'sent' => 1, 'already' => 0, 'failed' => 0], $counts);
        $this->assertSame(['getting' . self::DOMAIN], array_column($mailer->messages, 'to'));
        $this->assertSame('2026-01-15', $this->row($getting)['daily_sent']);

        // Run again, and nobody gets it twice.
        $mailer = new RecordingMailer();
        $counts = DailyEmail::run($mailer, $this->now, $only);
        $this->assertSame(1, $counts['already']);
        $this->assertCount(0, $mailer->messages);

        // A message that can't be sent isn't recorded as sent.
        mysqli_execute_query($GLOBALS['db'], 'UPDATE daily_email SET sent = NULL WHERE user_id = ?', [$getting]);
        $counts = DailyEmail::run(new RecordingMailer(true), $this->now, $only);
        $this->assertSame(1, $counts['failed']);
        $this->assertNull($this->row($getting)['daily_sent']);
    }

    public function testDeletingAUserDeletesTheirDailyEmailRow(): void
    {
        $hash = bin2hex(random_bytes(16));
        $id = $this->account('deleted', ['daily_news' => 'y', 'confirmed' => 'y', 'daily_hash' => $hash]);
        $user = new User();
        $user->id = $id;
        $this->assertTrue($user->delete());
        $this->assertSame(0, (int) mysqli_fetch_row(mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT COUNT(*) FROM daily_email WHERE user_id = ?',
            [$id]
        ))[0]);
        $this->assertNull(DailyEmail::subscribed($hash));
    }

    public function testAnAddressOnTwoSubscribedAccountsGetsOneEmail(): void
    {
        $a = $this->account('twice', ['daily_news' => 'y', 'confirmed' => 'y', 'daily_hash' => bin2hex(random_bytes(16))]);
        $b = $this->account('twice', ['daily_news' => 'y', 'confirmed' => 'y', 'daily_hash' => bin2hex(random_bytes(16))]);
        $mailer = new RecordingMailer();
        DailyEmail::run($mailer, $this->now, ['only' => [$a, $b], 'day' => $this->day()]);
        $this->assertCount(1, $mailer->messages);
    }
}
