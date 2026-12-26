<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Tests\Unit\Wp;

use WooDiscountRules\Wp\Lock;

final class LockTest extends ShopTestCase
{
    private const VISITORS = 6;
    private const TIMES = 20;

    /** Adds one to the number in a file, many times over, with a moment between reading and writing. */
    public static function addUp(string $file, int $lockSeconds): bool
    {
        for ($time = 0; $time < self::TIMES; ++$time) {
            if ($lockSeconds > 0 && !Lock::take('wp_add_up', $lockSeconds)) {
                return false;
            }
            $number = (int) file_get_contents($file);
            usleep(1000);
            file_put_contents($file, (string) ($number + 1));
            if ($lockSeconds > 0) {
                Lock::free('wp_add_up');
            }
        }

        return true;
    }

    public static function tryOnce(string $name): bool
    {
        return Lock::take($name, 0);
    }

    /** @return list<string> */
    private static function files(): array
    {
        return glob(WP_CONTENT_DIR . '/wp.sqlite-*.lock') ?: [];
    }

    public function testNothingIsLostUnderTheLock(): void
    {
        $file = WP_CONTENT_DIR . '/number';
        file_put_contents($file, '0');

        self::assertSame(array_fill(0, self::VISITORS, true), Together::run(self::VISITORS, [self::class, 'addUp'], [$file, 30]));
        self::assertSame((string) (self::VISITORS * self::TIMES), file_get_contents($file));
        self::assertSame([], self::files(), 'and no file is left');
    }

    public function testWithoutTheLockTheSameWorkLosesSome(): void
    {
        $file = WP_CONTENT_DIR . '/number';
        file_put_contents($file, '0');
        Together::run(self::VISITORS, [self::class, 'addUp'], [$file, 0]);

        self::assertLessThan(self::VISITORS * self::TIMES, (int) file_get_contents($file));
    }

    public function testSomebodyElseIsRefusedUntilItIsGivenBackAsOftenAsTaken(): void
    {
        self::assertTrue(Lock::take('wp_mine', 0));
        self::assertTrue(Lock::take('wp_mine', 0), 'the same request again');
        self::assertSame([false], Together::run(1, [self::class, 'tryOnce'], ['wp_mine']));
        Lock::free('wp_mine');
        self::assertSame([false], Together::run(1, [self::class, 'tryOnce'], ['wp_mine']));
        self::assertSame([true], Together::run(1, [self::class, 'tryOnce'], ['wp_other']));
        Lock::free('wp_mine');
        self::assertSame([true], Together::run(1, [self::class, 'tryOnce'], ['wp_mine']), 'even of a request that ended without giving it back');
        self::assertSame([true], Together::run(1, [self::class, 'tryOnce'], ['wp_mine']));
    }
}
