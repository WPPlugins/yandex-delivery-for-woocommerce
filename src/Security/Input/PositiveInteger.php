<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security\Input;

use InvalidArgumentException;

/** Parses a positive integer without saturating an overflowing decimal string. */
final class PositiveInteger
{
    /** @param mixed $value */
    public static function parse($value): int
    {
        if (is_int($value) && 0 < $value) {
            return $value;
        }
        if (! is_string($value) || ! ctype_digit($value)) {
            throw new InvalidArgumentException('A positive integer is required.');
        }
        $digits = ltrim($value, '0');
        $limit = (string) PHP_INT_MAX;
        if (
            '' === $digits
            || strlen($digits) > strlen($limit)
            || (strlen($digits) === strlen($limit) && 0 < strcmp($digits, $limit))
        ) {
            throw new InvalidArgumentException('The positive integer is out of range.');
        }

        return (int) $digits;
    }
}
