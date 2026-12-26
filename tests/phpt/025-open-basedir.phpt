--TEST--
save, load, view and metadata keep to open_basedir as PHP's own file functions do
--FILE--
<?php

use Usearch\Index;

$options = ['dimensions' => 4];
$index = new Index($options);
$index->add(1, [1.0, 0.0, 0.0, 0.0]);
$bytes = $index->saveBuffer();

/* The restriction can only be tightened, so every fixture comes first. The outside file is a
 * tmpfile(): it removes itself, and its open handle shows whether it was rewritten. */
$outside = tmpfile();
fwrite($outside, $bytes);
fflush($outside);
$target = stream_get_meta_data($outside)['uri'];

$dir = sys_get_temp_dir() . '/usearch-basedir-' . getmypid();
mkdir($dir);
mkdir("$dir/sub");
file_put_contents("$dir/inside.usearch", $bytes);
symlink($target, "$dir/link");
symlink(sys_get_temp_dir(), "$dir/out");
symlink("$target.missing", "$dir/dangling");
/* PHP's unlink() follows the outside links and refuses them, so the shell removes the directory,
 * and whatever a failing build wrote through the dangling link, also when the script dies early. */
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($dir) . ' ' . escapeshellarg("$target.missing")));

/* A custom metric saves through its own writer. */
$custom = new Index($options);
$custom->add(1, [1.0, 0.0, 0.0, 0.0]);
$custom->changeMetric(static fn (array $a, array $b): float => abs($a[0] - $b[0]));

ini_set('open_basedir', $dir);
chdir($dir);

function attempt(string $label, callable $call): void
{
    try {
        $call();
        echo "$label: ok\n";
    } catch (Usearch\Exception $e) {
        echo "$label: ", $e->getMessage(), "\n";
    }
}

$paths = [
    'outside' => $target,
    'dot-dot' => "$dir/../" . basename($target),
    'symlink' => "$dir/link",
    'through a symlinked directory' => "$dir/out/" . basename($target),
];
foreach ($paths as $what => $path) {
    echo "-- $what\n";
    $held = new Index($options);
    $held->add(7, [0.0, 1.0, 0.0, 0.0]);
    attempt('save', static fn () => $held->save($path));
    attempt('load', static fn () => $held->load($path));
    attempt('view', static fn () => $held->view($path));
    attempt('metadata', static fn () => Index::metadata($path));
    echo 'index kept: ', $held->contains(7) ? 'yes' : 'no', "\n";
}
echo "-- a symlink to a file that does not exist yet\n";
attempt('save', static fn () => $index->save("$dir/dangling"));
echo "-- a custom metric index\n";
attempt('save outside', static fn () => $custom->save($target));
attempt('save through the dangling link', static fn () => $custom->save("$dir/dangling"));
attempt('save inside', static fn () => $custom->save("$dir/custom.usearch"));

rewind($outside);
echo 'outside file untouched: ', stream_get_contents($outside) === $bytes ? 'yes' : 'no', "\n";
exec('test -e ' . escapeshellarg("$target.missing"), $lines, $absent);
echo 'dangling target created: ', $absent === 0 ? 'yes' : 'no', "\n";

echo "-- an empty path\n";
attempt('metadata', static fn () => Index::metadata(''));

echo "-- inside, absolute and relative\n";
attempt('save new', static fn () => $index->save("$dir/new.usearch"));
attempt('save relative', static fn () => $index->save('sub/relative.usearch'));
attempt('load', static fn () => (new Index($options))->load('inside.usearch'));
attempt('view', static fn () => (new Index($options))->view("$dir/sub/../inside.usearch"));
attempt('metadata', static fn () => Index::metadata('sub/relative.usearch'));
attempt('buffers', static fn () => (new Index($options))->loadBuffer($index->saveBuffer()));
?>
--EXPECTF--
-- outside
save: open_basedir restriction in effect
load: open_basedir restriction in effect
view: open_basedir restriction in effect
metadata: open_basedir restriction in effect
index kept: yes
-- dot-dot
save: open_basedir restriction in effect
load: open_basedir restriction in effect
view: open_basedir restriction in effect
metadata: open_basedir restriction in effect
index kept: yes
-- symlink
save: open_basedir restriction in effect
load: open_basedir restriction in effect
view: open_basedir restriction in effect
metadata: open_basedir restriction in effect
index kept: yes
-- through a symlinked directory
save: open_basedir restriction in effect
load: open_basedir restriction in effect
view: open_basedir restriction in effect
metadata: open_basedir restriction in effect
index kept: yes
-- a symlink to a file that does not exist yet
save: open_basedir restriction in effect
-- a custom metric index
save outside: open_basedir restriction in effect
save through the dangling link: open_basedir restriction in effect
save inside: ok
outside file untouched: yes
dangling target created: no
-- an empty path
metadata: could not resolve the file path
-- inside, absolute and relative
save new: ok
save relative: ok
load: ok
view: ok
metadata: ok
buffers: ok
