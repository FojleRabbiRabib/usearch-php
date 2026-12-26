<?php

/**
 * tests/memory/churn.php — Valgrind leak-gate driver for usearch-php.
 *
 * Runs thousands of complete index lifecycles (create, add, search, save,
 * load, view, destroy) plus error paths and vector-marshalling conversions.
 * Valgrind must report 0 definite and 0 indirect leaks for this to pass.
 *
 * Copyright 2026 Fojle Rabbi (Rabib)
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

use Usearch\Index;
use Usearch\Metric;
use Usearch\Scalar;

$tmp = tempnam(sys_get_temp_dir(), 'usearch-churn-');
if ($tmp === false) {
    fwrite(STDERR, "FAIL: tempnam failed\n");
    exit(1);
}

const ITERATIONS = 200;

/* An index whose graph holds one damaged byte, in the record of node 83 of 200. A load refuses it
 * only after those first 83 nodes have been read into the replacement index, so refusing it must
 * free that partial load. */
mt_srand(11);
$damagedOptions = ['dimensions' => 16, 'metric' => Metric::Cosine, 'connectivity' => 8];
$damagedSource = new Index($damagedOptions);
for ($k = 1; $k <= 200; $k++) {
    $row = [];
    for ($d = 0; $d < 16; $d++) {
        $row[] = mt_rand(0, 1000) / 1000.0;
    }
    $damagedSource->add($k, $row);
}
$damagedBytes = $damagedSource->saveBuffer();
/* Node levels, and so every offset after them, differ from one machine to another: locate node 83 by
 * reading the file. The graph follows the vector matrix and the 64-byte dense header: a 40-byte
 * header, one u16 level per node, then the records. */
$fields = static function (string $format, int $offset) use ($damagedBytes): array {
    $values = unpack($format, $damagedBytes, $offset);
    if ($values === false) {
        fwrite(STDERR, "FAIL: the damaged-graph fixture is too short to read\n");
        exit(1);
    }
    return array_values($values);
};
[$rows, $columns] = $fields('V2', 0);
$graph = 8 + $rows * $columns + 64;
[$size, $connectivity, $connectivityBase] = $fields('P3', $graph);
$levels = $fields('v' . $size, $graph + 40);
$record = $graph + 40 + 2 * $size;
for ($slot = 0; $slot < 83; ++$slot) {
    $record += 10 + 4 + 4 * $connectivityBase + $levels[$slot] * (4 + 4 * $connectivity);
}
/* The high byte of the level stored in that record. */
$damagedAt = $record + 9;
if ($rows !== 200 || $size !== 200 || $damagedBytes[$damagedAt] !== "\x00") {
    fwrite(STDERR, "FAIL: the damaged-graph fixture moved (length " . strlen($damagedBytes) . ")\n");
    exit(1);
}
$damagedBytes[$damagedAt] = "\x92";
unset($damagedSource, $row, $levels, $fields);

for ($i = 0; $i < ITERATIONS; $i++) {
    $idx = new Index([
        'dimensions' => 8,
        'metric' => Metric::Cosine,
        'quantization' => Scalar::F32,
        'connectivity' => 16,
        'expansionAdd' => 32,
        'expansionSearch' => 16,
    ]);

    /* Add a small batch. */
    for ($k = 0; $k < 10; $k++) {
        $vec = array_fill(0, 8, (float) ($k + $i * 0.01));
        $idx->add($k, $vec);
    }

    /* Search with array and packed forms. */
    $query = array_fill(0, 8, 1.0);
    $idx->search($query, 5);

    $packed = pack('f8', 1.0, 1.0, 1.0, 1.0, 1.0, 1.0, 1.0, 1.0);
    $idx->search($packed, 5);

    /* Exact fetch. */
    $idx->get(0);
    $idx->get(999); /* absent */

    /* Save and reload. */
    $idx->save($tmp);
    $reloaded = new Index(['dimensions' => 8]);
    $reloaded->load($tmp);
    $reloaded->search($query, 3);
    unset($reloaded);

    /* View and search. */
    $view = new Index(['dimensions' => 8]);
    $view->view($tmp);
    $view->search($query, 3);
    unset($view);

    /* Error path churn: must not leak temporary buffers. */
    try {
        $idx->add(99, [1.0, 2.0]); /* dimension mismatch */
    } catch (\ValueError $e) {
    }

    try {
        new Index(['dimensions' => 0]);
    } catch (\ValueError $e) {
    }

    try {
        $idx->search($query, 0); /* non-positive count */
    } catch (\ValueError $e) {
    }

    /* Oversized k clamps to size; the allocation path must stay clean. */
    $idx->search($query, PHP_INT_MAX);

    /* Non-finite components round-trip through the marshalling buffers. */
    $nan = new Index(['dimensions' => 3]);
    $nan->add(1, [NAN, INF, -INF]);
    $nan->get(1);
    $nan->distance([NAN, 0.0, 0.0], [1.0, 1.0, 1.0]);
    unset($nan);

    /* Multi-key groups: add, count, rename, remove. */
    $multi = new Index(['dimensions' => 3, 'multi' => true]);
    $multi->add(5, [1.0, 0.0, 0.0]);
    $multi->add(5, [0.0, 1.0, 0.0]);
    $multi->count(5);
    $multi->rename(5, 6);
    $multi->remove(6);
    unset($multi);

    /* Corrupt-file paths: every rejection must free its buffers. */
    foreach (['junk', 'empty', 'truncated'] as $kind) {
        $bad = tempnam(sys_get_temp_dir(), 'usearch-bad-');
        if ($kind === 'junk') {
            file_put_contents($bad, "not an index\n");
        } elseif ($kind === 'truncated') {
            copy($tmp, $bad);
            $fh = fopen($bad, 'r+');
            if ($fh === false) {
                fwrite(STDERR, "FAIL: cannot open {$bad}\n");
                exit(1);
            }
            ftruncate($fh, 64);
            fclose($fh);
        }
        foreach (['load', 'view'] as $method) {
            $victim = new Index(['dimensions' => 8]);
            try {
                $victim->$method($bad);
            } catch (\Usearch\Exception $e) {
            }
            unset($victim);
        }
        unlink($bad);
    }

    /* Filtered search: keep, drop, throw, and mutate-from-callback. Every
     * path must free the search buffers and the trampoline state. */
    $idx->filteredSearch($query, fn (int $key): bool => true, 3);
    $idx->filteredSearch($query, fn (int $key): bool => false, 3);
    try {
        $idx->filteredSearch($query, function (int $key): bool {
            throw new \RuntimeException('churn');
        }, 3);
    } catch (\RuntimeException $e) {
    }
    try {
        $idx->filteredSearch($query, function (int $key) use ($idx, $query): bool {
            $idx->add(PHP_INT_MAX - $key, $query);
            return true;
        }, 3);
    } catch (\Usearch\Exception $e) {
    }
    try {
        $idx->filteredSearch($query, fn (int $key): bool => true, 0);
    } catch (\ValueError $e) {
    }

    /* Custom metric: install, measure, throw from the callback, re-enter,
     * and switch back. Each path must free the trampoline strings and the
     * state, and leaving the callable installed until teardown must not
     * leak the state either. Vectors match the index's 8 dimensions. */
    $idx->changeMetric(function (string $a, string $b): float {
        return 0.5;
    });
    $idx->distance($query, $query);
    $idx->search($query, 2);
    try {
        $idx->changeMetric(function (string $a, string $b): float {
            throw new \RuntimeException('churn');
        });
        $idx->distance($query, $query);
    } catch (\RuntimeException $e) {
    }
    try {
        $idx->changeMetric(function (string $a, string $b) use ($idx, $query): float {
            $idx->add(42, $query);
            return 0.5;
        });
        $idx->distance($query, $query);
    } catch (\Usearch\Exception $e) {
    }
    $idx->changeMetric(\Usearch\Metric::L2sq);

    /* Exact brute-force search over caller data: hit, clamp, and rejects.
     * Every path must free the dataset, query, and result buffers. */
    Index::exactSearch([[1.0, 2.0, 3.0], [4.0, 5.0, 6.0]], [1.0, 2.0, 3.0], \Usearch\Metric::L2sq, 5);
    Index::exactSearch([], [1.0, 2.0, 3.0], \Usearch\Metric::L2sq);
    try {
        Index::exactSearch(['k' => [1.0]], [1.0], \Usearch\Metric::L2sq);
    } catch (\ValueError $e) {
    }
    try {
        Index::exactSearch([[1.0], [1.0, 2.0]], [1.0], \Usearch\Metric::L2sq);
    } catch (\ValueError $e) {
    }

    /* A refused second construction must allocate nothing, and neither may
     * the refused option values and metric/storage pairs. */
    try {
        $idx->__construct(['dimensions' => 8]);
    } catch (\Error $e) {
    }
    foreach (
        [
            ['dimensions' => 8, 'multi' => 'false'],
            ['dimensions' => 8, 'metric' => Metric::Hamming],
        ] as $refused
    ) {
        try {
            new Index($refused);
        } catch (\ValueError $e) {
        }
    }
    try {
        $idx->changeMetric(Metric::Sorensen);
    } catch (\ValueError $e) {
    }

    /* A labelled custom metric on quantized storage, measured and re-entered. */
    $half = new Index(['dimensions' => 8, 'quantization' => Scalar::F16]);
    $half->changeMetric(static fn (string $a, string $b): float => 0.5, Metric::Cosine);
    $half->distance($query, $query);
    $half->changeMetric(static function (string $a, string $b) use ($half, $query): float {
        $half->distance($query, $query);
        return 0.5;
    });
    try {
        $half->distance($query, $query);
    } catch (\Usearch\Exception $e) {
    }
    $half->changeMetric(Metric::Cosine);
    unset($half);

    /* An empty index: search returns no rows without allocating a result set. */
    $blank = new Index(['dimensions' => 8]);
    $blank->search($query, 10);
    unset($blank);

    /* Buffer variants: serialize, inspect, reload, view, and corrupt rejects.
     * The buffer view retains its payload on the object, so the churn must
     * show no leak when the viewed object dies before or after its source. */
    $bytes = $idx->saveBuffer();
    Index::metadataBuffer($bytes);
    $fromBuf = new Index(['dimensions' => 3]);
    $fromBuf->loadBuffer($bytes);
    $fromBuf->search($query, 2);
    unset($fromBuf);
    $bufView = new Index(['dimensions' => 3]);
    $bufView->viewBuffer($bytes);
    $bufView->search($query, 2);
    unset($bufView);
    foreach (['junk' => "not an index\n", 'short' => substr($bytes, 0, 16)] as $bad) {
        $victim = new Index(['dimensions' => 3]);
        try {
            $victim->loadBuffer($bad);
        } catch (\Usearch\Exception $e) {
        }
        try {
            $victim->viewBuffer($bad);
        } catch (\Usearch\Exception $e) {
        }
        unset($victim);
    }
    unset($bytes);

    /* A damaged graph is refused on both buffer entrances and the object still frees cleanly. */
    foreach (['loadBuffer', 'viewBuffer'] as $entrance) {
        $damaged = new Index($damagedOptions);
        try {
            $damaged->$entrance($damagedBytes);
            fwrite(STDERR, "FAIL: $entrance accepted a damaged graph\n");
            exit(1);
        } catch (\Usearch\Exception $e) {
            if ($e->getMessage() !== 'Index graph node level does not match its record') {
                fwrite(STDERR, "FAIL: unexpected refusal: " . $e->getMessage() . "\n");
                exit(1);
            }
        }
        unset($damaged);
    }

    unset($idx);
}

@unlink($tmp);
echo "CHURN COMPLETED: " . ITERATIONS . " cycles cleanly executed\n";
