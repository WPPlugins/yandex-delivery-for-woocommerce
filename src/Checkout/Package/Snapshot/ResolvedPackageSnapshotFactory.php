<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot;

use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Domain\Dto\ResolvedPackageSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;

/**
 * Freezes one package resolution after mapping and place planning are complete.
 */
final class ResolvedPackageSnapshotFactory
{
    /** @var ResolvedPackageSnapshotFingerprintFactory */
    private $fingerprints;

    public function __construct(?ResolvedPackageSnapshotFingerprintFactory $fingerprints = null)
    {
        $this->fingerprints = $fingerprints ?? new ResolvedPackageSnapshotFingerprintFactory();
    }

    /** @param array<string, mixed> $provenance */
    public function create(
        PackageScope $scope,
        MappedPackage $package,
        PlacePlan $placePlan,
        array $provenance = []
    ): ResolvedPackageSnapshot {
        $declaredValue = $package->getDeclaredValue();
        $fingerprint   = $this->fingerprints->create($scope, $package, $placePlan, $declaredValue, $provenance);

        return new ResolvedPackageSnapshot(
            $scope,
            $package,
            $placePlan,
            $declaredValue,
            $fingerprint,
            $provenance,
        );
    }
}
