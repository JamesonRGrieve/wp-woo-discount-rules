<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WooDiscountRules\Read;

final class ReadTest extends TestCase
{
    public function testOnlyTextIsAString(): void
    {
        self::assertSame('a', Read::string('a'));
        self::assertNull(Read::string(7));
    }

    public function testAScalarIsReadAsText(): void
    {
        self::assertSame('7', Read::scalar(7));
        self::assertSame('1', Read::scalar(true));
        self::assertNull(Read::scalar(['a']));
        self::assertNull(Read::scalar(null));
    }

    public function testOnlyAnIntegerIsWhole(): void
    {
        self::assertSame(7, Read::whole(7));
        self::assertNull(Read::whole('7'));
    }

    public function testANumberOrItsTextIsReadWhole(): void
    {
        self::assertSame(7, Read::int('7'));
        self::assertSame(7, Read::int(7.9));
        self::assertSame(0, Read::int('a'));
        self::assertSame(0, Read::int(null));
    }

    public function testOnlyANumberIsAFloat(): void
    {
        self::assertSame(2.0, Read::float(2));
        self::assertSame(1.5, Read::float(1.5));
        self::assertNull(Read::float('1.5'));
    }

    public function testAnythingButAnArrayIsEmpty(): void
    {
        self::assertSame(['a' => 1], Read::array(['a' => 1]));
        self::assertSame([], Read::array('a'));
    }

    public function testOnlyIntegersAreKept(): void
    {
        self::assertSame(['a' => 1, 3 => 0], Read::ints(['a' => 1, 'b' => '2', 3 => 0]));
        self::assertSame([], Read::ints('a'));
    }

    public function testOnlyTextsAreKept(): void
    {
        self::assertSame(['a' => 'x', 3 => ''], Read::strings(['a' => 'x', 'b' => 2, 3 => '']));
        self::assertSame([], Read::strings('a'));
    }

    public function testOnlyRowsAreKept(): void
    {
        self::assertSame(['a' => ['b' => 1], 3 => []], Read::rows(['a' => ['b' => 1], 'c' => 'd', 3 => []]));
        self::assertSame([], Read::rows('a'));
    }
}
