#!/usr/bin/env php
<?php
// ---------------------------------------------------------------------------
// radio_tool.php — CLI helper for the Sims Radio audio directory.
// Files keep their ORIGINAL names in ~/radio_audio/ (outside the web root).
// Public tokens are md5(filename), computed on the fly by index.php — there
// is no token map to maintain. This tool only moves files in and out.
//
// usage:
//   php radio_tool.php setup [srcdir]        move *.mp3 from srcdir into the
//                                            library (names preserved)
//   php radio_tool.php add <file.mp3>        move one track into the library
//   php radio_tool.php list                  print token -> filename map
//   php radio_tool.php remove <token|name>   move a track out (to ~/radio_removed)
// ---------------------------------------------------------------------------
$HOME = __DIR__;
$LIB  = $HOME . '/radio_audio';
$OUT  = $HOME . '/radio_removed';

if (!is_dir($LIB)) mkdir($LIB, 0755, true);

function names() {
    global $LIB;
    $n = array();
    foreach ((array)glob("$LIB/*.mp3") as $p) $n[] = basename($p);
    sort($n);
    return $n;
}

$cmd = isset($argv[1]) ? $argv[1] : 'list';

if ($cmd === 'list') {
    $ns = names();
    foreach ($ns as $name) echo md5($name) . "  $name\n";
    echo count($ns) . " tracks\n";
} elseif ($cmd === 'add' && isset($argv[2])) {
    $src = $argv[2];
    if (!is_file($src)) { fwrite(STDERR, "no such file: $src\n"); exit(1); }
    $dst = "$LIB/" . basename($src);
    if (is_file($dst)) { fwrite(STDERR, "already in library: " . basename($src) . "\n"); exit(1); }
    rename($src, $dst);
    echo "added " . basename($src) . "  (token " . md5(basename($src)) . ")\n";
} elseif ($cmd === 'setup') {
    $srcdir = isset($argv[2]) ? $argv[2] : $HOME . '/public_html/simsradio/layered';
    if (!is_dir($srcdir)) { fwrite(STDERR, "no such dir: $srcdir\n"); exit(1); }
    $n = $skip = 0;
    foreach ((array)glob("$srcdir/*.mp3") as $src) {
        $dst = "$LIB/" . basename($src);
        if (is_file($dst)) { $skip++; continue; }
        rename($src, $dst);
        $n++;
    }
    @rmdir($srcdir);
    echo "moved $n (skipped $skip duplicates); library now " . count(names()) . " tracks\n";
} elseif ($cmd === 'remove' && isset($argv[2])) {
    $target = $argv[2];
    if (!is_dir($OUT)) mkdir($OUT, 0755, true);
    foreach (names() as $name) {
        if (md5($name) === $target || $name === $target) {
            rename("$LIB/$name", "$OUT/$name");
            echo "removed $name -> radio_removed/\n";
            exit(0);
        }
    }
    fwrite(STDERR, "not found: $target\n");
    exit(1);
} else {
    echo "usage: php radio_tool.php setup [srcdir] | add <file.mp3> | list | remove <token|name>\n";
    exit(1);
}
