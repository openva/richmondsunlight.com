<?php

use PHPUnit\Framework\TestCase;

/**
 * SearchServer: the read-only connection to Manticore that rs-machine uses. It searches for the bills
 * of deploy/mysql/search-fixtures.sql.
 */
class SearchServerTest extends TestCase
{
    private mysqli $search;

    protected function setUp(): void
    {
        $search = SearchServer::connect();
        if ($search === null) {
            $this->markTestSkipped('Manticore is not available');
        }
        $this->search = $search;
    }

    public function testItFindsBills(): void
    {
        $result = $this->search->query('SELECT id FROM bills, bills_delta WHERE MATCH(\'skrellwort\')
            AND year = 2025 ORDER BY id ASC');

        $this->assertSame(
            ['995161', '995162', '995163', '995164', '995165'],
            array_map(strval(...), array_column($result->fetch_all(MYSQLI_ASSOC), 'id'))
        );
    }

    /**
     * Manticore has no password, so what other servers can connect to mustn't be able to change it.
     */
    public function testItCannotChangeAnything(): void
    {
        foreach ([
            'UPDATE bills SET year = 1999 WHERE id = 995161',
            'DELETE FROM bills WHERE id = 995161',
            'DROP TABLE bills',
            'SET GLOBAL query_log_format = plain',
            'SET ro = 0',
        ] as $sql) {
            try {
                $refused = @$this->search->query($sql) === false;
            } catch (mysqli_sql_exception) {
                $refused = true;
            }
            $this->assertTrue($refused, $sql);
        }
    }

    /**
     * Only the read-only port may be open to other servers.
     */
    public function testOnlyTheReadOnlyPortIsOpenToOtherServers(): void
    {
        preg_match_all('/^\s*listen\s*=\s*(\S+)/m', file_get_contents(__DIR__ . '/../../manticore.conf'), $listeners);

        $this->assertNotEmpty($listeners[1]);
        foreach ($listeners[1] as $listener) {
            $this->assertTrue(
                str_starts_with($listener, '127.0.0.1:') || str_ends_with($listener, ':mysql_readonly'),
                $listener
            );
        }
    }
}
