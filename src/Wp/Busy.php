<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules\Wp;

use RuntimeException;

/** The use counts of the rules could not be changed, because others were changing them all the time. */
final class Busy extends RuntimeException {}
