<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security\Input;

/** Validates RFC 6750 bearer-token bytes without rewriting credentials. */
final class DeliveryToken
{
    public static function isValid(string $value): bool
    {
        // Bound the local HTTP header; this is not a provider token-length contract.
        return 8192 >= strlen($value)
            && 1 === preg_match('~\A[A-Za-z0-9._+/\x7E-]+=*\z~D', $value);
    }
}
