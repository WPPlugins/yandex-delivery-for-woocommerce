<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\ValueObject;

/**
 * Injective length-prefixed encoding for ordered identity segments.
 */
final class CanonicalKey
{
    /**
     * @param string[] $segments
     */
    public static function encode(array $segments): string
    {
        $key = '';
        foreach ($segments as $segment) {
            $key .= strlen($segment) . ':' . $segment;
        }

        return $key;
    }
}
