<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Merchant\Runtime;

use Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot\ResolvedPackageSnapshotCodec;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputException;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\PlacePlan\PlacePlanRecordCodec;
use Yandex\Delivery\WooCommerce\Application\Shipment\PlacePlan\MerchantPlacePlanRuntime;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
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
use Yandex\Delivery\WooCommerce\Module\Checkout\CanonicalJson;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidence;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedOrderEvidence;

/** Merchant selection is scoped to the saved order, never to the administrator's cart. */
final class OrderPickupEditor
{
    /** @var ShipmentInputRuntime */
    private $inputs;

    /** @var MerchantPlacePlanRuntime */
    private $placePlans;

    public function __construct(ShipmentInputRuntime $inputs, MerchantPlacePlanRuntime $placePlans)
    {
        $this->inputs = $inputs;
        $this->placePlans = $placePlans;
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
            || in_array($order->get_status(), ['cancelled', 'refunded', 'trash', 'checkout-draft'], true)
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
        if ('completed' === $order->get_status() || [] !== self::startedItems($order)) {
            throw new ShipmentInputException('pickup_unavailable');
        }
        $repacked = [];
        $runtime = $this->runtime($order, [], $repacked);
        $payments = new PickupGroupPaymentPolicy();
        $method = $payments->searchMethod($payments->decide($runtime->pickupDeliveryGroup(), $runtime));
        $points = $runtime->search(PickupPointSearchQuery::inCityForPickup($city, $method));

        return ['points' => array_map([PickupPointPublicView::class, 'fromPoint'], $points->getPoints())];
    }

    /** @return array<string,mixed> */
    public function preview(\WC_Order $order, ?string $pointId = null): array
    {
        if (null === $pointId) {
            // Recalculation must use the same saved point for every shipping line.
            $points = [];
            /** @var \WC_Order_Item_Shipping $item */
            foreach ($order->get_items('shipping') as $item) {
                $points[] = trim((string) $item->get_meta(Meta::PICKUP_POINT_ID, true));
            }
            if (1 !== count(array_unique($points)) || '' === $points[0]) {
                throw new ShipmentInputException('selection_mismatch');
            }
            $pointId = $points[0];
        }

        return $this->quote($order, $pointId)[0];
    }

    public function save(\WC_Order $order, string $pointId, string $confirmation): void
    {
        $this->inputs->changePickup(
            $order,
            new ShipmentLock(new WpLock(), 300),
            function (\WC_Order $fresh) use ($pointId, $confirmation): PreparedOrderEvidence {
                [$preview, $prepared] = $this->quote($fresh, $pointId);
                if ($preview['blocked']) {
                    throw new ShipmentInputException('pickup_payment_changed');
                }
                if (! hash_equals($preview['confirmation'], $confirmation)) {
                    throw new ShipmentInputException('pickup_quote_stale');
                }

                return $prepared;
            },
        );
    }

    /** @return array{array<string,mixed>,PreparedOrderEvidence} */
    private function quote(\WC_Order $order, string $pointId): array
    {
        $started = self::startedItems($order);
        $locked = [] !== $started || 'completed' === $order->get_status();
        $previous = [];
        $fixed = [];
        $owner = null;
        /** @var \WC_Order_Item_Shipping $item */
        foreach ($order->get_items('shipping') as $item) {
            $saved = $item->get_meta(Meta::PICKUP_POINT_ID, true);
            if ($locked && ('' === trim($pointId) || $pointId !== $saved)) {
                throw new ShipmentInputException('pickup_unavailable');
            }
            $isOwner = [] !== $started && 'owner' === $item->get_meta(Meta::GROUP_ROLE, true);
            $isStarted = isset($started[$item->get_id()]);
            if ($isOwner || $isStarted) {
                $evidence = self::savedEvidence($item);
                if ($isOwner) {
                    $owner = $evidence->getQuote()->getPackageIdentity();
                }
                if ($isStarted) {
                    $fixed[] = $evidence;
                }
            }
            $previous[$item->get_id()] = [
                $item->get_meta(Meta::PREPARED_EVIDENCE_HASH, true),
                $saved,
                $item->get_total(),
            ];
        }
        $repacked = [];
        $runtime = $this->runtime($order, $started, $repacked);
        [$selection] = WordPressSelectionMutation::prepareGroupSelection($runtime, $pointId, new SystemClock());
        $point = $selection->getPickupPoint();
        if (null === $point) {
            throw new ShipmentInputException('selection_mismatch');
        }
        $raw = 0;
        $records = [];
        $hashes = [];
        $legs = array_values($selection->getRecords());
        $decision = $legs[0]['evidence']->getPaymentDecision()->getValue();
        // Keep started shipments in the total without replacing their original quotes.
        foreach ($fixed as $evidence) {
            $destination = $evidence->getDestination()->getSelection();
            if (
                null === $destination || $destination->getPickupPoint()->getId() !== $pointId
                || $evidence->getPaymentDecision()->getValue() !== $decision
            ) {
                throw new ShipmentInputException('selection_mismatch');
            }
            $hashes[] = $evidence->sha256();
            $legs[] = ['evidence' => $evidence, 'started' => true];
        }
        foreach ($legs as $leg) {
            $evidence = $leg['evidence'];
            $quote = $evidence->getQuote();
            $identity = $quote->getPackageIdentity();
            $raw += $quote->getRawPrice()->getMinorUnits();
            $records[] = [
                'identity' => $identity,
                'fingerprint' => $quote->getFingerprint(),
                'evidence' => $evidence,
                'started' => $leg['started'] ?? false,
                'reset_manual_plan' => isset($repacked[$identity->getScope()->getPackageKey()]),
            ];
        }
        if ([] === $started) {
            $prepared = PreparedOrderEvidence::fromGroup($selection, $records[0]['identity'], $records);
        } else {
            if (null === $owner || count($fixed) !== count($started)) {
                throw new ShipmentInputException('aggregate_mismatch');
            }
            $prepared = PreparedOrderEvidence::capture(
                hash('sha256', CanonicalJson::encode([$selection->getGroupFingerprint(), $hashes])),
                hash('sha256', CanonicalJson::encode([$selection->getAggregateFingerprint(), $hashes])),
                'pickup',
                $owner,
                $records,
            );
        }
        $aggregate = $prepared->getAggregate();
        if (null === $aggregate) {
            throw new ShipmentInputException('aggregate_mismatch');
        }
        $price = $aggregate->getTotalPriceMinorUnits();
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
            'days' => $aggregate->getEstimatedDeliveryDays(),
            'repacked' => [] !== $repacked,
        ];
        // Only stable terms belong here. A fresh provider quote can have a different ID and expiry.
        $terms = wp_json_encode([
            get_current_blog_id(), get_current_user_id(), $order->get_id(), $previous, $preview,
            $aggregate->getGroupFingerprint(), $selection->getPaymentContextFingerprint(),
            $decision, $started, $repacked,
        ]);
        if (! is_string($terms)) {
            throw new ShipmentInputException('evidence_malformed');
        }
        $preview['confirmation'] = hash_hmac('sha256', $terms, wp_salt('nonce'));

        return [$preview, $prepared];
    }

    private static function savedEvidence(\WC_Order_Item_Shipping $item): PreparedEvidence
    {
        return PreparedEvidence::fromCanonical(
            (string) $item->get_meta(Meta::PREPARED_EVIDENCE, true),
            (string) $item->get_meta(Meta::PREPARED_EVIDENCE_HASH, true),
        );
    }

    /** @return array<int,true> */
    private static function startedItems(\WC_Order $order): array
    {
        global $wpdb;
        if (! self::eligible($order)) {
            throw new ShipmentInputException('pickup_unavailable');
        }
        // Include removed shipping lines. An orphaned provider identity must still prevent edits.
        $table = (new TableNames($wpdb->prefix))->shipments();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read current execution identities under creation locks.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT shipping_item_id FROM %i WHERE site_id = %s AND order_id = %d ORDER BY shipping_item_id',
            $table,
            (string) get_current_blog_id(),
            $order->get_id(),
        ), ARRAY_A);
        if (! is_array($rows) || '' !== $wpdb->last_error) {
            throw new ShipmentInputException('persistence_conflict');
        }

        return array_fill_keys(array_map('intval', array_column($rows, 'shipping_item_id')), true);
    }

    /**
     * @param array<int,true> $started
     * @param array<string|int,string> $repacked Original plans bound to the confirmation, indexed by package.
     */
    private function runtime(\WC_Order $order, array $started, array &$repacked): WordPressCheckoutRuntime
    {
        $packages = [];
        $keys = [];
        foreach (self::packages($order) as $package) {
            if (isset($started[$package['shipping_item_id']])) {
                continue;
            }
            $packages[] = $package;
            $keys[$package['package_key']] = new ShipmentKey(
                (string) get_current_blog_id(),
                $order->get_id(),
                $package['shipping_item_id'],
            );
        }

        if ([] === $packages || count($packages) + count($started) !== count($order->get_items('shipping'))) {
            throw new ShipmentInputException('pickup_unavailable');
        }

        return WordPressCheckoutRuntime::forOrder(
            $order->get_id(),
            $packages,
            $order->get_payment_method(),
            function (PackageScope $scope, MappedPackage $mapped) use ($keys, $order, &$repacked): ?PlacePlan {
                $packageKey = $scope->getPackageKey();
                $key = $keys[$packageKey];
                /** @var \WC_Order_Item_Shipping $item */
                $item = $order->get_items('shipping')[$key->getShippingItemId()];
                // Decode allocations against the lines they were saved for, before checking the live order.
                $original = $mapped;
                if ('' !== $item->get_meta(Meta::PREPARED_EVIDENCE, true)) {
                    $payload = self::savedEvidence($item)->payload();
                    $original = (new ResolvedPackageSnapshotCodec())->decode($payload['resolved'])->getPackage();
                }
                $plan = $this->placePlans->load($key, $original);
                if (null === $plan) {
                    return null;
                }
                if (! $this->inputs->canReuseManualPlan($key, $mapped)) {
                    $repacked[$packageKey] = hash('sha256', (new PlacePlanRecordCodec())->encode($plan));

                    return null;
                }

                return new PlacePlan($mapped, $plan->getPlaces());
            },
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
                throw new ShipmentInputException('package_drift');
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
                throw new ShipmentInputException('aggregate_mismatch');
            }
            $package = ['package_key' => $key, 'contents' => $contents[$key], 'destination' => $address];
            unset($contents[$key]);
            $instance = (int) $item->get_meta(Meta::SHIPPING_METHOD_INSTANCE_ID, true)
                ?: (int) $item->get_instance_id();
            if (0 === $instance) {
                if (! function_exists('wc_get_shipping_zone')) {
                    throw new ShipmentInputException('pickup_unavailable');
                }
                $zone = wc_get_shipping_zone($package);
                $matches = [];
                foreach ($zone->get_shipping_methods(true) as $method) {
                    if (RateIds::METHOD === $method->id) {
                        $matches[] = $method->instance_id;
                    }
                }
                if (1 !== count($matches)) {
                    throw new ShipmentInputException('pickup_unavailable');
                }
                $instance = $matches[0];
            }
            $package['rates'] = [RateIds::pickupRateId($instance) => []];
            $package['shipping_item_id'] = $item->get_id();
            $packages[] = $package;
        }
        if ([] !== $contents || [] === $packages) {
            throw new ShipmentInputException('aggregate_mismatch');
        }

        return $packages;
    }
}
