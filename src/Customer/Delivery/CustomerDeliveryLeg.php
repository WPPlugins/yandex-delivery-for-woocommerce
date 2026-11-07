<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Customer\Delivery;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

/** Privacy-safe public projection for exactly one delivery leg. */
final class CustomerDeliveryLeg
{
    /** @var int */ private $position;
    /** @var int */ private $count;
    /** @var string */ private $statusKind;
    /** @var string */ private $statusLabel;
    /** @var string|null */ private $trackingUrl;
    /** @var string|null */ private $trackingNumber;
    /** @var bool */ private $terminal;
    /** @var bool */ private $stale;

    public function __construct(
        int $position,
        int $count,
        string $statusKind,
        string $statusLabel,
        ?string $trackingUrl,
        ?string $trackingNumber,
        bool $terminal,
        bool $stale
    ) {
        if (1 > $position || 3 < $count || $position > $count) {
            throw new InvalidArgumentException('Customer delivery leg position is invalid.');
        }
        $kinds = [
            'preparing', 'confirmed', 'in_transit', 'delivered',
            'returned', 'cancelled', 'unavailable',
        ];
        if (! in_array($statusKind, $kinds, true)) {
            throw new InvalidArgumentException('Customer delivery status kind is invalid.');
        }
        if ('' === trim($statusLabel) || 191 < strlen($statusLabel)) {
            throw new InvalidArgumentException('Customer delivery status label is invalid.');
        }
        if (null !== $trackingUrl && ! SafeWebUrl::isSafe($trackingUrl)) {
            throw new InvalidArgumentException('Customer tracking URL is invalid.');
        }
        if (null !== $trackingNumber && 1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $trackingNumber)) {
            throw new InvalidArgumentException('Customer tracking number is invalid.');
        }
        $this->position = $position;
        $this->count = $count;
        $this->statusKind = $statusKind;
        $this->statusLabel = $statusLabel;
        $this->trackingUrl = $trackingUrl;
        $this->trackingNumber = $trackingNumber;
        $this->terminal = $terminal;
        $this->stale = $stale;
    }

    public function position(): int
    {
        return $this->position;
    }
    public function count(): int
    {
        return $this->count;
    }
    public function statusKind(): string
    {
        return $this->statusKind;
    }
    public function statusLabel(): string
    {
        return $this->statusLabel;
    }
    public function trackingUrl(): ?string
    {
        return $this->trackingUrl;
    }
    public function trackingNumber(): ?string
    {
        return $this->trackingNumber;
    }
    public function isTerminal(): bool
    {
        return $this->terminal;
    }
    public function isStale(): bool
    {
        return $this->stale;
    }
}
