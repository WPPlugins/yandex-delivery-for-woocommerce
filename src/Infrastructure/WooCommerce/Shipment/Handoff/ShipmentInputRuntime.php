<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff;

use DomainException;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Application\Quote\Request\QuoteRequestFactory;
use Yandex\Delivery\WooCommerce\Application\Shipment\Create\ShipmentCreateInputLoader;
use Yandex\Delivery\WooCommerce\Application\Shipment\Concurrency\ShipmentLock;
use Yandex\Delivery\WooCommerce\Application\Shipment\PlacePlan\ShipmentPlacePlanResolver;
use Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot\ResolvedPackageSnapshotCodec;
use Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot\ResolvedPackageSnapshotFactory;
use Yandex\Delivery\WooCommerce\Checkout\Package\Input\NormalizedAddress;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedPackage;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedItem;
use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\WooItemMapper;
use Yandex\Delivery\WooCommerce\Domain\Dto\CreateShipmentData;
use Yandex\Delivery\WooCommerce\Domain\Dto\CreateShipmentRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryDestination;
use Yandex\Delivery\WooCommerce\Domain\Dto\Recipient;
use Yandex\Delivery\WooCommerce\Domain\Dto\ResolvedPackageSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentItem;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentPlace;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseContext;
use Yandex\Delivery\WooCommerce\Domain\Model\PlacePlan;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package\OrderPackageShippingItemMapper;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package\InternalShippingItemMeta;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package\ShippingItemPackageMetadataWriter;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Identity\WpdbOperatorRequestIdentityStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Input\ShipmentInputRecord;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Input\WpdbShipmentInputStore;
use Yandex\Delivery\WooCommerce\Module\Checkout\CheckoutModule;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedOrderEvidence;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidence;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidenceException;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedAggregateEvidence;
use Yandex\Delivery\WooCommerce\Ports\ShipmentRepository;

/**
 * The only merchant-facing T341 seam. It accepts a persisted Woo order and
 * only returns evidence-backed input; it never calls a provider or scheduler.
 */
final class ShipmentInputRuntime implements ShipmentCreateInputLoader
{
    public const SAFE_ERROR_CODES = [
        'shipping_item_not_found', 'evidence_missing', 'evidence_malformed', 'evidence_hash_invalid',
        'evidence_expired', 'identity_mismatch', 'package_drift', 'destination_drift',
        'selection_mismatch', 'payment_mismatch', 'source_mismatch', 'aggregate_mismatch',
        'persistence_conflict', 'pickup_quote_stale', 'pickup_payment_changed', 'pickup_unavailable',
        'pickup_forbidden', 'claim_conflict',
    ];

    /** @var WpdbShipmentInputStore */ private $inputs;
    /** @var WpdbOperatorRequestIdentityStore */ private $identities;
    /** @var OrderPackageShippingItemMapper */ private $itemMapper;
    /** @var WooItemMapper */ private $lineMapper;
    /** @var callable */ private $siteId;
    /** @var callable */ private $orderLoader;
    /** @var callable|null */ private $identityGenerator;
    /** @var ShipmentPlacePlanResolver|null */ private $placePlans;

    /**
     * @param callable|null $siteId Returns the stable WordPress site id.
     * @param callable|null $orderLoader Receives the numeric Woo order id.
     * @param callable|null $identityGenerator Overrides the default WooCommerce order-number identity.
     * @param array<string,string|bool> $physicalFallback
     */
    public function __construct(
        WpdbShipmentInputStore $inputs,
        ?callable $siteId = null,
        ?callable $orderLoader = null,
        ?callable $identityGenerator = null,
        ?WpdbOperatorRequestIdentityStore $identities = null,
        ?OrderPackageShippingItemMapper $itemMapper = null,
        ?WooItemMapper $lineMapper = null,
        ?ShipmentPlacePlanResolver $placePlans = null,
        array $physicalFallback = [],
        bool $fittingRequired = false,
        bool $partialRefusalRequired = false
    ) {
        $this->inputs = $inputs;
        $this->identities = $identities ?? new WpdbOperatorRequestIdentityStore($inputs);
        $this->itemMapper = $itemMapper ?? new OrderPackageShippingItemMapper(new ShippingItemPackageMetadataWriter());
        if (null === $lineMapper) {
            $weightUnit = function_exists('get_option') ? (string) get_option('woocommerce_weight_unit', 'kg') : 'kg';
            $dimensionUnit = function_exists('get_option') ? (string) get_option(
                'woocommerce_dimension_unit',
                'cm',
            ) : 'cm';
            $lineMapper = new WooItemMapper(
                $weightUnit,
                $dimensionUnit,
                $physicalFallback,
                $fittingRequired,
                $partialRefusalRequired,
            );
        }
        $this->lineMapper = $lineMapper;
        $this->siteId = $siteId ?? static function (): string {
            return function_exists('get_current_blog_id') ? (string) get_current_blog_id() : '1';
        };
        $this->orderLoader = $orderLoader ?? static function (int $orderId) {
            return function_exists('wc_get_order') ? wc_get_order($orderId) : null;
        };
        $this->identityGenerator = $identityGenerator;
        $this->placePlans = $placePlans;
    }

    /** @return ShipmentHandoffResult */
    public function prepareOrder(\WC_Order $order): ShipmentHandoffResult
    {
        $prepared = [];
        if (! method_exists($order, 'get_items') || ! method_exists($order, 'get_id')) {
            throw new \InvalidArgumentException('Woo order is invalid.');
        }
        $items            = $this->yandexItems($order);
        $evidenceByObject = [];
        $validationErrors = [];
        foreach ($items as $item) {
            try {
                $evidence = $this->readEvidence($item);
                $payload = $evidence->payload();
                $this->assertItemMatchesEvidence($item, $payload);
                $this->assertExactMappedItem($order, $item, $payload);
                $evidenceByObject[ spl_object_hash($item) ] = $evidence;
            } catch (ShipmentInputException $exception) {
                $validationErrors[ spl_object_hash($item) ] = $exception->getErrorCode();
            } catch (\Throwable $exception) {
                $validationErrors[ spl_object_hash($item) ] = 'evidence_malformed';
            }
        }
        if ([] !== $validationErrors) {
            $rejections = [];
            foreach ($items as $item) {
                $objectKey    = spl_object_hash($item);
                $rejections[] = new ShipmentHandoffRejection(
                    $this->itemId($item),
                    $validationErrors[ $objectKey ] ?? 'aggregate_mismatch',
                );
            }

            return new ShipmentHandoffResult([], $rejections);
        }
        try {
            $this->assertAggregateGroup($items, $evidenceByObject);
        } catch (\Throwable $exception) {
            $rejections = [];
            foreach ($items as $item) {
                $rejections[] = new ShipmentHandoffRejection($this->itemId($item), 'aggregate_mismatch');
            }

            return new ShipmentHandoffResult([], $rejections);
        }

        $rejections = [];
        foreach ($items as $item) {
            $itemId   = $this->itemId($item);
            $evidence = $evidenceByObject[ spl_object_hash($item) ];
            try {
                $key = new ShipmentKey($this->stableSiteId(), (int) $order->get_id(), $itemId);
                $existing = $this->inputs->find($key);
                if (
                    null !== $existing
                    && (
                        PreparedEvidence::SCHEMA_VERSION !== $existing->getSchemaVersion()
                        || ! hash_equals($existing->getPayloadJson(), $evidence->json())
                        || ! hash_equals($existing->getPayloadSha256(), $evidence->sha256())
                    )
                ) {
                    throw new ShipmentInputException('persistence_conflict');
                }
                try {
                    $winner = null === $existing
                        ? $this->identities->claim(
                            $key,
                            $this->identities->find($key)
                                ?? $this->newIdentity($order, $itemId, count($items) > 1),
                        )
                        : $existing->getOperatorRequestId();
                } catch (RuntimeException $exception) {
                    throw new ShipmentInputException('persistence_conflict', $exception);
                }
                if ('' === trim($winner)) {
                    throw new ShipmentInputException('persistence_conflict');
                }
                $candidate = new ShipmentInputRecord($key, $winner, PreparedEvidence::SCHEMA_VERSION, $evidence);
                try {
                    $complete = $this->inputs->saveAndResolve($candidate);
                } catch (RuntimeException $exception) {
                    throw new ShipmentInputException('persistence_conflict', $exception);
                }
                if (! $complete->isSameAs($candidate)) {
                    throw new ShipmentInputException('persistence_conflict');
                }
                $prepared[] = $complete;
            } catch (ShipmentInputException $exception) {
                $rejections[] = new ShipmentHandoffRejection($itemId, $exception->getErrorCode());
            } catch (\Throwable $exception) {
                $rejections[] = new ShipmentHandoffRejection($itemId, 'evidence_malformed');
            }
        }
        return new ShipmentHandoffResult($prepared, $rejections);
    }

    public function prepareShipment(string $shipmentKey): ShipmentInputRecord
    {
        $key = $this->shipmentKey($shipmentKey);
        $order = call_user_func($this->orderLoader, $key->getOrderId());
        if (! $order instanceof \WC_Order) {
            throw new ShipmentInputException('shipping_item_not_found');
        }
        $prepared = $this->prepareOrder($order);
        foreach ($prepared->getRejections() as $rejection) {
            if ($rejection->getShippingItemId() === $key->getShippingItemId()) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Allowlisted internal code.
                throw new ShipmentInputException($rejection->getErrorCode());
            }
        }
        foreach ($prepared->getPrepared() as $record) {
            if (hash_equals($key->toKey(), $record->getShipmentKey()->toKey())) {
                return $record;
            }
        }

        throw new ShipmentInputException('evidence_missing');
    }

    /**
     * Reconcile an explicitly saved admin order before any provider creation.
     * @param callable(string,string):PaymentDecision $resolvePayment Gateway and shipping instance ID.
     */
    public function synchronizeOrderPayment(
        \WC_Order $order,
        callable $resolvePayment,
        ShipmentRepository $shipments,
        ShipmentLock $lock
    ): bool {
        /** @var \WC_Order_Item_Shipping[] $items */
        $items = $this->yandexItems($order);
        if ([] === $items) {
            return false;
        }
        return $this->withCreationLocks($order, $items, $lock, function () use (
            $order,
            $items,
            $resolvePayment,
            $shipments
        ): bool {
            return $this->synchronizePaymentOwned($order, $items, $resolvePayment, $shipments);
        });
    }

    /** @param \WC_Order_Item_Shipping[] $items */
    private function withCreationLocks(\WC_Order $order, array $items, ShipmentLock $lock, callable $work): bool
    {
        usort($items, function ($left, $right): int {
            return $this->itemId($left) <=> $this->itemId($right);
        });
        $held = [];
        try {
            foreach ($items as $item) {
                $key = new ShipmentKey($this->stableSiteId(), (int) $order->get_id(), $this->itemId($item));
                if (! $lock->acquire($key)) {
                    throw new ShipmentInputException('claim_conflict');
                }
                $held[] = $key;
            }

            return $work();
        } finally {
            foreach (array_reverse($held) as $key) {
                $lock->release($key);
            }
        }
    }

    /**
     * @param \WC_Order_Item_Shipping[] $items
     * @param callable(string,string):PaymentDecision $resolvePayment
     */
    private function synchronizePaymentOwned(
        \WC_Order $order,
        array $items,
        callable $resolvePayment,
        ShipmentRepository $shipments
    ): bool {
        $before = [];
        $after = [];
        $owner = null;
        $changed = false;
        $gateway = trim((string) $order->get_payment_method());
        foreach ($items as $item) {
            $objectKey = spl_object_hash($item);
            $evidence = $this->readEvidence($item);
            $payload = $evidence->payload();
            $decision = ($payload['payment_gateway_id'] ?? null) === $gateway
                ? new PaymentDecision($payload['payment_decision'])
                : $resolvePayment($gateway, (string) $payload['quote']['shipping_method_instance_id']);
            $candidate = $evidence->withPayment($decision, $gateway);
            $before[$objectKey] = $evidence;
            $after[$objectKey] = $candidate;
            $changed = $changed || ! hash_equals($evidence->sha256(), $candidate->sha256());
            if ('owner' === $this->meta($item, InternalShippingItemMeta::GROUP_ROLE)) {
                $owner = $item;
            }
        }
        if (! $changed) {
            return false;
        }

        $this->assertAggregateGroup($items, $before);
        foreach ($items as $item) {
            $objectKey = spl_object_hash($item);
            $key = new ShipmentKey($this->stableSiteId(), (int) $order->get_id(), $this->itemId($item));
            // Even NEW or an uncertain attempt may carry a provider identity.
            // Never rewrite any shipment that has entered the execution flow.
            if (null !== $shipments->find($key)) {
                throw new ShipmentInputException('shipment_already_started');
            }
            $payload = $before[$objectKey]->payload();
            $this->assertItemMatchesEvidence($item, $payload);
            $this->assertExactMappedItem($order, $item, $payload);
            $record = $this->inputs->find($key);
            if (null !== $record) {
                if (! hash_equals($record->getPayloadSha256(), $before[$objectKey]->sha256())) {
                    throw new ShipmentInputException('persistence_conflict');
                }
            }
            $candidate = $after[$objectKey]->payload();
            $resolved = $this->currentResolvedPackage(
                $order,
                (new ResolvedPackageSnapshotCodec())->decode($payload['resolved']),
            );
            $payment = new PaymentDecision($candidate['payment_decision']);
            $this->assertCurrentDestination($order, $candidate, $resolved, $payment);
            if (
                PaymentDecision::CARD_ON_RECEIPT === $payment->getValue()
                && PaymentDecision::CARD_ON_RECEIPT !== $payload['payment_decision']
                && 'PICKUP' === $payload['destination']['type']
                && ! in_array('card_on_receipt', $payload['destination']['pickup_point']['payment_methods'], true)
            ) {
                throw new ShipmentInputException('pickup_payment_unsupported');
            }
        }
        if (null === $owner) {
            throw new ShipmentInputException('aggregate_mismatch');
        }
        $aggregate = PreparedAggregateEvidence::fromCanonical(
            $this->meta($owner, InternalShippingItemMeta::AGGREGATE_EVIDENCE),
            $this->meta($owner, InternalShippingItemMeta::AGGREGATE_EVIDENCE_HASH),
        );
        $replacement = PreparedAggregateEvidence::capture(
            $aggregate->getGroupFingerprint(),
            $aggregate->getAggregateFingerprint(),
            $aggregate->getMode(),
            $aggregate->getCanonicalOwner(),
            array_values($after),
        );
        $this->transaction('START TRANSACTION');
        try {
            $prepared = $this->prepareOrder($order);
            if (! $prepared->isComplete()) {
                throw new ShipmentInputException('persistence_conflict');
            }
            $records = [];
            foreach ($prepared->getPrepared() as $record) {
                $records[$record->getShipmentKey()->getShippingItemId()] = $record;
            }
            foreach ($items as $item) {
                $objectKey = spl_object_hash($item);
                $this->inputs->replacePayment($records[$this->itemId($item)], $after[$objectKey]);
                $item->update_meta_data('_ydwc_prepared_evidence_v1', $after[$objectKey]->json());
                $item->update_meta_data('_ydwc_prepared_evidence_sha256', $after[$objectKey]->sha256());
                if ($item === $owner) {
                    $item->update_meta_data(InternalShippingItemMeta::AGGREGATE_EVIDENCE, $replacement->json());
                    $item->update_meta_data(InternalShippingItemMeta::AGGREGATE_EVIDENCE_HASH, $replacement->sha256());
                }
                $item->save_meta_data();
                $item->read_meta_data(true);
                if (! hash_equals($after[$objectKey]->sha256(), $this->readEvidence($item)->sha256())) {
                    throw new ShipmentInputException('persistence_conflict');
                }
            }
            $this->assertAggregateGroup($items, $after);
            $this->transaction('COMMIT');
        } catch (\Throwable $exception) {
            $this->transaction('ROLLBACK');
            throw $exception;
        } finally {
            // WC metadata may have been cached before commit (or rollback).
            if (class_exists('WC_Cache_Helper')) {
                \WC_Cache_Helper::invalidate_cache_group('order-items');
            }
            foreach ($items as $item) {
                $item->read_meta_data(true);
            }
        }

        return true;
    }

    /**
     * Re-read the order under the same locks as offer creation. The callback
     * resolves the fresh quote before any local transaction starts.
     * @param callable(\WC_Order):PreparedOrderEvidence $confirmed
     */
    public function changePickup(\WC_Order $order, ShipmentLock $lock, callable $confirmed): void
    {
        /** @var \WC_Order_Item_Shipping[] $items */
        $items = $this->yandexItems($order);
        $this->withCreationLocks($order, $items, $lock, function () use ($order, $items, $confirmed): bool {
            $fresh = call_user_func($this->orderLoader, $order->get_id());
            if (
                ! $fresh instanceof \WC_Order || [] === $items
                || array_map([$this, 'itemId'], $items) !== array_map([$this, 'itemId'], $this->yandexItems($fresh))
            ) {
                throw new ShipmentInputException('claim_conflict');
            }
            $prepared = $confirmed($fresh);
            $this->persistPickup($fresh, $prepared);

            return true;
        });
    }

    private function persistPickup(\WC_Order $order, PreparedOrderEvidence $prepared): void
    {
        $aggregate = $prepared->getAggregate();
        /** @var \WC_Order_Item_Shipping[] $items */
        $items = $this->yandexItems($order);
        if (null === $aggregate || 'pickup' !== $aggregate->getMode() || count($items) !== $aggregate->getLegCount()) {
            throw new ShipmentInputException('aggregate_mismatch');
        }
        $records = [];
        foreach ($prepared->getRecords() as $record) {
            $records[$record['identity']->getScope()->getPackageKey()] = $record;
        }
        /** @var \WC_Order_Item_Product[] $lines */
        $lines = $order->get_items('line_item');
        $this->transaction('START TRANSACTION');
        try {
            foreach ($items as $item) {
                $package = 1 === count($items) ? array_key_first($records) : $this->linePackageKey($item);
                if (! isset($records[$package])) {
                    throw new ShipmentInputException('aggregate_mismatch');
                }
                $record = $records[$package];
                unset($records[$package]);
                $evidence = $record['evidence'];
                $key = new ShipmentKey($this->stableSiteId(), (int) $order->get_id(), $this->itemId($item));
                $old = $this->inputs->find($key);
                $previous = null === $old ? null : $old->getEvidence();
                if ('' !== $this->meta($item, InternalShippingItemMeta::PREPARED_EVIDENCE)) {
                    $live = $this->readEvidence($item);
                    if (null !== $previous && $previous->sha256() !== $live->sha256()) {
                        throw new ShipmentInputException('persistence_conflict');
                    }
                    $previous = $live;
                }
                if (null !== $previous) {
                    if ($previous->getPaymentDecision()->getValue() !== $evidence->getPaymentDecision()->getValue()) {
                        throw new ShipmentInputException('payment_mismatch');
                    }
                    if ($previous->getSource() !== $evidence->getSource()) {
                        throw new ShipmentInputException('package_drift');
                    }
                }
                if (! empty($record['started'])) {
                    if (
                        null === $old || ! hash_equals($old->getPayloadSha256(), $evidence->sha256())
                        || $this->meta($item, InternalShippingItemMeta::PREPARED_EVIDENCE_HASH) !== $evidence->sha256()
                    ) {
                        throw new ShipmentInputException('persistence_conflict');
                    }
                    // Only the order-level binding changes. Never replace a started leg's input or quote.
                    $item->update_meta_data(
                        InternalShippingItemMeta::GROUP_FINGERPRINT,
                        $aggregate->getGroupFingerprint(),
                    );
                    $item->update_meta_data(
                        InternalShippingItemMeta::AGGREGATE_FINGERPRINT,
                        $aggregate->getAggregateFingerprint(),
                    );
                    if ($aggregate->isCanonicalOwner($record['identity'])) {
                        $item->update_meta_data(InternalShippingItemMeta::AGGREGATE_EVIDENCE, $aggregate->json());
                        $item->update_meta_data(
                            InternalShippingItemMeta::AGGREGATE_EVIDENCE_HASH,
                            $aggregate->sha256(),
                        );
                    }
                    $item->save_meta_data();
                    $item->read_meta_data(true);
                    continue;
                }
                if (! empty($record['reset_manual_plan'])) {
                    if (null === $this->placePlans) {
                        throw new ShipmentInputException('persistence_conflict');
                    }
                    // Reset only the incompatible plan covered by this confirmation, in the quote transaction.
                    $this->placePlans->clearManualPlan($key);
                }
                if (null !== $old) {
                    $this->inputs->replacePickup($old, $evidence);
                }
                if (1 === count($items)) {
                    foreach ($lines as $line) {
                        $product = $line->get_product();
                        if ('' === $this->linePackageKey($line) && $product && $product->needs_shipping()) {
                            $line->update_meta_data(InternalShippingItemMeta::PACKAGE_KEY, (string) $package);
                            $line->save_meta_data();
                            $line->read_meta_data(true);
                        }
                    }
                }
                foreach (['_ydwc_pickup_selection_required', '_ydwc_pickup_estimate_available'] as $flag) {
                    $item->delete_meta_data($flag);
                }
                if (! $aggregate->isCanonicalOwner($record['identity'])) {
                    $item->delete_meta_data(InternalShippingItemMeta::AGGREGATE_EVIDENCE);
                    $item->delete_meta_data(InternalShippingItemMeta::AGGREGATE_EVIDENCE_HASH);
                }
                CheckoutModule::writePreparedItem($item, $record, $aggregate);
                $this->itemMapper->associate($item, $record['identity'], $evidence->getQuote()->getFingerprint());
                $item->read_meta_data(true);
                if (! hash_equals($evidence->sha256(), $this->readEvidence($item)->sha256())) {
                    throw new ShipmentInputException('persistence_conflict');
                }
                $resolved = (new ResolvedPackageSnapshotCodec())->decode($evidence->payload()['resolved']);
                $this->currentResolvedPackage($order, $resolved);
            }
            if (! $this->prepareOrder($order)->isComplete()) {
                throw new ShipmentInputException('persistence_conflict');
            }
            $this->transaction('COMMIT');
        } catch (\Throwable $failure) {
            $this->transaction('ROLLBACK');
            throw $failure;
        } finally {
            if (class_exists('WC_Cache_Helper')) {
                \WC_Cache_Helper::invalidate_cache_group('order-items');
            }
            foreach (array_merge($items, $lines) as $item) {
                $item->read_meta_data(true);
            }
        }
    }

    private function transaction(string $command): void
    {
        if (false === $this->inputs->connection()->query($command)) {
            throw new ShipmentInputException('persistence_conflict');
        }
    }

    public function load(string $shipmentKey, string $operatorRequestId): CreateShipmentRequest
    {
        try {
            $key = $this->shipmentKey($shipmentKey);
        } catch (\Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new ShipmentInputException('identity_mismatch', $exception);
        }
        try {
            $record = $this->inputs->find($key);
        } catch (RuntimeException $exception) {
            throw new ShipmentInputException(
                'evidence_hash_invalid' === $exception->getMessage() ? 'evidence_hash_invalid' : 'evidence_malformed',
                $exception, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception cause, not rendered output.
            );
        }
        if (null === $record) {
            throw new ShipmentInputException('evidence_missing');
        }
        if (PreparedEvidence::SCHEMA_VERSION !== $record->getSchemaVersion()) {
            throw new ShipmentInputException('evidence_malformed');
        }
        if (! hash_equals($record->getOperatorRequestId(), $operatorRequestId)) {
            throw new ShipmentInputException('identity_mismatch');
        }
        $evidence = $record->getEvidence();
        $order = call_user_func($this->orderLoader, $key->getOrderId());
        if (! is_object($order) || ! method_exists($order, 'get_items')) {
            throw new ShipmentInputException('shipping_item_not_found');
        }
        $payload = $evidence->payload();
        $item = $this->findExactMappedItem($order, $key->getShippingItemId(), $payload);
        $this->assertItemMatchesEvidence($item, $payload);
        $liveEvidence = $this->readEvidence($item);
        $livePayload = $liveEvidence->payload();
        $this->assertDurableMatchesLive($payload, $livePayload);
        $this->assertCurrentOrderAggregate($order);
        return $this->createInput($key, $record->getOperatorRequestId(), $order, $item, $payload);
    }

    /**
     * Reconstructs the currently valid selected package for merchant workflows.
     *
     * The durable checkout evidence remains the source of truth.  In
     * particular, this uses the same selected-package closure check as shipment
     * creation: every expected line is consumed once and no extra explicitly
     * selected line is accepted.  Merchant composition must never remap an
     * order or guess package membership on its own. Only the pickup editor may
     * save a plan against the displayed lines after a measurement change.
     * Shipment creation still requires a matching quote.
     */
    public function loadMappedPackage(ShipmentKey $shipmentKey, bool $forPlaceEdit = false): MappedPackage
    {
        try {
            $record = $this->inputs->find($shipmentKey);
        } catch (RuntimeException $exception) {
            throw new ShipmentInputException(
                'evidence_hash_invalid' === $exception->getMessage() ? 'evidence_hash_invalid' : 'evidence_malformed',
                $exception, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception cause, not rendered output.
            );
        }
        if (null === $record) {
            throw new ShipmentInputException('evidence_missing');
        }
        if (PreparedEvidence::SCHEMA_VERSION !== $record->getSchemaVersion()) {
            throw new ShipmentInputException('evidence_malformed');
        }
        $evidence = $record->getEvidence();
        $order = call_user_func($this->orderLoader, $shipmentKey->getOrderId());
        if (! is_object($order) || ! method_exists($order, 'get_items')) {
            throw new ShipmentInputException('shipping_item_not_found');
        }
        $payload = $evidence->payload();
        $item = $this->findExactMappedItem($order, $shipmentKey->getShippingItemId(), $payload);
        $this->assertItemMatchesEvidence($item, $payload);
        $liveEvidence = $this->readEvidence($item);
        $this->assertDurableMatchesLive($payload, $liveEvidence->payload());
        $this->assertCurrentOrderAggregate($order);
        try {
            $resolved = (new ResolvedPackageSnapshotCodec())->decode($payload['resolved']);
        } catch (\Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new ShipmentInputException('evidence_malformed', $exception);
        }

        $editPickup = $forPlaceEdit && DeliveryDestination::PICKUP === $payload['destination']['type'];

        return $this->currentResolvedPackage($order, $resolved, $editPickup)->getPackage();
    }

    /** Saved manual allocations reference line positions, so they cannot follow a reordered or replaced item. */
    public function canReuseManualPlan(ShipmentKey $key, MappedPackage $current): bool
    {
        $record = $this->inputs->find($key);
        if (null === $record) {
            throw new ShipmentInputException('evidence_missing');
        }
        $payload = $record->getEvidence()->payload();
        $original = (new ResolvedPackageSnapshotCodec())->decode($payload['resolved'])->getLines();

        return $this->sameAllocationLines($original, $current->getItems());
    }

    /**
     * @param MappedItem[] $original
     * @param MappedItem[] $items
     */
    private function sameAllocationLines(array $original, array $items): bool
    {
        if (count($original) !== count($items)) {
            return false;
        }
        foreach ($original as $index => $line) {
            if (! $this->sameAllocationItem($line, $items[$index])) {
                return false;
            }
        }

        return true;
    }

    /** @param object $item */
    private function isYandexItem($item): bool
    {
        if (! is_object($item) || ! method_exists($item, 'get_meta')) {
            return false;
        }
        $rate = (string) $item->get_meta('_ydwc_selected_rate_id', true);
        $method = method_exists($item, 'get_method_id') ? (string) $item->get_method_id() : '';
        return 0 === strpos($rate, 'yandex_delivery_') || 'yandex_delivery' === $method;
    }

    /**
     * @param object $order
     * @return array<int, object>
     */
    private function yandexItems($order): array
    {
        if (! is_object($order) || ! method_exists($order, 'get_items')) {
            throw new ShipmentInputException('shipping_item_not_found');
        }
        $items = [];
        foreach ($order->get_items('shipping') as $item) {
            if ($this->isYandexItem($item) && 0 < $this->itemId($item)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /** @param object $order */
    private function assertCurrentOrderAggregate($order): void
    {
        $items            = $this->yandexItems($order);
        $evidenceByObject = [];
        foreach ($items as $item) {
            $evidence = $this->readEvidence($item);
            $this->assertItemMatchesEvidence($item, $evidence->payload());
            $evidenceByObject[ spl_object_hash($item) ] = $evidence;
        }
        $this->assertAggregateGroup($items, $evidenceByObject);
    }

    /**
     * @param object[]                        $items
     * @param array<string, PreparedEvidence> $evidenceByObject
     */
    private function assertAggregateGroup(array $items, array $evidenceByObject): void
    {
        if ([] === $items) {
            return;
        }
        if (count($items) !== count($evidenceByObject)) {
            throw new ShipmentInputException('aggregate_mismatch');
        }

        $owner                = null;
        $ownerEvidence        = null;
        $aggregateJson        = '';
        $aggregateHash        = '';
        $groupFingerprint     = null;
        $aggregateFingerprint = null;
        $mode                 = null;
        foreach ($items as $item) {
            $objectKey = spl_object_hash($item);
            $evidence  = $evidenceByObject[ $objectKey ] ?? null;
            if (! $evidence instanceof PreparedEvidence) {
                throw new ShipmentInputException('aggregate_mismatch');
            }
            $role       = $this->meta($item, InternalShippingItemMeta::GROUP_ROLE);
            $allocation = $this->meta($item, InternalShippingItemMeta::CUSTOMER_COST_ALLOCATION);
            if (
                ! in_array($role, [ 'owner', 'companion' ], true)
                || ('owner' === $role ? 'aggregate' : 'zero') !== $allocation
                || (string) count($items) !== $this->meta($item, InternalShippingItemMeta::GROUP_LEG_COUNT)
            ) {
                throw new ShipmentInputException('aggregate_mismatch');
            }

            $itemGroup     = $this->meta($item, InternalShippingItemMeta::GROUP_FINGERPRINT);
            $itemAggregate = $this->meta($item, InternalShippingItemMeta::AGGREGATE_FINGERPRINT);
            $itemMode      = $this->meta($item, InternalShippingItemMeta::GROUP_MODE);
            if (
                1 !== preg_match('/^[a-f0-9]{64}$/', $itemGroup)
                || 1 !== preg_match('/^[a-f0-9]{64}$/', $itemAggregate)
                || ! in_array($itemMode, [ 'courier', 'pickup' ], true)
                || ! hash_equals($itemMode, $this->evidenceMode($evidence))
            ) {
                throw new ShipmentInputException('aggregate_mismatch');
            }
            if (null === $groupFingerprint) {
                $groupFingerprint     = $itemGroup;
                $aggregateFingerprint = $itemAggregate;
                $mode                 = $itemMode;
            } elseif (
                ! hash_equals($groupFingerprint, $itemGroup)
                || ! hash_equals((string) $aggregateFingerprint, $itemAggregate)
                || ! hash_equals((string) $mode, $itemMode)
            ) {
                throw new ShipmentInputException('aggregate_mismatch');
            }

            $itemAggregateJson = $this->meta($item, InternalShippingItemMeta::AGGREGATE_EVIDENCE);
            $itemAggregateHash = $this->meta($item, InternalShippingItemMeta::AGGREGATE_EVIDENCE_HASH);
            if ('owner' === $role) {
                if (null !== $owner || '' === $itemAggregateJson || '' === $itemAggregateHash) {
                    throw new ShipmentInputException('aggregate_mismatch');
                }
                $owner         = $item;
                $ownerEvidence = $evidence;
                $aggregateJson = $itemAggregateJson;
                $aggregateHash = $itemAggregateHash;
            } elseif ('' !== $itemAggregateJson || '' !== $itemAggregateHash) {
                throw new ShipmentInputException('aggregate_mismatch');
            }
        }
        if (null === $owner || ! $ownerEvidence instanceof PreparedEvidence) {
            throw new ShipmentInputException('aggregate_mismatch');
        }
        try {
            $aggregate = PreparedAggregateEvidence::fromCanonical($aggregateJson, $aggregateHash);
            if (
                ! hash_equals((string) $groupFingerprint, $aggregate->getGroupFingerprint())
                || ! hash_equals((string) $aggregateFingerprint, $aggregate->getAggregateFingerprint())
                || ! hash_equals((string) $mode, $aggregate->getMode())
                || count($items) !== $aggregate->getLegCount()
                || ! $aggregate->isCanonicalOwner($ownerEvidence->getQuote()->getPackageIdentity())
            ) {
                throw new \InvalidArgumentException('Aggregate metadata differs from its canonical payload.');
            }
            $aggregate->assertMatches(array_values($evidenceByObject));
        } catch (\Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining is not output.
            throw new ShipmentInputException('aggregate_mismatch', $exception);
        }
    }

    private function evidenceMode(PreparedEvidence $evidence): string
    {
        return 0 === strpos(
            $evidence->getQuote()->getPackageIdentity()->getSelectedRateId(),
            'yandex_delivery_pickup:',
        ) ? 'pickup' : 'courier';
    }

    /** @param object $item */
    private function readEvidence($item): PreparedEvidence
    {
        /** @var \WC_Order_Item_Shipping $item */
        $json = (string) $item->get_meta('_ydwc_prepared_evidence_v1', true);
        $hash = (string) $item->get_meta('_ydwc_prepared_evidence_sha256', true);
        if ('' === $json || '' === $hash) {
            throw new ShipmentInputException('evidence_missing');
        }
        try {
            return PreparedEvidence::fromCanonical($json, $hash);
        } catch (PreparedEvidenceException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining is not output.
            throw new ShipmentInputException($exception->category(), $exception);
        }
    }

    /**
     * @param object $item
     * @param array<string, mixed> $payload
     */
    private function assertItemMatchesEvidence($item, array $payload): void
    {
        $quote = $payload['quote'];
        if (
            ! is_array($quote)
            || ! hash_equals((string) $quote['package_key'], $this->meta($item, '_ydwc_package_key'))
            || ! hash_equals(
                (string) $quote['shipping_method_instance_id'],
                $this->meta($item, '_ydwc_shipping_method_instance_id'),
            )
            || ! hash_equals((string) $quote['selected_rate_id'], $this->meta($item, '_ydwc_selected_rate_id'))
        ) {
            throw new ShipmentInputException('package_drift');
        }
        if (! hash_equals((string) $quote['package_fingerprint'], $this->meta($item, '_ydwc_package_fingerprint'))) {
            throw new ShipmentInputException('package_drift');
        }
        if (isset($payload['selection']) && null !== $payload['selection']) {
            $selection = $payload['selection'];
            if (
                ! is_array($selection)
                || ! hash_equals(
                    (string) $selection['pickup_point_id'],
                    $this->meta($item, '_yandex_delivery_pickup_point_id'),
                )
                || ! hash_equals(
                    (string) $selection['quote_id'],
                    $this->meta($item, '_yandex_delivery_quote_reference'),
                )
                || (int) $quote['adjusted_price_minor_units'] !== (int) $this->meta(
                    $item,
                    '_yandex_delivery_rate_minor_units',
                )
            ) {
                throw new ShipmentInputException('selection_mismatch');
            }
        }
    }

    /**
     * @param object $order
     * @param object $item
     * @param array<string, mixed> $payload
     */
    private function createInput(
        ShipmentKey $key,
        string $operatorRequestId,
        $order,
        $item,
        array $payload
    ): CreateShipmentRequest {
        try {
            $quote = QuoteSnapshot::fromEvidence($payload['quote']);
            $resolved = (new ResolvedPackageSnapshotCodec())->decode($payload['resolved']);
            $payment = new PaymentDecision((string) $payload['payment_decision']);
            $currentPayment = $this->currentPayment($order, $payment, $payload['payment_gateway_id'] ?? null);
            if (! hash_equals($payment->getValue(), $currentPayment->getValue())) {
                throw new ShipmentInputException('payment_mismatch');
            }
            $currentResolved = $this->currentResolvedPackage($order, $resolved);
            $this->assertCurrentDestination($order, $payload, $currentResolved, $currentPayment);
            // Checkout expiry guards whether a quote may be selected while the
            // order is placed. Once WooCommerce has durably saved the verified
            // evidence, merchant execution must consume that frozen agreement
            // instead of recalculating it from current provider/default state.
            if (
                ! hash_equals(
                    $quote->getPackageIdentity()->getSelectedRateId(),
                    $this->meta($item, '_ydwc_selected_rate_id'),
                )
                || ! hash_equals($quote->getFingerprint(), $currentResolved->getFingerprint())
            ) {
                throw new DomainException('Order, package, warehouse or canonical selection changed after checkout.');
            }
            $package = $currentResolved->getPackage();
            $automaticPlan = new PlacePlan($package, $currentResolved->getPlaces());
            $placePlan = null === $this->placePlans
                ? $automaticPlan
                : $this->placePlans->resolve($key, $package, $automaticPlan);
            if (
                DeliveryDestination::PICKUP === $payload['destination']['type']
                && ! $automaticPlan->hasSameMeasurements($placePlan)
            ) {
                throw new ShipmentInputException('package_drift');
            }
            $data = $this->shipmentData($order, $payload, $currentResolved, $placePlan);
            return new CreateShipmentRequest(
                $key,
                $quote,
                $this->parcels($placePlan),
                $operatorRequestId,
                $payment,
                $data,
            );
        } catch (ShipmentInputException $exception) {
            throw $exception;
        } catch (DomainException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new ShipmentInputException('package_drift', $exception);
        } catch (\Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new ShipmentInputException('evidence_malformed', $exception);
        }
    }

    /**
     * @param object $order
     * @param array<string, mixed> $payload
     */
    private function shipmentData(
        $order,
        array $payload,
        ResolvedPackageSnapshot $resolved,
        PlacePlan $placePlan
    ): CreateShipmentData {
        $firstName = $this->orderValue($order, 'get_shipping_first_name');
        $lastName = $this->orderValue($order, 'get_shipping_last_name');
        if ('' === $firstName) {
            $firstName = $this->orderValue($order, 'get_billing_first_name');
        }
        if ('' === $lastName) {
            $lastName = $this->orderValue($order, 'get_billing_last_name');
        }
        $phone = $this->orderValue($order, 'get_billing_phone');
        if ('' === $phone) {
            $phone = $this->orderValue($order, 'get_shipping_phone');
        }
        $email = $this->orderValue($order, 'get_billing_email');
        if ('' === $email) {
            $email = $this->orderValue($order, 'get_shipping_email');
        }
        if ('' === $firstName || '' === $phone) {
            throw new ShipmentInputException('destination_drift');
        }
        $destination = 'PICKUP' === $payload['destination']['type']
            ? DeliveryDestination::pickupStation((string) $payload['selection']['pickup_point_id'])
            : DeliveryDestination::courierAddress((string) $payload['destination']['location']);
        $pickup = DeliveryDestination::PICKUP === $destination->getType();
        $package = $resolved->getPackage();
        $fittingRequired = $pickup && $package->isFittingRequired();
        $partialRefusalRequired = $pickup && $package->isPartialRefusalRequired();
        $places = [];
        $placeByBarcode = [];
        foreach ($placePlan->getPlaces() as $place) {
            $places[] = new ShipmentPlace($place->getBarcode(), $place->getEffectiveParcel());
            $placeByBarcode[ $place->getBarcode() ] = $place;
        }
        $items = [];
        $lines = $resolved->getLines();
        foreach ($placeByBarcode as $barcode => $place) {
            foreach ($place->getAllocations() as $allocation) {
                $line = $lines[ $allocation->getItemIndex() ] ?? null;
                if (null === $line || ! $line->isShippable()) {
                    throw new ShipmentInputException('evidence_malformed');
                } $quantity = $line->getQuantity();
                $unit = intdiv($line->getDiscountedTotal()->getMinorUnits(), $quantity);
                $items[] = new ShipmentItem(
                    $line->getName(),
                    '' === $line->getSku() ? $line->getName() : $line->getSku(),
                    $allocation->getQuantity(),
                    MoneyRUB::fromMinorUnits($unit),
                    MoneyRUB::fromMinorUnits($unit),
                    $barcode,
                    $fittingRequired,
                );
            }
        }
        return new CreateShipmentData(
            (string) $payload['source'],
            new Recipient(
                $firstName,
                $phone,
                '' === $lastName ? null : $lastName,
                null,
                '' === $email ? null : $email,
            ),
            $destination,
            $this->quoteMoney($payload),
            $items,
            $places,
            $partialRefusalRequired,
        );
    }

    /** @param object $order */
    private function currentResolvedPackage(
        $order,
        ResolvedPackageSnapshot $durableResolved,
        bool $forPickupEdit = false
    ): ResolvedPackageSnapshot {
        try {
            /** @var \WC_Order $order */
            $available = [];
            $packageKey = $durableResolved->getScope()->getPackageKey();
            $legacyMeasurements = 'ceil' !== ($durableResolved->getProvenance()['measurement_rounding'] ?? null);
            foreach ($order->get_items('line_item') as $line) {
                if (
                    ! is_object($line)
                    || ! method_exists($line, 'get_product')
                    || ! method_exists($line, 'get_quantity')
                    || ! method_exists($line, 'get_total')
                    || ! method_exists($line, 'get_total_tax')
                ) {
                    throw new \InvalidArgumentException('Order line is unavailable.');
                }
                $linePackage = $this->linePackageKey($line);
                if (! hash_equals($packageKey, $linePackage)) {
                    continue;
                }
                $product = $line->get_product();
                if (! is_object($product)) {
                    throw new \InvalidArgumentException('Order product is unavailable.');
                }
                $contents = [
                    'data' => $product,
                    'quantity' => (int) $line->get_quantity(),
                    'line_total' => (string) $line->get_total(),
                    'line_tax' => (string) $line->get_total_tax(),
                    'variation_id' => method_exists($line, 'get_variation_id') ? (int) $line->get_variation_id() : 0,
                ];
                $available[] = $this->lineMapper->map(
                    [ 'contents' => [ $contents ] ],
                    $legacyMeasurements,
                )->getItems()[0];
            }
            if ($forPickupEdit) {
                // Allocation indices refer to the displayed lines. A new measurement needs a new quote,
                // but must not prevent the merchant from saving the box that will be quoted.
                if (! $this->sameAllocationLines($durableResolved->getLines(), $available)) {
                    throw new ShipmentInputException('package_drift');
                }

                return $durableResolved;
            }
            $selected = [];
            $used = [];
            foreach ($durableResolved->getLines() as $expected) {
                $chosen = null;
                foreach ($available as $index => $actual) {
                    if (isset($used[ $index ]) || ! $this->sameFrozenMappedLine($expected, $actual)) {
                        continue;
                    }
                    $chosen = $index;
                    break;
                }
                if (null === $chosen) {
                    throw new \InvalidArgumentException('Selected package line is missing or drifted.');
                }
                $used[ $chosen ] = true;
                // Keep the quoted fallback flag if the same dimensions have since been filled in explicitly.
                $selected[] = $expected->isPhysicalFallbackApplied() ? $expected : $available[$chosen];
            }
            foreach (array_keys($available) as $index) {
                if (! isset($used[ $index ])) {
                    throw new \InvalidArgumentException('Selected package has an unmatched live line.');
                }
            }
            $mapped = new MappedPackage(
                $selected,
                $durableResolved->getPackage()->isFittingRequired(),
                $durableResolved->getPackage()->isPartialRefusalRequired(),
            );
            $plan = new PlacePlan($mapped, $durableResolved->getPlaces());
            $current = (new ResolvedPackageSnapshotFactory())->create(
                $durableResolved->getScope(),
                $mapped,
                $plan,
                $durableResolved->getProvenance(),
            );
            if (! hash_equals($durableResolved->getFingerprint(), $current->getFingerprint())) {
                throw new \InvalidArgumentException('Selected package fingerprint drifted.');
            }
            return $current;
        } catch (ShipmentInputException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new ShipmentInputException('package_drift', $exception);
        }
    }

    /** @param object $line */
    private function linePackageKey($line): string
    {
        return method_exists($line, 'get_meta') ? trim((string) $line->get_meta('_ydwc_package_key', true)) : '';
    }

    private function sameAllocationItem(MappedItem $expected, MappedItem $actual): bool
    {
        return $expected->getSku() === $actual->getSku()
            && $expected->getName() === $actual->getName()
            && $expected->getProductType() === $actual->getProductType()
            && $expected->getQuantity() === $actual->getQuantity()
            && $expected->isShippable() === $actual->isShippable();
    }

    private function sameFrozenMappedLine(MappedItem $expected, MappedItem $actual): bool
    {
        if (
            ! $this->sameAllocationItem($expected, $actual)
            || ! $expected->getDiscountedTotal()->equals($actual->getDiscountedTotal())
            || ! $expected->getTaxTotal()->equals($actual->getTaxTotal())
        ) {
            return false;
        }
        if ($expected->isPhysicalFallbackApplied() && ! $actual->isPhysicalFallbackApplied()) {
            // A disabled fallback can leave the live parcel incomplete. Explicit values must match the quote.
            return null !== $actual->getParcel()
                ? $this->sameParcel($expected->getParcel(), $actual->getParcel())
                : $this->samePresentMeasurements($expected->getParcel(), $actual->getPresentMeasurements());
        }

        return $expected->isPhysicalFallbackApplied() === $actual->isPhysicalFallbackApplied()
            && $this->sameParcel($expected->getParcel(), $actual->getParcel());
    }

    private function sameParcel(?Parcel $expected, ?Parcel $actual): bool
    {
        if (null === $expected || null === $actual) {
            return null === $expected && null === $actual;
        }
        return $expected->lineMeasurements() === $actual->lineMeasurements();
    }

    /** @param array<string,string> $actual */
    private function samePresentMeasurements(?Parcel $expected, array $actual): bool
    {
        if (null === $expected) {
            return false;
        }
        $quoted = $expected->lineMeasurements();
        foreach ($actual as $key => $value) {
            if (! isset($quoted[$key]) || (string) $quoted[$key] !== (string) $value) {
                return false;
            }
        }

        return true;
    }

    /** @param object $order */
    private function currentPayment($order, PaymentDecision $evidencePayment, ?string $gatewayId): PaymentDecision
    {
        if (! method_exists($order, 'get_payment_method')) {
            throw new ShipmentInputException('payment_mismatch');
        }
        $method = trim((string) $order->get_payment_method());
        if ('' === $method) {
            throw new ShipmentInputException('payment_mismatch');
        }
        if (null !== $gatewayId) {
            if (! hash_equals($gatewayId, $method)) {
                throw new ShipmentInputException('payment_mismatch');
            }

            // Settings may change after checkout; the accepted collection
            // instruction belongs to the order, not the current mapping.
            return $evidencePayment;
        }
        // Legacy orders have no gateway identity. Retain their previous drift
        // check instead of guessing or rewriting an accepted payment decision.
        if ('cod' === $method) {
            // COD can still be prepaid when the selected shipping-method
            // instance disallows postpay. That policy decision is frozen in
            // the server-issued checkout evidence, never inferred from the
            // gateway alone during shipment handoff.
            return $evidencePayment;
        }

        return new PaymentDecision(PaymentDecision::PREPAID);
    }

    /**
     * @param object $order
     * @param array<string, mixed> $payload
     */
    private function assertCurrentDestination(
        $order,
        array $payload,
        ResolvedPackageSnapshot $currentResolved,
        PaymentDecision $payment
    ): void {
        $address = self::currentAddress($order);
        try {
            $normalizedAddress = NormalizedAddress::fromWooDestination($address);
            $normalizedAddress->assertDomesticRu();
        } catch (\Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining is not output.
            throw new ShipmentInputException('destination_drift', $exception);
        }
        $pickup = 'PICKUP' === $payload['destination']['type'];
        $storedAddress = $pickup
            ? ($payload['destination']['checkout_address'] ?? null)
            : ($payload['destination']['address'] ?? null);
        $storedAddressFingerprint = $pickup
            ? ($payload['destination']['checkout_address_fingerprint'] ?? null)
            : $normalizedAddress->fingerprint();
        try {
            $normalizedStoredAddress = is_array($storedAddress)
                ? NormalizedAddress::fromWooDestination($storedAddress)
                : null;
            if (null !== $normalizedStoredAddress) {
                $normalizedStoredAddress->assertDomesticRu();
            }
        } catch (\Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining is not output.
            throw new ShipmentInputException('destination_drift', $exception);
        }
        if (
            null === $normalizedStoredAddress
            || $normalizedStoredAddress->toArray() !== $normalizedAddress->toArray()
            || ! is_string($storedAddressFingerprint)
            || ! hash_equals($normalizedAddress->fingerprint(), $storedAddressFingerprint)
        ) {
            throw new ShipmentInputException('destination_drift');
        }
        $warehouse = new WarehouseContext((string) $payload['source'], 'manual');
        $factory = new QuoteRequestFactory();
        $includeAddressDetails = $pickup
            || $normalizedAddress->toProviderLine() === $payload['destination']['location'];
        $request = 'PICKUP' === $payload['destination']['type']
            ? $factory->forPickup(
                $warehouse,
                $currentResolved,
                (string) $payload['selection']['pickup_point_id'],
                $payment,
                PaymentDecision::CARD_ON_RECEIPT === $payment->getValue()
                    ? $currentResolved->getDeclaredValue()
                    : null,
            )
            : $factory->forCourier(
                $warehouse,
                $currentResolved,
                $address,
                $payment,
                PaymentDecision::CARD_ON_RECEIPT === $payment->getValue()
                    ? $currentResolved->getDeclaredValue()
                    : null,
                $includeAddressDetails,
            );
        $expectedLocation = $pickup
            ? (string) $payload['selection']['pickup_point_id']
            : $normalizedAddress->toProviderLine($includeAddressDetails);
        if (
            ! hash_equals((string) $payload['destination']['location'], $expectedLocation)
            || ! hash_equals(
                (string) $payload['destination']['request_destination_fingerprint'],
                $request->getDestinationFingerprint(),
            )
        ) {
            throw new ShipmentInputException('destination_drift');
        }
    }

    /**
     * @param object $order
     * @return array<string, string>
     */
    public static function currentAddress($order): array
    {
        $fields = [ 'country', 'state', 'postcode', 'city', 'address', 'address_1', 'address_2' ];
        $address = [];
        foreach ($fields as $field) {
            $methodField = 'address' === $field ? 'address_1' : $field;
            $shipping = 'get_shipping_' . $methodField;
            $billing = 'get_billing_' . $methodField;
            $value = method_exists($order, $shipping) ? trim((string) $order->$shipping()) : '';
            if ('' === $value && method_exists($order, $billing)) {
                $value = trim((string) $order->$billing());
            }
            $address[ $field ] = $value;
        }
        if (
            [] === array_filter($address, static function (string $value): bool {
                return '' !== $value;
            })
        ) {
            throw new ShipmentInputException('destination_drift');
        }
        return $address;
    }

    /** @return array<int,Parcel> */
    private function parcels(PlacePlan $placePlan): array
    {
        $parcels = [];
        foreach ($placePlan->getPlaces() as $place) {
            $parcels[] = $place->getEffectiveParcel();
        } return $parcels;
    }
    /** @param array<string,mixed> $payload */ private function quoteMoney(array $payload): MoneyRUB
    {
        return MoneyRUB::fromMinorUnits((int) $payload['quote']['adjusted_price_minor_units']);
    }
    /** @param object $item */ private function meta($item, string $key): string
    {
        return method_exists($item, 'get_meta') ? (string) $item->get_meta($key, true) : '';
    }
    /** @param object $item */ private function itemId($item): int
    {
        return method_exists($item, 'get_id') ? (int) $item->get_id() : 0;
    }
    /**
     * @param object $order
     * @param object $expected
     * @param array<string, mixed> $payload
     */
    private function assertExactMappedItem($order, $expected, array $payload): void
    {
        $mapped = $this->mappedItem($order, $payload);
        if (null === $mapped || $this->itemId($mapped) !== $this->itemId($expected)) {
            throw new ShipmentInputException('package_drift');
        }
    }
    /**
     * @param object $order
     * @param array<string, mixed> $payload
     */
    private function mappedItem($order, array $payload): ?object
    {
        try {
            $quote = QuoteSnapshot::fromEvidence($payload['quote']);
            return $this->itemMapper->find($order, $quote->getPackageIdentity(), $quote->getFingerprint());
        } catch (\Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new ShipmentInputException('package_drift', $exception);
        }
    }
    /**
     * @param object $order
     * @param array<string, mixed> $payload
     */
    private function findExactMappedItem($order, int $itemId, array $payload): object
    {
        $mapped = $this->mappedItem($order, $payload);
        if (null === $mapped) {
            /** @var \WC_Order $typedOrder */
            $typedOrder = $order;
            foreach ($typedOrder->get_items('shipping') as $candidate) {
                if ($itemId === $this->itemId($candidate)) {
                    throw new ShipmentInputException('package_drift');
                }
            } throw new ShipmentInputException('shipping_item_not_found');
        } if ($itemId !== $this->itemId($mapped)) {
            throw new ShipmentInputException('package_drift');
        } return $mapped;
    }
    /**
     * @param array<string, mixed> $durable
     * @param array<string, mixed> $live
     */
    private function assertDurableMatchesLive(array $durable, array $live): void
    {
        if (! hash_equals((string) $durable['source'], (string) $live['source'])) {
            throw new ShipmentInputException('source_mismatch');
        } if (! hash_equals((string) $durable['payment_decision'], (string) $live['payment_decision'])) {
            throw new ShipmentInputException('payment_mismatch');
        } if ($durable['destination'] !== $live['destination']) {
            throw new ShipmentInputException('destination_drift');
        } if ($durable['selection'] !== $live['selection']) {
            throw new ShipmentInputException('selection_mismatch');
        } if ($durable['quote'] !== $live['quote'] || $durable['resolved'] !== $live['resolved']) {
            throw new ShipmentInputException('package_drift');
        }
    }
    /** @param object $order */ private function orderValue($order, string $method): string
    {
        return method_exists($order, $method) ? trim((string) $order->$method()) : '';
    }
    private function stableSiteId(): string
    {
        $site = call_user_func($this->siteId);
        if (! is_string($site) && ! is_int($site)) {
            throw new RuntimeException('Site id is invalid.');
        } $site = (string) $site;
        if ('' === trim($site)) {
            throw new RuntimeException('Site id is invalid.');
        } return $site;
    }
    private function newIdentity(\WC_Order $order, int $shippingItemId, bool $multipleShipments): string
    {
        if (null !== $this->identityGenerator) {
            $identity = call_user_func($this->identityGenerator);
        } else {
            /** @var mixed $number Third-party WooCommerce filters can override the documented string result. */
            $number = method_exists($order, 'get_order_number') ? $order->get_order_number() : $order->get_id();
            if (! is_string($number) && ! is_int($number)) {
                throw new RuntimeException('WooCommerce order number is invalid.');
            }
            $identity = trim((string) $number);
            if ('' === $identity) {
                $identity = (string) $order->get_id();
            }
            // Separate API requests for the same order must not share an operator identity.
            if ($multipleShipments) {
                $identity .= '-' . $shippingItemId;
            }
        }
        // The persisted identity must fit shipment_inputs.operator_request_id without truncation.
        if (
            ! is_string($identity)
            || '' === trim($identity)
            || strlen($identity) > 128
            || 1 !== preg_match('//u', $identity)
            || 1 === preg_match('/[\x00-\x1F\x7F]/', $identity)
        ) {
            throw new RuntimeException('Operator request identity is invalid.');
        }
        return $identity;
    }
    private function shipmentKey(string $value): ShipmentKey
    {
        return ShipmentKey::fromKey($value);
    }
}
