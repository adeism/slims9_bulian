#!/usr/bin/env php
<?php
/**
 * Copy the Commands service into the chatbot's bundled fallback.
 *
 * `plugins/chatbot/Support/vendor/CliAnything.php` must stay byte-identical to
 * `plugins/Commands/Support/CliAnything.php`: the chatbot suite asserts it, and
 * a stale copy means the tested behaviour is not the shipped behaviour.
 *
 *   php plugins/Commands/sync-vendor.php
 *
 * @license GPLv3
 */

$root = dirname(__DIR__, 2);
$source = $root . '/plugins/Commands/Support/CliAnything.php';
$target = $root . '/plugins/chatbot/Support/vendor/CliAnything.php';

if (!is_file($source)) {
    fwrite(STDERR, "Missing source: $source\n");
    exit(1);
}

if (!is_dir(dirname($target))) {
    fwrite(STDERR, "Missing target directory: " . dirname($target) . "\n");
    exit(1);
}

$before = sha1_file($target);
copy($source, $target);
$after = sha1_file($target);

printf(
    "%s\n  %s\n  from %s\n  to   %s\n",
    $before === $after ? 'Already in sync.' : 'Copied.',
    $after,
    $source,
    $target
);
