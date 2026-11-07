<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Customer\Delivery;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

/** Closed customer vocabulary over persisted local status evidence. */
final class CustomerDeliveryStatusMapper
{
    private const STALE_AFTER_SECONDS = 86400;

    /** @var callable():DateTimeImmutable */ private $now;

    /** @param callable():DateTimeImmutable|null $now */
    public function __construct(?callable $now = null)
    {
        $this->now = $now ?? static function (): DateTimeImmutable {
            return new DateTimeImmutable('now', new \DateTimeZone('UTC'));
        };
    }

    public function leg(
        int $position,
        int $count,
        ?CustomerShipmentSnapshot $snapshot
    ): CustomerDeliveryLeg {
        if (null === $snapshot) {
            return new CustomerDeliveryLeg(
                $position,
                $count,
                'preparing',
                __('Preparing delivery', 'yandex-delivery-for-woocommerce'),
                null,
                null,
                false,
                false,
            );
        }
        [ $kind, $label, $terminal ] = $this->status($snapshot);
        [ $trackingUrl, $trackingNumber ] = $this->tracking($snapshot);
        $now = call_user_func($this->now);
        $stale = ! $terminal
            && $now instanceof DateTimeImmutable
            && $snapshot->observedAt()->getTimestamp() <= $now->getTimestamp() - self::STALE_AFTER_SECONDS;

        return new CustomerDeliveryLeg(
            $position,
            $count,
            $kind,
            $label,
            $trackingUrl,
            $trackingNumber,
            $terminal,
            $stale,
        );
    }

    /** @return array{string,string,bool} */
    private function status(CustomerShipmentSnapshot $snapshot): array
    {
        $terminal = strtoupper((string) $snapshot->terminalOutcome());
        if ('DELIVERED' === $terminal) {
            return [ 'delivered', __('Delivered', 'yandex-delivery-for-woocommerce'), true ];
        }
        if ('RETURNED' === $terminal) {
            return [ 'returned', __('Returned', 'yandex-delivery-for-woocommerce'), true ];
        }
        if ('CANCELLED' === $terminal || 'CANCELED' === $terminal) {
            return [ 'cancelled', __('Cancelled', 'yandex-delivery-for-woocommerce'), true ];
        }
        if ($snapshot->isTerminal()) {
            return [ 'unavailable', __('Final status unavailable', 'yandex-delivery-for-woocommerce'), true ];
        }

        $candidates = array_reverse($snapshot->statusHistory());
        if (null !== $snapshot->logisticsStatus()) {
            $candidates[] = $snapshot->logisticsStatus();
        }
        foreach ($candidates as $candidate) {
            $mapped = $this->providerStatus($candidate);
            if (null !== $mapped) {
                return $mapped;
            }
        }
        switch ($snapshot->state()) {
            case 'NEW':
            case 'CREATE_SENT':
            case 'OFFER_RECEIVED':
            case 'CONFIRM_SENT':
                return [ 'preparing', __('Preparing delivery', 'yandex-delivery-for-woocommerce'), false ];
            case 'CONFIRMED':
                return [ 'confirmed', __('Delivery confirmed', 'yandex-delivery-for-woocommerce'), false ];
            default:
                return [ 'unavailable', __('Status unavailable', 'yandex-delivery-for-woocommerce'), false ];
        }
    }

    /** @return array{string,string,bool}|null */
    private function providerStatus(string $status): ?array
    {
        switch (strtolower(trim($status))) {
            case 'created':
            case 'ready':
            case 'ready_for_pickup':
                return [ 'confirmed', __('Delivery confirmed', 'yandex-delivery-for-woocommerce'), false ];
            case 'delivery_in_progress':
            case 'in_transit':
                return [ 'in_transit', __('In transit', 'yandex-delivery-for-woocommerce'), false ];
            case 'delivered':
                return [ 'delivered', __('Delivered', 'yandex-delivery-for-woocommerce'), true ];
            case 'returned':
                return [ 'returned', __('Returned', 'yandex-delivery-for-woocommerce'), true ];
            case 'cancelled':
            case 'canceled':
                return [ 'cancelled', __('Cancelled', 'yandex-delivery-for-woocommerce'), true ];
            default:
                return null;
        }
    }

    /** @return array{string|null,string|null} */
    private function tracking(CustomerShipmentSnapshot $snapshot): array
    {
        foreach ([ $snapshot->pollingTracking(), $snapshot->trackingValue() ] as $value) {
            if (null === $value) {
                continue;
            }
            if (SafeWebUrl::isSafe($value)) {
                return [ $value, null ];
            }
            if (1 === preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $value)) {
                return [ null, $value ];
            }
        }

        return [ null, null ];
    }
}
