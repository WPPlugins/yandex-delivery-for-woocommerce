<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidence;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedGroupSelection;

/** Strict current-schema codec for the one checkout group selection. */
final class PreparedGroupSelectionCodec
{
    /** @return array<string, mixed> */
    public function encode(PreparedGroupSelection $selection): array
    {
        $records = [];
        foreach ($selection->getRecords() as $record) {
            $evidence = $record['evidence'];
            $records[] = [
                'package_identity_key' => $evidence->packageIdentityKey(),
                'offer_fingerprint'    => $record['offer_fingerprint'],
                'prepared_json'        => $evidence->json(),
                'prepared_sha256'      => $evidence->sha256(),
            ];
        }

        return [
            'schema_version'             => PreparedGroupSelection::SCHEMA_VERSION,
            'group_fingerprint'          => $selection->getGroupFingerprint(),
            'aggregate_fingerprint'      => $selection->getAggregateFingerprint(),
            'mode'                       => $selection->getMode(),
            'payment_context_fingerprint' => $selection->getPaymentContextFingerprint(),
            'pickup_point_id'            => null === $selection->getPickupPoint()
                ? null
                : $selection->getPickupPoint()->getId(),
            'total_price_minor_units'    => $selection->getTotalPrice()->getMinorUnits(),
            'estimated_delivery_days'    => $selection->getEstimatedDeliveryDays(),
            'records'                    => $records,
        ];
    }

    /** @param array<string, mixed> $payload */
    public function decode(array $payload): PreparedGroupSelection
    {
        $keys = [
            'schema_version',
            'group_fingerprint',
            'aggregate_fingerprint',
            'mode',
            'payment_context_fingerprint',
            'pickup_point_id',
            'total_price_minor_units',
            'estimated_delivery_days',
            'records',
        ];
        if (
            ! self::hasExactKeys($payload, $keys)
            || PreparedGroupSelection::SCHEMA_VERSION !== $payload['schema_version']
            || ! is_string($payload['group_fingerprint'])
            || ! is_string($payload['aggregate_fingerprint'])
            || ! is_string($payload['mode'])
            || ! is_string($payload['payment_context_fingerprint'])
            || (null !== $payload['pickup_point_id'] && ! is_string($payload['pickup_point_id']))
            || ! is_int($payload['total_price_minor_units'])
            || 0 > $payload['total_price_minor_units']
            || (null !== $payload['estimated_delivery_days'] && ! is_int($payload['estimated_delivery_days']))
            || ! is_array($payload['records'])
            || [] === $payload['records']
            || array_values($payload['records']) !== $payload['records']
        ) {
            throw new InvalidArgumentException('Prepared group selection payload is malformed.');
        }

        $records = [];
        foreach ($payload['records'] as $record) {
            if (
                ! is_array($record)
                || ! self::hasExactKeys(
                    $record,
                    [ 'package_identity_key', 'offer_fingerprint', 'prepared_json', 'prepared_sha256' ],
                )
                || ! is_string($record['package_identity_key'])
                || ! is_string($record['offer_fingerprint'])
                || ! is_string($record['prepared_json'])
                || ! is_string($record['prepared_sha256'])
            ) {
                throw new InvalidArgumentException('Prepared group selection record is malformed.');
            }
            $evidence = PreparedEvidence::fromCanonical(
                $record['prepared_json'],
                $record['prepared_sha256'],
            );
            if (! hash_equals($record['package_identity_key'], $evidence->packageIdentityKey())) {
                throw new InvalidArgumentException('Prepared group record identity is invalid.');
            }
            $records[] = [
                'evidence'          => $evidence,
                'offer_fingerprint' => $record['offer_fingerprint'],
            ];
        }

        return PreparedGroupSelection::restore(
            $payload['group_fingerprint'],
            $payload['aggregate_fingerprint'],
            $payload['mode'],
            $payload['payment_context_fingerprint'],
            $payload['total_price_minor_units'],
            $payload['estimated_delivery_days'],
            $payload['pickup_point_id'],
            $records,
        );
    }

    /**
     * @param array<string, mixed> $value
     * @param string[]             $keys
     */
    private static function hasExactKeys(array $value, array $keys): bool
    {
        return count($value) === count($keys) && ! array_diff(array_keys($value), $keys);
    }
}
