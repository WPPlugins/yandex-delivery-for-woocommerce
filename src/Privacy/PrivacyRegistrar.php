<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Privacy;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\RateIds;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\ShipmentRuntime\{
    WordPressShipmentRuntimeConfigurationAdapter
};

/** WordPress privacy hooks and retention for plugin-owned checkout evidence. */
final class PrivacyRegistrar
{
    public const CRON_HOOK = 'yandex_delivery_woocommerce_privacy_cleanup';

    private const PAGE_SIZE                   = 20;
    private const RETENTION_CLEANUP_PAGE_SIZE = 100;
    private const TERMINAL_STATUSES           = [ 'completed', 'cancelled', 'refunded', 'failed' ];
    private const PERSONAL_META_KEYS          = [
        '_ydwc_prepared_evidence_v1',
        '_ydwc_prepared_evidence_sha256',
        '_yandex_delivery_pickup_point_id',
        '_yandex_delivery_quote_reference',
    ];

    /** @var \wpdb */ private $wpdb;
    /** @var TableNames */ private $tables;
    /** @var callable */ private $orderQuery;
    /** @var callable */ private $retentionDays;
    /** @var callable */ private $siteId;
    /** @var callable */ private $now;
    /** @var bool */ private $registered = false;

    /**
     * @param callable(array<string,mixed>): array<int,object>|null $orderQuery
     * @param callable(): int|null $retentionDays
     * @param callable(): string|null $siteId
     * @param callable(): DateTimeImmutable|null $now
     */
    public function __construct(
        \wpdb $wpdb,
        TableNames $tables,
        ?callable $orderQuery = null,
        ?callable $retentionDays = null,
        ?callable $siteId = null,
        ?callable $now = null
    ) {
        $this->wpdb          = $wpdb;
        $this->tables        = $tables;
        $this->orderQuery    = null !== $orderQuery ? $orderQuery : static function (array $arguments): array {
            if (! function_exists('wc_get_orders')) {
                return [];
            }
            $orders = wc_get_orders($arguments);

            $result = [];
            if (is_array($orders)) {
                foreach ($orders as $order) {
                    if (is_object($order)) {
                        $result[] = $order;
                    }
                }
            }

            return $result;
        };
        $this->retentionDays = null !== $retentionDays ? $retentionDays : static function (): int {
            return (new WordPressShipmentRuntimeConfigurationAdapter())->load()->privacyEvidenceRetentionDays();
        };
        $this->siteId        = null !== $siteId ? $siteId : static function (): string {
            return function_exists('get_current_blog_id') ? (string) get_current_blog_id() : '1';
        };
        $this->now           = null !== $now ? $now : static function (): DateTimeImmutable {
            return new DateTimeImmutable('now', new DateTimeZone('UTC'));
        };
    }

    public static function forWordPress(\wpdb $wpdb): self
    {
        return new self($wpdb, new TableNames((string) $wpdb->prefix));
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }
        add_filter('wp_privacy_personal_data_exporters', [ $this, 'registerExporter' ]);
        add_filter('wp_privacy_personal_data_erasers', [ $this, 'registerEraser' ]);
        add_action('init', [ $this, 'scheduleRetention' ], 20, 0);
        add_action(self::CRON_HOOK, [ $this, 'cleanupExpiredEvidence' ], 10, 0);
        $this->registered = true;
    }

    /**
     * @param array<string,mixed> $exporters Existing exporters.
     * @return array<string,mixed>
     */
    public function registerExporter(array $exporters): array
    {
        $exporters['yandex-delivery-woocommerce'] = [
            'exporter_friendly_name' => __('Yandex Delivery for WooCommerce', 'yandex-delivery-for-woocommerce'),
            'callback'               => [ $this, 'exportPersonalData' ],
        ];

        return $exporters;
    }

    /**
     * @param array<string,mixed> $erasers Existing erasers.
     * @return array<string,mixed>
     */
    public function registerEraser(array $erasers): array
    {
        $erasers['yandex-delivery-woocommerce'] = [
            'eraser_friendly_name' => __('Yandex Delivery for WooCommerce', 'yandex-delivery-for-woocommerce'),
            'callback'             => [ $this, 'erasePersonalData' ],
        ];

        return $erasers;
    }

    /** @return array{data: array<int,array<string,mixed>>, done: bool} */
    public function exportPersonalData(string $emailAddress, int $page = 1): array
    {
        $orders = $this->ordersForEmail($emailAddress, $page);
        $data   = [];
        foreach ($orders as $order) {
            foreach ($this->yandexShippingItems($order) as $item) {
                $data[] = [
                    'group_id'    => 'yandex-delivery-woocommerce',
                    'group_label' => __('Yandex Delivery', 'yandex-delivery-for-woocommerce'),
                    'item_id'     => 'order-' . $this->orderId($order) . '-shipping-' . $this->itemId($item),
                    'data'        => $this->exportedItemData($order, $item),
                ];
            }
        }

        return [
            'data' => $data,
            'done' => count($orders) < self::PAGE_SIZE,
        ];
    }

    /** @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool} */
    public function erasePersonalData(string $emailAddress, int $page = 1): array
    {
        $orders        = $this->ordersForEmail($emailAddress, $page);
        $retentionDays = $this->days();
        $itemsRemoved  = false;
        $itemsRetained = false;
        $messages      = [];
        foreach ($orders as $order) {
            if ([] === $this->yandexShippingItems($order)) {
                continue;
            }
            if (! $this->isRetentionExpired($order, $retentionDays)) {
                $itemsRetained = true;
                continue;
            }
            if ($this->purgeOrderEvidence($order)) {
                $itemsRemoved = true;
            } else {
                $itemsRetained = true;
            }
        }
        if ($itemsRetained) {
            $messages[] = __(
                'Yandex Delivery evidence required for an active or retained order was not erased.',
                'yandex-delivery-for-woocommerce',
            );
        }

        return [
            'items_removed'  => $itemsRemoved,
            'items_retained' => $itemsRetained,
            'messages'       => $messages,
            'done'           => count($orders) < self::PAGE_SIZE,
        ];
    }

    public function scheduleRetention(): void
    {
        if (! function_exists('wp_next_scheduled') || ! function_exists('wp_schedule_event')) {
            return;
        }
        if (false === wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 300, 'daily', self::CRON_HOOK);
        }
    }

    /** @return int Number of orders whose plugin evidence was removed. */
    public function cleanupExpiredEvidence(): int
    {
        $retentionDays = $this->days();
        $cutoff = $this->now()->modify('-' . $retentionDays . ' days');
        if (false === $cutoff) {
            throw new RuntimeException('Retention cutoff is invalid.');
        }
        $removed = 0;
        $page    = 1;
        do {
            $orders = $this->queryOrders(
                [
                    'status'       => self::TERMINAL_STATUSES,
                    'date_created' => '<' . $cutoff->format('Y-m-d H:i:s'),
                    'limit'        => self::RETENTION_CLEANUP_PAGE_SIZE,
                    'page'         => $page,
                    'orderby'      => 'ID',
                    'order'        => 'ASC',
                    'return'       => 'objects',
                ],
            );
            foreach ($orders as $order) {
                if (! $this->hasPersonalEvidence($order) || ! $this->isRetentionExpired($order, $retentionDays)) {
                    continue;
                }
                if (! $this->purgeOrderEvidence($order)) {
                    throw new RuntimeException('Expired Yandex Delivery evidence could not be purged.');
                }
                ++$removed;
            }
            ++$page;
        } while (self::RETENTION_CLEANUP_PAGE_SIZE === count($orders));

        return $removed;
    }

    /** @return object[] */
    private function ordersForEmail(string $emailAddress, int $page): array
    {
        $emailAddress = trim($emailAddress);
        if (1 > $page || '' === $emailAddress || (function_exists('is_email') && false === is_email($emailAddress))) {
            return [];
        }

        return $this->queryOrders(
            [
                'billing_email' => $emailAddress,
                'limit'         => self::PAGE_SIZE,
                'page'          => $page,
                'orderby'       => 'ID',
                'order'         => 'ASC',
                'return'        => 'objects',
            ],
        );
    }

    /**
     * @param array<string,mixed> $arguments WooCommerce query arguments.
     * @return object[]
     */
    private function queryOrders(array $arguments): array
    {
        $orders = call_user_func($this->orderQuery, $arguments);
        $result = [];
        if (is_array($orders)) {
            foreach ($orders as $order) {
                if (is_object($order)) {
                    $result[] = $order;
                }
            }
        }

        return $result;
    }

    /**
     * @param object $order WooCommerce order.
     * @return object[]
     */
    private function yandexShippingItems($order): array
    {
        if (! method_exists($order, 'get_items')) {
            return [];
        }
        $items = $order->get_items('shipping');
        if (! is_iterable($items)) {
            return [];
        }
        /** @var object[] $result */
        $result = [];
        foreach ($items as $item) {
            if (! is_object($item) || ! method_exists($item, 'get_meta')) {
                continue;
            }
            $rate   = (string) $item->get_meta('_ydwc_selected_rate_id', true);
            $method = method_exists($item, 'get_method_id') ? (string) $item->get_method_id() : '';
            if ('yandex_delivery' === $method || 0 === strpos($rate, 'yandex_delivery_')) {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * @param object $order WooCommerce order.
     * @param object $item WooCommerce shipping item.
     * @return array<int,array{name:string,value:string}>
     */
    private function exportedItemData($order, $item): array
    {
        $data    = [
            [
                'name'  => __('Order', 'yandex-delivery-for-woocommerce'),
                'value' => '#' . $this->orderId($order),
            ],
            [
                'name'  => __('Delivery method', 'yandex-delivery-for-woocommerce'),
                'value' => $this->deliveryMethodLabel($this->itemMeta($item, '_ydwc_selected_rate_id')),
            ],
        ];
        $pointId = trim($this->itemMeta($item, '_yandex_delivery_pickup_point_id'));
        if ('' !== $pointId) {
            $data[] = [
                'name'  => __('Pickup point', 'yandex-delivery-for-woocommerce'),
                'value' => $pointId,
            ];
        }
        $evidence = json_decode($this->itemMeta($item, '_ydwc_prepared_evidence_v1'), true);
        if (is_array($evidence) && isset($evidence['destination']['type'], $evidence['destination']['location'])) {
            $data[] = [
                'name'  => __('Destination type', 'yandex-delivery-for-woocommerce'),
                'value' => $this->destinationTypeLabel((string) $evidence['destination']['type']),
            ];
            $data[] = [
                'name'  => __('Delivery destination', 'yandex-delivery-for-woocommerce'),
                'value' => (string) $evidence['destination']['location'],
            ];
        }

        return $data;
    }

    private function deliveryMethodLabel(string $rateId): string
    {
        $methodId = explode(':', trim($rateId), 2)[0];
        if (RateIds::PICKUP === $methodId) {
            return _x('Pickup delivery', 'privacy export delivery method', 'yandex-delivery-for-woocommerce');
        }
        if (RateIds::COURIER === $methodId) {
            return _x('Courier delivery', 'privacy export delivery method', 'yandex-delivery-for-woocommerce');
        }

        return __('Yandex Delivery', 'yandex-delivery-for-woocommerce');
    }

    private function destinationTypeLabel(string $type): string
    {
        if ('PICKUP' === strtoupper(trim($type))) {
            return _x('Pickup point', 'privacy export destination type', 'yandex-delivery-for-woocommerce');
        }
        if ('COURIER' === strtoupper(trim($type))) {
            return _x('Courier address', 'privacy export destination type', 'yandex-delivery-for-woocommerce');
        }

        return __('Delivery destination', 'yandex-delivery-for-woocommerce');
    }

    /** @param object $order */
    private function isRetentionExpired($order, int $retentionDays): bool
    {
        $status = method_exists($order, 'get_status') ? strtolower(preg_replace(
            '/^wc-/',
            '',
            (string) $order->get_status(),
        ) ?? '') : '';
        if (! in_array($status, self::TERMINAL_STATUSES, true)) {
            return false;
        }
        $date = null;
        foreach ([ 'get_date_completed', 'get_date_modified', 'get_date_created' ] as $method) {
            if (method_exists($order, $method)) {
                $candidate = $order->$method();
                if (is_object($candidate) && method_exists($candidate, 'getTimestamp')) {
                    $date = (int) $candidate->getTimestamp();
                    break;
                }
            }
        }
        if (null === $date) {
            return false;
        }

        return $date <= $this->now()->getTimestamp() - ($retentionDays * 86400);
    }

    /** @param object $order */
    private function hasPersonalEvidence($order): bool
    {
        foreach ($this->yandexShippingItems($order) as $item) {
            foreach (self::PERSONAL_META_KEYS as $key) {
                if ('' !== $this->itemMeta($item, $key)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param object $order */
    private function purgeOrderEvidence($order): bool
    {
        $wpdb = $this->wpdb;
        $orderId = $this->orderId($order);
        $siteId  = trim((string) call_user_func($this->siteId));
        if (1 > $orderId || '' === $siteId) {
            return false;
        }
        $affectedRows = $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE site_id=%s AND order_id=%d",
            TableNames::validatedIdentifier($this->tables->shipmentInputs()),
            $siteId,
            $orderId,
        ));
        if (false === $affectedRows || '' !== (string) $wpdb->last_error) {
            return false;
        }
        foreach ($this->yandexShippingItems($order) as $item) {
            if (! method_exists($item, 'delete_meta_data') || ! method_exists($item, 'save')) {
                return false;
            }
            foreach (self::PERSONAL_META_KEYS as $key) {
                call_user_func([ $item, 'delete_meta_data' ], $key);
            }
            call_user_func([ $item, 'save' ]);
        }

        return true;
    }

    private function days(): int
    {
        $days = (int) call_user_func($this->retentionDays);

        return min(3650, max(1, $days));
    }

    private function now(): DateTimeImmutable
    {
        $now = call_user_func($this->now);
        if (! $now instanceof DateTimeImmutable) {
            throw new RuntimeException('Privacy clock is invalid.');
        }

        return $now;
    }

    /** @param object $order */
    private function orderId($order): int
    {
        return method_exists($order, 'get_id') ? (int) $order->get_id() : 0;
    }

    /** @param object $item */
    private function itemId($item): int
    {
        return method_exists($item, 'get_id') ? (int) $item->get_id() : 0;
    }

    /** @param object $item */
    private function itemMeta($item, string $key): string
    {
        return method_exists($item, 'get_meta') ? (string) call_user_func([ $item, 'get_meta' ], $key, true) : '';
    }
}
