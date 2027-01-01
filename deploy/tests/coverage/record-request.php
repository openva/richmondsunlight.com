<?php

declare(strict_types=1);

/*
 * Records which lines of the site's code a web request runs, for the test coverage report. While
 * request-coverage.sh has it turned on, Apache's PHP runs this before every page
 * (auto_prepend_file). It's never used outside of Docker.
 *
 * For each of the site's files that the request loads, this saves the status of every line (1 if it
 * ran, -1 if it didn't) in coverage/requests/. The name is a hash of the contents, so requests that
 * run the same lines of a file share one record. merge.php combines them.
 */

if (!extension_loaded('pcov')) {
    return;
}

// This is the first shutdown function to be registered, so it's the first to run. The one within it
// goes to the end of the line, so that the code that other shutdown functions run is recorded, too.
register_shutdown_function(static function (): void {
    register_shutdown_function(static function (): void {
        \pcov\stop();

        // Only the site's own code: the libraries' would be a lot to collect, and isn't reported
        $files = array_filter(
            \pcov\waiting(),
            static fn(string $file): bool => !str_contains($file, '/includes/vendor/')
        );
        if ($files === []) {
            return;
        }

        $directory = dirname(__DIR__, 3) . '/coverage/requests';
        foreach (\pcov\collect(\pcov\inclusive, array_values($files)) as $file => $lines) {
            $record = json_encode(['file' => $file, 'lines' => $lines]);
            $path = $directory . '/' . hash('xxh128', $record) . '.json';
            if (file_exists($path)) {
                continue;
            }
            // Renamed into place, so that a record is never half-written
            $temporary = $path . '.' . getmypid();
            if (@file_put_contents($temporary, $record) !== false) {
                @rename($temporary, $path);
            }
        }
    });
});

\pcov\start();
