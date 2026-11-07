<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Point\Endpoint;

use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint\PickupPointSchedule;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint\PickupPointServices;

/** One browser-safe pickup-point projection shared by search and selection responses. */
final class PickupPointPublicView
{
    /** @return array<string, mixed> */
    public static function fromPoint(PickupPoint $point): array
    {
        $dayOffs = [];
        foreach ($point->getDayOffs() as $dayOff) {
            $dayOffs[] = [
                'timestamp' => $dayOff->getTimestamp(),
                'date_utc'  => $dayOff->getDateUtc(),
            ];
        }

        return [
            'id'                    => $point->getId(),
            'name'                  => $point->getName(),
            'full_address'          => $point->getFullAddress(),
            'lat'                   => $point->getLat(),
            'long'                  => $point->getLong(),
            'type'                  => $point->getType(),
            'payment_methods'       => $point->getPaymentMethods(),
            'available_for_dropoff' => $point->isAvailableForDropoff(),
            'operator_id'           => $point->getOperatorId(),
            'schedule'              => self::schedule($point->getSchedule()),
            'dayoffs'               => $dayOffs,
            'services'              => self::services($point->getServices()),
        ];
    }

    /** @param mixed $value */
    public static function isSafe($value): bool
    {
        $expectedKeys = [
            'id', 'name', 'full_address', 'lat', 'long', 'type', 'payment_methods',
            'available_for_dropoff', 'operator_id', 'schedule', 'dayoffs', 'services',
        ];
        if (! is_array($value) || ! self::hasExactKeys($value, $expectedKeys)) {
            return false;
        }
        foreach ([ 'id', 'name', 'full_address' ] as $key) {
            if (! is_string($value[ $key ]) || '' === trim($value[ $key ])) {
                return false;
            }
        }
        if (
            ! self::coordinate($value['lat'], -90.0, 90.0)
            || ! self::coordinate($value['long'], -180.0, 180.0)
            || ! in_array($value['type'], [ PickupPoint::TYPE_PICKUP_POINT, PickupPoint::TYPE_TERMINAL ], true)
            || ! self::stringList($value['payment_methods'])
            || ! is_bool($value['available_for_dropoff'])
            || ! self::safeSchedule($value['schedule'])
            || ! self::safeDayOffs($value['dayoffs'])
            || ! self::safeServices($value['services'])
        ) {
            return false;
        }
        if (
            null !== $value['operator_id']
            && (! is_string($value['operator_id']) || '' === trim($value['operator_id']))
        ) {
            return false;
        }

        return true;
    }

    /** @return array<string, mixed>|null */
    private static function schedule(?PickupPointSchedule $schedule): ?array
    {
        if (null === $schedule) {
            return null;
        }
        $restrictions = [];
        foreach ($schedule->getRestrictions() as $restriction) {
            $restrictions[] = [
                'days'              => $restriction->getDays(),
                'time_from_minutes' => $restriction->getTimeFromMinutes(),
                'time_to_minutes'   => $restriction->getTimeToMinutes(),
            ];
        }

        return [
            'time_zone_offset_hours' => $schedule->getTimeZoneOffsetHours(),
            'restrictions'           => $restrictions,
        ];
    }

    /** @return array<string, bool|null>|null */
    private static function services(?PickupPointServices $services): ?array
    {
        if (null === $services) {
            return null;
        }

        return [
            'fitting_allowed'        => $services->isFittingAllowed(),
            'partial_refuse_allowed' => $services->isPartialRefuseAllowed(),
            'unboxing_allowed'       => $services->isUnboxingAllowed(),
        ];
    }

    /** @param mixed $value */
    private static function safeSchedule($value): bool
    {
        if (null === $value) {
            return true;
        }
        if (
            ! is_array($value)
            || ! self::hasExactKeys($value, [ 'time_zone_offset_hours', 'restrictions' ])
            || null !== $value['time_zone_offset_hours'] && ! is_int($value['time_zone_offset_hours'])
            || ! is_array($value['restrictions'])
            || array_values($value['restrictions']) !== $value['restrictions']
        ) {
            return false;
        }
        foreach ($value['restrictions'] as $restriction) {
            if (
                ! is_array($restriction)
                || ! self::hasExactKeys($restriction, [ 'days', 'time_from_minutes', 'time_to_minutes' ])
                || ! is_array($restriction['days'])
                || array_values($restriction['days']) !== $restriction['days']
                || count(array_unique($restriction['days'])) !== count($restriction['days'])
                || ! self::dayList($restriction['days'])
                || ! self::minute($restriction['time_from_minutes'])
                || ! self::minute($restriction['time_to_minutes'])
            ) {
                return false;
            }
        }

        return true;
    }

    /** @param mixed $value */
    private static function safeDayOffs($value): bool
    {
        if (! is_array($value) || array_values($value) !== $value) {
            return false;
        }
        foreach ($value as $dayOff) {
            if (
                ! is_array($dayOff)
                || ! self::hasExactKeys($dayOff, [ 'timestamp', 'date_utc' ])
                || ! is_int($dayOff['timestamp'])
                || 0 > $dayOff['timestamp']
                || ! is_string($dayOff['date_utc'])
                || '' === trim($dayOff['date_utc'])
            ) {
                return false;
            }
        }

        return true;
    }

    /** @param mixed $value */
    private static function safeServices($value): bool
    {
        if (null === $value) {
            return true;
        }
        $expectedKeys = [ 'fitting_allowed', 'partial_refuse_allowed', 'unboxing_allowed' ];
        if (! is_array($value) || ! self::hasExactKeys($value, $expectedKeys)) {
            return false;
        }
        foreach ($value as $flag) {
            if (null !== $flag && ! is_bool($flag)) {
                return false;
            }
        }

        return true;
    }

    /** @param mixed $value */
    private static function coordinate($value, float $minimum, float $maximum): bool
    {
        if (! is_int($value) && ! is_float($value)) {
            return false;
        }
        $value = (float) $value;

        return ! is_infinite($value) && ! is_nan($value) && $minimum <= $value && $maximum >= $value;
    }

    /** @param mixed $value */
    private static function stringList($value): bool
    {
        if (! is_array($value) || array_values($value) !== $value) {
            return false;
        }
        foreach ($value as $item) {
            if (! is_string($item) || '' === trim($item)) {
                return false;
            }
        }

        return true;
    }

    /** @param mixed[] $days */
    private static function dayList(array $days): bool
    {
        foreach ($days as $day) {
            if (! is_int($day) || 1 > $day || 7 < $day) {
                return false;
            }
        }

        return true;
    }

    /** @param mixed $value */
    private static function minute($value): bool
    {
        return null === $value || is_int($value) && 0 <= $value && 1439 >= $value;
    }

    /**
     * @param array<mixed> $value
     * @param string[]     $keys
     */
    private static function hasExactKeys(array $value, array $keys): bool
    {
        return count($value) === count($keys)
            && [] === array_diff($keys, array_keys($value))
            && [] === array_diff(array_keys($value), $keys);
    }
}
