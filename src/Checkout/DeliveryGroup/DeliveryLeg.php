<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Dto\ResolvedPackageSnapshot;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\CanonicalKey;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;

/**
 * Immutable server-owned physical delivery leg.
 *
 * A leg intentionally contains a package scope rather than a selected rate so
 * the same membership survives the customer's courier/pickup mode change.
 */
final class DeliveryLeg
{
    private const FINGERPRINT_VERSION = 'delivery-leg-v1';

    /** @var ResolvedPackageSnapshot */
    private $package;

    /** @var string */
    private $sourceStationId;

    /** @var string */
    private $instanceSettingsRevision;

    /** @var DeliveryLegAvailability */
    private $availability;

    /** @var string */
    private $fingerprint;

    public function __construct(
        ResolvedPackageSnapshot $package,
        string $sourceStationId,
        string $instanceSettingsRevision,
        DeliveryLegAvailability $availability,
        bool $standaloneDropoff = false
    ) {
        self::assertCanonicalText($sourceStationId, 'Delivery leg source station ID');
        self::assertCanonicalText($instanceSettingsRevision, 'Delivery leg instance settings revision');

        $this->package                  = $package;
        $this->sourceStationId          = $sourceStationId;
        $this->instanceSettingsRevision = $instanceSettingsRevision;
        $this->availability             = $availability;
        $parts = [
            self::FINGERPRINT_VERSION,
            $package->getScope()->toKey(),
            $package->getFingerprint(),
            $sourceStationId,
            $instanceSettingsRevision,
            $availability->isCourierAvailable() ? '1' : '0',
            $availability->isPickupAvailable() ? '1' : '0',
        ];
        if ($standaloneDropoff) {
            $parts[] = 'standalone_dropoff';
        }
        $this->fingerprint = hash('sha256', CanonicalKey::encode($parts));
    }

    public function getPackage(): ResolvedPackageSnapshot
    {
        return $this->package;
    }

    public function getScope(): PackageScope
    {
        return $this->package->getScope();
    }

    public function getSourceStationId(): string
    {
        return $this->sourceStationId;
    }

    public function getInstanceSettingsRevision(): string
    {
        return $this->instanceSettingsRevision;
    }

    public function getAvailability(): DeliveryLegAvailability
    {
        return $this->availability;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    /** Stable ordering key; never derived from the Woo package array position. */
    public function getCanonicalKey(): string
    {
        return $this->getScope()->toKey();
    }

    private static function assertCanonicalText(string $value, string $label): void
    {
        if ('' === trim($value) || trim($value) !== $value || 1 !== preg_match('//u', $value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are not rendered output.
            throw new InvalidArgumentException($label . ' is required and must be canonical UTF-8 text.');
        }
    }
}
