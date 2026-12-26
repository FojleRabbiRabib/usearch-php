--TEST--
Custom metric persistence requires rebinding and preserves state on failed restore
--FILE--
<?php
use Usearch\Index;
use Usearch\Metric;

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (Usearch\Exception $error) {
        check(str_contains($error->getMessage(), $message), $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected Usearch exception: $message");
}

$metric = static function (string $a, string $b): float {
    $x = unpack('f2', $a);
    $y = unpack('f2', $b);
    return abs($x[1] - $y[1]) + abs($x[2] - $y[2]);
};
$path = tempnam(sys_get_temp_dir(), 'usearch-custom-');
check($path !== false, 'Could not allocate fixture');
try {
    $source = new Index(['dimensions' => 2, 'metric' => Metric::L2sq]);
    $source->add(1, [1, 2]);
    $source->add(2, [4, 6]);
    $source->add(3, [9, 9]);
    $source->remove(3);
    $source->save($path);
    $builtin = $source->saveBuffer();
    check(file_get_contents($path) === $builtin, 'Built-in file and buffer differ');
    foreach ([false, true] as $fromBuffer) {
        $view = new Index(['dimensions' => 2]);
        if ($fromBuffer) {
            $view->viewBuffer(substr($builtin, 0));
        } else {
            $view->view($path);
        }
        check($view->distance([1, 2], [4, 6]) === 25.0, 'Built-in view metric changed');
        rejects(fn () => $view->loadBuffer(''), 'read-only');
        check($view->size() === 2, 'Built-in view lost on rejected reload');
        unset($view);
    }

    foreach (range(0, 10) as $label) {
        $source->changeMetric($metric, $label);
        $source->save($path);
        $buffer = $source->saveBuffer();
        check(file_get_contents($path) === $buffer, "Custom file and buffer differ for label $label");
        check(strlen($buffer) === $source->serializedLength(), 'Serialized length changed');
        check(Index::metadata($path)['metric'] === 0, 'Missing custom file marker');
        check(Index::metadataBuffer($buffer)['metric'] === 0, 'Missing custom buffer marker');
        check($source->search([5, 5], 1)[0]['distance'] === 2.0, 'Saving changed the live metric');

        foreach ([false, true] as $fromBuffer) {
            $target = new Index(['dimensions' => 2]);
            $target->add(99, [0, 0]);
            $target->changeMetric($metric);
            rejects(fn () => $target->loadBuffer(''), 'empty buffer');
            rejects(fn () => $target->loadBuffer('invalid'), '');
            rejects(fn () => $target->load($path . '.absent'), '');
            rejects(fn () => $target->view($path), 'requires a custom metric');
            rejects(fn () => $target->viewBuffer($buffer), 'requires a custom metric');
            check($target->contains(99), 'Failed restore replaced index');
            check($target->distance([1, 2], [4, 6]) === 7.0, 'Failed restore replaced callback');

            if ($fromBuffer) {
                $target->loadBuffer($buffer);
            } else {
                $target->load($path);
            }
            check($target->size() === 2 && !$target->contains(99), 'Successful restore failed to replace index');
            check(Index::metadataBuffer($target->saveBuffer())['metric'] === 0, 'Pending resave lost marker');
            $found = static fn (int $key): bool => $key === 2;
            rejects(fn () => $target->add(4, [11, 11]), 'install it with changeMetric()');
            rejects(fn () => $target->search([5, 5], 1), 'install it with changeMetric()');
            rejects(fn () => $target->filteredSearch([5, 5], $found, 1), 'install it with changeMetric()');
            rejects(fn () => $target->distance([1, 2], [4, 6]), 'install it with changeMetric()');

            $target->changeMetric($metric);
            check($target->distance([1, 2], [4, 6]) === 7.0, 'Reinstalled distance is wrong');
            check($target->search([5, 5], 1)[0]['distance'] === 2.0, 'Reinstalled search is wrong');
            check($target->filteredSearch([5, 5], $found, 1)[0]['distance'] === 2.0, 'Reinstalled filter is wrong');
            $target->add(4, [11, 11]);
            check($target->contains(4), 'Reinstalled metric cannot insert');

            $target->loadBuffer($builtin);
            check($target->distance([1, 2], [4, 6]) === 25.0, 'Built-in replacement retained custom metric');
        }
    }

    $target->changeMetric(new class (WeakReference::create($target)) {
        public function __construct(private WeakReference $index)
        {
        }

        public function __invoke(string $a, string $b): float
        {
            return 123.0;
        }

        public function __destruct()
        {
            check($this->index->get()?->distance([1, 2], [4, 6]) === 25.0, 'Destructor saw stale index state');
        }
    });
    $target->loadBuffer($builtin);

    $pathWithRestore = new class ($target, $builtin, $path) {
        public function __construct(
            private Index $index,
            private string $buffer,
            private string $path,
        ) {
        }

        public function __toString(): string
        {
            $this->index->loadBuffer($this->buffer);
            return $this->path;
        }
    };
    $target->changeMetric($metric);
    $target->save($pathWithRestore);
    check(file_get_contents($path) === $builtin, 'Save did not use the index current after coercion');

    echo "Custom metric persistence checks passed\n";
} finally {
    unlink($path);
}
?>
--EXPECTF--
Custom metric persistence checks passed
