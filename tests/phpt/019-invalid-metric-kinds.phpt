--TEST--
Metric kinds are validated before USearch calls while custom callback labels remain valid.
--FILE--
<?php

use Usearch\Index;
use Usearch\Metric;
use Usearch\Scalar;

$invalidKinds = [0, -1, 11, 999];

foreach ($invalidKinds as $kind) {
    try {
        new Index(['dimensions' => 2, 'metric' => $kind]);
        echo "FAIL: constructor accepted {$kind}\n";
    } catch (ValueError) {
        echo "PASS: constructor rejected {$kind}\n";
    }
}

/* Every built-in kind remains valid with a compatible scalar format. */
foreach (range(1, 10) as $kind) {
    $isBinary = $kind >= 7;
    $index = new Index([
        'dimensions' => $isBinary ? 8 : 2,
        'metric' => $kind,
        'quantization' => $isBinary ? Scalar::B1 : Scalar::F32,
    ]);
    $index->changeMetric($kind);
    echo "PASS: built-in kind {$kind}\n";
}

/* Rejected built-in changes leave the active built-in metric untouched. */
$builtIn = new Index(['dimensions' => 2, 'metric' => Metric::L2sq]);
foreach ($invalidKinds as $kind) {
    try {
        $builtIn->changeMetric($kind);
        echo "FAIL: built-in changeMetric accepted {$kind}\n";
    } catch (ValueError) {
        echo "PASS: built-in changeMetric rejected {$kind}\n";
    }

    if ($builtIn->distance([1.0, 2.0], [4.0, 6.0]) !== 25.0) {
        echo "FAIL: built-in metric changed after rejected {$kind}\n";
    } else {
        echo "PASS: built-in metric preserved after {$kind}\n";
    }
}

/* Validation must precede exactSearch's empty-dataset return. */
foreach ($invalidKinds as $kind) {
    try {
        Index::exactSearch([], [1.0], $kind);
        echo "FAIL: exactSearch accepted {$kind}\n";
    } catch (ValueError) {
        echo "PASS: exactSearch rejected {$kind}\n";
    }
}

/* Labels 0..10 describe serialization; the callback remains the active metric. */
$custom = new Index(['dimensions' => 2, 'metric' => Metric::L2sq]);
$custom->add(1, [3.0, 0.0]);
$custom->add(2, [2.0, 2.0]);

$l1 = static function (string $a, string $b): float {
    $x = unpack('g2', $a);
    $y = unpack('g2', $b);
    if ($x === false || $y === false) {
        throw new RuntimeException('invalid packed vector');
    }
    return abs($x[1] - $y[1]) + abs($x[2] - $y[2]);
};
$replacement = static function (string $a, string $b): float {
    return 0.0;
};

foreach (range(0, 10) as $kind) {
    $custom->changeMetric($l1, $kind);
    $rows = $custom->search([0.0, 0.0], 2);

    if (array_column($rows, 'key') !== [1, 2] || array_column($rows, 'distance') !== [3.0, 4.0]) {
        echo "FAIL: custom callback behavior changed for kind {$kind}\n";
    } else {
        echo "PASS: custom callback kind {$kind}\n";
    }
}

/* Invalid callback labels must not replace the installed callback state. */
$custom->changeMetric($l1, 0);
foreach ([-1, 11, 999] as $kind) {
    try {
        $custom->changeMetric($replacement, $kind);
        echo "FAIL: custom metric kind accepted {$kind}\n";
    } catch (ValueError) {
        echo "PASS: custom metric kind rejected {$kind}\n";
    }

    $rows = $custom->search([0.0, 0.0], 2);
    if (array_column($rows, 'distance') !== [3.0, 4.0]) {
        echo "FAIL: custom callback replaced after rejected {$kind}\n";
    } else {
        echo "PASS: custom callback preserved after {$kind}\n";
    }
}
?>
--EXPECTF--
PASS: constructor rejected 0
PASS: constructor rejected -1
PASS: constructor rejected 11
PASS: constructor rejected 999
PASS: built-in kind 1
PASS: built-in kind 2
PASS: built-in kind 3
PASS: built-in kind 4
PASS: built-in kind 5
PASS: built-in kind 6
PASS: built-in kind 7
PASS: built-in kind 8
PASS: built-in kind 9
PASS: built-in kind 10
PASS: built-in changeMetric rejected 0
PASS: built-in metric preserved after 0
PASS: built-in changeMetric rejected -1
PASS: built-in metric preserved after -1
PASS: built-in changeMetric rejected 11
PASS: built-in metric preserved after 11
PASS: built-in changeMetric rejected 999
PASS: built-in metric preserved after 999
PASS: exactSearch rejected 0
PASS: exactSearch rejected -1
PASS: exactSearch rejected 11
PASS: exactSearch rejected 999
PASS: custom callback kind 0
PASS: custom callback kind 1
PASS: custom callback kind 2
PASS: custom callback kind 3
PASS: custom callback kind 4
PASS: custom callback kind 5
PASS: custom callback kind 6
PASS: custom callback kind 7
PASS: custom callback kind 8
PASS: custom callback kind 9
PASS: custom callback kind 10
PASS: custom metric kind rejected -1
PASS: custom callback preserved after -1
PASS: custom metric kind rejected 11
PASS: custom callback preserved after 11
PASS: custom metric kind rejected 999
PASS: custom callback preserved after 999
