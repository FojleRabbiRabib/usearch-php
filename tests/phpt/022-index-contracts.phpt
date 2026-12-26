--TEST--
Index contracts: one construction, final class, boolean multi, bit-set metrics on B1, custom distance()
--FILE--
<?php

use Usearch\Index;
use Usearch\Metric;
use Usearch\Scalar;

function attempt(string $label, callable $operation): void
{
    try {
        $operation();
        echo "$label: accepted\n";
    } catch (Throwable $e) {
        echo "$label: ", get_class($e), ': ', $e->getMessage(), "\n";
    }
}

echo "-- construction happens once\n";
$idx = new Index(['dimensions' => 2, 'metric' => Metric::L2sq]);
$idx->add(1, [1.0, 2.0]);
attempt('second construct', fn () => $idx->__construct(['dimensions' => 8]));
attempt('second construct, no options', fn () => $idx->__construct());
var_dump($idx->dimensions(), $idx->size(), $idx->distance([1.0, 2.0], [4.0, 6.0]));

echo "-- the class is final\n";
var_dump((new ReflectionClass(Index::class))->isFinal());

echo "-- multi takes a boolean\n";
foreach (['string "false"' => 'false', 'int 1' => 1, 'null' => null, 'true' => true, 'false' => false] as $label => $value) {
    attempt("multi $label", fn () => new Index(['dimensions' => 2, 'multi' => $value]));
}

echo "-- bit-set metrics need B1\n";
$binary = new Index(['dimensions' => 8, 'metric' => Metric::Hamming, 'quantization' => Scalar::B1]);
foreach ([Metric::Jaccard, Metric::Hamming, Metric::Tanimoto, Metric::Sorensen] as $metric) {
    attempt("{$metric->name} default F32", fn () => new Index(['dimensions' => 8, 'metric' => $metric]));
    attempt("{$metric->name} U8 given first", fn () => new Index(['quantization' => Scalar::U8, 'dimensions' => 8, 'metric' => $metric]));
    attempt("{$metric->name} B1", fn () => new Index(['dimensions' => 8, 'metric' => $metric, 'quantization' => Scalar::B1]));
    attempt("{$metric->name} exactSearch", fn () => Index::exactSearch([[1.0, 0.0]], [1.0, 0.0], $metric));
    attempt("{$metric->name} changeMetric on F32", fn () => $idx->changeMetric($metric));
    attempt("{$metric->name} changeMetric on B1", fn () => $binary->changeMetric($metric));
}
var_dump($idx->distance([1.0, 2.0], [4.0, 6.0]));

echo "-- distance() uses the installed callback whatever its label\n";
$l1 = static function (string $a, string $b): float {
    $x = unpack('g2', $a);
    $y = unpack('g2', $b);
    return abs($x[1] - $y[1]) + abs($x[2] - $y[2]);
};
foreach ([Metric::Cosine, Metric::Hamming, Metric::Haversine] as $label) {
    $idx->changeMetric($l1, $label);
    printf("%s label: %s\n", $label->name, $idx->distance([1.0, 2.0], [4.0, 6.0]));
}

echo "-- and refuses re-entry on every storage format\n";
foreach ([Scalar::F32, Scalar::F16, Scalar::I8, Scalar::B1] as $scalar) {
    $inner = new Index(['dimensions' => 8, 'quantization' => $scalar] + ($scalar === Scalar::B1 ? ['metric' => Metric::Hamming] : []));
    $vector = array_fill(0, 8, 0.5);
    $inner->changeMetric(static function (string $a, string $b) use ($inner, $vector): float {
        $inner->distance($vector, $vector);
        return 0.0;
    }, Metric::Cosine);
    attempt($scalar->name, fn () => $inner->distance($vector, $vector));
}
?>
--EXPECTF--
-- construction happens once
second construct: Error: Usearch\Index is already constructed
second construct, no options: Error: Usearch\Index is already constructed
int(2)
int(1)
float(25)
-- the class is final
bool(true)
-- multi takes a boolean
multi string "false": ValueError: multi must be a boolean
multi int 1: ValueError: multi must be a boolean
multi null: ValueError: multi must be a boolean
multi true: accepted
multi false: accepted
-- bit-set metrics need B1
Jaccard default F32: ValueError: Jaccard, Hamming, Tanimoto and Sorensen require Scalar::B1 quantization
Jaccard U8 given first: ValueError: Jaccard, Hamming, Tanimoto and Sorensen require Scalar::B1 quantization
Jaccard B1: accepted
Jaccard exactSearch: ValueError: exactSearch() measures f32 vectors, so Jaccard, Hamming, Tanimoto and Sorensen are not available
Jaccard changeMetric on F32: ValueError: Jaccard, Hamming, Tanimoto and Sorensen require Scalar::B1 quantization
Jaccard changeMetric on B1: accepted
Hamming default F32: ValueError: Jaccard, Hamming, Tanimoto and Sorensen require Scalar::B1 quantization
Hamming U8 given first: ValueError: Jaccard, Hamming, Tanimoto and Sorensen require Scalar::B1 quantization
Hamming B1: accepted
Hamming exactSearch: ValueError: exactSearch() measures f32 vectors, so Jaccard, Hamming, Tanimoto and Sorensen are not available
Hamming changeMetric on F32: ValueError: Jaccard, Hamming, Tanimoto and Sorensen require Scalar::B1 quantization
Hamming changeMetric on B1: accepted
Tanimoto default F32: ValueError: Jaccard, Hamming, Tanimoto and Sorensen require Scalar::B1 quantization
Tanimoto U8 given first: ValueError: Jaccard, Hamming, Tanimoto and Sorensen require Scalar::B1 quantization
Tanimoto B1: accepted
Tanimoto exactSearch: ValueError: exactSearch() measures f32 vectors, so Jaccard, Hamming, Tanimoto and Sorensen are not available
Tanimoto changeMetric on F32: ValueError: Jaccard, Hamming, Tanimoto and Sorensen require Scalar::B1 quantization
Tanimoto changeMetric on B1: accepted
Sorensen default F32: ValueError: Jaccard, Hamming, Tanimoto and Sorensen require Scalar::B1 quantization
Sorensen U8 given first: ValueError: Jaccard, Hamming, Tanimoto and Sorensen require Scalar::B1 quantization
Sorensen B1: accepted
Sorensen exactSearch: ValueError: exactSearch() measures f32 vectors, so Jaccard, Hamming, Tanimoto and Sorensen are not available
Sorensen changeMetric on F32: ValueError: Jaccard, Hamming, Tanimoto and Sorensen require Scalar::B1 quantization
Sorensen changeMetric on B1: accepted
float(25)
-- distance() uses the installed callback whatever its label
Cosine label: 7
Hamming label: 7
Haversine label: 7
-- and refuses re-entry on every storage format
F32: Usearch\Exception: cannot measure inside this index's own custom metric callback
F16: Usearch\Exception: cannot measure inside this index's own custom metric callback
I8: Usearch\Exception: cannot measure inside this index's own custom metric callback
B1: Usearch\Exception: cannot measure inside this index's own custom metric callback
