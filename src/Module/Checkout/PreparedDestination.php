<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Checkout;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\Package\Input\NormalizedAddress;
use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryDestination;
use Yandex\Delivery\WooCommerce\Domain\Dto\SelectionSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;

/** Immutable destination and optional pickup selection prepared for evidence. */
final class PreparedDestination
{
    private const TIMESTAMP_FORMAT = 'Y-m-d\TH:i:s.uP';

    /** @var array<string, mixed> */
    private $destinationEvidence;

    /** @var SelectionSnapshot|null */
    private $selection;

    /** @param array<string, mixed> $destinationEvidence */
    private function __construct(array $destinationEvidence, ?SelectionSnapshot $selection)
    {
        $this->destinationEvidence = $destinationEvidence;
        $this->selection = $selection;
    }

    public static function courier(
        NormalizedAddress $address,
        string $requestDestinationFingerprint,
        bool $includeAddressDetails = true
    ): self {
        self::assertRequestFingerprint($requestDestinationFingerprint);
        if (! $address->hasStreetAddress($includeAddressDetails)) {
            throw new InvalidArgumentException('Courier evidence requires a street address.');
        }
        $providerLine = $address->toProviderLine($includeAddressDetails);

        return new self(
            [
                'type'                            => DeliveryDestination::COURIER,
                'location'                        => $providerLine,
                'request_destination_fingerprint' => $requestDestinationFingerprint,
                'address'                         => $address->toArray(),
                'provider_address_line'           => $providerLine,
            ],
            null,
        );
    }

    public static function pickup(
        SelectionSnapshot $selection,
        string $requestDestinationFingerprint,
        NormalizedAddress $checkoutAddress
    ): self {
        self::assertRequestFingerprint($requestDestinationFingerprint);
        $pickupPoint = $selection->getPickupPoint();
        if (! $pickupPoint->isCustomerSelectable()) {
            throw new InvalidArgumentException('Prepared pickup point is not customer selectable.');
        }

        return new self(
            [
                'type'                            => DeliveryDestination::PICKUP,
                'location'                        => $pickupPoint->getId(),
                'request_destination_fingerprint' => $requestDestinationFingerprint,
                'pickup_point'                    => self::pickupPointEvidence($pickupPoint),
                'checkout_address'                => $checkoutAddress->toArray(),
                'checkout_address_fingerprint'    => $checkoutAddress->fingerprint(),
            ],
            $selection,
        );
    }

    /**
     * Restore only the strict canonical destination/selection shape.
     * Quote linkage is validated by PreparedEvidence.
     *
     * @param array<string, mixed> $destination
     * @param mixed                $selection
     */
    public static function fromEvidence(array $destination, $selection): self
    {
        $type = $destination['type'] ?? null;
        if (DeliveryDestination::COURIER === $type) {
            return self::restoreCourier($destination, $selection);
        }
        if (DeliveryDestination::PICKUP === $type) {
            return self::restorePickup($destination, $selection);
        }

        throw new InvalidArgumentException('Prepared evidence destination type is invalid.');
    }

    /** @return array<string, mixed> */
    public function destinationEvidence(): array
    {
        return $this->destinationEvidence;
    }

    /** @return array<string, mixed>|null */
    public function selectionEvidence(): ?array
    {
        if (null === $this->selection) {
            return null;
        }

        $identity = $this->selection->getPackageIdentity();
        $scope = $identity->getScope();

        return [
            'package_key'                 => $scope->getPackageKey(),
            'shipping_method_instance_id' => $scope->getShippingMethodInstanceId(),
            'selected_rate_id'            => $identity->getSelectedRateId(),
            'pickup_point_id'             => $this->selection->getPickupPoint()->getId(),
            'quote_id'                    => $this->selection->getQuoteId(),
            'fingerprint'                 => $this->selection->getFingerprint(),
            'expires_at'                  => self::timestamp($this->selection->getExpiresAt()),
        ];
    }

    public function getSelection(): ?SelectionSnapshot
    {
        return $this->selection;
    }

    /**
     * @param array<string, mixed> $destination
     * @param mixed                $selection
     */
    private static function restoreCourier(array $destination, $selection): self
    {
        if (
            null !== $selection
            || ! self::hasExactKeys(
                $destination,
                [ 'type', 'location', 'request_destination_fingerprint', 'address', 'provider_address_line' ],
            )
            || ! is_array($destination['address'])
            || ! is_string($destination['location'])
            || ! is_string($destination['provider_address_line'])
            || ! is_string($destination['request_destination_fingerprint'])
        ) {
            throw new InvalidArgumentException('Prepared courier destination is malformed.');
        }

        $address = NormalizedAddress::fromWooDestination($destination['address']);
        $restored = self::courier($address, $destination['request_destination_fingerprint']);
        if (! self::sameEvidence($restored->destinationEvidence(), $destination)) {
            // Orders accepted before address-line merging keep their exact frozen quote.
            $restored = self::courier($address, $destination['request_destination_fingerprint'], false);
        }
        if (! self::sameEvidence($restored->destinationEvidence(), $destination)) {
            throw new InvalidArgumentException('Prepared courier destination has a noncanonical shape.');
        }

        return $restored;
    }

    /**
     * @param array<string, mixed> $destination
     * @param mixed                $selection
     */
    private static function restorePickup(array $destination, $selection): self
    {
        if (
            ! self::hasExactKeys(
                $destination,
                [
                    'type',
                    'location',
                    'request_destination_fingerprint',
                    'pickup_point',
                    'checkout_address',
                    'checkout_address_fingerprint',
                ],
            )
            || ! is_string($destination['location'])
            || ! is_string($destination['request_destination_fingerprint'])
            || ! is_array($destination['pickup_point'])
            || ! is_array($destination['checkout_address'])
            || ! is_string($destination['checkout_address_fingerprint'])
            || ! is_array($selection)
        ) {
            throw new InvalidArgumentException('Prepared pickup destination is malformed.');
        }

        $pickupPoint = self::pickupPointFromEvidence($destination['pickup_point']);
        $checkoutAddress = NormalizedAddress::fromWooDestination($destination['checkout_address']);
        $snapshot = self::selectionFromEvidence($selection, $pickupPoint);
        $restored = self::pickup(
            $snapshot,
            $destination['request_destination_fingerprint'],
            $checkoutAddress,
        );
        if (
            ! self::sameEvidence($restored->destinationEvidence(), $destination)
            || ! self::sameEvidence($restored->selectionEvidence(), $selection)
        ) {
            throw new InvalidArgumentException('Prepared pickup destination has a noncanonical shape.');
        }

        return $restored;
    }

    /** @return array<string, mixed> */
    private static function pickupPointEvidence(PickupPoint $pickupPoint): array
    {
        return [
            'id'                    => $pickupPoint->getId(),
            'name'                  => $pickupPoint->getName(),
            'address'               => $pickupPoint->getFullAddress(),
            'latitude'              => $pickupPoint->getLat(),
            'longitude'             => $pickupPoint->getLong(),
            'type'                  => $pickupPoint->getType(),
            'payment_methods'       => $pickupPoint->getPaymentMethods(),
            'available_for_dropoff' => $pickupPoint->isAvailableForDropoff(),
        ];
    }

    /** @param array<string, mixed> $evidence */
    private static function pickupPointFromEvidence(array $evidence): PickupPoint
    {
        if (
            ! self::hasExactKeys(
                $evidence,
                [
                    'id', 'name', 'address', 'latitude', 'longitude', 'type',
                    'payment_methods', 'available_for_dropoff',
                ],
            )
            || ! is_string($evidence['id'])
            || ! is_string($evidence['name'])
            || ! is_string($evidence['address'])
            || ! is_float($evidence['latitude'])
            || ! is_float($evidence['longitude'])
            || ! is_string($evidence['type'])
            || ! is_array($evidence['payment_methods'])
            || array_values($evidence['payment_methods']) !== $evidence['payment_methods']
            || ! is_bool($evidence['available_for_dropoff'])
        ) {
            throw new InvalidArgumentException('Prepared pickup point is malformed.');
        }

        return new PickupPoint(
            $evidence['id'],
            $evidence['name'],
            $evidence['address'],
            $evidence['latitude'],
            $evidence['longitude'],
            $evidence['type'],
            $evidence['payment_methods'],
            $evidence['available_for_dropoff'],
        );
    }

    /** @param array<string, mixed> $evidence */
    private static function selectionFromEvidence(array $evidence, PickupPoint $pickupPoint): SelectionSnapshot
    {
        $keys = [
            'package_key',
            'shipping_method_instance_id',
            'selected_rate_id',
            'pickup_point_id',
            'quote_id',
            'fingerprint',
            'expires_at',
        ];
        if (! self::hasExactKeys($evidence, $keys)) {
            throw new InvalidArgumentException('Prepared pickup selection is malformed.');
        }
        foreach ($keys as $key) {
            if (! is_string($evidence[ $key ]) || '' === trim($evidence[ $key ])) {
                throw new InvalidArgumentException('Prepared pickup selection is malformed.');
            }
        }
        if (! hash_equals($pickupPoint->getId(), $evidence['pickup_point_id'])) {
            throw new InvalidArgumentException('Prepared pickup selection point differs from its destination.');
        }

        return new SelectionSnapshot(
            new PackageIdentity(
                new PackageScope(
                    $evidence['package_key'],
                    $evidence['shipping_method_instance_id'],
                ),
                $evidence['selected_rate_id'],
            ),
            $pickupPoint,
            $evidence['quote_id'],
            $evidence['fingerprint'],
            self::canonicalTimestamp($evidence['expires_at']),
        );
    }

    /**
     * @param array<string, mixed>|null $left
     * @param array<string, mixed>      $right
     */
    private static function sameEvidence(?array $left, array $right): bool
    {
        return null !== $left
            && hash_equals(CanonicalJson::encode($left), CanonicalJson::encode($right));
    }

    /**
     * @param array<string, mixed> $value
     * @param string[]             $keys
     */
    private static function hasExactKeys(array $value, array $keys): bool
    {
        return count($value) === count($keys) && ! array_diff(array_keys($value), $keys);
    }

    private static function assertRequestFingerprint(string $value): void
    {
        if ('' === trim($value)) {
            throw new InvalidArgumentException('Request destination fingerprint is required.');
        }
    }

    private static function timestamp(DateTimeImmutable $date): string
    {
        return $date->format(self::TIMESTAMP_FORMAT);
    }

    private static function canonicalTimestamp(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat(self::TIMESTAMP_FORMAT, $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (
            false === $date
            || (false !== $errors && (0 < $errors['warning_count'] || 0 < $errors['error_count']))
            || ! hash_equals($date->format(self::TIMESTAMP_FORMAT), $value)
        ) {
            throw new InvalidArgumentException('Prepared pickup selection expiry is invalid.');
        }

        return $date;
    }
}
