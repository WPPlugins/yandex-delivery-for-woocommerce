<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Policy;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

/** Immutable customer price plus a canonical, integer-only audit breakdown. */
final class PricingDecision
{
    private const EVIDENCE_KEYS = [
        'raw_price_minor_units',
        'free_shipping_applied',
        'percentage_markup_basis_points',
        'percentage_markup_minor_units',
        'price_after_percentage_minor_units',
        'fixed_markup_minor_units',
        'price_after_fixed_minor_units',
        'rounding_step_minor_units',
        'rounding_mode',
        'rounded_price_minor_units',
        'minimum_price_minor_units',
        'minimum_applied',
        'price_after_minimum_minor_units',
        'maximum_price_minor_units',
        'maximum_applied',
        'final_price_minor_units',
    ];

    /** @var MoneyRUB */
    private $price;

    /** @var array<string, bool|int|string> */
    private $evidence;

    /** @param array<string, bool|int|string> $evidence */
    public function __construct(MoneyRUB $price, array $evidence)
    {
        if (
            count(self::EVIDENCE_KEYS) !== count($evidence)
            || array_diff(self::EVIDENCE_KEYS, array_keys($evidence))
        ) {
            throw new InvalidArgumentException('Pricing evidence is noncanonical or does not match its final price.');
        }
        $normalized = [];
        foreach (self::EVIDENCE_KEYS as $key) {
            $normalized[ $key ] = $evidence[ $key ];
        }
        $integerKeys = array_values(
            array_diff(
                self::EVIDENCE_KEYS,
                [ 'free_shipping_applied', 'rounding_mode', 'minimum_applied', 'maximum_applied' ],
            ),
        );
        if (
            ! self::nonNegativeIntegers($normalized, $integerKeys)
            || ! is_bool($normalized['free_shipping_applied'])
            || ! is_bool($normalized['minimum_applied'])
            || ! is_bool($normalized['maximum_applied'])
            || ! is_string($normalized['rounding_mode'])
            || ! in_array(
                $normalized['rounding_mode'],
                [ PricingPolicy::ROUND_DOWN, PricingPolicy::ROUND_UP, PricingPolicy::ROUND_NEAREST ],
                true,
            )
            || $price->getMinorUnits() !== $normalized['final_price_minor_units']
        ) {
            throw new InvalidArgumentException('Pricing evidence is noncanonical or does not match its final price.');
        }

        $this->price    = $price;
        $this->evidence = $normalized;
    }

    public function getPrice(): MoneyRUB
    {
        return $this->price;
    }

    /** @return array<string, bool|int|string> */
    public function toEvidence(): array
    {
        return $this->evidence;
    }

    /** @param array<string, mixed> $evidence */
    public static function fromEvidence(MoneyRUB $price, array $evidence): self
    {
        return new self($price, $evidence);
    }

    /**
     * @param array<string, mixed> $evidence
     * @param string[]             $keys
     */
    private static function nonNegativeIntegers(array $evidence, array $keys): bool
    {
        foreach ($keys as $key) {
            if (! isset($evidence[ $key ]) || ! is_int($evidence[ $key ]) || 0 > $evidence[ $key ]) {
                return false;
            }
        }

        return true;
    }
}
