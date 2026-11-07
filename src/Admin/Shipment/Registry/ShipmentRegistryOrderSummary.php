<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

/** HPOS-neutral safe projection of one WooCommerce order. */
final class ShipmentRegistryOrderSummary
{
    /** @var int */ private $orderId;
    /** @var bool */ private $exists;
    /** @var string|null */ private $number;
    /** @var string|null */ private $status;
    /** @var string|null */ private $editUrl;

    public function __construct(
        int $orderId,
        bool $exists,
        ?string $number,
        ?string $status,
        ?string $editUrl = null
    ) {
        if (1 > $orderId || ($exists && (null === $number || null === $status))) {
            throw new InvalidArgumentException('Shipment registry order summary is invalid.');
        }
        $this->orderId = $orderId;
        $this->exists = $exists;
        $this->number = self::safeText($number, 64);
        $this->status = self::safeCode($status);
        $this->editUrl = null !== $editUrl && SafeWebUrl::isSafe($editUrl) ? $editUrl : null;
    }

    public static function missing(int $orderId): self
    {
        return new self($orderId, false, null, null);
    }

    public function orderId(): int
    {
        return $this->orderId;
    }
    public function exists(): bool
    {
        return $this->exists;
    }
    public function number(): ?string
    {
        return $this->number;
    }
    public function status(): ?string
    {
        return $this->status;
    }
    public function editUrl(): ?string
    {
        return $this->editUrl;
    }

    private static function safeText(?string $value, int $maximum): ?string
    {
        if (null === $value) {
            return null;
        }
        if (
            $value !== trim($value)
            || '' === $value
            || strlen($value) > $maximum
            || preg_match('/[\x00-\x1F\x7F]/', $value)
        ) {
            throw new InvalidArgumentException('Shipment registry order text is invalid.');
        }

        return $value;
    }

    private static function safeCode(?string $value): ?string
    {
        if (null === $value) {
            return null;
        }
        if (1 !== preg_match('/^[a-z0-9_-]{1,32}$/D', $value)) {
            throw new InvalidArgumentException('Shipment registry order status is invalid.');
        }

        return $value;
    }
}
