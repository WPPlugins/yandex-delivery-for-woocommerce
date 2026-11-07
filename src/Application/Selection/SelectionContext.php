<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Selection;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\Security\GuardedCheckoutContext;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;

/** Server-derived package and checkout binding for one selection operation. */
final class SelectionContext
{
    /** @var string */
    private $checkoutBindingHash;

    /** @var PackageIdentity */
    private $packageIdentity;

    /** @var string */
    private $packageFingerprint;

    public function __construct(
        string $checkoutBindingHash,
        PackageIdentity $packageIdentity,
        string $packageFingerprint
    ) {
        if ('' === trim($checkoutBindingHash) || '' === trim($packageFingerprint)) {
            throw new InvalidArgumentException('A checkout binding and package fingerprint are required.');
        }

        $this->checkoutBindingHash = $checkoutBindingHash;
        $this->packageIdentity     = $packageIdentity;
        $this->packageFingerprint  = $packageFingerprint;
    }

    public function getPackageIdentity(): PackageIdentity
    {
        return $this->packageIdentity;
    }

    public function getPackageFingerprint(): string
    {
        return $this->packageFingerprint;
    }

    public function isFor(GuardedCheckoutContext $checkout): bool
    {
        return hash_equals($this->checkoutBindingHash, $checkout->getBindingHash());
    }
}
