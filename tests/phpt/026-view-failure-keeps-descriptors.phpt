--TEST--
view() leaves other descriptors open when it fails, and its own is not inherited by child processes
--SKIPIF--
<?php if (!is_dir('/proc/self/fd')) echo 'skip needs /proc/self/fd'; ?>
--FILE--
<?php

use Usearch\Index;

/* Descriptor 0 is the one at risk, so make sure something holds it. */
$held = file_exists('/proc/self/fd/0') ? null : fopen('/dev/null', 'r');

$empty = tempnam(sys_get_temp_dir(), 'usearch-empty-');
$junk = tempnam(sys_get_temp_dir(), 'usearch-junk-');
file_put_contents($junk, str_repeat('x', 500));
register_shutdown_function(static function () use ($empty, $junk): void {
    unlink($empty);
    unlink($junk);
});

$before = readlink('/proc/self/fd/0');
$cases = ['missing' => "$empty.nope", 'directory' => sys_get_temp_dir(), 'empty' => $empty, 'junk' => $junk];
foreach ($cases as $what => $path) {
    try {
        (new Index(['dimensions' => 4]))->view($path);
        echo "$what: viewed\n";
    } catch (Usearch\Exception $e) {
        clearstatcache(true);
        echo "$what: refused, ", @readlink('/proc/self/fd/0') === $before ? 'descriptor kept' : 'DESCRIPTOR CLOSED', "\n";
    }
}

/* A live view keeps its file open; a command the script starts must not get it. */
$source = new Index(['dimensions' => 4]);
$source->add(1, [1.0, 0.0, 0.0, 0.0]);
$source->save($junk);
$viewer = new Index(['dimensions' => 4]);
$viewer->view($junk);
$listing = (string) shell_exec('ls -l /proc/self/fd');
echo 'child inherits the viewed file: ', str_contains($listing, $junk) ? 'yes' : 'no', "\n";
?>
--EXPECTF--
missing: refused, descriptor kept
directory: refused, descriptor kept
empty: refused, descriptor kept
junk: refused, descriptor kept
child inherits the viewed file: no
