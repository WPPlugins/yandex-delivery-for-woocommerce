<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Quote\Request;

use JsonException;
use Yandex\Delivery\WooCommerce\Checkout\Package\Input\NormalizedAddress;
use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryDestination;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\ResolvedPackageSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseContext;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

/** Builds one normalized pricing request from previously resolved evidence. */
final class QuoteRequestFactory
{
    /** @param array<string, mixed> $address */
    public function forCourier(
        WarehouseContext $warehouse,
        ResolvedPackageSnapshot $snapshot,
        array $address,
        PaymentDecision $paymentDecision,
        ?MoneyRUB $clientPrice = null,
        bool $includeAddressDetails = true
    ): QuoteRequest {
        $normalizedAddress = NormalizedAddress::fromWooDestination($address);
        if (! $normalizedAddress->hasStreetAddress($includeAddressDetails)) {
            throw new \InvalidArgumentException('A street address is required for a courier quote.');
        }

        return $this->create(
            $warehouse,
            $snapshot,
            DeliveryDestination::courierAddress($normalizedAddress->fingerprint()),
            $paymentDecision,
            $clientPrice,
            $normalizedAddress->toProviderLine($includeAddressDetails),
        );
    }

    /** @param array<string, mixed> $address */
    public static function destinationAddressFingerprint(array $address): string
    {
        return NormalizedAddress::fromWooDestination($address)->fingerprint();
    }

    public function forPickup(
        WarehouseContext $warehouse,
        ResolvedPackageSnapshot $snapshot,
        string $customerPlatformStationId,
        PaymentDecision $paymentDecision,
        ?MoneyRUB $clientPrice = null
    ): QuoteRequest {
        $destination = DeliveryDestination::pickupStation($customerPlatformStationId);

        return $this->create($warehouse, $snapshot, $destination, $paymentDecision, $clientPrice);
    }

    /**
     * @param string|null $courierAddressLine
     */
    private function create(
        WarehouseContext $warehouse,
        ResolvedPackageSnapshot $snapshot,
        DeliveryDestination $destination,
        PaymentDecision $paymentDecision,
        ?MoneyRUB $clientPrice,
        ?string $courierAddressLine = null
    ): QuoteRequest {
        $parcels = [];
        foreach ($snapshot->getPlaces() as $place) {
            $parcels[] = $place->getEffectiveParcel();
        }

        return new QuoteRequest(
            $snapshot->getScope(),
            $parcels,
            $snapshot->getDeclaredValue(),
            self::fingerprint(
                [
                    'type'            => $destination->getType(),
                    'location'        => $destination->getLocation(),
                    'courier_address' => $courierAddressLine,
                ],
            ),
            $warehouse->getPlatformStationId(),
            $destination,
            $paymentDecision,
            $clientPrice,
            $courierAddressLine,
        );
    }

    /** @param array<string, mixed> $value */
    private static function fingerprint(array $value): string
    {
        $value = self::canonicalize($value);
        try {
            $encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new \InvalidArgumentException('Quote destination must be JSON serializable.');
        }

        return hash('sha256', $encoded);
    }

    /** @param mixed $value
     * @return mixed
     */
    private static function canonicalize($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $child) {
            $value[ $key ] = self::canonicalize($child);
        }
        if (array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value);
        }

        return $value;
    }
}
