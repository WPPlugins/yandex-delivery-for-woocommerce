<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Checkout;

use InvalidArgumentException;

/** Canonical JSON used for checkout evidence which is later consumed by T341. */
final class CanonicalJson
{
    /** @param mixed $value */
    public static function encode($value): string
    {
        $normalized = self::normalize($value);
        $json       = json_encode(
            $normalized,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
        );
        if (! is_string($json) || JSON_ERROR_NONE !== json_last_error() || ! preg_match('//u', $json)) {
            throw new InvalidArgumentException('Prepared evidence must be valid UTF-8 JSON.');
        }

        return $json;
    }

    /**
     * @param string $json
     * @return array<string, mixed>
     */
    public static function decodeObject(string $json): array
    {
        if ('' === $json || ! preg_match('//u', $json)) {
            throw new InvalidArgumentException('Prepared evidence JSON must be UTF-8.');
        }
        $value = json_decode($json, true);
        if (
            JSON_ERROR_NONE !== json_last_error()
            || ! is_array($value)
            || self::isList($value)
            || ! hash_equals(self::encode($value), $json)
        ) {
            throw new InvalidArgumentException('Prepared evidence JSON is malformed or noncanonical.');
        }

        return $value;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function normalize($value)
    {
        if (null === $value || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            if (is_float($value) && (is_nan($value) || is_infinite($value))) {
                throw new InvalidArgumentException('Prepared evidence cannot contain non-finite numbers.');
            }

            return $value;
        }
        if (! is_array($value)) {
            throw new InvalidArgumentException('Prepared evidence may contain only JSON values.');
        }

        $result = [];
        if (self::isList($value)) {
            foreach ($value as $child) {
                $result[] = self::normalize($child);
            }
            return $result;
        }
        foreach ($value as $key => $child) {
            if (! is_string($key) || ! preg_match('//u', $key)) {
                throw new InvalidArgumentException('Prepared evidence object keys must be UTF-8 strings.');
            }
            $result[ $key ] = self::normalize($child);
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    /** @param array<mixed> $value */
    private static function isList(array $value): bool
    {
        return array_keys($value) === range(0, count($value) - 1);
    }
}
