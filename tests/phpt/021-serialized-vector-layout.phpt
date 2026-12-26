--TEST--
Serialized vector layout is validated before restoring an index
--FILE--
<?php

use Usearch\Index;
use Usearch\Metric;
use Usearch\Scalar;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$path = tempnam(sys_get_temp_dir(), 'usearch-layout-');
check($path !== false, 'Could not create index fixture');
try {
    $options = ['dimensions' => 5, 'metric' => Metric::L2sq];
    $empty = new Index($options);
    $valid = $empty->saveBuffer();
    $shape = unpack('Lrows/Lwidth', $valid);
    check($shape === ['rows' => 0, 'width' => 20], 'Unexpected empty F32 vector layout');

    // These fixtures have no stored rows. Only the declared width is varied.
    $header = substr($valid, 8);
    $checks = [
        [pack('L2', 0, $shape['width'] - 1) . $header, 'vector row width'],
        [pack('L2', 0, $shape['width'] + 1) . $header, 'vector row width'],
        [substr($valid, 0, 7), 'matrix dimensions'],
        [substr($valid, 0, 8), 'metadata exceeds'],
    ];

    foreach (['load', 'loadBuffer', 'view', 'viewBuffer'] as $method) {
        $pathMethod = $method === 'load' || $method === 'view';
        $restore = static function (Index $index, string $bytes) use ($method, $pathMethod, $path): void {
            if ($pathMethod) {
                check(file_put_contents($path, $bytes) === strlen($bytes), 'Fixture write failed');
            }
            $index->$method($pathMethod ? $path : $bytes);
        };

        $target = new Index($options);
        $target->add(9, [1, 2, 3, 4, 5]);
        foreach ($checks as [$bytes, $reason]) {
            try {
                $restore($target, $bytes);
                throw new RuntimeException("$method accepted an invalid vector layout");
            } catch (Usearch\Exception $error) {
                check(str_contains($error->getMessage(), $reason), "$method reported an unexpected error");
            }
            check($target->get(9) === [1.0, 2.0, 3.0, 4.0, 5.0], "$method replaced the current index");
        }

        $restore($target, $valid);
        check($target->size() === 0 && $target->dimensions() === 5, "$method rejected a valid empty index");
        unset($target);

        $binary = new Index(['dimensions' => 9, 'metric' => Metric::Hamming, 'quantization' => Scalar::B1]);
        $binary->add(1, [1, 0, 0, 0, 0, 0, 0, 0, 1]);
        $target = new Index($options);
        $restore($target, $binary->saveBuffer());
        check($target->size() === 1 && $target->dimensions() === 9, "$method rejected a packed row");
        check($target->get(1) === $binary->get(1), "$method changed the packed row");
        unset($target);
    }

    echo "Serialized vector layout checks passed\n";
} finally {
    unlink($path);
}
?>
--EXPECTF--
Serialized vector layout checks passed
