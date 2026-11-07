<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Checkout;

/** Typed checkout data used by the Classic/Blocks transport module. */
interface CheckoutRuntimeContext
{
    /** @return array<string, mixed>|null */
    public function checkoutGroup(): ?array;

    /** @param array<string, mixed> $package
     * @return array<string, mixed>
     */
    public function prepareShippingPackage(array $package, int $instanceId): array;

    public function mapsBrowserKey(): string;
}
