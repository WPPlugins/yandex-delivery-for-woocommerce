<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Customer\Delivery;

use Throwable;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package\InternalShippingItemMeta;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedAggregateEvidence;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidence;

/** Builds the public view only from hash-validated frozen evidence and local status snapshots. */
final class CustomerDeliveryViewReader
{
    /** @var CustomerShipmentSnapshotReader */ private $snapshots;
    /** @var CustomerDeliveryStatusMapper */ private $statuses;

    public function __construct(
        CustomerShipmentSnapshotReader $snapshots,
        ?CustomerDeliveryStatusMapper $statuses = null
    ) {
        $this->snapshots = $snapshots;
        $this->statuses = $statuses ?? new CustomerDeliveryStatusMapper();
    }

    /** @param object $order */
    public function read($order): ?CustomerDeliveryView
    {
        if (! is_object($order) || ! method_exists($order, 'get_id') || ! method_exists($order, 'get_items')) {
            return null;
        }
        try {
            $orderId = (int) $order->get_id();
            if (1 > $orderId) {
                return null;
            }
            $records = $this->records($order->get_items('shipping'));
            if (1 > count($records) || 3 < count($records)) {
                return null;
            }
            $aggregate = $this->aggregate($records);
            $evidences = array_map(static function (array $record): PreparedEvidence {
                return $record['evidence'];
            }, $records);
            $aggregate->assertMatches($evidences);
            if ($aggregate->getLegCount() !== count($records)) {
                return null;
            }
            $itemIds = array_map(static function (array $record): int {
                return $record['item_id'];
            }, $records);
            $snapshots = $this->snapshots->findForOrder($orderId, $itemIds);
            $legs = [];
            $count = count($records);
            foreach ($records as $index => $record) {
                $legs[] = $this->statuses->leg(
                    $index + 1,
                    $count,
                    $snapshots[ $record['item_id'] ] ?? null,
                );
            }
            $mode = $aggregate->getMode();

            return new CustomerDeliveryView(
                $mode,
                'pickup' === $mode
                    ? __('Pickup point delivery', 'yandex-delivery-for-woocommerce')
                    : __('Courier delivery', 'yandex-delivery-for-woocommerce'),
                $aggregate->getEstimatedDeliveryDays(),
                $legs,
            );
        } catch (Throwable $exception) {
            return null;
        }
    }

    /**
     * @param mixed $items
     * @return array<int,array{item:object,item_id:int,evidence:PreparedEvidence}>
     */
    private function records($items): array
    {
        if (! is_iterable($items)) {
            return [];
        }
        $records = [];
        $seen = [];
        foreach ($items as $item) {
            if (! is_object($item) || ! method_exists($item, 'get_meta') || ! method_exists($item, 'get_id')) {
                continue;
            }
            $json = (string) call_user_func(
                [ $item, 'get_meta' ],
                InternalShippingItemMeta::PREPARED_EVIDENCE,
                true,
            );
            $hash = (string) call_user_func(
                [ $item, 'get_meta' ],
                InternalShippingItemMeta::PREPARED_EVIDENCE_HASH,
                true,
            );
            if ('' === $json && '' === $hash) {
                continue;
            }
            if ('' === $json || '' === $hash) {
                throw new \InvalidArgumentException('Prepared public delivery evidence is incomplete.');
            }
            $itemId = (int) call_user_func([ $item, 'get_id' ]);
            if (1 > $itemId || isset($seen[ $itemId ])) {
                throw new \InvalidArgumentException('Public delivery item identity is invalid.');
            }
            $seen[ $itemId ] = true;
            $records[] = [
                'item' => $item,
                'item_id' => $itemId,
                'evidence' => PreparedEvidence::fromCanonical($json, $hash),
            ];
        }

        return $records;
    }

    /** @param array<int,array{item:object,item_id:int,evidence:PreparedEvidence}> $records */
    private function aggregate(array $records): PreparedAggregateEvidence
    {
        $aggregate = null;
        foreach ($records as $record) {
            $json = (string) call_user_func(
                [ $record['item'], 'get_meta' ], // @phpstan-ignore-line -- Woo method checked during collection.
                InternalShippingItemMeta::AGGREGATE_EVIDENCE,
                true,
            );
            $hash = (string) call_user_func(
                [ $record['item'], 'get_meta' ], // @phpstan-ignore-line -- Woo method checked during collection.
                InternalShippingItemMeta::AGGREGATE_EVIDENCE_HASH,
                true,
            );
            if ('' === $json && '' === $hash) {
                continue;
            }
            if (null !== $aggregate || '' === $json || '' === $hash) {
                throw new \InvalidArgumentException('Public aggregate evidence owner is invalid.');
            }
            $aggregate = PreparedAggregateEvidence::fromCanonical($json, $hash);
            if (! $aggregate->isCanonicalOwner($record['evidence']->getQuote()->getPackageIdentity())) {
                throw new \InvalidArgumentException('Public aggregate evidence owner differs.');
            }
        }
        if (! $aggregate instanceof PreparedAggregateEvidence) {
            throw new \InvalidArgumentException('Public aggregate evidence is unavailable.');
        }

        return $aggregate;
    }
}
