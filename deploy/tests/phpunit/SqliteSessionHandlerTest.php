<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * SqliteSessionHandler, which keeps PHP's sessions in a SQLite database.
 */
class SqliteSessionHandlerTest extends TestCase
{
    private string $file;

    private string|false $lifetime;

    protected function setUp(): void
    {
        // As htdocs/.htaccess sets it for the site, which the command line doesn't read
        $this->lifetime = ini_set('session.gc_maxlifetime', '7948800');
        $this->file = tempnam(sys_get_temp_dir(), 'rs-sessions-test-');
        unlink($this->file);
    }

    protected function tearDown(): void
    {
        if ($this->lifetime !== false) {
            ini_set('session.gc_maxlifetime', $this->lifetime);
        }
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (file_exists($this->file . $suffix)) {
                unlink($this->file . $suffix);
            }
        }
    }

    private function handler(): SqliteSessionHandler
    {
        $handler = new SqliteSessionHandler($this->file);
        $this->assertTrue($handler->open('', 'PHPSESSID'));
        return $handler;
    }

    /**
     * Sets when a session was last written, as if it had been then.
     */
    private function age(string $id, int $seconds): void
    {
        $db = new PDO('sqlite:' . $this->file);
        $db->prepare('UPDATE sessions SET updated = ? WHERE id = ?')->execute([time() - $seconds, $id]);
    }

    private function updated(string $id): int
    {
        $db = new PDO('sqlite:' . $this->file);
        $statement = $db->prepare('SELECT updated FROM sessions WHERE id = ?');
        $statement->execute([$id]);
        return (int) $statement->fetchColumn();
    }

    public function testASessionIsReadBackByAnotherRequest(): void
    {
        $data = 'id|s:16:"abcdefghijklmnop";name|s:7:"O\'Brien";' . "\0\xff";
        $this->assertTrue($this->handler()->write('session1', $data));

        $this->assertSame($data, $this->handler()->read('session1'));
    }

    public function testAnUnknownSessionIsEmpty(): void
    {
        $this->assertSame('', $this->handler()->read('nonesuch'));
        $this->assertFalse($this->handler()->validateId('nonesuch'));
    }

    public function testWritingReplacesASession(): void
    {
        $handler = $this->handler();
        $handler->write('session1', 'first');
        $handler->write('session1', 'second');

        $this->assertSame('second', $this->handler()->read('session1'));
    }

    public function testADestroyedSessionIsGone(): void
    {
        $handler = $this->handler();
        $handler->write('session1', 'data');
        $handler->write('session2', 'other');
        $this->assertTrue($handler->destroy('session1'));

        $this->assertSame('', $this->handler()->read('session1'));
        $this->assertSame('other', $this->handler()->read('session2'));
    }

    public function testAnExpiredSessionIsNotReadAndIsCollected(): void
    {
        $lifetime = (int) ini_get('session.gc_maxlifetime');
        $handler = $this->handler();
        $handler->write('old', 'data');
        $handler->write('new', 'data');
        $this->age('old', $lifetime + 60);

        $this->assertSame('', $this->handler()->read('old'));
        $this->assertSame(1, $handler->gc($lifetime));
        $this->assertSame('data', $this->handler()->read('new'));
    }

    public function testUsingAnUnchangedSessionIsRecordedOnlyOnceADay(): void
    {
        $this->handler()->write('session1', 'data');

        // Written an hour ago: not recorded again
        $this->age('session1', 3600);
        $handler = $this->handler();
        $handler->read('session1');
        $this->assertTrue($handler->updateTimestamp('session1', 'data'));
        $this->assertLessThan(time() - 3000, $this->updated('session1'));

        // Written two days ago: recorded
        $this->age('session1', 2 * 86400);
        $handler = $this->handler();
        $handler->read('session1');
        $this->assertTrue($handler->updateTimestamp('session1', 'data'));
        $this->assertGreaterThanOrEqual(time() - 5, $this->updated('session1'));
    }

    public function testPhpKeepsASessionWithIt(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $previous = session_id();
        session_set_save_handler(new SqliteSessionHandler($this->file), true);

        session_id('phpsession1');
        session_start(['use_cookies' => 0, 'cache_limiter' => '']);
        $_SESSION['id'] = 'abcdefghijklmnop';
        session_write_close();
        $_SESSION = [];

        session_id('phpsession1');
        session_start(['use_cookies' => 0, 'cache_limiter' => '']);
        $this->assertSame('abcdefghijklmnop', $_SESSION['id']);
        session_destroy();

        $this->assertSame('', $this->handler()->read('phpsession1'));

        // Put back the settings' handler, for the tests that follow
        session_set_save_handler(new SqliteSessionHandler(PHP_SESSIONS_DB), true);
        session_id($previous);
    }
}
