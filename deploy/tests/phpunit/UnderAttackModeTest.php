<?php

use PHPUnit\Framework\TestCase;

/**
 * UnderAttackMode, which turns Cloudflare's Under Attack Mode on when the server is overloaded, and
 * off after the load has been normal for 30 minutes. Cloudflare is only pretended here.
 */
class UnderAttackModeTest extends TestCase
{
    private string $state_file;
    private string $level = 'medium';
    private bool $challenged = false;
    private int $now = 1_800_000_000;

    /** What setting the level does: 'work', 'fail', or 'work, but seem to fail'. */
    private string $setting = 'work';

    /** @var string[] */
    private array $reports = [];

    protected function setUp(): void
    {
        $this->state_file = sys_get_temp_dir() . '/under-attack-' . bin2hex(random_bytes(4)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->state_file);
        Cloudflare::use();
    }

    /**
     * Check once a minute, for this many minutes, on a server with two CPUs. Each check is by a new
     * object, as each is a new process on the server.
     */
    private function minutes(int $minutes, float $load, float $share = 0.9, ?float $load_5 = null, bool $full = false): void
    {
        for ($i = 0; $i < $minutes; $i++) {
            $monitor = new UnderAttackMode(
                $this->state_file,
                fn() => $this->level,
                function (string $level): void {
                    if ($this->setting !== 'fail') {
                        $this->level = $level;
                    }
                    if ($this->setting !== 'work') {
                        throw new RuntimeException('Timed out');
                    }
                },
                fn() => $this->challenged,
                function (string $message): void {
                    $this->reports[] = $message;
                }
            );
            $monitor->check($load, $load_5 ?? $load, 2, $share, $full, $this->now);
            $this->now += 60;
        }
    }

    public function testTurnsOnWhenOverloadedAndOffAfterThirtyNormalMinutes(): void
    {
        $this->level = 'high';
        $this->minutes(1, 9);
        $this->assertSame('high', $this->level);
        $this->minutes(1, 9);
        $this->assertSame('under_attack', $this->level);
        $this->minutes(10, 9);
        $this->assertCount(1, $this->reports);

        $this->minutes(30, 0.5);
        $this->assertSame('under_attack', $this->level);
        $this->minutes(1, 0.5);
        $this->assertSame('high', $this->level, 'The level it was at is restored.');
        $this->assertCount(2, $this->reports);

        // And it can happen again.
        $this->minutes(2, 9);
        $this->assertSame('under_attack', $this->level);
    }

    public function testIgnoresLoadThatIsBriefOrIsNotApaches(): void
    {
        $this->minutes(1, 9);
        $this->minutes(1, 1);
        $this->minutes(1, 9);
        $this->assertSame('medium', $this->level);

        $this->minutes(10, 9, 0.4);
        $this->minutes(10, 3.9);
        $this->assertSame('medium', $this->level);
    }

    public function testTurnsOnWhenEveryWorkerIsBusyWhateverTheLoad(): void
    {
        $this->minutes(1, 0.1, 0, null, true);
        $this->assertSame('medium', $this->level);
        $this->minutes(1, 0.1, 0, null, true);
        $this->assertSame('under_attack', $this->level);
        $this->assertStringContainsString('workers are busy', $this->reports[0]);

        // The 30 minutes don't start until there's a free worker.
        $this->minutes(40, 0.1, 0, null, true);
        $this->minutes(30, 0.1);
        $this->assertSame('under_attack', $this->level);
        $this->minutes(1, 0.1);
        $this->assertSame('medium', $this->level);
    }

    public function testCountsWaitingConnections(): void
    {
        $this->assertSame(0, UnderAttackMode::waiting(''));
        $this->assertSame(0, UnderAttackMode::waiting("LISTEN 0      511    *:80   *:*\n"));
        $this->assertSame(19, UnderAttackMode::waiting(
            "LISTEN 7      511    *:80   *:*\nLISTEN 12     511    *:443  *:*\n"
        ));
    }

    public function testFindsApachesShareOfTheLoad(): void
    {
        $this->assertSame(0.0, UnderAttackMode::apache_share("Ss   systemd\nS    apache2\nR+   ps\n"));
        $this->assertSame(0.75, UnderAttackMode::apache_share(
            "Ss   systemd\nR    apache2\nD    apache2\nS    apache2\nRN   indexer\nR    apache2\nR+   ps\n"
        ));
    }

    public function testThirtyMinutesStartOverIfTheLoadRises(): void
    {
        $this->minutes(2, 9);
        $this->minutes(25, 0.5);
        $this->minutes(1, 3);
        $this->minutes(30, 0.5);
        $this->assertSame('under_attack', $this->level);
        $this->minutes(1, 0.5);
        $this->assertSame('medium', $this->level);
    }

    public function testBriefLoadDoesNotStartTheThirtyMinutesOver(): void
    {
        $this->minutes(2, 9);
        $this->minutes(25, 0.5);
        $this->minutes(1, 3, 0.9, 0.9);
        $this->minutes(5, 0.5);
        $this->assertSame('medium', $this->level);
    }

    public function testLeavesAloneWhatSomebodyTurnedOnByHand(): void
    {
        $this->level = 'under_attack';
        $this->minutes(5, 9);
        $this->minutes(60, 0.5);
        $this->assertSame('under_attack', $this->level);
        $this->assertSame([], $this->reports);
    }

    public function testDoesNotTurnItBackOnIfSomebodyTurnsItOff(): void
    {
        $this->minutes(2, 9);
        $this->level = 'low';
        $this->minutes(5, 9);
        $this->minutes(31, 0.5);
        $this->assertSame('low', $this->level);
        $this->assertCount(1, $this->reports);
    }

    public function testTurnsOffIfTheApiIsChallenged(): void
    {
        $this->minutes(2, 9);
        $this->challenged = true;
        $this->minutes(1, 9);
        $this->assertSame('medium', $this->level);
        $this->assertStringContainsString('API', $this->reports[1]);

        // It isn't tried again for an hour.
        $this->minutes(59, 9);
        $this->assertSame('medium', $this->level);
        $this->minutes(1, 9);
        $this->assertSame('under_attack', $this->level);
    }

    public function testRetriesWhatFailsAndReportsItOnce(): void
    {
        $this->setting = 'fail';
        $this->minutes(5, 9);
        $this->assertCount(1, $this->reports);
        $this->setting = 'work';
        $this->minutes(1, 9);
        $this->assertSame('under_attack', $this->level);

        $this->setting = 'fail';
        $this->minutes(35, 0.5);
        $this->assertSame('under_attack', $this->level);
        $this->setting = 'work';
        $this->minutes(1, 0.5);
        $this->assertSame('medium', $this->level);
    }

    public function testTurnsOffWhatOnlySeemedToFailToTurnOn(): void
    {
        $this->setting = 'work, but seem to fail';
        $this->minutes(2, 9);
        $this->assertSame('under_attack', $this->level);
        $this->setting = 'work';
        $this->minutes(31, 0.5);
        $this->assertSame('medium', $this->level);
    }

    public function testDoesNothingIfItCannotRememberIt(): void
    {
        file_put_contents($this->state_file, '{"high_checks":5}');
        $file = $this->state_file;
        mkdir($file . '.new');
        try {
            $this->minutes(1, 9);
            $this->fail('It should have said that it couldn’t save its state.');
        } catch (RuntimeException) {
            $this->assertSame('medium', $this->level);
        } finally {
            rmdir($file . '.new');
        }
    }

    public function testReadsAndChangesCloudflaresLevel(): void
    {
        $api = sys_get_temp_dir() . '/cloudflare-level-' . bin2hex(random_bytes(4));
        mkdir($api . '/zone1/settings', 0777, true);
        $file = $api . '/zone1/settings/security_level';
        file_put_contents($file, '{"success":true,"result":{"id":"security_level","value":"medium"}}');
        Cloudflare::use('token1', 'zone1', 'file://' . $api . '/');
        try {
            $this->assertSame('medium', Cloudflare::security_level());
            Cloudflare::set_security_level('medium');

            // Cloudflare's answer isn't the level asked for.
            $this->expectException(RuntimeException::class);
            Cloudflare::set_security_level('under_attack');
        } finally {
            unlink($file);
            rmdir($api . '/zone1/settings');
            rmdir($api . '/zone1');
            rmdir($api);
        }
    }
}
