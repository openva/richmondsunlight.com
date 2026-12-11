<?php

declare(strict_types=1);

/*
 * Rector's configuration: it modernizes PHP to the version the site requires (8.4, as in
 * composer.json's "php"), with the sets of rules for each PHP version up to it. The version is
 * named here, not read from composer.json, because the pre-commit hook runs Rector on copies of
 * the staged files, outside the repository.
 *
 * The pre-commit hook (.git/hooks/pre-commit) runs it, in dry-run mode, on the PHP files a commit
 * changes, and stops the commit if it would change any, showing what. To apply its changes:
 *
 *     htdocs/includes/vendor/bin/rector process path/to/file.php
 */

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/htdocs',
        __DIR__ . '/deploy',
        __DIR__ . '/tests',
    ])
    ->withSkip([
        __DIR__ . '/htdocs/includes/vendor',
        __DIR__ . '/htdocs/js',
        __DIR__ . '/deploy/browser-tests',
    ])
    ->withPhpSets(php84: true)
    ->withCache(sys_get_temp_dir() . '/rector-richmondsunlight');
