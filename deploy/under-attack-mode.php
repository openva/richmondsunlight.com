<?php

/**
 * Check the server's load, and turn Cloudflare's Under Attack Mode on or off if need be. Run every
 * minute by deploy/systemd/under-attack-mode.timer. See docs/under-attack-mode.md.
 *
 * With --status, only show what it finds, and Cloudflare's security level.
 */

require_once __DIR__ . '/../htdocs/includes/settings.inc.php';
require_once __DIR__ . '/../htdocs/includes/class.Cloudflare.php';
require_once __DIR__ . '/../htdocs/includes/class.Log.php';
require_once __DIR__ . '/../htdocs/includes/class.UnderAttackMode.php';

if (!Cloudflare::enabled()) {
    fwrite(STDERR, "CLOUDFLARE_API_TOKEN and CLOUDFLARE_ZONE_ID aren't both set.\n");
    exit(1);
}

[$load_1, $load_5] = sys_getloadavg();
$cpus = (int) shell_exec('nproc');

// Look several times, a second apart, since either of these can change from moment to moment.
$threads = '';
$waiting = [];
for ($i = 0; $i < 5; $i++) {
    if ($i > 0) {
        sleep(1);
    }
    $threads .= shell_exec('ps -eLo stat=,comm=') . "\n";
    $sockets = shell_exec("ss -Hltn '( sport = :80 or sport = :443 )'");
    if (!is_string($sockets)) {
        fwrite(STDERR, "ss found no web server, so whether Apache's workers are all busy isn't known.\n");
    }
    $waiting[] = UnderAttackMode::waiting((string) $sockets);
}
$share = UnderAttackMode::apache_share($threads);
// Every worker is busy if connections were waiting every time.
$full = min($waiting) > 0;

/*
 * Whether Cloudflare challenges a request to the API like the site's own (see get_content()), which
 * marks its response with this header. No answer at all isn't a challenge: the server's overloaded.
 */
$api_challenged = function (): bool {
    if (API_URL == '') {
        return false;
    }
    $ch = curl_init(API_URL);
    curl_setopt($ch, CURLOPT_NOBODY, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_USERAGENT, 'rs-bot');
    return preg_match('/^cf-mitigated:\s*challenge/mi', (string) curl_exec($ch)) === 1;
};

if (in_array('--status', $argv, true)) {
    echo "Load average: $load_1 (1 minute), $load_5 (5 minutes), with $cpus CPUs\n";
    echo "Apache's share of that, just now: " . round($share * 100) . "%\n";
    echo 'Connections waiting for Apache, each second: ' . implode(', ', $waiting)
        . ($full ? ' (all of its workers are busy)' : '') . "\n";
    echo 'API challenged by Cloudflare: ' . ($api_challenged() ? 'yes' : 'no') . "\n";
    try {
        echo 'Cloudflare security level: ' . Cloudflare::security_level() . "\n";
    } catch (RuntimeException $e) {
        echo 'Cloudflare security level: unknown (' . $e->getMessage() . ")\n";
        exit(1);
    }
    exit;
}

// systemd sets STATE_DIRECTORY (see under-attack-mode.service).
$monitor = new UnderAttackMode(
    (getenv('STATE_DIRECTORY') ?: '/var/lib/rs-under-attack-mode') . '/state.json',
    Cloudflare::security_level(...),
    Cloudflare::set_security_level(...),
    $api_challenged,
    function (string $message, int $level): void {
        (new Log())->put($message, $level);
    }
);
$monitor->check($load_1, $load_5, $cpus, $share, $full, time());
