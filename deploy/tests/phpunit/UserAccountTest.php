<?php

use PHPUnit\Framework\TestCase;

/**
 * Visitors' accounts: create_user(), get_user(), update_user() and logged_in() (in
 * functions.inc.php), and User. A visitor's session ID is their account's cookie_hash. Each test's
 * users are deleted afterward.
 */
class UserAccountTest extends TestCase
{
    /** The cookie hashes of users made by a test. */
    private array $hashes = [];

    protected function setUp(): void
    {
        $database = new Database();
        if ($database->connect_mysqli() === false) {
            $this->markTestSkipped('No database.');
        }
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
    }

    protected function tearDown(): void
    {
        if (isset($_SESSION['id'])) {
            $this->hashes[] = $_SESSION['id'];
        }
        $mc = $this->memcached();
        foreach (array_unique($this->hashes) as $hash) {
            mysqli_execute_query(
                $GLOBALS['db'],
                'DELETE dashboard_user_data FROM dashboard_user_data
                    JOIN users ON users.id = dashboard_user_data.user_id WHERE users.cookie_hash = ?',
                [$hash]
            );
            mysqli_execute_query($GLOBALS['db'], 'DELETE FROM users WHERE cookie_hash = ?', [$hash]);
            $mc?->delete('user-' . $hash);
            $mc?->delete('user-session-' . $hash);
        }
        $_SESSION = [];
    }

    private function memcached(): ?Memcached
    {
        if (MEMCACHED_SERVER == '' || !class_exists('Memcached')) {
            return null;
        }
        $mc = new Memcached();
        $mc->addServer(MEMCACHED_SERVER, MEMCACHED_PORT);
        return $mc;
    }

    /**
     * A user, and a session as them.
     *
     * @param array<string,string|null> $fields
     */
    private function user(array $fields = []): string
    {
        $hash = create_session_id();
        $this->hashes[] = $hash;
        $fields += ['name' => 'Test Visitor', 'email' => 'visitor@example.com', 'url' => null,
            'zip' => '23219', 'password' => null];
        mysqli_execute_query(
            $GLOBALS['db'],
            'INSERT INTO users SET cookie_hash = ?, name = ?, email = ?, url = ?, zip = ?, password = ?,
                date_created = NOW()',
            [$hash, $fields['name'], $fields['email'], $fields['url'], $fields['zip'], $fields['password']]
        );
        $_SESSION['id'] = $hash;
        return $hash;
    }

    /** The stored record of a user. */
    private function stored(string $hash): ?array
    {
        $result = mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT users.*, dashboard_user_data.organization, dashboard_user_data.type
                FROM users LEFT JOIN dashboard_user_data ON dashboard_user_data.user_id = users.id
                WHERE cookie_hash = ?',
            [$hash]
        );
        return mysqli_fetch_assoc($result) ?: null;
    }

    public function testCreatingAUserStartsTheirSession(): void
    {
        create_user(['name' => 'New Visitor', 'email' => 'new@example.com', 'url' => '']);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $_SESSION['id']);
        $user = $this->stored($_SESSION['id']);
        $this->assertSame('New Visitor', $user['name']);
        $this->assertSame('new@example.com', $user['email']);
        $this->assertNull($user['url']);
        $this->assertNull($user['password']);
        $this->assertSame('192.0.2.10', $user['ip']);
    }

    /**
     * Commenting, tagging and voting in a poll make an account with nothing in it.
     */
    public function testCreatingAUserWithNothing(): void
    {
        create_user();

        $this->assertNotNull($this->stored($_SESSION['id']));
    }

    /**
     * register.php's account, with a Photosynthesis (dashboard) record.
     */
    public function testRegistering(): void
    {
        create_user(['dashboard' => 'y', 'type' => 'free', 'name' => 'Pat Doe', 'email' => 'pat@example.com',
            'password' => 'correct horse', 'organization' => 'Friends of the James']);

        $user = $this->stored($_SESSION['id']);
        $this->assertTrue(Password::verify('correct horse', $user['password']));
        $this->assertSame('Friends of the James', $user['organization']);
        $this->assertSame('free', $user['type']);
    }

    /**
     * A value's characters are its own, not more fields (as "&" would be in a query string).
     */
    public function testAValueIsOnlyItsField(): void
    {
        create_user(['name' => 'Pat & Sam', 'email' => 'pat@example.com&trusted=y']);

        $user = $this->stored($_SESSION['id']);
        $this->assertSame('Pat & Sam', $user['name']);
        $this->assertSame('pat@example.com&trusted=y', $user['email']);
        $this->assertSame('n', $user['trusted']);
    }

    public function testOnlyAccountFieldsCanBeSet(): void
    {
        create_user(['name' => 'Pat', 'trusted' => 'y', 'representative_id' => '1']);

        $user = $this->stored($_SESSION['id']);
        $this->assertSame('n', $user['trusted']);
        $this->assertNull($user['representative_id']);
    }

    public function testGettingTheUser(): void
    {
        $hash = $this->user(['name' => 'Jo', 'email' => 'jo@example.com']);

        $user = get_user();
        $this->assertSame('Jo', $user['name']);
        $this->assertSame('jo@example.com', $user['email']);
        $this->assertSame((string) $this->stored($hash)['id'], $user['id']);
    }

    public function testNoSessionIsNoUser(): void
    {
        $this->assertFalse(get_user());
        $_SESSION['id'] = create_session_id();
        $this->assertFalse(get_user());
    }

    public function testUpdatingChangesOnlyTheGivenFields(): void
    {
        $hash = $this->user(['name' => 'Jo', 'email' => 'jo@example.com', 'url' => 'https://example.com/']);

        $this->assertTrue(update_user(['name' => 'Jo Smith', 'zip' => '22030']));

        $user = $this->stored($hash);
        $this->assertSame('Jo Smith', $user['name']);
        $this->assertSame('22030', $user['zip']);
        $this->assertSame('jo@example.com', $user['email']);
        $this->assertSame('https://example.com/', $user['url']);
    }

    /**
     * your-legislators.php stores where a visitor is, from its query string.
     */
    public function testUpdatingWhereTheyAre(): void
    {
        $hash = $this->user();

        $this->assertTrue(update_user(['zip' => '23219', 'city' => 'Richmond', 'latitude' => '37.54',
            'longitude' => '-77.43', 'house_district_id' => '5', 'senate_district_id' => null]));

        $user = $this->stored($hash);
        $this->assertSame('Richmond', $user['city']);
        $this->assertSame(5, $user['house_district_id']);
        $this->assertNull($user['senate_district_id']);
        $this->assertEqualsWithDelta(37.54, (float) $user['latitude'], 0.001);
    }

    /**
     * your-legislators.php's zip and city come from its query string. Anything in them must not
     * become another field: a link to the page could otherwise set a visitor's email and password,
     * and with them, log in as them.
     */
    public function testAnUpdatedValueIsOnlyItsField(): void
    {
        $hash = $this->user(['email' => 'jo@example.com', 'password' => Password::hash('secret')]);

        $this->assertTrue(update_user(['zip' => '23219', 'city' => 'R&email=m@x.co&password=p']));
        $this->assertSame('R&email=m@x.co&password=p', $this->stored($hash)['city']);

        $user = $this->stored($hash);
        $this->assertSame('jo@example.com', $user['email']);
        $this->assertTrue(Password::verify('secret', $user['password']));
    }

    public function testUpdatingThePasswordStoresItsHash(): void
    {
        $hash = $this->user(['password' => Password::hash('old')]);

        update_user(['password' => 'new']);
        $this->assertTrue(Password::verify('new', $this->stored($hash)['password']));

        // A blank one isn't a new password.
        update_user(['password' => ' ', 'name' => 'Jo']);
        $this->assertTrue(Password::verify('new', $this->stored($hash)['password']));
    }

    public function testUpdatingNothingOrNobodyFails(): void
    {
        $this->user();
        $this->assertFalse(update_user([]));
        $this->assertFalse(update_user(['trusted' => 'y']));

        $_SESSION = [];
        $this->assertFalse(update_user(['name' => 'Nobody']));
    }

    /**
     * get_user() keeps a copy of the user for an hour, which an update must replace.
     */
    public function testTheUserIsUpdatedAtOnce(): void
    {
        $this->user(['name' => 'Jo']);
        $this->assertSame('Jo', get_user()['name']);

        update_user(['name' => 'Jo Smith']);

        $this->assertSame('Jo Smith', get_user()['name']);
    }

    public function testLoggedIn(): void
    {
        $this->assertFalse(logged_in());

        $_SESSION['id'] = create_session_id();
        $this->assertFalse(logged_in());

        $this->user();
        $this->assertTrue(logged_in());
        // Again, from Memcached.
        $this->assertTrue(logged_in());
    }

    /**
     * Somebody who has only commented has an account without a password: they're a user, but not
     * registered.
     */
    public function testWhetherAUserIsRegistered(): void
    {
        $this->user();
        $user = new User();
        $this->assertTrue($user->logged_in());
        $this->assertFalse($user->registered);

        $this->user(['password' => Password::hash('secret')]);
        $user = new User();
        $this->assertTrue($user->logged_in());
        $this->assertTrue($user->registered);
        // Again, from Memcached.
        $user = new User();
        $this->assertTrue($user->logged_in());
        $this->assertTrue($user->registered);

        $_SESSION = [];
        $this->assertFalse((new User())->logged_in());
    }

    /**
     * logged_in('registered') is whether they've signed up, even once logged_in() has cached that
     * they're a user.
     */
    public function testLoggedInAsARegisteredUser(): void
    {
        $this->user();
        $this->assertTrue(logged_in());
        $this->assertFalse(logged_in('registered'));

        $this->user(['password' => Password::hash('secret')]);
        $this->assertTrue(logged_in('registered'));
        $this->assertTrue(logged_in('registered'));
    }

    /**
     * A check that they're a user (logged_in()) mustn't leave a registered user cached as
     * unregistered, for User.
     */
    public function testARegisteredUserStaysRegistered(): void
    {
        $this->user(['password' => Password::hash('secret')]);
        $this->assertTrue(logged_in());

        $user = new User();
        $this->assertTrue($user->logged_in());
        $this->assertTrue($user->registered);
    }

    public function testDeletingAUser(): void
    {
        $hash = $this->user();
        $user = new User();
        $user->id = (int) $this->stored($hash)['id'];

        $this->assertTrue($user->delete());

        $this->assertNull($this->stored($hash));
        $this->assertFalse((new User())->delete());
    }
}
