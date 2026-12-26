--TEST--
save() raises when the file cannot be written, including when only the last flush fails
--SKIPIF--
<?php if (!file_exists('/dev/full')) echo 'skip needs /dev/full'; ?>
--FILE--
<?php

use Usearch\Index;

/* /dev/full accepts the open and refuses every byte. A small index stays in the stream's buffer
 * until it is closed; a larger one fails while it is still being written. */
function build(int $vectors): Index
{
    $index = new Index(['dimensions' => 16]);
    for ($key = 1; $key <= $vectors; ++$key) {
        $index->add($key, array_fill(0, 16, $key / 1000.0));
    }
    return $index;
}

foreach (['small' => 1, 'large' => 500] as $size => $vectors) {
    foreach (['built-in', 'custom'] as $metric) {
        $index = build($vectors);
        if ($metric === 'custom') {
            $index->changeMetric(static fn (array $a, array $b): float => abs($a[0] - $b[0]));
        }
        try {
            $index->save('/dev/full');
            echo "$size $metric: reported success\n";
        } catch (Usearch\Exception $e) {
            echo "$size $metric: ", $e->getMessage(), "\n";
        }
    }
}
?>
--EXPECTF--
small built-in: No space left on device
small custom: No space left on device
large built-in: No space left on device
large custom: No space left on device
