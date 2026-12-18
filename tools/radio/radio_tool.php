#!/usr/bin/env php
<?php
// ---------------------------------------------------------------------------
// radio_tool.php — CLI helper for the Sims Radio token library.
// The audio library lives OUTSIDE the web root (~/radio_audio/<token>.mp3)
// with a token -> original-filename map in library.json, so track URLs are
// unguessable and the files are not statically servable.
//
// usage:
//   php radio_tool.php setup [srcdir]   move+rename all *.mp3 from srcdir
//                                       (default: ~/public_html/simsradio/layered)
//   php radio_tool.php add <file.mp3>   add a single track
//   php radio_tool.php list             print token -> original map
// ---------------------------------------------------------------------------
$HOME = __DIR__;
$LIB  = $HOME . '/radio_audio';
$JSON = $LIB . '/library.json';

function lib_load($j) {
    $d = @file_get_contents($j);
    $a = $d ? json_decode($d, true) : null;
    return is_array($a) ? $a : array();
}
function lib_save($j, $lib) {
    file_put_contents($j, json_encode($lib, JSON_PRETTY_PRINT));
}
function token() {
    return substr(hash('sha256', uniqid(mt_rand(), true) . microtime(true) . mt_rand()), 0, 16);
}

$cmd = isset($argv[1]) ? $argv[1] : 'list';
if (!is_dir($LIB)) mkdir($LIB, 0755, true);

if ($cmd === 'list') {
    $lib = lib_load($JSON);
    foreach ($lib as $t => $orig) echo "$t  $orig\n";
    echo count($lib) . " tracks\n";
} elseif ($cmd === 'add' && isset($argv[2])) {
    $src = $argv[2];
    if (!is_file($src)) { fwrite(STDERR, "no such file: $src\n"); exit(1); }
    $lib = lib_load($JSON);
    $t = token();
    rename($src, "$LIB/$t.mp3");
    $lib[$t] = basename($src);
    lib_save($JSON, $lib);
    echo "added $t  <- " . basename($src) . "\n";
} elseif ($cmd === 'setup') {
    $srcdir = isset($argv[2]) ? $argv[2] : $HOME . '/public_html/simsradio/layered';
    if (!is_dir($srcdir)) { fwrite(STDERR, "no such dir: $srcdir\n"); exit(1); }
    $lib = lib_load($JSON);
    $n = 0;
    foreach (glob("$srcdir/*.mp3") as $src) {
        $t = token();
        rename($src, "$LIB/$t.mp3");
        $lib[$t] = basename($src);
        $n++;
    }
    lib_save($JSON, $lib);
    @rmdir($srcdir);
    echo "moved+renamed $n files; library now " . count($lib) . " tracks\n";
} else {
    echo "usage: php radio_tool.php setup [srcdir] | add <file.mp3> | list\n";
    exit(1);
}