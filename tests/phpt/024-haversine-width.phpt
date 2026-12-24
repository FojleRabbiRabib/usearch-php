--TEST--
Haversine reads a latitude and a longitude from every vector, so it needs two scalars per vector
--FILE--
<?php

use Usearch\Index;
use Usearch\Metric;

function attempt(string $label, callable $call): void
{
    try {
        $result = $call();
        echo "$label: ", is_scalar($result) || $result === null ? var_export($result, true) : 'ok', "\n";
    } catch (Throwable $e) {
        echo "$label: ", get_class($e), ': ', $e->getMessage(), "\n";
    }
}

echo "-- the constructor\n";
attempt('one dimension', static fn () => new Index(['metric' => Metric::Haversine, 'dimensions' => 1]));
attempt('three dimensions', static fn () => (new Index(['metric' => Metric::Haversine, 'dimensions' => 3]))->dimensions());

echo "-- no dimensions given: the width is two, and distances are real\n";
$geo = new Index(['metric' => Metric::Haversine]);
$geo->add(1, [10.0, 20.0]);
$geo->add(2, [-30.0, 45.0]);
echo 'dimensions: ', $geo->dimensions(), "\n";
$found = $geo->search([10.0, 20.0], 2);
echo 'nearest: ', $found[0]['key'], ', exact: ', var_export($found[0]['distance'] < 1e-6, true), "\n";
echo 'next is farther: ', var_export($found[1]['distance'] > 0.1, true), "\n";

echo "-- a narrower index cannot be switched to Haversine\n";
$narrow = new Index(['dimensions' => 1, 'metric' => Metric::L2sq]);
$narrow->add(1, [0.5]);
attempt('changeMetric', static fn () => $narrow->changeMetric(Metric::Haversine));

echo "-- exactSearch over one-scalar vectors\n";
attempt('exactSearch', static fn () => (new Index(['dimensions' => 2]))->exactSearch([[1.0], [2.0]], [1.0], Metric::Haversine));

echo "-- a file that names Haversine for one-scalar vectors\n";
$single = new Index(['dimensions' => 1, 'metric' => Metric::Cosine]);
$single->add(1, [0.5]);
$bytes = $single->saveBuffer();
$dense = 8 + 1 * 4;
$bytes[$dense + 13] = 'h';
foreach (['loadBuffer', 'viewBuffer'] as $entrance) {
    attempt($entrance, static fn () => (new Index(['dimensions' => 1]))->$entrance($bytes));
}
?>
--EXPECTF--
-- the constructor
one dimension: ValueError: haversine needs at least 2 dimensions (latitude and longitude)
three dimensions: 3
-- no dimensions given: the width is two, and distances are real
dimensions: 2
nearest: 1, exact: true
next is farther: true
-- a narrower index cannot be switched to Haversine
changeMetric: ValueError: haversine needs at least 2 dimensions (latitude and longitude)
-- exactSearch over one-scalar vectors
exactSearch: ValueError: haversine needs at least 2 dimensions (latitude and longitude)
-- a file that names Haversine for one-scalar vectors
loadBuffer: Usearch\Exception: Index metric needs at least 2 dimensions
viewBuffer: Usearch\Exception: Index metric needs at least 2 dimensions
