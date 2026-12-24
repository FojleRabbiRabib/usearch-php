--TEST--
A damaged index graph is refused before it is used; empty metadata and unservable capacity raise instead of ending the process
--FILE--
<?php

use Usearch\Exception;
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

/* Locate every part of the serialized graph by reading the file, so a change of layout or of the seeded
 * graph shows up as a moved fixture, not as a test that quietly stops testing. The graph follows the
 * vector matrix (two u32 sizes and one row per vector) and the 64-byte dense header: five u64 header
 * fields, one i16 level per node, then the node records (u64 key, i16 level, then a counted slot list
 * per level, level 0 being connectivity_base wide). */
[$rows, $columns] = array_values(unpack('V2', $good));
$dense = 8 + $rows * $columns;
$graph = $dense + 64;
$h = array_values(unpack('P5', $good, $graph));
[$size, $connectivity, $connectivityBase, $maxLevel, $entry] = $h;
$levels = [];
foreach (unpack('v' . $size, $good, $graph + 40) as $level) {
    $levels[] = $level;
}
$nodeAt = [];
$cursor = $graph + 40 + 2 * $size;
foreach ($levels as $slot => $level) {
    $nodeAt[$slot] = $cursor;
    $cursor += 10 + 4 + 4 * $connectivityBase + $level * (4 + 4 * $connectivity);
}
if ($rows !== 200 || $size !== 200 || $connectivity !== 8 || $connectivityBase !== 16 || $cursor !== strlen($good)
    || $levels[$entry] !== $maxLevel || $maxLevel < 1) {
    echo "FIXTURE MOVED: rows $rows, size $size, connectivity $connectivity/$connectivityBase, end $cursor of ", strlen($good), "\n";
    return;
}
$upper = null;   // a node that has level-1 neighbours
$bottom = null;  // a node that only exists at level 0
foreach ($levels as $slot => $level) {
    if ($upper === null && $level >= 1 && unpack('V', $good, $nodeAt[$slot] + 14 + 4 * $connectivityBase)[1] > 0) {
        $upper = $slot;
    }
    if ($bottom === null && $level === 0) {
        $bottom = $slot;
    }
}

function put(string $bytes, int $at, string $format, int $value): string
{
    return substr_replace($bytes, pack($format, $value), $at, strlen(pack($format, $value)));
}

$cases = [
    'size differs from the vectors' => put($good, $graph, 'P', $size + 1),
    'connectivity too small' => put($good, $graph + 8, 'P', 1),
    'base connectivity below connectivity' => put($good, $graph + 16, 'P', 4),
    'top level out of range' => put($good, $graph + 24, 'P', 40000),
    'entry point past the nodes' => put($good, $graph + 32, 'P', $size),
    'entry point below the top level' => put($good, $graph + 32, 'P', $bottom),
    'negative node level' => put($good, $graph + 40 + 2 * $bottom, 'v', 0xFFFF),
    'node records longer than the file' => put($good, $graph + 16, 'P', 1 << 20),
    'record level disagrees with the table' => put($good, $nodeAt[83] + 8, 'v', 0x9200),
    'neighbour list longer than its record' => put($good, $nodeAt[0] + 10, 'V', 17),
    'neighbour past the nodes' => put($good, $nodeAt[0] + 14, 'V', $size),
    'neighbour missing the upper level' => put($good, $nodeAt[$upper] + 18 + 4 * $connectivityBase, 'V', $bottom),
    'node level above any real index' => put($good, $graph + 40 + 2 * $bottom, 'v', 256),
    'node level at the signed limit' => put($good, $graph + 40 + 2 * $bottom, 'v', 32767),
    'another format version' => put($good, $dense + 7, 'v', 9),
    'another key type' => put($good, $dense + 15, 'C', 11),
    'another slot type' => put($good, $dense + 16, 'C', 11),
    'multi flag that is not a bool' => put($good, $dense + 41, 'C', 2),
    'multi flag with the high bit set' => put($good, $dense + 41, 'C', 0x80),
    'metric without an implementation for the scalar kind' => put(
        put(put($good, $dense + 13, 'C', ord('h')), $dense + 14, 'C', 23),
        $dense + 33,
        'P',
        64
    ),
    'metric byte that names no metric' => put($good, $dense + 13, 'C', ord('z')),
];

$path = tempnam(sys_get_temp_dir(), 'usearch-contain-');
$entrances = [
    'load' => static fn (Index $i, string $bytes) => $i->load($path),
    'view' => static fn (Index $i, string $bytes) => $i->view($path),
    'loadBuffer' => static fn (Index $i, string $bytes) => $i->loadBuffer($bytes),
    'viewBuffer' => static fn (Index $i, string $bytes) => $i->viewBuffer($bytes),
];
try {
    echo "-- the intact file restores through every entrance\n";
    file_put_contents($path, $good);
    foreach ($entrances as $name => $restore) {
        $index = new Index($options);
        $restore($index, $good);
        echo "$name: ", $index->size(), " ", count($index->search(array_fill(0, 16, 0.5), 3)), "\n";
    }

    foreach ($cases as $label => $bad) {
        echo "-- $label\n";
        file_put_contents($path, $bad);
        foreach ($entrances as $name => $restore) {
            $index = new Index($options);
            $index->loadBuffer($good);
            try {
                $restore($index, $bad);
                echo "$name: accepted\n";
            } catch (Exception $e) {
                echo "$name: ", $e->getMessage(), "\n";
            }
            if ($index->size() !== 200 || count($index->search(array_fill(0, 16, 0.5), 3)) !== 3) {
                echo "$name: the previous index was damaged\n";
            }
        }
    }
} finally {
    unlink($path);
}

echo "-- an index without vectors that claims zero dimensions\n";
$none = (new Index($options))->saveBuffer();
/* No vector rows, so the dense header follows the two sizes. A row width of zero agrees with zero
 * dimensions, which is what made this file consistent enough to be accepted before. */
$none = put(put($none, 4, 'V', 0), 8 + 33, 'P', 0);
foreach (['loadBuffer', 'viewBuffer'] as $name) {
    try {
        (new Index($options))->$name($none);
        echo "$name: accepted\n";
    } catch (Exception $e) {
        echo "$name: ", $e->getMessage(), "\n";
    }
}

echo "-- metadata refuses a multi flag that is not a bool\n";
foreach ([2, 6, 0x80] as $flag) {
    $bad = put($good, $dense + 41, 'C', $flag);
    $meta = tempnam(sys_get_temp_dir(), 'usearch-meta-');
    file_put_contents($meta, $bad);
    foreach (['metadata' => $meta, 'metadataBuffer' => $bad] as $name => $input) {
        try {
            Index::$name($input);
            echo "$name: accepted\n";
        } catch (Exception $e) {
            echo "$name: ", $e->getMessage(), "\n";
        }
    }
    unlink($meta);
}
var_dump(Index::metadataBuffer($good)['multi']);

/* Kinds 5, 8, 9 under version 2.9 are the old numbering of the current ones. */
$old = substr_replace(substr_replace($good, pack('v', 9), $dense + 9, 2), "\x05\x08\x09", $dense + 14, 3);
$meta = tempnam(sys_get_temp_dir(), 'usearch-meta-');
file_put_contents($meta, $old);
var_dump(Index::metadata($meta)['quantization'] === Index::metadataBuffer($old)['quantization']);
unlink($meta);
foreach ([0, -1] as $dimensions) {
    try {
        Index::metadataBuffer(put($good, $dense + 33, 'P', $dimensions));
        echo "accepted\n";
    } catch (Exception $e) {
        echo $e->getMessage(), "\n";
    }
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
-- the intact file restores through every entrance
load: 200 3
view: 200 3
loadBuffer: 200 3
viewBuffer: 200 3
-- size differs from the vectors
load: Index graph size does not match the number of vectors
view: Index graph size does not match the number of vectors
loadBuffer: Index graph size does not match the number of vectors
viewBuffer: Index graph size does not match the number of vectors
-- connectivity too small
load: Index graph connectivity is invalid
view: Index graph connectivity is invalid
loadBuffer: Index graph connectivity is invalid
viewBuffer: Index graph connectivity is invalid
-- base connectivity below connectivity
load: Index graph connectivity is invalid
view: Index graph connectivity is invalid
loadBuffer: Index graph connectivity is invalid
viewBuffer: Index graph connectivity is invalid
-- top level out of range
load: Index graph entry point is invalid
view: Index graph entry point is invalid
loadBuffer: Index graph entry point is invalid
viewBuffer: Index graph entry point is invalid
-- entry point past the nodes
load: Index graph entry point is invalid
view: Index graph entry point is invalid
loadBuffer: Index graph entry point is invalid
viewBuffer: Index graph entry point is invalid
-- entry point below the top level
load: Index graph entry point is below its top level
view: Index graph entry point is below its top level
loadBuffer: Index graph entry point is below its top level
viewBuffer: Index graph entry point is below its top level
-- negative node level
load: Index graph has an invalid node level
view: Index graph has an invalid node level
loadBuffer: Index graph has an invalid node level
viewBuffer: Index graph has an invalid node level
-- node records longer than the file
load: Index graph node records exceed the available input
view: Index graph node records exceed the available input
loadBuffer: Index graph node records exceed the available input
viewBuffer: Index graph node records exceed the available input
-- record level disagrees with the table
load: Index graph node level does not match its record
view: Index graph node level does not match its record
loadBuffer: Index graph node level does not match its record
viewBuffer: Index graph node level does not match its record
-- neighbour list longer than its record
load: Index graph neighbour list is longer than its record
view: Index graph neighbour list is longer than its record
loadBuffer: Index graph neighbour list is longer than its record
viewBuffer: Index graph neighbour list is longer than its record
-- neighbour past the nodes
load: Index graph links to a missing node or level
view: Index graph links to a missing node or level
loadBuffer: Index graph links to a missing node or level
viewBuffer: Index graph links to a missing node or level
-- neighbour missing the upper level
load: Index graph links to a missing node or level
view: Index graph links to a missing node or level
loadBuffer: Index graph links to a missing node or level
viewBuffer: Index graph links to a missing node or level
-- node level above any real index
load: Index graph has an invalid node level
view: Index graph has an invalid node level
loadBuffer: Index graph has an invalid node level
viewBuffer: Index graph has an invalid node level
-- node level at the signed limit
load: Index graph has an invalid node level
view: Index graph has an invalid node level
loadBuffer: Index graph has an invalid node level
viewBuffer: Index graph has an invalid node level
-- another format version
load: File format may be different, please rebuild
view: File format may be different, please rebuild
loadBuffer: File format may be different, please rebuild
viewBuffer: File format may be different, please rebuild
-- another key type
load: Key type doesn't match, consider rebuilding
view: Key type doesn't match, consider rebuilding
loadBuffer: Key type doesn't match, consider rebuilding
viewBuffer: Key type doesn't match, consider rebuilding
-- another slot type
load: Slot type doesn't match, consider rebuilding
view: Slot type doesn't match, consider rebuilding
loadBuffer: Slot type doesn't match, consider rebuilding
viewBuffer: Slot type doesn't match, consider rebuilding
-- multi flag that is not a bool
load: Index metadata has an invalid multi flag
view: Index metadata has an invalid multi flag
loadBuffer: Index metadata has an invalid multi flag
viewBuffer: Index metadata has an invalid multi flag
-- multi flag with the high bit set
load: Index metadata has an invalid multi flag
view: Index metadata has an invalid multi flag
loadBuffer: Index metadata has an invalid multi flag
viewBuffer: Index metadata has an invalid multi flag
-- metric without an implementation for the scalar kind
load: Index metric does not support its scalar kind
view: Index metric does not support its scalar kind
loadBuffer: Index metric does not support its scalar kind
viewBuffer: Index metric does not support its scalar kind
-- metric byte that names no metric
load: Index metric does not support its scalar kind
view: Index metric does not support its scalar kind
loadBuffer: Index metric does not support its scalar kind
viewBuffer: Index metric does not support its scalar kind
-- an index without vectors that claims zero dimensions
loadBuffer: Index metadata has invalid vector dimensions or scalar kind
viewBuffer: Index metadata has invalid vector dimensions or scalar kind
-- metadata refuses a multi flag that is not a bool
metadata: Index metadata has an invalid multi flag
metadataBuffer: Index metadata has an invalid multi flag
metadata: Index metadata has an invalid multi flag
metadataBuffer: Index metadata has an invalid multi flag
metadata: Index metadata has an invalid multi flag
metadataBuffer: Index metadata has an invalid multi flag
bool(false)
bool(true)
Index metadata has invalid vector dimensions or scalar kind
Index metadata has invalid vector dimensions or scalar kind
-- an empty buffer has no metadata
Usearch\Exception: cannot read metadata from an empty buffer
int(16)
-- a capacity the allocator cannot serve raises instead of ending the process
Usearch\Exception: Out of memory!
bool(true)
Usearch\Exception: Out of memory!
bool(true)
