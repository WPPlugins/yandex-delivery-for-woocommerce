<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;

/**
 * Session-bound package selection with its exact quote.
 */
final class SelectionSnapshot
{
    /** @var PackageIdentity */
    private $packageIdentity;

    /** @var PickupPoint */
    private $pickupPoint;

    /** @var string */
    private $quoteId;

    /** @var string */
    private $fingerprint;

    /** @var DateTimeImmutable */
    private $expiresAt;

    public function __construct(
        PackageIdentity $packageIdentity,
        PickupPoint $pickupPoint,
        string $quoteId,
        string $fingerprint,
        DateTimeImmutable $expiresAt
    ) {
        if ('' === $quoteId || '' === $fingerprint) {
            throw new \InvalidArgumentException('Selection quote and fingerprint are required.');
        }

        $this->packageIdentity = $packageIdentity;
        $this->pickupPoint     = $pickupPoint;
        $this->quoteId         = $quoteId;
        $this->fingerprint     = $fingerprint;
        $this->expiresAt       = $expiresAt;
    }

    public function getPackageIdentity(): PackageIdentity
    {
        return $this->packageIdentity;
    }

    public function getPickupPoint(): PickupPoint
    {
        return $this->pickupPoint;
    }

    public function getQuoteId(): string
    {
        return $this->quoteId;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }
}
