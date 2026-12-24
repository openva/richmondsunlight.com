<?php

/**
 * Turns on Cloudflare's Under Attack Mode, which challenges every visitor, when Apache's workers
 * overload the server, or are all busy, and turns it off once things have been normal for 30 minutes.
 * deploy/under-attack-mode.php runs this every minute. See docs/under-attack-mode.md.
 *
 * Nothing here depends on how many workers Apache is allowed (MaxRequestWorkers), or on the size of
 * the server, so that either can be changed.
 *
 * It turns off only what it turned on: if somebody has already turned on Under Attack Mode by hand,
 * it's left alone.
 */
class UnderAttackMode
{
    /** The load is excessive when the 1-minute average, per CPU, is at least this... */
    const HIGH_LOAD = 2.0;

    /**
     * ...and Apache's workers are at least this share of what's using, or waiting for, the CPU or
     * disk. Otherwise, something else is to blame, like the search indexer.
     */
    const APACHE_SHARE = 0.5;

    /** How many checks in a row, a minute apart, must find a problem before anything is done. */
    const HIGH_CHECKS = 2;

    /**
     * The load is normal when the 5-minute average, per CPU, is below this. (Not the 1-minute
     * average, which any brief job could raise, starting the 30 minutes over.)
     */
    const NORMAL_LOAD = 1.0;

    /** How long the load must be normal, in seconds, before Under Attack Mode is turned off. */
    const COOLDOWN = 1800;

    /** How long to wait, in seconds, before trying again after it blocked the site's own API. */
    const HOLD = 3600;

    /** What's remembered between checks, to begin with. */
    const INITIAL_STATE = [
        // How many checks in a row have found an excessive load, or every worker busy
        'high_checks' => 0,
        // The security level to go back to: set just before turning on Under Attack Mode
        'previous' => null,
        // Whether Cloudflare has confirmed that it's on
        'on' => false,
        // When things became normal again
        'normal_since' => null,
        // Not to be turned on until this time
        'hold_until' => 0,
        // The last error reported, so that it isn't reported every minute
        'error' => null,
    ];

    private array $state = self::INITIAL_STATE;

    /**
     * @param string  $state_file     Where to remember things between checks.
     * @param Closure $get_level      Returns the zone's security level, or throws a RuntimeException.
     * @param Closure $set_level      Changes it to the level it's given, or throws one.
     * @param Closure $api_challenged Whether Cloudflare is challenging the site's requests to its API.
     * @param Closure $report         Logs a message, given its text and its level (see Log::put()).
     */
    public function __construct(
        private readonly string $state_file,
        private readonly Closure $get_level,
        private readonly Closure $set_level,
        private readonly Closure $api_challenged,
        private readonly Closure $report
    ) {
        $saved = is_file($state_file) ? json_decode((string) file_get_contents($state_file), true) : null;
        if (is_array($saved)) {
            $this->state = array_merge($this->state, array_intersect_key($saved, $this->state));
        }
    }

    /**
     * How many connections are waiting for Apache to accept them. A free worker accepts one at once,
     * so if there are still some waiting a few seconds later, every worker that Apache is allowed is
     * busy. (The number of workers doesn't show that, because Apache keeps idle ones.)
     *
     * @param string $sockets The listening sockets, from "ss -Hltn", whose second column is this.
     */
    public static function waiting(string $sockets): int
    {
        preg_match_all('/^LISTEN\s+(\d+)/m', $sockets, $matches);
        return (int) array_sum($matches[1]);
    }

    /**
     * What share of the threads that count toward the load average are Apache's, from 0 to 1.
     *
     * @param string $threads The state and command of every thread, from "ps -eLo stat=,comm=".
     *                        Several of these, one after another, give a better average.
     */
    public static function apache_share(string $threads): float
    {
        // R is running, or waiting for the CPU, and D is waiting for the disk. ps itself is always R.
        preg_match_all('/^\s*[RD]\S*+\s++(?!ps\s*$)(.+?)\s*$/m', $threads, $matches);
        $apache = count(array_keys($matches[1], 'apache2', true));
        return $apache / max(1, count($matches[1]));
    }

    /**
     * Check the load, and turn Under Attack Mode on or off if need be.
     *
     * @param float $load_1  The 1-minute load average.
     * @param float $load_5  The 5-minute load average.
     * @param int   $cpus    How many CPUs the server has.
     * @param float $share   Apache's share of the load (see apache_share()).
     * @param bool  $full    Whether all of Apache's workers are busy (see waiting()).
     * @param int   $now     The time.
     */
    public function check(float $load_1, float $load_5, int $cpus, float $share, bool $full, int $now): void
    {
        $cpus = max(1, $cpus);
        $high = $full || ($load_1 / $cpus >= self::HIGH_LOAD && $share >= self::APACHE_SHARE);
        $normal = !$full && $load_5 / $cpus < self::NORMAL_LOAD;
        $this->state['high_checks'] = $high ? $this->state['high_checks'] + 1 : 0;

        try {
            if (!$this->state['on'] && $this->state['high_checks'] >= self::HIGH_CHECKS
                && $now >= $this->state['hold_until']) {
                $this->turn_on($load_1, $full);
            } elseif ($this->state['on'] && ($this->api_challenged)()) {
                $this->turn_off('Cloudflare’s Under Attack Mode was blocking the site’s own requests to '
                    . 'its API, so it’s been turned off, though the server may still be overloaded. The '
                    . 'API needs a configuration rule: see docs/under-attack-mode.md.', 6);
                $this->state['hold_until'] = $now + self::HOLD;
            }

            // Even if it isn't known to be on: turning it on may have worked, though it seemed to fail.
            if ($this->state['previous'] !== null) {
                $this->state['normal_since'] = $normal ? ($this->state['normal_since'] ?? $now) : null;
                if ($normal && $now - $this->state['normal_since'] >= self::COOLDOWN) {
                    $this->turn_off('The server has been back to normal for ' . self::COOLDOWN / 60
                        . ' minutes, so Cloudflare’s Under Attack Mode has been turned off.', 5);
                }
            }
            $this->state['error'] = null;
        } catch (RuntimeException $e) {
            // It's tried again at the next check.
            if ($this->state['error'] !== $e->getMessage()) {
                $this->state['error'] = $e->getMessage();
                ($this->report)('Cloudflare’s Under Attack Mode couldn’t be turned '
                    . ($this->state['on'] ? 'off' : 'on') . ' (load average ' . round($load_1, 1)
                    . ($full ? ', and all of Apache’s workers are busy' : '') . '): ' . $e->getMessage(), 6);
            }
        }

        $this->save();
    }

    private function turn_on(float $load, bool $full): void
    {
        if ($this->state['previous'] === null) {
            $level = ($this->get_level)();
            if ($level === 'under_attack') {
                return;
            }
            // Save this first, so that however this ends, a later check will turn it off.
            $this->state['previous'] = $level;
            $this->save();
        }

        ($this->set_level)('under_attack');
        $this->state['on'] = true;
        $this->state['normal_since'] = null;
        ($this->report)(($full ? 'All of Apache’s workers are busy, and visitors are waiting'
            : 'Apache is overloading the server') . ' (load average ' . round($load, 1) . '), so '
            . 'Cloudflare’s Under Attack Mode has been turned on. It’ll be turned off after things have '
            . 'been normal for ' . self::COOLDOWN / 60 . ' minutes.'
            . ($full ? ' If this continues, check the database, and try restarting Apache.' : ''), 5);
    }

    private function turn_off(string $message, int $level): void
    {
        // If it's already off, then somebody turned it off by hand, or it never was on.
        if (($this->get_level)() === 'under_attack') {
            ($this->set_level)($this->state['previous']);
            ($this->report)($message, $level);
        }
        $this->state = self::INITIAL_STATE;
    }

    /**
     * @throws RuntimeException If it can't be saved, because Under Attack Mode mustn't be turned on
     *                          if that would be forgotten.
     */
    private function save(): void
    {
        $new = $this->state_file . '.new';
        if (@file_put_contents($new, json_encode($this->state)) === false || !@rename($new, $this->state_file)) {
            throw new RuntimeException('Couldn’t write ' . $this->state_file);
        }
    }
}
