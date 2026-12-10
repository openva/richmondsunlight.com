<?php

use PHPUnit\Framework\TestCase;

/**
 * Import::lis_api_request() tries a request to LIS's API once more when it times out, can't
 * connect, or gets a server error, since LIS sometimes stops responding for a minute or two.
 */
class ImportLisApiRetryTest extends TestCase
{
    private const OK = ['body' => '{"Legislations":[{"LegislationID":1}]}', 'status' => 200, 'error' => ''];
    private const TIMEOUT = [
        'body' => false,
        'status' => 0,
        'error' => 'Operation timed out after 60002 milliseconds with 0 bytes received',
    ];

    public function testATimeoutIsTriedAgain(): void
    {
        $import = $this->import([self::TIMEOUT, self::OK]);

        $this->assertSame(['Legislations' => [['LegislationID' => 1]]], $import->request());
        $this->assertSame(2, $import->fetches);
        $this->assertSame([5], $import->pauses);
        $this->assertSame([], $import->warnings(), 'a request that succeeds on retry is no warning');
    }

    /** A timeout partway through a response, as on December 9, 2026, has a status of 200. */
    public function testAPartialResponseIsTriedAgain(): void
    {
        $partial = ['body' => false, 'status' => 200, 'error' => 'Operation timed out after 60002 milliseconds'];
        $import = $this->import([$partial, self::OK]);

        $this->assertSame(['Legislations' => [['LegislationID' => 1]]], $import->request());
        $this->assertSame(2, $import->fetches);
    }

    public function testAServerErrorIsTriedAgain(): void
    {
        $import = $this->import([['body' => 'Bad Gateway', 'status' => 502, 'error' => ''], self::OK]);

        $this->assertSame(['Legislations' => [['LegislationID' => 1]]], $import->request());
        $this->assertSame(2, $import->fetches);
    }

    public function testItIsTriedOnlyOnceMore(): void
    {
        $import = $this->import([self::TIMEOUT, self::TIMEOUT, self::OK]);

        $this->assertSame([], $import->request());
        $this->assertSame(2, $import->fetches);
        $this->assertCount(1, $import->warnings());
    }

    public function testAClientErrorIsNotTriedAgain(): void
    {
        $import = $this->import([['body' => 'Not Found', 'status' => 404, 'error' => ''], self::OK]);

        $this->assertSame([], $import->request());
        $this->assertSame(1, $import->fetches);
        $this->assertSame([], $import->pauses);
        $this->assertCount(1, $import->warnings());
    }

    public function testASuccessIsNotTriedAgain(): void
    {
        $import = $this->import([self::OK, self::OK]);

        $import->request();
        $this->assertSame(1, $import->fetches);
        $this->assertSame([], $import->pauses);
    }

    /**
     * An Import whose requests to LIS get the given responses, in order.
     */
    private function import(array $responses)
    {
        $log = new class extends Log {
            public array $messages = [];

            public function put($message, $level = 3)
            {
                $this->messages[] = [$level, $message];
                return true;
            }
        };

        return new class ($log, $responses) extends Import {
            public int $fetches = 0;
            public array $pauses = [];

            public function __construct(private Log $testLog, private array $responses)
            {
                parent::__construct($testLog);
            }

            public function request()
            {
                return $this->lis_api_request('/Legislation/api/getlegislationsessionlistasync', [
                    'sessionCode' => '20271',
                ]);
            }

            /** The messages logged at level 5 or above. */
            public function warnings(): array
            {
                return array_values(array_filter($this->testLog->messages, static fn($m) => $m[0] >= 5));
            }

            protected function lis_api_fetch(string $url): array
            {
                return $this->responses[$this->fetches++];
            }

            protected function lis_api_pause(int $seconds): void
            {
                $this->pauses[] = $seconds;
            }
        };
    }
}
