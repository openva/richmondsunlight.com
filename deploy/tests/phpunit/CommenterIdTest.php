<?php

use PHPUnit\Framework\TestCase;

/**
 * commenter_id(): finding the account of somebody who has commented before without logging in, by
 * their name and email, and never an account that is more than a commenter's. The users are the
 * test's own, deleted afterward.
 */
class CommenterIdTest extends TestCase
{
    /** Users made by a test. */
    private array $users = [];

    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->users as $user_id) {
            mysqli_execute_query($GLOBALS['db'], 'DELETE FROM dashboard_user_data WHERE user_id = ?', [$user_id]);
            mysqli_execute_query($GLOBALS['db'], 'DELETE FROM users WHERE id = ?', [$user_id]);
        }
    }

    /** Make a user, and return its ID. */
    private function user(string $name, string $email, array $fields = []): int
    {
        $fields = ['name' => $name, 'email' => $email, 'cookie_hash' => bin2hex(random_bytes(16))] + $fields;
        $sql = 'INSERT INTO users SET date_created = NOW()';
        foreach (array_keys($fields) as $field) {
            $sql .= ', ' . $field . ' = ?';
        }
        mysqli_execute_query($GLOBALS['db'], $sql, array_values($fields));
        $id = (int) mysqli_insert_id($GLOBALS['db']);
        $this->users[] = $id;

        return $id;
    }

    public function testFindsTheNewestOfACommentersAccountsIgnoringCase(): void
    {
        $this->user('Commenter Test', 'commenter-test@example.com');
        $newest = $this->user('Commenter Test', 'commenter-test@example.com');

        $this->assertSame($newest, commenter_id('Commenter Test', 'commenter-test@example.com'));
        $this->assertSame($newest, commenter_id(' commenter test ', 'COMMENTER-TEST@example.com'));
    }

    public function testFindsNoAccountForAnotherNameOrEmail(): void
    {
        $this->user('Commenter Test', 'commenter-test@example.com');

        $this->assertNull(commenter_id('Commenter Tester', 'commenter-test@example.com'));
        $this->assertNull(commenter_id('Commenter Test', 'commenter-tester@example.com'));
        $this->assertNull(commenter_id('', ''));
    }

    public function testNeverFindsAnAccountThatsMoreThanACommenters(): void
    {
        $this->user('Commenter Password', 'commenter-test@example.com', ['password' => 'a hash']);
        $this->user('Commenter Trusted', 'commenter-test@example.com', ['trusted' => 'y']);
        $this->user('Commenter Legislator', 'commenter-test@example.com', ['representative_id' => 1]);
        $photosynthesis = $this->user('Commenter Photosynthesis', 'commenter-test@example.com');
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO dashboard_user_data SET user_id = ?, last_access = NOW(), unsub_hash = "cmtrtest",
                date_created = NOW()',
            [$photosynthesis]
        );

        foreach (['Password', 'Trusted', 'Legislator', 'Photosynthesis'] as $kind) {
            $this->assertNull(commenter_id('Commenter ' . $kind, 'commenter-test@example.com'), $kind);
        }
    }

    public function testSkipsAnAccountThatsMoreThanACommentersForAnOlderOneThatIsnt(): void
    {
        $commenter = $this->user('Commenter Test', 'commenter-test@example.com');
        $this->user('Commenter Test', 'commenter-test@example.com', ['trusted' => 'y']);

        $this->assertSame($commenter, commenter_id('Commenter Test', 'commenter-test@example.com'));
    }
}
