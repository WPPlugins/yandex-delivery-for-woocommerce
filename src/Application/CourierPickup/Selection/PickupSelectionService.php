<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe-code domain exceptions are not rendered output.
// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Fingerprints require helper-independent canonical JSON.
// phpcs:disable Generic.Files.LineLength.TooLong -- Validation expressions intentionally keep each invariant together.

use Throwable;
use Yandex\Delivery\WooCommerce\Application\Shipment\Create\ShipmentCreateInputLoader;
use Yandex\Delivery\WooCommerce\Domain\Model\ShipmentState;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ProviderStatus;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Ports\P65CourierPickupCandidateReader;
use Yandex\Delivery\WooCommerce\Ports\P65WarehouseActivityResolver;
use Yandex\Delivery\WooCommerce\Ports\PickupCompositionSelector;

/** Server-owned candidate issuance and full submit-time revalidation. */
final class PickupSelectionService implements PickupCompositionSelector
{
    public const MAX_CANDIDATES = 50;
    private const READY_STATUS = 'ready_for_pickup';

    /** @var P65CourierPickupCandidateReader */ private $reader;
    /** @var P65WarehouseActivityResolver */ private $warehouses;
    /** @var ShipmentCreateInputLoader */ private $inputs;
    /** @var PickupCandidateTokenCodec */ private $tokens;

    public function __construct(P65CourierPickupCandidateReader $reader, P65WarehouseActivityResolver $warehouses, ShipmentCreateInputLoader $inputs, PickupCandidateTokenCodec $tokens)
    {
        $this->reader = $reader;
        $this->warehouses = $warehouses;
        $this->inputs = $inputs;
        $this->tokens = $tokens;
    }

    /** @return PickupCandidate[] in shipment-id order */
    public function listCandidates(string $siteId, string $context): array
    {
        return $this->candidateReport($siteId, $context)->candidates();
    }

    public function candidateReport(string $siteId, string $context): PickupCandidateReport
    {
        $this->assertContext($siteId, $context);
        $candidates = [];
        $blocked = [];
        foreach ($this->reader->listForSite($siteId, self::MAX_CANDIDATES) as $record) {
            try {
                $member = $this->validate($record, $siteId);
            } catch (PickupSelectionFailure $failure) {
                $reason = $failure->reasonCode();
                $blocked[ $reason ] = ($blocked[ $reason ] ?? 0) + 1;
                continue;
            }
            $candidates[] = new PickupCandidate(
                $this->tokens->issue($siteId, $context, $member->shipmentKey(), $member->fingerprint()),
                $member,
            );
        }

        return new PickupCandidateReport($candidates, $blocked);
    }

    /** @param string[] $candidateTokens */
    public function compose(string $siteId, string $context, array $candidateTokens): PickupCompositionCandidate
    {
        $this->assertContext($siteId, $context);
        if ([] === $candidateTokens) {
            throw new PickupSelectionFailure(PickupSelectionFailure::EMPTY_SELECTION);
        }
        if (self::MAX_CANDIDATES < count($candidateTokens)) {
            throw new PickupSelectionFailure(PickupSelectionFailure::SELECTION_LIMIT);
        }

        $members = [];
        $seenTokens = [];
        $seenShipments = [];
        foreach ($candidateTokens as $token) {
            if (! is_string($token) || '' === $token || isset($seenTokens[ $token ])) {
                throw new PickupSelectionFailure(PickupSelectionFailure::DUPLICATE_CANDIDATE);
            }
            $seenTokens[ $token ] = true;
            $claims = $this->tokens->decode($token, $siteId, $context);
            if (isset($seenShipments[ $claims['shipment'] ])) {
                throw new PickupSelectionFailure(PickupSelectionFailure::DUPLICATE_CANDIDATE);
            }
            $seenShipments[ $claims['shipment'] ] = true;
            $record = $this->reader->findForSite($siteId, $claims['shipment']);
            if (null === $record) {
                throw new PickupSelectionFailure(PickupSelectionFailure::CANDIDATE_MISSING);
            }
            $member = $this->validate($record, $siteId);
            if (! hash_equals($claims['fingerprint'], $member->fingerprint())) {
                throw new PickupSelectionFailure(PickupSelectionFailure::CANDIDATE_CHANGED);
            }
            $members[] = $member;
        }

        usort($members, static function (PickupCompositionMember $left, PickupCompositionMember $right): int {
            return $left->shipmentId() <=> $right->shipmentId();
        });
        $stationId = $members[0]->stationId();
        $weight = 0;
        $volume = 0;
        foreach ($members as $member) {
            if (! hash_equals($stationId, $member->stationId())) {
                throw new PickupSelectionFailure(PickupSelectionFailure::MIXED_WAREHOUSE);
            }
            $weight = $this->checkedAdd($weight, $member->weightGrams());
            $volume = $this->checkedAdd($volume, $member->volumeMm3());
        }

        return new PickupCompositionCandidate($stationId, $members, $weight, $volume, $this->volumeM3($volume));
    }

    private function assertContext(string $siteId, string $context): void
    {
        if ('' === trim($siteId) || '' === trim($context)) {
            throw new PickupSelectionFailure(PickupSelectionFailure::INVALID_CONTEXT);
        }
    }

    private function validate(PickupCandidateRecord $record, string $siteId): PickupCompositionMember
    {
        $shipmentId = $this->positiveInteger($record->value('shipment_id'), PickupSelectionFailure::SHIPMENT_IDENTITY_MISSING);
        $orderId = $this->positiveInteger($record->value('order_id'), PickupSelectionFailure::SHIPMENT_IDENTITY_MISSING);
        $shippingItemId = $this->positiveInteger($record->value('shipping_item_id'), PickupSelectionFailure::SHIPMENT_IDENTITY_MISSING);
        if (! is_string($record->value('site_id')) || ! hash_equals($siteId, $record->value('site_id'))) {
            throw new PickupSelectionFailure(PickupSelectionFailure::SHIPMENT_IDENTITY_MISSING);
        }
        $shipmentKey = (new ShipmentKey($siteId, $orderId, $shippingItemId))->toKey();
        if (ShipmentState::CONFIRMED !== $record->value('shipment_state')) {
            throw new PickupSelectionFailure(PickupSelectionFailure::SHIPMENT_NOT_CONFIRMED);
        }
        $providerRequestId = $this->nonBlank($record->value('provider_request_id'), PickupSelectionFailure::SHIPMENT_IDENTITY_MISSING);
        $operatorRequestId = $this->nonBlank($record->value('operator_request_id'), PickupSelectionFailure::SHIPMENT_IDENTITY_MISSING);
        $stationId = $this->nonBlank($record->value('station_id'), PickupSelectionFailure::WAREHOUSE_MISSING);

        if (null === $record->value('polling_present')) {
            throw new PickupSelectionFailure(PickupSelectionFailure::POLLING_MISSING);
        }
        if (! in_array($record->value('polling_terminal'), [ 0, '0' ], true)) {
            throw new PickupSelectionFailure(PickupSelectionFailure::STATUS_TERMINAL);
        }
        $latestStatus = $this->latestStatus($record->value('status_history_json'));
        if (self::READY_STATUS !== $latestStatus) {
            throw new PickupSelectionFailure(PickupSelectionFailure::STATUS_NOT_READY);
        }
        if (null !== $record->value('cancellation_id')) {
            throw new PickupSelectionFailure(PickupSelectionFailure::CANCELLATION_PRESENT);
        }
        if (null !== $record->value('active_membership_id')) {
            throw new PickupSelectionFailure(PickupSelectionFailure::ACTIVE_MEMBERSHIP);
        }
        if (! $this->warehouses->isActive($siteId, $stationId)) {
            throw new PickupSelectionFailure(PickupSelectionFailure::WAREHOUSE_INACTIVE);
        }

        try {
            $input = $this->inputs->load($shipmentKey, $operatorRequestId);
        } catch (Throwable $exception) {
            throw new PickupSelectionFailure(PickupSelectionFailure::PHYSICAL_EVIDENCE_MISSING);
        }
        if ($input->getShipmentKey()->toKey() !== $shipmentKey || $input->getOperatorRequestId() !== $operatorRequestId) {
            throw new PickupSelectionFailure(PickupSelectionFailure::SHIPMENT_IDENTITY_MISSING);
        }
        $data = $input->getShipmentData();
        if (! hash_equals($stationId, $data->getSourcePlatformStationId())) {
            throw new PickupSelectionFailure(PickupSelectionFailure::SOURCE_MISMATCH);
        }
        $places = $data->getPlaces();
        if ([] === $places) {
            throw new PickupSelectionFailure(PickupSelectionFailure::PHYSICAL_EVIDENCE_MISSING);
        }
        $parcels = [];
        $weight = 0;
        $volume = 0;
        foreach ($places as $place) {
            try {
                $parcel = $place->getParcel();
                $length = $parcel->getLengthMillimeters();
                $width = $parcel->getWidthMillimeters();
                $height = $parcel->getHeightMillimeters();
                $parcelWeight = $parcel->getWeightGrams();
            } catch (Throwable $exception) {
                throw new PickupSelectionFailure(PickupSelectionFailure::PHYSICAL_EVIDENCE_MISSING);
            }
            foreach ([ $length, $width, $height, $parcelWeight ] as $value) {
                if (! is_int($value) || 0 >= $value) {
                    throw new PickupSelectionFailure(PickupSelectionFailure::PHYSICAL_EVIDENCE_MISSING);
                }
            }
            $parcelVolume = $this->checkedMultiply($this->checkedMultiply($length, $width), $height);
            $weight = $this->checkedAdd($weight, $parcelWeight);
            $volume = $this->checkedAdd($volume, $parcelVolume);
            $parcels[] = [ 'length_mm' => $length, 'width_mm' => $width, 'height_mm' => $height, 'weight_g' => $parcelWeight ];
        }

        $canonical = [
            'shipment_id' => $shipmentId,
            'shipment_key' => $shipmentKey,
            'operator_request_id' => $operatorRequestId,
            'provider_request_id' => $providerRequestId,
            'station_id' => $stationId,
            'parcels' => $parcels,
            'weight_g' => $weight,
            'volume_mm3' => $volume,
        ];
        $json = json_encode($canonical, JSON_UNESCAPED_SLASHES);
        if (! is_string($json)) {
            throw new PickupSelectionFailure(PickupSelectionFailure::PHYSICAL_EVIDENCE_MISSING);
        }

        return new PickupCompositionMember($shipmentId, $shipmentKey, $orderId, $shippingItemId, $operatorRequestId, $providerRequestId, $stationId, $parcels, $weight, $volume, hash('sha256', $json));
    }

    /** @param mixed $history */
    private function latestStatus($history): string
    {
        if (! is_string($history) || '' === $history) {
            throw new PickupSelectionFailure(PickupSelectionFailure::STATUS_MISSING);
        }
        $decoded = json_decode($history, true);
        if (! is_array($decoded) || [] === $decoded) {
            throw new PickupSelectionFailure(PickupSelectionFailure::STATUS_MISSING);
        }
        try {
            $normalized = ProviderStatus::values(ProviderStatus::normalizeList($decoded));
        } catch (\InvalidArgumentException $exception) {
            throw new PickupSelectionFailure(PickupSelectionFailure::STATUS_UNKNOWN);
        }
        $latest = end($normalized);
        if (! is_string($latest)) {
            throw new PickupSelectionFailure(PickupSelectionFailure::STATUS_MISSING);
        }

        return $latest;
    }

    /** @param mixed $value */
    private function positiveInteger($value, string $reason): int
    {
        if (is_string($value) && ctype_digit($value)) {
            $canonical = ltrim($value, '0');
            $canonical = '' === $canonical ? '0' : $canonical;
            if (
                strlen($canonical) > strlen((string) PHP_INT_MAX)
                || (strlen($canonical) === strlen((string) PHP_INT_MAX) && strcmp($canonical, (string) PHP_INT_MAX) > 0)
            ) {
                throw new PickupSelectionFailure($reason);
            }
            $value = (int) $canonical;
        }
        if (! is_int($value) || 0 >= $value) {
            throw new PickupSelectionFailure($reason);
        }

        return $value;
    }

    /** @param mixed $value */
    private function nonBlank($value, string $reason): string
    {
        if (! is_string($value) || '' === trim($value)) {
            throw new PickupSelectionFailure($reason);
        }

        return $value;
    }

    private function checkedAdd(int $left, int $right): int
    {
        if (0 > $right || $left > PHP_INT_MAX - $right) {
            throw new PickupSelectionFailure(PickupSelectionFailure::PHYSICAL_OVERFLOW);
        }

        return $left + $right;
    }

    private function checkedMultiply(int $left, int $right): int
    {
        if (0 >= $left || 0 >= $right || $left > intdiv(PHP_INT_MAX, $right)) {
            throw new PickupSelectionFailure(PickupSelectionFailure::PHYSICAL_OVERFLOW);
        }

        return $left * $right;
    }

    private function volumeM3(int $volumeMm3): string
    {
        $whole = intdiv($volumeMm3, 1000000000);
        $remainder = $volumeMm3 % 1000000000;
        if (0 === $remainder) {
            return (string) $whole;
        }

        return $whole . '.' . rtrim(str_pad((string) $remainder, 9, '0', STR_PAD_LEFT), '0');
    }
}
