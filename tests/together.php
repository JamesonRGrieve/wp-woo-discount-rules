<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/* Run by `Unit/Wp/Together.php` in a process of its own: loads WordPress, says so, and does its part when it is told to. */

require __DIR__ . '/../vendor/autoload.php';

/** @var list<string> $argv */
$content = $argv[1];
require __DIR__ . '/wordpress.php';
add_filter('pre_wp_mail', '__return_true');

/** @var array{callable-string, list<int|string>} $job */
$job = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
echo "ready\n";
fgets(STDIN);
try {
    $answer = $job[0](...$job[1]);
} catch (Throwable $e) {
    $answer = $e->getMessage();
}
echo json_encode($answer, JSON_THROW_ON_ERROR), "\n";
