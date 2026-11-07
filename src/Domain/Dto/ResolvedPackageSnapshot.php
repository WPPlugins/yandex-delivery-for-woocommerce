<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedItem;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Checkout\Package\Place\EffectivePlace;
use Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot\ResolvedPackageSnapshotFingerprintFactory;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;

/**
 * Immutable, package-scoped evidence used by quote and shipment workflows.
 *
 * Lines and places are resolved before this object is created. Consumers must
 * use those resolved values rather than repeat WooCommerce mapping or place
 * planning while handling the same package.
 */
final class ResolvedPackageSnapshot
{
    /** @var PackageScope */
    private $scope;

    /** @var MappedPackage */
    private $package;

    /** @var PlacePlan */
    private $placePlan;

    /** @var MoneyRUB */
    private $declaredValue;

    /** @var string */
    private $fingerprint;

    /** @var array<string, mixed> */
    private $provenance;

    /**
     * @param array<string, mixed> $provenance Source identifiers and other
     *                                         primitive evidence for this resolution.
     */
    public function __construct(
        PackageScope $scope,
        MappedPackage $package,
        PlacePlan $placePlan,
        MoneyRUB $declaredValue,
        string $fingerprint,
        array $provenance
    ) {
        if ('' === trim($fingerprint)) {
            throw new InvalidArgumentException('Resolved package fingerprint is required.');
        }

        if (! $package->getDeclaredValue()->equals($declaredValue)) {
            throw new InvalidArgumentException('Resolved package declared value must match its normalized lines.');
        }

        // Re-validate the plan against the exact lines captured by this snapshot.
        new PlacePlan($package, $placePlan->getPlaces());

        $this->assertProvenance($provenance);
        $expectedFingerprint = (new ResolvedPackageSnapshotFingerprintFactory())->create(
            $scope,
            $package,
            $placePlan,
            $declaredValue,
            $provenance,
        );
        if (! hash_equals($expectedFingerprint, $fingerprint)) {
            throw new InvalidArgumentException('Resolved package fingerprint does not match its contents.');
        }

        $this->scope         = $scope;
        $this->package       = $package;
        $this->placePlan     = $placePlan;
        $this->declaredValue = $declaredValue;
        $this->fingerprint   = $fingerprint;
        $this->provenance    = $provenance;
    }

    public function getScope(): PackageScope
    {
        return $this->scope;
    }

    /** @return MappedItem[] */
    public function getLines(): array
    {
        return $this->package->getItems();
    }

    /**
     * Exposes the normalized package only for integrations which need its
     * already-resolved aggregate values. It must not be remapped from Woo data.
     */
    public function getPackage(): MappedPackage
    {
        return $this->package;
    }

    public function getPlacePlan(): PlacePlan
    {
        return $this->placePlan;
    }

    /** @return EffectivePlace[] */
    public function getPlaces(): array
    {
        return $this->placePlan->getPlaces();
    }

    public function getDeclaredValue(): MoneyRUB
    {
        return $this->declaredValue;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    /** @return array<string, mixed> */
    public function getProvenance(): array
    {
        return $this->provenance;
    }

    /** @param array<mixed> $value */
    private function assertProvenance(array $value): void
    {
        foreach ($value as $key => $child) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Resolved package provenance keys must be strings.');
            }

            $this->assertProvenanceValue($child);
        }
    }

    /** @param mixed $value */
    private function assertProvenanceValue($value): void
    {
        if (null === $value || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return;
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException(
                'Resolved package provenance must contain only primitive values and arrays.',
            );
        }

        foreach ($value as $key => $child) {
            $this->assertProvenanceValue($child);
        }
    }
}
