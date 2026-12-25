<?php

// SPDX-License-Identifier: AGPL-3.0-or-later
// What the plugin uses of WooCommerce that php-stubs/woocommerce-stubs leaves out. For static analysis only.

declare(strict_types=1);

namespace Automattic\WooCommerce\StoreApi\Exceptions;

class RouteException extends \Exception
{
    /** @param array<array-key, mixed> $additional_data */
    public function __construct(string $error_code, string $message, int $http_status_code = 400, array $additional_data = []) {}
}
