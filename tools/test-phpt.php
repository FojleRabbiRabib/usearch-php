#!/usr/bin/env php
<?php

/**
 * PHPT test runner for usearch-php.
 *
 * Copyright 2026 Fojle Rabbi (Rabib)
 * SPDX-License-Identifier: Apache-2.0
 *
 * Executes every *.phpt in tests/phpt/ against a specific PHP binary, checking
 * that the --EXPECTF-- block matches the output exactly. A case whose
 * --SKIPIF-- block prints "skip <reason>" is reported and counted. Usage:
 *
 *   php tools/test-phpt.php [path-to-php-binary]
 *
 * Exits 0 when every case passes, 1 on the first failure.
 */

declare(strict_types=1);

const EXTENSION_FLAG = '-d';
const EXTENSION_LINE = 'extension=%s/usearch.so';

/**
 * @return array<string, string>
 */
function phpt_sections(string $body): array
{
    $sections = [];
    $current = null;
    $lines = preg_split('/\r?\n/', $body);
    if ($lines === false) {
        return $sections;
    }
    foreach ($lines as $line) {
        if (preg_match('/^--[A-Z]+--\s*$/', $line) === 1) {
            $current = trim($line, "- \t");
            $sections[$current] = '';
            continue;
        }
        if ($current !== null) {
            $sections[$current] .= $line . "\n";
        }
    }
    return $sections;
}

/**
 * Runs one section of a case as its own script against the built module.
 *
 * @return array{string, int} the whole output and the exit code
 */
function phpt_run(string $phpBinary, string $moduleDir, string $code): array
{
    $script = tempnam(sys_get_temp_dir(), 'usearch-phpt-');
    if ($script === false) {
        fwrite(STDERR, "FAIL: tempnam failed\n");
        exit(1);
    }
    file_put_contents($script, $code);

    $cmd = array_merge(
        [$phpBinary, '-n', EXTENSION_FLAG, sprintf(EXTENSION_LINE, $moduleDir)],
        array_map('escapeshellarg', [$script])
    );
    /* One process, both results. Running it twice would double every side
     * effect in the case and could pair run 1's output with run 2's exit. */
    $outputLines = [];
    $exitCode = 0;
    exec(implode(' ', $cmd) . ' 2>&1', $outputLines, $exitCode);
    unlink($script);
    return [implode("\n", $outputLines), $exitCode];
}

/**
 * @param string $phpBinary PHP binary to run the cases against.
 */
function main(string $phpBinary): int
{
    $root = dirname(__DIR__);
    $moduleDir = $root . '/modules';
    if (!is_file($moduleDir . '/usearch.so')) {
        fwrite(STDERR, "FAIL: {$moduleDir}/usearch.so not found; build the extension first\n");
        return 1;
    }

    $cases = glob(__DIR__ . '/../tests/phpt/*.phpt');
    if ($cases === false || $cases === []) {
        fwrite(STDERR, "FAIL: no phpt cases found\n");
        return 1;
    }
    sort($cases);

    $passed = 0;
    $failed = 0;
    $skipped = 0;
    foreach ($cases as $case) {
        $raw = file_get_contents($case);
        if ($raw === false) {
            fwrite(STDERR, "FAIL: cannot read {$case}\n");
            return 1;
        }
        $sections = phpt_sections($raw);
        if (!isset($sections['FILE'], $sections['EXPECTF'])) {
            printf("SKIP %-52s missing FILE or EXPECTF section\n", basename($case));
            $skipped++;
            continue;
        }

        if (isset($sections['SKIPIF'])) {
            [$reason, $skipExit] = phpt_run($phpBinary, $moduleDir, $sections['SKIPIF']);
            if ($skipExit === 0 && str_starts_with($reason, 'skip')) {
                printf("SKIP %-52s %s\n", basename($case), trim(substr($reason, 4)));
                $skipped++;
                continue;
            }
            /* A section that prints anything else, or dies, must not hide the case. */
            if ($skipExit !== 0 || $reason !== '') {
                $failed++;
                printf("FAIL %-52s (SKIPIF, exit %d)\n%s\n", basename($case), $skipExit, $reason);
                continue;
            }
        }

        [$output, $exitCode] = phpt_run($phpBinary, $moduleDir, $sections['FILE']);

        $expected = rtrim($sections['EXPECTF'], "\n");
        /* The expectation covers the whole output: no multiline anchors, and
         * %s stays within one line as it does in PHP's own runner. */
        $expectedRe = '/^' . strtr(
            preg_quote($expected, '/'),
            [
                '%s' => '[^\r\n]+',
                '%d' => '[+-]?\d+',
                '%i' => '[+-]?\d+',
                '%f' => '[+-]?\d*\.?\d+(?:[Ee][+-]?\d+)?',
                '%e' => "[^\r\n]*",
                '%A' => '.+',
                '%c' => '.',
            ]
        ) . '$/s';

        $ok = preg_match($expectedRe, rtrim($output, "\n")) === 1 && $exitCode === 0;

        if ($ok) {
            $passed++;
            printf("PASS %-52s\n", basename($case));
        } else {
            $failed++;
            printf("FAIL %-52s (exit %d)\n", basename($case), $exitCode);
            echo "--- expected ---\n" . rtrim($expected, "\n") . "\n";
            echo "--- actual ---\n" . rtrim($output, "\n") . "\n";
        }
    }

    printf("\n%d passed, %d failed, %d skipped\n", $passed, $failed, $skipped);
    return $failed === 0 ? 0 : 1;
}

$requestedBinary = $_SERVER['argv'][1] ?? PHP_BINARY;
exit(main(is_string($requestedBinary) ? $requestedBinary : PHP_BINARY));
