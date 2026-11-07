<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Quote\Response;

use DateTimeImmutable;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryQuote;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

/**
 * Normalizes the documented quote success payload into the application result.
 *
 * This is deliberately the only place where the wire decimal is converted to
 * kopecks. Decimal strings are assembled as integer strings so no float can
 * introduce a price or rounding decision.
 */
final class QuoteResponseNormalizer
{
    /** @param array<string, mixed> $payload */
    public function normalize(array $payload, string $identitySeed, DateTimeImmutable $expiresAt): QuoteResponse
    {
        if ('' === $identitySeed) {
            throw new InvalidArgumentException('Quote identity seed is required.');
        }

        $price        = self::pricingTotal(self::required($payload, 'pricing_total'));
        $deliveryDays = self::optionalNonNegativeInt($payload, 'delivery_days');

        return new QuoteResponse(DeliveryQuote::fromPricingTotal($price, $identitySeed, $expiresAt, $deliveryDays));
    }

    /** @param array<string, mixed> $payload
     * @return mixed
     */
    private static function required(array $payload, string $key)
    {
        if (! array_key_exists($key, $payload)) {
            throw new InvalidArgumentException('Required quote field is missing.');
        }

        return $payload[ $key ];
    }

    /** @param mixed $value */
    private static function pricingTotal($value): MoneyRUB
    {
        if (! is_string($value) || ! preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))? RUB$/D', $value, $matches)) {
            throw new InvalidArgumentException('Pricing total must be a canonical RUB decimal.');
        }

        $fraction = isset($matches[2]) ? str_pad($matches[2], 2, '0') : '00';
        $kopecks  = ltrim($matches[1] . $fraction, '0');
        $kopecks  = '' === $kopecks ? '0' : $kopecks;
        $maximum  = (string) PHP_INT_MAX;

        if (
            strlen($kopecks) > strlen($maximum)
            || (strlen($kopecks) === strlen($maximum) && strcmp($kopecks, $maximum) > 0)
        ) {
            throw new InvalidArgumentException('Pricing total exceeds the supported range.');
        }

        return MoneyRUB::fromMinorUnits((int) $kopecks);
    }

    /** @param array<string, mixed> $payload */
    private static function optionalNonNegativeInt(array $payload, string $key): ?int
    {
        if (! array_key_exists($key, $payload)) {
            return null;
        }

        $value = $payload[ $key ];
        if (is_int($value) && 0 <= $value) {
            return $value;
        }
        if (! is_string($value) || ! preg_match('/^(?:0|[1-9][0-9]*)$/D', $value)) {
            throw new InvalidArgumentException('Delivery days must be a non-negative integer.');
        }

        $maximum = (string) PHP_INT_MAX;
        if (
            strlen($value) > strlen($maximum) || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) > 0)
        ) {
            throw new InvalidArgumentException('Delivery days exceed the supported range.');
        }

        return (int) $value;
    }
}
