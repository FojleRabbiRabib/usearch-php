<?php

/**
 * tests/quality/graph-fuzz.php — damaged-file gate for usearch-php.
 *
 * Mutates a valid saved index from its dense header to its last byte (graph header, node levels and
 * node records, plus the metric, scalar and dimension fields), then restores each mutant through
 * load() and view() in a child process. A mutant may be accepted or refused with Usearch\Exception;
 * the child must never be killed by a signal or abort. Accepted mutants are searched, read, extended
 * and shrunk before the child exits, so an out-of-bounds read that only shows on use still counts.
 *
 * A second pass writes every metric against every scalar kind into the dense header, because random
 * edits almost never land on those two bytes.
 *
 * Usage: php -n -d extension=modules/usearch.so tests/quality/graph-fuzz.php [modules/usearch.so]
 *
 * The gate also requires that the graph check actually refused a share of the mutants, so a build
 * without the check cannot pass by being lucky.
 *
 * Copyright 2026 Fojle Rabbi (Rabib)
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

use Usearch\Index;
use Usearch\Metric;

const SEEDS = [11, 23, 47];
const MUTANTS_PER_SEED = 400;
const MIN_REFUSED_BY_GRAPH_CHECK = 150;
// Serialized metric kinds (a letter each) and scalar kinds with their width in bits.
const METRIC_CODES = ['i', 'c', 'e', 'p', 'h', 'd', 'b', 't', 's', 'j'];
const SCALAR_BITS = [1 => 1, 4 => 16, 5 => 8, 6 => 8, 7 => 8, 8 => 8, 10 => 64, 11 => 32, 12 => 16, 17 => 8, 23 => 8];
const CHILD_ADDRESS_SPACE_KB = 4000000;
const CHILD_SECONDS = 30.0;

/** @return array{string, int} the saved index bytes and the offset of its dense header */
function buildBase(int $seed): array
{
    mt_srand($seed);
    $index = new Index(['dimensions' => 16, 'metric' => Metric::Cosine, 'connectivity' => 8]);
    for ($key = 1; $key <= 200; ++$key) {
        $vector = [];
        for ($d = 0; $d < 16; ++$d) {
            $vector[] = mt_rand(0, 1000) / 1000.0;
        }
        $index->add($key, $vector);
    }
    for ($key = 5; $key <= 200; $key += 17) {
        $index->remove($key);
    }
    return [$index->saveBuffer(), 8 + 200 * 64];
}

/** Child mode: restore one file, then use the index if it was accepted. */
function child(string $mode, string $path, int $dimensions): int
{
    try {
        try {
            // metadata() reads the same header without the restore checks.
            if (!is_bool(Index::metadata($path)['multi'])) {
                throw new LogicException('metadata() returned a multi flag that is not a bool');
            }
        } catch (Usearch\Exception) {
            // A refusal is fine; the restore below is judged on its own.
        }
        $index = new Index(['dimensions' => 16, 'metric' => Metric::Cosine, 'connectivity' => 8]);
        $mode === 'view' ? $index->view($path) : $index->load($path);
        $query = array_fill(0, $dimensions, 0.5);
        $index->search($query, 5);
        $index->get(1);
        $index->contains(7);
        $index->count(9);
        if ($mode === 'load') {
            $index->add(900001, $query);
            $index->remove(2);
            $index->search($query, 5);
        }
        echo "OK\n";
    } catch (Usearch\Exception $e) {
        echo 'REFUSED ', $e->getMessage(), "\n";
    } catch (Throwable $e) {
        echo 'OTHER ', get_class($e), ': ', $e->getMessage(), "\n";
    }
    return 0;
}

/** @return array{string, int|null} the child's first output line and the signal that ended it, if any */
function runChild(string $module, string $mode, string $path, int $dimensions): array
{
    // A hostile file must not take the machine with it: no core dump into the working tree, and a
    // cap on address space so an absurd allocation fails instead of swallowing memory.
    $command = ['/bin/sh', '-c', 'ulimit -c 0; ulimit -v ' . CHILD_ADDRESS_SPACE_KB . '; exec "$@"', 'sh', PHP_BINARY];
    $command = [...$command, '-n', '-d', 'extension=' . $module, __FILE__];
    $command = [...$command, '--child', $mode, $path, (string) $dimensions];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname($path));
    if (!is_resource($process)) {
        fwrite(STDERR, "FAIL: could not start a child process\n");
        exit(1);
    }
    $deadline = microtime(true) + CHILD_SECONDS;
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $output = '';
    $errors = '';
    $open = [$pipes[1], $pipes[2]];
    while ($open !== [] && microtime(true) < $deadline) {
        $ready = $open;
        $none = null;
        if (stream_select($ready, $none, $none, 0, 200000) === false) {
            break;
        }
        foreach ($ready as $stream) {
            $chunk = (string) fread($stream, 8192);
            $stream === $pipes[1] ? $output .= $chunk : $errors .= $chunk;
            if (feof($stream)) {
                $open = array_values(array_filter($open, static fn ($candidate) => $candidate !== $stream));
            }
        }
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    // The pipes close before the process is reaped, so wait for it to finish before judging how.
    do {
        $status = proc_get_status($process);
        if ($status['running']) {
            usleep(1000);
        }
    } while ($status['running'] && microtime(true) < $deadline);
    if ($status['running']) {
        proc_terminate($process, 9);
        $status = ['running' => false, 'signaled' => true, 'termsig' => 9, 'exitcode' => -1];
    }
    proc_close($process);
    $signal = $status['signaled'] ? $status['termsig'] : null;
    if ($signal === null && $status['exitcode'] !== 0) {
        $signal = $status['exitcode'];
        $output = trim($errors) . ' ' . $output;
    }
    return [trim(explode("\n", $output, 2)[0]), $signal];
}

/** @return array<int, int> offset => replacement byte */
function mutate(string $bytes, int $from): array
{
    $edits = [];
    $count = mt_rand(1, 8);
    for ($n = 0; $n < $count; ++$n) {
        if (mt_rand(0, 3) === 0) {
            // A whole aligned 32-bit word: the unit the graph is made of.
            $at = $from + 4 * mt_rand(0, intdiv(strlen($bytes) - $from - 4, 4));
            $word = [0, 0xFFFFFFFF, 0x7FFFFFFF, 0x00010000][mt_rand(0, 3)];
            foreach (str_split(pack('V', $word)) as $i => $byte) {
                $edits[$at + $i] = ord($byte);
            }
            continue;
        }
        $edits[mt_rand($from, strlen($bytes) - 1)] = mt_rand(0, 3) === 0 ? 255 : mt_rand(0, 255);
    }
    return $edits;
}

if (($argv[1] ?? '') === '--child') {
    exit(child($argv[2], $argv[3], (int) $argv[4]));
}

// Children run in the temporary directory, so the module has to be named by its absolute path.
$module = realpath($argv[1] ?? 'modules/usearch.so');
if ($module === false) {
    fwrite(STDERR, "FAIL: the extension module to test was not found\n");
    exit(1);
}
$dir = sys_get_temp_dir() . '/usearch-graph-fuzz-' . getmypid();
mkdir($dir);
$path = $dir . '/mutant.usearch';

$state = ['tally' => [], 'crashes' => [], 'refusedByGraph' => 0, 'restores' => 0];

/** Restores one damaged file through both entrances and records how each child ended. */
$check = static function (string $label, string $bytes, int $dimensions) use ($module, $path, &$state): void {
    file_put_contents($path, $bytes);
    foreach (['load', 'view'] as $mode) {
        [$line, $signal] = runChild($module, $mode, $path, $dimensions);
        ++$state['restores'];
        $key = $mode . ' ' . ($signal === null ? preg_replace('/[0-9]+/', 'N', $line) : "KILLED by $signal");
        $state['tally'][$key] = ($state['tally'][$key] ?? 0) + 1;
        if ($signal !== null || str_starts_with($line, 'OTHER') || $line === '') {
            $state['crashes'][] = "$label $mode: $line (signal " . var_export($signal, true) . ')';
        }
        if (str_starts_with($line, 'REFUSED Index graph')) {
            ++$state['refusedByGraph'];
        }
    }
};

foreach (SEEDS as $seed) {
    [$base, $from] = buildBase($seed);
    for ($n = 0; $n < MUTANTS_PER_SEED; ++$n) {
        $edits = mutate($base, $from);
        $mutant = $base;
        foreach ($edits as $at => $value) {
            $mutant[$at] = chr($value);
        }
        $check("seed $seed mutant $n edits " . json_encode($edits), $mutant, 16);
    }
}

// Every metric against every scalar kind, written into the dense header. Random edits almost never
// land on those two bytes, and a pair the core has no distance function for crashes the first search.
// The vector rows are 64 bytes wide, so the dimension count follows from the bits per scalar.
[$base, $from] = buildBase(11);
foreach (METRIC_CODES as $metric) {
    foreach (SCALAR_BITS as $kind => $bits) {
        $dimensions = intdiv(64 * 8, $bits);
        $mutant = substr_replace($base, $metric . chr($kind), $from + 13, 2);
        $mutant = substr_replace($mutant, pack('P', $dimensions), $from + 33, 8);
        $check("metric $metric scalar $kind", $mutant, $dimensions);
    }
}
// The multi byte, which random edits reach about once in a thousand mutants.
foreach ([2, 0x80] as $flag) {
    $check("multi flag $flag", substr_replace($base, chr($flag), $from + 41, 1), 16);
}
unlink($path);
rmdir($dir);

ksort($state['tally']);
echo "GRAPH FUZZ GATE: {$state['restores']} restores of damaged files\n";
foreach ($state['tally'] as $outcome => $count) {
    printf("  %5d  %s\n", $count, $outcome);
}
foreach (array_slice($state['crashes'], 0, 5) as $line) {
    echo "  CRASH $line\n";
}
if ($state['crashes'] !== []) {
    echo "GRAPH FUZZ GATE: FAIL (" . count($state['crashes'])
        . " restores ended the process or raised something other than Usearch\\Exception)\n";
    exit(1);
}
if ($state['refusedByGraph'] < MIN_REFUSED_BY_GRAPH_CHECK) {
    echo "GRAPH FUZZ GATE: FAIL (only {$state['refusedByGraph']} refusals came from the graph check, expected at least "
        . MIN_REFUSED_BY_GRAPH_CHECK . ")\n";
    exit(1);
}
echo "GRAPH FUZZ GATE: PASS ({$state['refusedByGraph']} refused by the graph check, none ended the process)\n";
