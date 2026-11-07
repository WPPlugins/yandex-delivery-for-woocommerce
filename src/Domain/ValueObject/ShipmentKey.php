<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\ValueObject;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Security\Input\PositiveInteger;

/**
 * Unique shipment identity for one order shipping item.
 */
final class ShipmentKey
{
    /** @var string */
    private $siteId;

    /** @var int */
    private $orderId;

    /** @var int */
    private $shippingItemId;

    public function __construct(string $siteId, int $orderId, int $shippingItemId)
    {
        if ('' === $siteId || 0 >= $orderId || 0 >= $shippingItemId) {
            throw new InvalidArgumentException('Site, order and shipping item identity are required.');
        }

        $this->siteId         = $siteId;
        $this->orderId        = $orderId;
        $this->shippingItemId = $shippingItemId;
    }

    public static function fromKey(string $value): self
    {
        $parts = explode(':', trim($value));
        if (count($parts) < 3) {
            throw new InvalidArgumentException('Shipment key is invalid.');
        }

        $shippingItemId = array_pop($parts);
        $orderId        = array_pop($parts);
        $siteId         = implode(':', $parts);
        if (
            '' === $siteId
            || ! is_string($orderId)
            || ! ctype_digit($orderId)
            || ! is_string($shippingItemId)
            || ! ctype_digit($shippingItemId)
            || 0 >= (int) $orderId
            || 0 >= (int) $shippingItemId
        ) {
            throw new InvalidArgumentException('Shipment key is invalid.');
        }

        return new self($siteId, PositiveInteger::parse($orderId), PositiveInteger::parse($shippingItemId));
    }

    public function getSiteId(): string
    {
        return $this->siteId;
    }

    public function getOrderId(): int
    {
        return $this->orderId;
    }

    public function getShippingItemId(): int
    {
        return $this->shippingItemId;
    }

    public function toKey(): string
    {
        return $this->siteId . ':' . $this->orderId . ':' . $this->shippingItemId;
    }
}
