<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Wp;

use wpdb;

/**
 * A lock with a name, which one request at a time can hold; it ends with the request at the latest. MySQL and MariaDB
 * have such locks. WordPress on SQLite only pretends to (its GET_LOCK() locks nothing), so there it is a lock of the
 * operating system on a file beside the database, which is on this machine too. Whoever can't be sure to hold it is
 * refused. The same in every companion plugin that locks, but for its namespace.
 */
final class Lock
{
    private const PAUSE_MICROSECONDS = 20_000;

    /** @var array<string, array{resource, int}> the files this request holds, and how often each */
    private static array $files = [];

    /** @param int $seconds how long to wait for somebody else who has it */
    public static function take(string $name, int $seconds): bool
    {
        global $wpdb;
        if (self::onSqlite()) {
            return self::takeFile($name, $seconds);
        }

        // 0 is somebody else's, null an error; only 1 means it is ours.
        return $wpdb instanceof wpdb && $wpdb->get_var((string) $wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, $seconds)) === '1';
    }

    /** Gives back what take() gave. */
    public static function free(string $name): void
    {
        global $wpdb;
        if (self::onSqlite()) {
            self::freeFile($name);
        } elseif ($wpdb instanceof wpdb) {
            $wpdb->query((string) $wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    private static function onSqlite(): bool
    {
        return defined('DB_ENGINE') && constant('DB_ENGINE') === 'sqlite';
    }

    private static function takeFile(string $name, int $seconds): bool
    {
        if (isset(self::$files[$name])) {
            ++self::$files[$name][1]; // as MySQL does for the same connection

            return true;
        }
        $path = self::path($name);
        if ($path === null) {
            return false;
        }
        $until = microtime(true) + (float) $seconds;
        do {
            $file = fopen($path, 'c');
            if ($file === false) {
                return false;
            }
            if (flock($file, LOCK_EX | LOCK_NB) && self::isStill($file, $path)) {
                self::$files[$name] = [$file, 1];

                return true;
            }
            fclose($file);
            usleep(self::PAUSE_MICROSECONDS);
        } while (microtime(true) < $until);

        return false;
    }

    private static function freeFile(string $name): void
    {
        if (!isset(self::$files[$name]) || --self::$files[$name][1] > 0) {
            return;
        }
        $path = self::path($name);
        if ($path !== null) {
            wp_delete_file($path);
        }
        fclose(self::$files[$name][0]);
        unset(self::$files[$name]);
    }

    private static function path(string $name): ?string
    {
        return defined('FQDB') ? self::beside(constant('FQDB'), $name) : null;
    }

    private static function beside(mixed $database, string $name): ?string
    {
        return is_string($database) && is_file($database) ? $database . '-' . hash('sha256', $name) . '.lock' : null;
    }

    /**
     * Whether the open file is the one at the path: whoever held the lock before deletes the file, and a lock on a
     * deleted file keeps nobody out.
     *
     * @param resource $file
     */
    private static function isStill($file, string $path): bool
    {
        clearstatcache(true, $path);
        $open = fstat($file);

        return $open !== false && is_file($path) && fileinode($path) === $open['ino'];
    }
}
