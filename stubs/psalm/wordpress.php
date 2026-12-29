<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * For Psalm alone, over php-stubs/wordpress-stubs: that package gives these functions' exact types in PHPStan's
 * notation, which Psalm can't read and takes for unknown.
 */

/**
 * @template T of string|array<array-key, mixed>
 *
 * @param T $value
 *
 * @return (T is string ? string : array<array-key, mixed>)
 */
function wp_unslash($value) {}
