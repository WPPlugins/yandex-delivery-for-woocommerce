<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security\Contour;

/** Both API contours accept the account from the token or an optional merchant scope. */
final class MerchantIdRequirement
{
    public static function isSatisfied(string $contour, string $merchantId): bool
    {
        $merchantId = trim($merchantId);

        return ContourRegistry::createDefault()->has(strtolower(trim($contour)))
            && 191 >= strlen($merchantId)
            && ! preg_match('/[\x00-\x1F\x7F]/', $merchantId);
    }
}
