<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Merchant\Runtime;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Application\Selection\PickupGroupPaymentPolicy;
use Yandex\Delivery\WooCommerce\Application\Shipment\Concurrency\ShipmentLock;
use Yandex\Delivery\WooCommerce\Checkout\Point\Endpoint\PickupPointPublicView;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointSearchQuery;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package\InternalShippingItemMeta as Meta;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputRuntime;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipping\RateIds;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Checkout\WordPressCheckoutRuntime;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Checkout\WordPressSelectionMutation;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WpLock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\SystemClock;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedOrderEvidence;

/** Merchant selection is scoped to the saved order, never to the administrator's cart. */
final class OrderPickupEditor
{
    /** @var ShipmentInputRuntime */
    private $inputs;

    public function __construct(ShipmentInputRuntime $inputs)
    {
        $this->inputs = $inputs;
    }

    public static function canEdit(int $orderId): bool
    {
        // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers this order meta capability.
        return function_exists('current_user_can') && current_user_can('edit_shop_order', $orderId);
    }

    public static function eligible(\WC_Order $order): bool
    {
        if (
            ! method_exists($order, 'get_status')
            || in_array($order->get_status(), ['cancelled', 'refunded', 'completed', 'trash', 'checkout-draft'], true)
            || 'RUB' !== $order->get_currency() || '' === trim($order->get_payment_method())
        ) {
            return false;
        }
        /** @var \WC_Order_Item_Shipping[] $items */
        $items = $order->get_items('shipping');
        foreach ($items as $item) {
            $rate = (string) $item->get_meta(Meta::SELECTED_RATE_ID, true);
            if (
                ! in_array($item->get_method_id(), [RateIds::METHOD, RateIds::PICKUP], true)
                || ('' !== $rate && 0 !== strpos($rate, RateIds::PICKUP . ':'))
                || 'courier' === $item->get_meta(Meta::GROUP_MODE, true)
                || 0 >= $item->get_id()
            ) {
                return false;
            }
        }

        return [] !== $items;
    }

    /** @return array<string,mixed> */
    public function search(\WC_Order $order, int $city): array
    {
        $runtime = $this->runtime($order);
        $payments = new PickupGroupPaymentPolicy();
        $method = $payments->searchMethod($payments->decide($runtime->pickupDeliveryGroup(), $runtime));
        $points = $runtime->search(PickupPointSearchQuery::inCityForPickup($city, $method));

        return ['points' => array_map([PickupPointPublicView::class, 'fromPoint'], $points->getPoints())];
    }

    /** @return array<string,mixed> */
    public function preview(\WC_Order $order, string $pointId): array
    {
        return $this->quote($order, $pointId)[0];
    }

    public function save(\WC_Order $order, string $pointId, string $confirmation): void
    {
        $this->inputs->changePickup(
            $order,
            new ShipmentLock(new WpLock(), 300),
            function (\WC_Order $fresh) use ($pointId, $confirmation): PreparedOrderEvidence {
                [$preview, $prepared] = $this->quote($fresh, $pointId);
                if ($preview['blocked'] || ! hash_equals($preview['confirmation'], $confirmation)) {
                    throw new InvalidArgumentException('Pickup quote or order changed.');
                }

                return $prepared;
            },
        );
    }

    /** @return array{array<string,mixed>,PreparedOrderEvidence} */
    private function quote(\WC_Order $order, string $pointId): array
    {
        $runtime = $this->runtime($order);
        [$selection] = WordPressSelectionMutation::prepareGroupSelection($runtime, $pointId, new SystemClock());
        $point = $selection->getPickupPoint();
        if (null === $point) {
            throw new InvalidArgumentException('Pickup point missing.');
        }
        $price = $selection->getTotalPrice()->getMinorUnits();
        $raw = 0;
        $records = [];
        $previous = [];
        /** @var \WC_Order_Item_Shipping $item */
        foreach ($order->get_items('shipping') as $item) {
            $previous[$item->get_id()] = [
                $item->get_meta(Meta::PREPARED_EVIDENCE_HASH, true),
                $item->get_meta(Meta::PICKUP_POINT_ID, true),
                $item->get_total(),
            ];
        }
        foreach ($selection->getRecords() as $leg) {
            $evidence = $leg['evidence'];
            $quote = $evidence->getQuote();
            $raw += $quote->getRawPrice()->getMinorUnits();
            $records[] = [
                'identity' => $quote->getPackageIdentity(),
                'fingerprint' => $quote->getFingerprint(),
                'evidence' => $evidence,
            ];
        }
        $prepared = PreparedOrderEvidence::fromGroup($selection, $records[0]['identity'], $records);
        $decision = $records[0]['evidence']->getPaymentDecision()->getValue();
        $amount = sprintf('%d.%02d', intdiv($price, 100), $price % 100);
        $orderCharge = wc_format_decimal($order->get_shipping_total(), 2);
        $postpaid = PaymentDecision::CARD_ON_RECEIPT === $decision;
        $preview = [
            'point_id' => $point->getId(),
            'address' => $point->getFullAddress(),
            'price' => $amount . ' ₽',
            'order_charge' => $orderCharge . ' ₽',
            'estimate' => sprintf('%d.%02d ₽', intdiv($raw, 100), $raw % 100),
            'postpaid' => $postpaid,
            'blocked' => $postpaid && $orderCharge !== $amount,
            'days' => $selection->getEstimatedDeliveryDays(),
        ];
        // Only stable terms belong here. A fresh provider quote can have a different ID and expiry.
        $terms = wp_json_encode([
            get_current_blog_id(), get_current_user_id(), $order->get_id(), $previous, $preview,
            $selection->getGroupFingerprint(), $selection->getPaymentContextFingerprint(), $decision,
        ]);
        if (! is_string($terms)) {
            throw new InvalidArgumentException('Cannot encode pickup terms.');
        }
        $preview['confirmation'] = hash_hmac('sha256', $terms, wp_salt('nonce'));

        return [$preview, $prepared];
    }

    private function runtime(\WC_Order $order): WordPressCheckoutRuntime
    {
        global $wpdb;
        if (! self::eligible($order)) {
            throw new InvalidArgumentException('Order is not editable.');
        }
        // A merchant may have replaced the shipping line since the first shipment was created.
        $table = (new TableNames($wpdb->prefix))->shipments();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Check all shipping item IDs without stale cache.
        $shipment = $wpdb->get_var($wpdb->prepare(
            'SELECT 1 FROM %i WHERE site_id = %s AND order_id = %d LIMIT 1',
            $table,
            (string) get_current_blog_id(),
            $order->get_id(),
        ));
        if (null !== $shipment || '' !== $wpdb->last_error) {
            throw new InvalidArgumentException('Shipment already exists or could not be checked.');
        }

        return WordPressCheckoutRuntime::forOrder(
            $order->get_id(),
            self::packages($order),
            $order->get_payment_method(),
        );
    }

    /** @return array<int,array<string,mixed>> */
    private static function packages(\WC_Order $order): array
    {
        $address = ShipmentInputRuntime::currentAddress($order);
        /** @var \WC_Order_Item_Shipping[] $shipping */
        $shipping = $order->get_items('shipping');
        $contents = [];
        /** @var \WC_Order_Item_Product $line */
        foreach ($order->get_items('line_item') as $line) {
            $product = $line->get_product();
            if (! $product) {
                throw new InvalidArgumentException('The product no longer exists.');
            }
            $key = (string) $line->get_meta(Meta::PACKAGE_KEY, true);
            if (! $product->needs_shipping() && '' === $key) {
                continue;
            }
            $contents[$key][] = [
                'data' => $product,
                'product_id' => $line->get_product_id(),
                'variation_id' => $line->get_variation_id(),
                'quantity' => $line->get_quantity(),
                'line_total' => $line->get_total(),
                'line_tax' => $line->get_total_tax(),
            ];
        }
        $packages = [];
        foreach ($shipping as $item) {
            $key = (string) $item->get_meta(Meta::PACKAGE_KEY, true);
            if (1 === count($shipping)) {
                if ('' === $key) {
                    $knownKey = array_key_first(array_diff_key($contents, ['' => true]));
                    $key = (string) ($knownKey ?? 'order-' . $order->get_id());
                }
                $contents[$key] = array_merge($contents[$key] ?? [], $contents[''] ?? []);
                unset($contents['']);
            }
            if ('' === $key || empty($contents[$key])) {
                throw new InvalidArgumentException('The order package cannot be matched.');
            }
            $package = ['package_key' => $key, 'contents' => $contents[$key], 'destination' => $address];
            unset($contents[$key]);
            $instance = (int) $item->get_meta(Meta::SHIPPING_METHOD_INSTANCE_ID, true)
                ?: (int) $item->get_instance_id();
            if (0 === $instance) {
                if (! function_exists('wc_get_shipping_zone')) {
                    throw new InvalidArgumentException('Shipping zones unavailable.');
                }
                $zone = wc_get_shipping_zone($package);
                $matches = [];
                foreach ($zone->get_shipping_methods(true) as $method) {
                    if (RateIds::METHOD === $method->id) {
                        $matches[] = $method->instance_id;
                    }
                }
                if (1 !== count($matches)) {
                    throw new InvalidArgumentException('The shipping method is ambiguous.');
                }
                $instance = $matches[0];
            }
            $package['rates'] = [RateIds::pickupRateId($instance) => []];
            $packages[] = $package;
        }
        if ([] !== $contents || [] === $packages) {
            throw new InvalidArgumentException('Unexpected package membership.');
        }

        return $packages;
    }
}
