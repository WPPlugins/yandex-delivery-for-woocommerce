<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

use Yandex\Delivery\WooCommerce\Domain\Dto\ConfirmShipmentRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\CreateShipmentRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryDestination;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentItem;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentPlace;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;

/** Serializes core DTOs into the literal B2B Platform wire shapes. */
final class DeliveryApiPayloadSerializer
{
    /** @return array<string, mixed> */
    public static function quote(QuoteRequest $request): array
    {
        $places      = self::quotePlaces($request->getParcels());
        $destination = $request->getDestination();

        return [
            'source'               => [ 'platform_station_id' => $request->getSourcePlatformStationId() ],
            'destination'          => self::quoteDestination($request),
            'tariff'               => self::tariff($destination),
            'total_weight'         => self::totalWeight($request->getParcels()),
            'total_assessed_price' => $request->getDeclaredValue()->getMinorUnits(),
            'client_price'         => $request->getClientPrice()->getMinorUnits(),
            'payment_method'       => self::paymentMethod($request->getPaymentDecision(), $destination),
            'places'               => $places,
        ];
    }

    /** @return array<string, mixed> */
    public static function create(CreateShipmentRequest $request): array
    {
        $data        = $request->getShipmentData();
        $destination = $data->getDestination();
        $recipient   = $data->getRecipient();
        $recipientInfo = [
            'first_name' => $recipient->getFirstName(),
        ];
        foreach (
            [
                'last_name' => $recipient->getLastName(),
                'patronymic' => $recipient->getPatronymic(),
            ] as $field => $value
        ) {
            if (null !== $value) {
                $recipientInfo[ $field ] = $value;
            }
        }
        $recipientInfo['phone'] = $recipient->getPhone();
        if (null !== $recipient->getEmail()) {
            $recipientInfo['email'] = $recipient->getEmail();
        }

        return [
            'info' => [
                'operator_request_id' => $request->getOperatorRequestId(),
                'referral_source' => 'woocommerce_yandex_ndd',
            ],
            'source'           => [ 'platform_station' => [ 'platform_id' => $data->getSourcePlatformStationId() ] ],
            'destination'      => self::createDestination($destination),
            'items'            => self::items($data->getItems()),
            'places'           => self::shipmentPlaces($data->getPlaces()),
            'billing_info'     => [
                'payment_method' => self::paymentMethod($request->getPaymentDecision(), $destination),
                'delivery_cost'  => $data->getDeliveryCost()->getMinorUnits(),
            ],
            'recipient_info'   => $recipientInfo,
            'last_mile_policy' => self::tariff($destination),
            'particular_items_refuse' => $data->isPartialRefusalAllowed(),
        ];
    }

    /** Confirm is intentionally only offer_id; no internal data crosses the wire. */
    /** @return array<string, string> */
    public static function confirm(ConfirmShipmentRequest $request): array
    {
        return [ 'offer_id' => $request->getOfferId() ];
    }

    /** @return array<string, string> */
    public static function cancel(string $requestId): array
    {
        return [ 'request_id' => $requestId ];
    }

    /** @param Parcel[] $parcels */
    private static function totalWeight(array $parcels): int
    {
        $total = 0;
        foreach ($parcels as $parcel) {
            $total += $parcel->getWeightGrams();
        }

        return $total;
    }

    /**
     * Calculator places intentionally carry physical dimensions only. Shipment
     * barcodes are not part of the pricing contract.
     *
     * @param Parcel[] $parcels
     * @return array<int, array<string, array<string, int>>>
     */
    private static function quotePlaces(array $parcels): array
    {
        $places = [];
        foreach ($parcels as $parcel) {
            $places[] = [
                'physical_dims' => [
                    'weight_gross' => $parcel->getWeightGrams(),
                    'dx'           => self::millimetersToCentimeters($parcel->getLengthMillimeters()),
                    'dy'           => self::millimetersToCentimeters($parcel->getWidthMillimeters()),
                    'dz'           => self::millimetersToCentimeters($parcel->getHeightMillimeters()),
                ],
            ];
        }

        return $places;
    }

    private static function millimetersToCentimeters(int $millimeters): int
    {
        return max(1, (int) ceil($millimeters / 10));
    }

    private static function paymentMethod(PaymentDecision $paymentDecision, DeliveryDestination $destination): string
    {
        if (PaymentDecision::PREPAID === $paymentDecision->getValue()) {
            return 'already_paid';
        }

        return DeliveryDestination::COURIER === $destination->getType() ? 'postpay' : 'card_on_receipt';
    }

    private static function tariff(DeliveryDestination $destination): string
    {
        return DeliveryDestination::PICKUP === $destination->getType() ? 'self_pickup' : 'time_interval';
    }

    /** @return array<string, mixed> */
    private static function quoteDestination(QuoteRequest $request): array
    {
        $destination = $request->getDestination();
        if (DeliveryDestination::PICKUP === $destination->getType()) {
            return [ 'platform_station_id' => $destination->getLocation() ];
        }

        return [ 'address' => $request->getCourierAddressLine() ];
    }

    /** @return array<string, mixed> */
    private static function createDestination(DeliveryDestination $destination): array
    {
        if (DeliveryDestination::PICKUP === $destination->getType()) {
            return [
                'type'             => 'platform_station',
                'platform_station' => [ 'platform_id' => $destination->getLocation() ],
            ];
        }

        return [
            'type'            => 'custom_location',
            'custom_location' => [ 'details' => [ 'full_address' => $destination->getLocation() ] ],
        ];
    }

    /** @param ShipmentItem[] $items
     * @return array<int, array<string, mixed>>
     */
    private static function items(array $items): array
    {
        return array_map(
            static function (ShipmentItem $item): array {
                return [
                    'count'           => $item->getCount(),
                    'name'            => $item->getName(),
                    'article'         => $item->getArticle(),
                    'billing_details' => [
                        'unit_price'          => $item->getUnitPrice()->getMinorUnits(),
                        'assessed_unit_price' => $item->getAssessedUnitPrice()->getMinorUnits(),
                    ],
                    'place_barcode'   => $item->getPlaceBarcode(),
                    'fitting'         => $item->isFittingRequired(),
                ];
            },
            $items,
        );
    }

    /** @param ShipmentPlace[] $places
     * @return array<int, array<string, mixed>>
     */
    private static function shipmentPlaces(array $places): array
    {
        return array_map(
            static function (ShipmentPlace $place): array {
                $parcel = $place->getParcel();

                return [
                    'physical_dims' => [
                        'weight_gross' => $parcel->getWeightGrams(),
                        'dx'           => self::millimetersToCentimeters($parcel->getLengthMillimeters()),
                        'dy'           => self::millimetersToCentimeters($parcel->getWidthMillimeters()),
                        'dz'           => self::millimetersToCentimeters($parcel->getHeightMillimeters()),
                    ],
                    'barcode'       => $place->getBarcode(),
                ];
            },
            $places,
        );
    }
}
