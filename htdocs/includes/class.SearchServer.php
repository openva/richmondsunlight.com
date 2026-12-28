<?php

/**
 * A connection to the search engine, Manticore, for searches in its SQL, by the site or by rs-machine
 * (see docs/search.md). It's read-only. (/search/ doesn't use this, but Manticore's own client.)
 *
 *     $search = SearchServer::connect();
 *     $result = $search?->query('SELECT id FROM bills, bills_delta WHERE MATCH(\'"data center"\')');
 *
 * rs-machine copies this file from this repo's deploy branch.
 */
class SearchServer
{
    /** The read-only port (see deploy/manticore.conf). */
    private const int PORT = 9307;

    /** How many seconds to wait to connect, and then for each query's results. */
    private const int CONNECT_TIMEOUT = 5;
    private const int READ_TIMEOUT = 30;

    /**
     * Connect to Manticore, on MANTICORE_SERVER, or, if that's empty, on this server.
     *
     * @return mysqli|null Null if it can't be reached
     */
    public static function connect(): ?mysqli
    {
        $server = defined('MANTICORE_SERVER') && MANTICORE_SERVER !== '' ? MANTICORE_SERVER : '127.0.0.1';
        $search = mysqli_init();
        $search->options(MYSQLI_OPT_CONNECT_TIMEOUT, self::CONNECT_TIMEOUT);
        $search->options(MYSQLI_OPT_READ_TIMEOUT, self::READ_TIMEOUT);
        try {
            return @$search->real_connect($server, '', '', '', self::PORT) ? $search : null;
        } catch (mysqli_sql_exception) {
            return null;
        }
    }
}
