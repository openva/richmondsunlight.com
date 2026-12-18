<?php

declare(strict_types=1);

/**
 * Keeps PHP's sessions (who's logged in) in a SQLite database on the web server, instead of in
 * Memcached, which also holds the site's page caches. When Memcached filled up, it threw out
 * sessions that hadn't been used in a while to make room for pages, and logged their visitors out
 * long before their cookies expired. A session here lasts until it's been unused for
 * session.gc_maxlifetime (92 days; see htdocs/.htaccess), and survives restarts and reboots.
 *
 * The settings register it (session_set_save_handler()) when PHP_SESSIONS_DB names a database
 * file, which is made the first time a session is opened. Its directory must be writable by
 * Apache: deploy/postdeploy.sh makes /var/lib/rs-sessions/.
 *
 * Sessions aren't locked, as Memcached's handler locks them, so if two requests change one session
 * at once, the last to finish wins. A session holds little more than the visitor's ID, which doesn't
 * change while they're logged in.
 */
class SqliteSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    /**
     * How long a session may go unwritten before reading it records that it was used. Recording
     * every page view would mean a write for each, which isn't needed to keep a 92-day session.
     */
    public const TOUCH_AFTER = 86400;

    private ?PDO $db = null;

    /**
     * When each session read by this request was last written, so that updateTimestamp() can tell
     * whether it needs recording again.
     *
     * @var array<string,int>
     */
    private array $updated = [];

    public function __construct(private readonly string $file)
    {
    }

    public function open(string $path, string $name): bool
    {
        if ($this->db !== null) {
            return true;
        }
        try {
            $db = new PDO('sqlite:' . $this->file, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                // How long to wait (in seconds) for another request that's writing
                PDO::ATTR_TIMEOUT => 5,
            ]);
            // Let requests read while another writes
            $db->exec('PRAGMA journal_mode = WAL');
            $db->exec('PRAGMA synchronous = NORMAL');
            $db->exec('CREATE TABLE IF NOT EXISTS sessions (
                id TEXT PRIMARY KEY NOT NULL,
                data BLOB NOT NULL,
                updated INTEGER NOT NULL
            )');
            $db->exec('CREATE INDEX IF NOT EXISTS sessions_updated ON sessions (updated)');
        } catch (PDOException $e) {
            error_log('Could not open the sessions database, ' . $this->file . ': ' . $e->getMessage());
            return false;
        }
        $this->db = $db;
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        try {
            $statement = $this->db()->prepare('SELECT data, updated FROM sessions WHERE id = ? AND updated >= ?');
            $statement->execute([$id, $this->oldest()]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('Could not read a session: ' . $e->getMessage());
            return false;
        }
        if ($row === false) {
            return '';
        }
        $this->updated[$id] = (int) $row['updated'];
        return (string) $row['data'];
    }

    public function write(string $id, string $data): bool
    {
        try {
            $statement = $this->db()->prepare('INSERT INTO sessions (id, data, updated) VALUES (?, ?, ?)
                ON CONFLICT (id) DO UPDATE SET data = excluded.data, updated = excluded.updated');
            $statement->bindValue(1, $id);
            $statement->bindValue(2, $data, PDO::PARAM_LOB);
            $statement->bindValue(3, time(), PDO::PARAM_INT);
            $statement->execute();
        } catch (PDOException $e) {
            error_log('Could not save a session: ' . $e->getMessage());
            return false;
        }
        $this->updated[$id] = time();
        return true;
    }

    public function destroy(string $id): bool
    {
        try {
            $this->db()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
        } catch (PDOException $e) {
            error_log('Could not delete a session: ' . $e->getMessage());
            return false;
        }
        unset($this->updated[$id]);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        try {
            $statement = $this->db()->prepare('DELETE FROM sessions WHERE updated < ?');
            $statement->execute([time() - $max_lifetime]);
        } catch (PDOException $e) {
            error_log('Could not delete expired sessions: ' . $e->getMessage());
            return false;
        }
        return $statement->rowCount();
    }

    /**
     * Whether a session with this ID exists. (PHP asks only if session.use_strict_mode is on.)
     */
    public function validateId(string $id): bool
    {
        return $this->read($id) !== '' || isset($this->updated[$id]);
    }

    /**
     * Records that an unchanged session was used, so that it doesn't expire while it's still in
     * use: PHP calls this instead of write() when the session's data hasn't changed. But only if it
     * hasn't been recorded for a day.
     */
    public function updateTimestamp(string $id, string $data): bool
    {
        if (isset($this->updated[$id]) && $this->updated[$id] > time() - self::TOUCH_AFTER) {
            return true;
        }
        return $this->write($id, $data);
    }

    private function db(): PDO
    {
        if ($this->db === null) {
            throw new PDOException('The sessions database is not open');
        }
        return $this->db;
    }

    /**
     * When the oldest session that hasn't expired was last used.
     */
    private function oldest(): int
    {
        return time() - (int) ini_get('session.gc_maxlifetime');
    }
}
