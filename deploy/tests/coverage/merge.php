<?php

declare(strict_types=1);

/*
 * Adds the code that web requests ran (coverage/requests/, from record-request.php) to the code that
 * PHPUnit ran (coverage/phpunit.cov, from run-all.sh), and writes the total to coverage/clover.xml,
 * for SonarQube Cloud, and to coverage/html/, to browse. Run by request-coverage.sh.
 */

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\Driver\Selector;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Report\Facade;
use SebastianBergmann\CodeCoverage\Serialization\Merger;
use SebastianBergmann\CodeCoverage\Serialization\Serializer;
use SebastianBergmann\CodeCoverage\Serialization\Unserializer;

ini_set('memory_limit', '1G');

$root = dirname(__DIR__, 3);
require $root . '/htdocs/includes/vendor/autoload.php';

$phpunit_report = $root . '/coverage/phpunit.cov';
$requests_report = $root . '/coverage/requests.cov';

// A line ran if it ran in any request
$lines = [];
foreach (glob($root . '/coverage/requests/*.json') ?: [] as $path) {
    $record = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    foreach ($record['lines'] as $line => $status) {
        $lines[$record['file']][$line] = max($status, $lines[$record['file']][$line] ?? $status);
    }
}
if ($lines === []) {
    fwrite(STDERR, "No web requests were recorded, so the coverage report has only PHPUnit's.\n");
    exit(1);
}

// Report on the same files as PHPUnit does (phpunit.xml's <source>)
$phpunit = (new Unserializer())->unserialize($phpunit_report);
$filter = new Filter();
$filter->includeFiles(array_map(
    static fn(string $file): string => $phpunit['basePath'] . '/' . $file,
    $phpunit['codeCoverage']->coveredFiles()
));

$requests = new CodeCoverage((new Selector())->forLineCoverage($filter), $filter);
$requests->excludeUncoveredFiles();
$requests->append(RawCodeCoverageData::fromLineCoverage($lines), 'Web requests');
(new Serializer())->serialize($requests_report, $requests);

$merged = (new Merger())->merge([$phpunit_report, $requests_report]);
$report = Facade::fromSerializedData($merged);
$report->renderClover($root . '/coverage/clover.xml');
$report->renderHtml($root . '/coverage/html');

$before = Facade::fromSerializedData($phpunit)->summary();
$after = $report->summary();
printf(
    "Test coverage: %.1f%% of lines (%.1f%% by PHPUnit alone). See coverage/html/index.html.\n",
    100 * $after->numberOfExecutedLines() / max(1, $after->numberOfExecutableLines()),
    100 * $before->numberOfExecutedLines() / max(1, $before->numberOfExecutableLines())
);
