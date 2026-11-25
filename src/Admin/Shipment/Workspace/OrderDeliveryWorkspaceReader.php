<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Workspace;

use OverflowException;
use Throwable;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryMode;
use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryDestination;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidence;
use Yandex\Delivery\WooCommerce\Ports\WarehouseRepository;

/** Reads only immutable checkout evidence; it never recalculates current defaults. */
final class OrderDeliveryWorkspaceReader
{
    public const ISSUE_PACKAGE = 'package';
    public const ISSUE_DESTINATION = 'destination';
    public const ISSUE_WAREHOUSE = 'warehouse';
    public const ISSUE_PAYMENT = 'payment';
    public const ISSUE_HANDOFF = 'handoff';

    /** @var WarehouseRepository|null */ private $warehouses;

    /** @var (callable():?string)|null */ private $legacyDropoffPoint;

    /** @param (callable():?string)|null $legacyDropoffPoint */
    public function __construct(?WarehouseRepository $warehouses = null, ?callable $legacyDropoffPoint = null)
    {
        $this->legacyDropoffPoint = $legacyDropoffPoint;
        $this->warehouses = $warehouses;
    }

    /** @param object[] $shippingItems */
    public function read(array $shippingItems): OrderDeliveryWorkspace
    {
        $legs = [];
        $issues = [];
        $expectedMode = null;
        $expectedDestination = null;
        $total = 0;

        foreach ($shippingItems as $item) {
            try {
                $evidence = $this->evidence($item);
                $quote = $evidence->getQuote();
                $destinationEvidence = $evidence->getDestination()->destinationEvidence();
                $mode = $this->mode($destinationEvidence);
                $destination = $this->destination($destinationEvidence);
                $this->assertPackage($evidence);
                if (null !== $expectedMode && ! hash_equals($expectedMode, $mode)) {
                    $issues[] = self::ISSUE_DESTINATION;
                }
                if (null !== $expectedDestination && ! hash_equals($expectedDestination, $destination)) {
                    $issues[] = self::ISSUE_DESTINATION;
                }
                $expectedMode = $expectedMode ?? $mode;
                $expectedDestination = $expectedDestination ?? $destination;
                $price = $quote->getAdjustedPrice()->getMinorUnits();
                if ($price > PHP_INT_MAX - $total) {
                    throw new OverflowException('Delivery price total is outside the supported range.');
                }
                $total += $price;
                $legs[] = new OrderDeliveryLeg(
                    $mode,
                    $destination,
                    $this->warehouse($evidence, $issues),
                    $price,
                    $quote->getEstimatedDeliveryDays(),
                );
            } catch (Throwable $exception) {
                $issues[] = $this->issueFor($exception);
            }
        }

        if ([] === $shippingItems || count($legs) !== count($shippingItems)) {
            $issues[] = self::ISSUE_HANDOFF;
        }

        return new OrderDeliveryWorkspace($legs, $issues);
    }

    /** @param object $item */
    private function evidence($item): PreparedEvidence
    {
        if (! is_object($item) || ! method_exists($item, 'get_meta')) {
            throw new \InvalidArgumentException('Shipping item evidence is unavailable.');
        }
        $json = (string) $item->get_meta('_ydwc_prepared_evidence_v1', true);
        $hash = (string) $item->get_meta('_ydwc_prepared_evidence_sha256', true);
        if ('' === $json || '' === $hash) {
            throw new \UnexpectedValueException('Shipping item evidence is missing.');
        }

        return PreparedEvidence::fromCanonical($json, $hash);
    }

    /** @param array<string,mixed> $destination */
    private function mode(array $destination): string
    {
        if (DeliveryDestination::COURIER === $destination['type']) {
            return DeliveryMode::COURIER;
        }
        if (DeliveryDestination::PICKUP === $destination['type']) {
            return DeliveryMode::PICKUP;
        }
        throw new \DomainException('Prepared destination mode is unsupported.');
    }

    /** @param array<string,mixed> $destination */
    private function destination(array $destination): string
    {
        if (DeliveryDestination::COURIER === $destination['type']) {
            return (string) $destination['provider_address_line'];
        }
        if (DeliveryDestination::PICKUP === $destination['type']) {
            $point = $destination['pickup_point'];

            return trim((string) $point['name'] . ' — ' . (string) $point['address'], " —\t\n\r\0\x0B");
        }
        throw new \DomainException('Prepared destination is unsupported.');
    }

    private function assertPackage(PreparedEvidence $evidence): void
    {
        $payload = $evidence->payload();
        $resolved = (new \Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot\ResolvedPackageSnapshotCodec())
            ->decode($payload['resolved']);
        $shippable = 0;
        foreach ($resolved->getLines() as $line) {
            if ($line->isShippable()) {
                ++$shippable;
            }
        }
        if (0 === $shippable || [] === $resolved->getPlaces()) {
            throw new \LengthException('Prepared package data is incomplete.');
        }
    }

    /** @param string[] $issues */
    private function warehouse(PreparedEvidence $evidence, array &$issues): ?string
    {
        if (null === $this->warehouses || true === $evidence->isStandaloneDropoff()) {
            return null;
        }
        $source = $evidence->getSource();
        try {
            $warehouse = $this->warehouses->find($source);
            if (null === $warehouse) {
                // A frozen source can be the assigned dropoff, not the catalog identity.
                foreach ($this->warehouses->list() as $candidate) {
                    if ($source === $candidate->getDropoffPointId()) {
                        $warehouse = $candidate;
                        if ($candidate->isActive()) {
                            break;
                        }
                    }
                }
                if (
                    null === $warehouse
                    && null === $evidence->isStandaloneDropoff()
                    && null !== $this->legacyDropoffPoint
                    && $source === ($this->legacyDropoffPoint)()
                ) {
                    return null;
                }
            }
        } catch (Throwable $exception) {
            $warehouse = null;
        }
        if (null === $warehouse || ! $warehouse->isActive()) {
            $issues[] = self::ISSUE_WAREHOUSE;

            return null;
        }

        return $warehouse->getName();
    }

    private function issueFor(Throwable $exception): string
    {
        if ($exception instanceof \LengthException) {
            return self::ISSUE_PACKAGE;
        }
        if ($exception instanceof \DomainException) {
            return self::ISSUE_DESTINATION;
        }

        return self::ISSUE_HANDOFF;
    }
}
