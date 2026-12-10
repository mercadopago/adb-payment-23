<?php
/**
 * Coverage of the PHP files changed by a pull request.
 *
 * Usage: php pull-request-coverage-checker.php <clover.xml> <min-percentage> <branch> [<file> ...]
 * Files are paths relative to the module root, the parent of this Tests/ directory (bin/run-test.sh
 * passes the PHP files of `git diff --numstat`). Coverage is read from the <file> metrics of the clover
 * report, so a file counts even when it has no class or its class name does not match its path.
 * Exits non-zero (uncaught exception) when the coverage is below the minimum or a changed file is
 * missing from the report.
 */

/**
 * Elements and covered elements of each file in the clover report, by absolute path.
 */
function get_file_metrics($cloverFile) {
    $xml     = new SimpleXMLElement(file_get_contents($cloverFile));
    $metrics = [];

    foreach ($xml->xpath('//file') as $file) {
        $metrics[(string) $file['name']] = [
            'elements'        => (int) $file->metrics['elements'],
            'coveredelements' => (int) $file->metrics['coveredelements'],
        ];
    }

    return $metrics;
}

/**
 * Sum the metrics of the changed files. Files without executable code (interfaces, for example) have
 * no elements and are left out. A changed file missing from the report is an error: bin/run-test.sh
 * runs PHPUnit with --whitelist on the whole module, so every module file is in the report.
 *
 * @SuppressWarnings(PHPMD.DevelopmentCodeFragment)
 */
function get_elements($cloverFile, $pullRequestFiles, $moduleRoot) {
    $metrics         = get_file_metrics($cloverFile);
    $totalElements   = 0;
    $checkedElements = 0;
    $missingFiles    = [];

    foreach ($pullRequestFiles as $file) {
        $path = $moduleRoot . '/' . $file;

        if (!isset($metrics[$path])) {
            $missingFiles[] = $file;
            continue;
        }

        if ($metrics[$path]['elements'] === 0) {
            print_r($file . ' has no executable code' . PHP_EOL);
            continue;
        }

        $totalElements   += $metrics[$path]['elements'];
        $checkedElements += $metrics[$path]['coveredelements'];
    }

    if (count($missingFiles) > 0) {
        throw new Exception('Changed PHP files missing from the coverage report: ' . implode(', ', $missingFiles));
    }

    return [
        'totalElements'   => $totalElements,
        'checkedElements' => $checkedElements,
    ];
}

/**
 * The changed files to measure (paths relative to the module root).
 *
 * @SuppressWarnings(PHPMD.DevelopmentCodeFragment)
 */
function parse_pull_request_files($argv) {
    $pullRequestFiles = [];

    for ($i = 4; $i < count($argv); $i++) {
        $filename = str_replace('src/', '', $argv[$i]);

        if (!is_testable($filename)) {
            continue;
        }

        $pullRequestFiles[] = $filename;
        print_r($filename . ' is a testable file' . PHP_EOL);
    }

    return $pullRequestFiles;
}

/**
 * Only PHP files outside Tests/ are measured: test code is not production code to cover.
 */
function is_testable($filename) {
    // Add all untestable php files
    $whitelist = [
        'registration.php',
    ];

    if (substr($filename, -4) !== '.php') {
        return false;
    }

    if (strpos($filename, 'Tests/') === 0) {
        return false;
    }

    return in_array($filename, $whitelist) ? false : true;
}

function is_hotfix_branch($branchName) {
    return strpos($branchName, 'hotfix') !== false;
}

function is_release_branch($branchName) {
    return strpos($branchName, 'release') !== false;
}

/**
 * Hotfix and release branches are not checked.
 */
function is_skipped_branch($branchName) {
    return is_hotfix_branch($branchName) || is_release_branch($branchName);
}

function validate_clover_file($cloverFile) {
    if (!file_exists($cloverFile)) {
        throw new InvalidArgumentException('Invalid clover file provided');
    }
}

function validate_percentage_param($percentage) {
    if (!$percentage) {
        throw new InvalidArgumentException('An integer checked percentage must be given as second parameter');
    }
}

/**
 * @SuppressWarnings(PHPMD.DevelopmentCodeFragment)
 */
function validate_pull_request_coverage($totalElements, $checkedElements, $percentage) {
    $coverage = ($checkedElements / $totalElements) * 100;

    if ($coverage >= $percentage) {
        print_r('Code coverage is ' . $coverage);
        print_r(' -> Pull Request OK');
        return;
    }

    print_r('Code coverage is ' . round($coverage, 2) . '%, which is below the accepted ' . $percentage . '%');
    print_r(' -> Pull Request Rejected');

    throw new Exception('Code coverage is ' . round($coverage, 2) . '%, which is below the accepted ' . $percentage . '%');
}

/**
 * @SuppressWarnings(PHPMD.DevelopmentCodeFragment)
 */
function execute($argv) {
    $branchName       = $argv[3];
    $cloverFile       = $argv[1];
    $percentage       = min(100, max(0, (int) $argv[2]));
    $pullRequestFiles = parse_pull_request_files($argv);

    if (is_skipped_branch($branchName)) {
        print_r('Branch ' . $branchName . ' is not checked (hotfix or release)' . PHP_EOL);
        return;
    }

    validate_clover_file($cloverFile);
    validate_percentage_param($percentage);

    if (count($pullRequestFiles) === 0) {
        print_r('Pull request does not contain testable files');
        return;
    }

    $elements        = get_elements($cloverFile, $pullRequestFiles, dirname(__DIR__));
    $totalElements   = $elements['totalElements'];
    $checkedElements = $elements['checkedElements'];

    if ($totalElements == 0) {
        print_r('Changed PHP files have no executable code to cover' . PHP_EOL);
        return;
    }

    // An executable file without any covered element is 0%, below any accepted minimum.
    validate_pull_request_coverage($totalElements, $checkedElements, $percentage);
}

execute($argv);
