<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are not rendered output.
// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical persistence handoff is helper-independent.
// phpcs:disable Generic.Files.LineLength.TooLong -- Typed mapper expressions remain atomic.

use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\PickupComposition;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\PickupParcelSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\PickupShipmentSnapshot;

/** Deterministic frozen composition candidate; persistence remains P65-S03-owned. */
final class PickupCompositionCandidate
{
    /** @var string */ private $stationId;
    /** @var PickupCompositionMember[] */ private $members;
    /** @var int */ private $weightGrams;
    /** @var int */ private $volumeMm3;
    /** @var string */ private $volumeM3;
    /** @var string */ private $canonicalJson;
    /** @var string */ private $sha256;

    /** @param PickupCompositionMember[] $members */
    public function __construct(string $stationId, array $members, int $weightGrams, int $volumeMm3, string $volumeM3)
    {
        $data = [
            'version' => 1,
            'station_id' => $stationId,
            'members' => array_map(static function (PickupCompositionMember $member): array {
                return $member->canonicalData();
            }, $members),
            'weight_g' => $weightGrams,
            'volume_mm3' => $volumeMm3,
            'volume_m3' => $volumeM3,
        ];
        $json = json_encode($data, JSON_UNESCAPED_SLASHES);
        if (! is_string($json)) {
            throw new PickupSelectionFailure(PickupSelectionFailure::PHYSICAL_EVIDENCE_MISSING);
        }
        $this->stationId = $stationId;
        $this->members = array_values($members);
        $this->weightGrams = $weightGrams;
        $this->volumeMm3 = $volumeMm3;
        $this->volumeM3 = $volumeM3;
        $this->canonicalJson = $json;
        $this->sha256 = hash('sha256', $json);
    }

    public function stationId(): string
    {
        return $this->stationId;
    }
    /** @return PickupCompositionMember[] */
    public function members(): array
    {
        return $this->members;
    }
    public function weightGrams(): int
    {
        return $this->weightGrams;
    }
    public function volumeMm3(): int
    {
        return $this->volumeMm3;
    }
    public function volumeM3(): string
    {
        return $this->volumeM3;
    }
    public function canonicalJson(): string
    {
        return $this->canonicalJson;
    }
    public function sha256(): string
    {
        return $this->sha256;
    }

    /** Canonical handoff to the S03 persistence contract. */
    public function toPickupComposition(): PickupComposition
    {
        return new PickupComposition(array_map(
            static function (PickupCompositionMember $member): PickupShipmentSnapshot {
                $parcels = array_map(
                    static function (array $parcel): PickupParcelSnapshot {
                        return new PickupParcelSnapshot($parcel['length_mm'], $parcel['width_mm'], $parcel['height_mm'], $parcel['weight_g']);
                    },
                    $member->parcels(),
                );

                return new PickupShipmentSnapshot(
                    $member->shipmentId(),
                    $member->orderId(),
                    $member->shippingItemId(),
                    $member->providerRequestId(),
                    $member->stationId(),
                    $parcels,
                );
            },
            $this->members,
        ));
    }
}
