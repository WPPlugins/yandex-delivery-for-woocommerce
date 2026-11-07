<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Input;

use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;

/** One immutable provider-neutral input for a WooCommerce shipping package. */
final class CheckoutPackageInput
{
    /** @var PackageScope */
    private $scope;

    /** @var MappedPackage */
    private $package;

    /** @var NormalizedAddress */
    private $destination;

    public function __construct(PackageScope $scope, MappedPackage $package, NormalizedAddress $destination)
    {
        $this->scope       = $scope;
        $this->package     = $package;
        $this->destination = $destination;
    }

    public function getScope(): PackageScope
    {
        return $this->scope;
    }

    public function getPackage(): MappedPackage
    {
        return $this->package;
    }

    /** Package merchandise after discounts and before tax. */
    public function getMerchandiseTotal(): MoneyRUB
    {
        return $this->package->getDiscountedTotal();
    }

    public function getDestination(): NormalizedAddress
    {
        return $this->destination;
    }
}
