<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Input;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\WooItemMapper;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;

/** Normalizes the complete Woo package boundary before provider decisions. */
final class WooPackageInputFactory
{
    /** @var WooItemMapper */
    private $items;

    /** @param array<string,string|bool> $physicalFallback */
    public function __construct(
        string $weightUnit = 'kg',
        string $dimensionUnit = 'cm',
        int $priceDecimals = 2,
        array $physicalFallback = [],
        bool $fittingRequired = false,
        bool $partialRefusalRequired = false
    ) {
        $this->items = new WooItemMapper(
            $weightUnit,
            $dimensionUnit,
            $priceDecimals,
            $physicalFallback,
            $fittingRequired,
            $partialRefusalRequired,
        );
    }

    /** @param array<string, mixed> $package */
    public function create(array $package, PackageScope $scope): CheckoutPackageInput
    {
        $destination = $package['destination'] ?? null;
        if (null === $destination) {
            throw new IncompleteCheckoutAddress('The checkout destination address is unavailable.');
        }
        if (! is_array($destination)) {
            throw new InvalidArgumentException('The checkout destination address is unavailable.');
        }

        $address = NormalizedAddress::fromWooDestination($destination);
        $address->assertDomesticRu();

        return new CheckoutPackageInput(
            $scope,
            $this->items->map($package),
            $address,
        );
    }
}
