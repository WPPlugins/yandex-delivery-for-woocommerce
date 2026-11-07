<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security\Input;

/** Non-transforming text/size gate for opaque identifiers, not an ID alphabet. */
final class PlainTextIdentifier
{
    public static function isValid(string $value, int $maximumLength = 191): bool
    {
        return '' !== trim($value)
            && strlen($value) <= $maximumLength
            && 1 === preg_match('//u', $value)
            && 0 === preg_match('/[\p{Cc}<>]/u', $value);
    }
}
