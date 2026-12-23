--TEST--
A native C++ failure raises Usearch\Exception instead of ending the process; empty metadata and unservable capacity are refused
--FILE--
<?php

use Usearch\Index;
use Usearch\Metric;

mt_srand(11);
$options = ['dimensions' => 16, 'metric' => Metric::Cosine, 'connectivity' => 8];
$source = new Index($options);
for ($key = 1; $key <= 200; ++$key) {
    $vector = [];
    for ($d = 0; $d < 16; ++$d) {
        $vector[] = mt_rand(0, 1000) / 1000.0;
    }
    $source->add($key, $vector);
}
$good = $source->saveBuffer();

/* One byte of the serialized neighbour graph: the high byte of the level of the node in slot 83. The
 * index still loads; the next insertion walks into that node, the core's assertion throws a C++
 * exception, and the exception must not escape. The offset belongs to this exact build of the file
 * format and the seeded graph, so say so loudly if either moves. */
const DAMAGED_OFFSET = 19795;
if (strlen($good) !== 30064 || $good[DAMAGED_OFFSET] !== "\x00") {
    echo "FIXTURE MOVED: length ", strlen($good), ", byte ", bin2hex($good[DAMAGED_OFFSET] ?? ''), "\n";
    return;
}
$bad = $good;
$bad[DAMAGED_OFFSET] = "\x92";

$path = tempnam(sys_get_temp_dir(), 'usearch-contain-');
try {
    file_put_contents($path, $bad);

    $probe = array_fill(0, 16, 0.5);
    echo "-- an intact index accepts an insertion after load\n";
    $ok = new Index($options);
    $ok->loadBuffer($good);
    $ok->add(100001, $probe);
    var_dump($ok->size());

    echo "-- the damaged one raises a PHP exception, from a file and from a buffer\n";
    $restores = [
        'load' => static fn (Index $i) => $i->load($path),
        'loadBuffer' => static fn (Index $i) => $i->loadBuffer($bad),
    ];
    foreach ($restores as $label => $restore) {
        $damaged = new Index($options);
        $restore($damaged);
        echo "$label: size ", $damaged->size(), "\n";
        try {
            $damaged->add(100001, $probe);
            echo "$label: add accepted\n";
        } catch (Throwable $e) {
            echo "$label: ", get_class($e), ': ', $e->getMessage(), "\n";
        }
    }
    echo "still running\n";
} finally {
    unlink($path);
}

echo "-- an empty buffer has no metadata\n";
try {
    Index::metadataBuffer('');
    echo "accepted\n";
} catch (Throwable $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
var_dump(Index::metadataBuffer($good)['dimensions']);

echo "-- a capacity the allocator cannot serve raises instead of ending the process\n";
foreach ([1 << 56, PHP_INT_MAX] as $capacity) {
    $big = new Index(['dimensions' => 16]);
    try {
        $big->reserve($capacity);
        echo "reserve accepted\n";
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
    var_dump($big->capacity() < 1000000);
}
?>
--EXPECTF--
-- an intact index accepts an insertion after load
int(201)
-- the damaged one raises a PHP exception, from a file and from a buffer
load: size 200
load: Usearch\Exception: Native index failure: Linking to missing level
loadBuffer: size 200
loadBuffer: Usearch\Exception: Native index failure: Linking to missing level
still running
-- an empty buffer has no metadata
Usearch\Exception: cannot read metadata from an empty buffer
int(16)
-- a capacity the allocator cannot serve raises instead of ending the process
Usearch\Exception: Out of memory!
bool(true)
Usearch\Exception: Out of memory!
bool(true)
