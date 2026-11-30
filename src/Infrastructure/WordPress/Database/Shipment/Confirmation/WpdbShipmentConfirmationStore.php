<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Confirmation;

use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\ConfirmationResponse;
use Yandex\Delivery\WooCommerce\Domain\Dto\Offer;
use Yandex\Delivery\WooCommerce\Domain\Model\ShipmentState;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;

/**
 * Confirmation has a separate CAS row because a concurrent worker must lose
 * before it can issue an external request. Aggregate writes are kept in the
 * same local transaction as the CAS state change.
 */
final class WpdbShipmentConfirmationStore
{
    /** @var \wpdb */
    private $wpdb;
    /** @var string */
    private $confirmations;
    /** @var string */
    private $shipments;

    /** @var callable(ShipmentKey): void|null */
    private $initializePolling;

    /** @param callable(ShipmentKey): void|null $initializePolling Writes the cursor in the confirmation transaction. */
    public function __construct(\wpdb $wpdb, TableNames $tableNames, ?callable $initializePolling = null)
    {
        $this->wpdb = $wpdb;
        $this->confirmations = $tableNames->shipmentConfirmations();
        $this->shipments = $tableNames->shipments();
        $this->initializePolling = $initializePolling;
    }

    public function find(string $shipmentKey, string $operatorRequestId): ?ShipmentConfirmationRecord
    {
        $key = $this->key($shipmentKey);
        // Validate again before binding the identifier at the query boundary.
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE site_id = %s AND order_id = %d AND shipping_item_id = %d AND'
                . ' operator_request_id = %s LIMIT 1',
            TableNames::validatedIdentifier($this->confirmations),
            $key['site_id'],
            $key['order_id'],
            $key['shipping_item_id'],
            $operatorRequestId,
        ), ARRAY_A);
        $this->throwOnError('load confirmation');

        return is_array($row) ? $this->hydrate($shipmentKey, $row) : null;
    }

    /** Creates the durable READY boundary after create-offer persistence. */
    public function ensureReady(
        string $shipmentKey,
        string $operatorRequestId,
        string $offerId,
        ?string $accountFingerprint = null,
        ?Offer $offer = null
    ): ShipmentConfirmationRecord {
        $existing = $this->find($shipmentKey, $operatorRequestId);
        if (null !== $existing) {
            if ($existing->getOfferId() !== $offerId) {
                throw new ShipmentConfirmationPersistenceException(
                    'Confirmation identity conflicts with the persisted offer.',
                );
            }

            return $existing;
        }
        $key = $this->key($shipmentKey);
        $now = gmdate('Y-m-d H:i:s');
        $result = $this->wpdb->insert($this->confirmations, [
            'site_id' => $key['site_id'],
            'order_id' => $key['order_id'],
            'shipping_item_id' => $key['shipping_item_id'],
            'operator_request_id' => $operatorRequestId,
            'offer_id' => $offerId,
            'state' => ShipmentConfirmationRecord::READY,
            'request_id' => null,
            'evidence_code' => null,
            'account_fingerprint' => $accountFingerprint,
            'offer_terms_json' => null === $offer ? null : $this->encodeTerms($offer),
            'row_version' => 1,
            'created_at_utc' => $now,
            'updated_at_utc' => $now,
        ]);
        if (false === $result) {
            $winner = $this->find($shipmentKey, $operatorRequestId);
            if (null !== $winner && $winner->getOfferId() === $offerId) {
                return $winner;
            }
            throw new ShipmentConfirmationPersistenceException('Persist confirmation readiness.');
        }
        $this->throwOnError('persist confirmation readiness');

        return new ShipmentConfirmationRecord(
            $shipmentKey,
            $operatorRequestId,
            $offerId,
            ShipmentConfirmationRecord::READY,
            null,
            null,
            1,
            $accountFingerprint,
            $offer,
        );
    }

    /**
     * Claims the sole external call. A failed compare-and-swap returns null and
     * therefore never permits this caller to send the provider request.
     */
    public function claimRequestSent(
        ShipmentConfirmationRecord $record,
        bool $merchantContinuation = false,
        ?string $accountFingerprint = null
    ): ?ShipmentConfirmationRecord {
        $states = $merchantContinuation
            ? [ShipmentConfirmationRecord::REJECTED, ShipmentConfirmationRecord::REVIEW]
            : [ShipmentConfirmationRecord::READY];
        if (! in_array($record->getState(), $states, true)) {
            return null;
        }
        $from = $merchantContinuation ? ShipmentState::MANUAL_ACTION_REQUIRED : ShipmentState::OFFER_RECEIVED;
        $key = $this->key($record->getShipmentKey());
        $this->begin();
        try {
            if (
                ! $this->compareAndSwap(
                    $record,
                    ShipmentConfirmationRecord::REQUEST_SENT,
                    'CONFIRM_REQUEST_SENT',
                    ['account_fingerprint' => $accountFingerprint ?? $record->getAccountFingerprint()],
                )
            ) {
                $this->rollback();
                return null;
            }
            $this->updateShipmentState($key, $from, ShipmentState::CONFIRM_SENT, []);
            $this->commit();
        } catch (\Throwable $exception) {
            $this->rollback();
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new ShipmentConfirmationPersistenceException('Persist confirmation request boundary.', 0, $exception);
        }

        return new ShipmentConfirmationRecord(
            $record->getShipmentKey(),
            $record->getOperatorRequestId(),
            $record->getOfferId(),
            ShipmentConfirmationRecord::REQUEST_SENT,
            null,
            'CONFIRM_REQUEST_SENT',
            $record->getRowVersion() + 1,
            $accountFingerprint ?? $record->getAccountFingerprint(),
            $record->getOffer(),
        );
    }

    public function confirm(
        ShipmentConfirmationRecord $record,
        ConfirmationResponse $response
    ): ?ShipmentConfirmationRecord {
        $from = [
            ShipmentConfirmationRecord::REQUEST_SENT => ShipmentState::CONFIRM_SENT,
            ShipmentConfirmationRecord::MANUAL_ACTION_REQUIRED => ShipmentState::MANUAL_ACTION_REQUIRED,
        ][$record->getState()] ?? null;
        if (null === $from) {
            return null;
        }
        $key = $this->key($record->getShipmentKey());
        $this->begin();
        try {
            if (
                ! $this->compareAndSwap(
                    $record,
                    ShipmentConfirmationRecord::CONFIRMED,
                    $response->getEvidence(),
                    ['request_id' => $response->getRequestId()],
                )
            ) {
                $this->rollback();
                return null;
            }
            $this->updateShipmentState($key, $from, ShipmentState::CONFIRMED, [
                'request_id' => $response->getRequestId(),
                'tracking_url' => $response->getTrackingUrl(),
                'logistics_status' => $response->getLogisticsStatus(),
                'recovery_evidence' => null,
            ]);
            if (null !== $this->initializePolling) {
                ($this->initializePolling)(ShipmentKey::fromKey($record->getShipmentKey()));
            }
            $this->commit();
        } catch (\Throwable $exception) {
            $this->rollback();
            throw new ShipmentConfirmationPersistenceException(
                'Persist observed confirmation response.',
                0,
                $exception, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception cause, not rendered output.
            );
        }

        return new ShipmentConfirmationRecord(
            $record->getShipmentKey(),
            $record->getOperatorRequestId(),
            $record->getOfferId(),
            ShipmentConfirmationRecord::CONFIRMED,
            $response->getRequestId(),
            $response->getEvidence(),
            $record->getRowVersion() + 1,
        );
    }

    /**
     * Reopens a claim only when the adapter supplied affirmative pre-I/O proof.
     * A generic provider exception must instead remain REQUEST_SENT and be
     * handled as an unknown outcome.
     */
    public function releaseProvenPreIoFailure(
        ShipmentConfirmationRecord $record,
        ?ShipmentConfirmationRecord $merchantRecord = null
    ): ?ShipmentConfirmationRecord {
        if (ShipmentConfirmationRecord::REQUEST_SENT !== $record->getState()) {
            return null;
        }
        $key = $this->key($record->getShipmentKey());
        $next = null === $merchantRecord ? ShipmentConfirmationRecord::READY : $merchantRecord->getState();
        $evidence = null === $merchantRecord ? 'CONFIRM_PROVIDER_PRE_IO_FAILURE' : $merchantRecord->getEvidenceCode();
        $this->begin();
        try {
            if (
                ! $this->compareAndSwap($record, $next, $evidence)
            ) {
                $this->rollback();
                return null;
            }
            $to = null === $merchantRecord ? ShipmentState::OFFER_RECEIVED : ShipmentState::MANUAL_ACTION_REQUIRED;
            $this->updateShipmentState($key, ShipmentState::CONFIRM_SENT, $to, []);
            $this->commit();
        } catch (\Throwable $exception) {
            $this->rollback();
            throw new ShipmentConfirmationPersistenceException(
                'Release proven pre-I/O confirmation failure.',
                0,
                $exception, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception cause, not rendered output.
            );
        }

        return new ShipmentConfirmationRecord(
            $record->getShipmentKey(),
            $record->getOperatorRequestId(),
            $record->getOfferId(),
            $next,
            null,
            $evidence,
            $record->getRowVersion() + 1,
            $record->getAccountFingerprint(),
            $record->getOffer(),
        );
    }

    public function requireManualAction(
        ShipmentConfirmationRecord $record,
        string $evidence,
        bool $rejected = false
    ): void {
        $key = $this->key($record->getShipmentKey());
        $this->begin();
        try {
            if (
                ! $this->compareAndSwap(
                    $record,
                    $rejected
                        ? ShipmentConfirmationRecord::REJECTED
                        : ShipmentConfirmationRecord::MANUAL_ACTION_REQUIRED,
                    $rejected ? $evidence : 'MANUAL_ACTION_REQUIRED',
                )
            ) {
                throw new ShipmentConfirmationPersistenceException(
                    'Confirmation state changed before manual action was persisted.',
                );
            }
            $this->updateShipmentState(
                $key,
                'CONFIRM_SENT',
                'MANUAL_ACTION_REQUIRED',
                [ 'recovery_evidence' => $evidence ],
            );
            $this->commit();
        } catch (\Throwable $exception) {
            $this->rollback();
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new ShipmentConfirmationPersistenceException('Persist manual confirmation action.', 0, $exception);
        }
    }

    /** Consume the version submitted by the merchant before a read or an offer refresh. */
    public function claimContinuation(ShipmentConfirmationRecord $record): ?ShipmentConfirmationRecord
    {
        if (! $this->compareAndSwap($record, $record->getState(), $record->getEvidenceCode())) {
            return null;
        }
        return $this->find($record->getShipmentKey(), $record->getOperatorRequestId());
    }

    public function replaceRejectedOffer(ShipmentConfirmationRecord $record, Offer $offer): ?ShipmentConfirmationRecord
    {
        if (
            ShipmentConfirmationRecord::REJECTED !== $record->getState()
            && ShipmentConfirmationRecord::REVIEW !== $record->getState()
        ) {
            return null;
        }

        $key = $this->key($record->getShipmentKey());
        $this->begin();
        try {
            if (
                ! $this->compareAndSwap($record, ShipmentConfirmationRecord::REVIEW, 'REPLACEMENT_OFFER', [
                    'offer_id' => $offer->getOfferId(),
                    'offer_terms_json' => $this->encodeTerms($offer),
                ])
            ) {
                $this->rollback();
                return null;
            }
            $this->updateShipmentState(
                $key,
                ShipmentState::MANUAL_ACTION_REQUIRED,
                ShipmentState::MANUAL_ACTION_REQUIRED,
                [
                    'offer_id' => $offer->getOfferId(),
                    'recovery_evidence' => 'REPLACEMENT_OFFER',
                ],
                $record->getOfferId(),
            );
            $this->commit();
        } catch (\Throwable $exception) {
            $this->rollback();
            throw $exception;
        }

        return $this->find($record->getShipmentKey(), $record->getOperatorRequestId());
    }

    private function encodeTerms(Offer $offer): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Typed scalar data must fail on encoding errors.
        return json_encode([
            'price' => null === $offer->getPrice() ? null : $offer->getPrice()->getMinorUnits(),
            'expires_at' => $offer->getExpiresAt(),
            'intervals' => $offer->getIntervals(),
        ], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string|null> $values */
    private function compareAndSwap(
        ShipmentConfirmationRecord $record,
        string $state,
        ?string $evidence,
        array $values = []
    ): bool {
        $data = [
            'state' => $state,
            'evidence_code' => $evidence,
            'updated_at_utc' => gmdate('Y-m-d H:i:s'),
            'row_version' => $record->getRowVersion() + 1,
        ];
        $data += $values;
        $formats = array_merge(['%s', '%s', '%s', '%d'], array_fill(0, count($values), '%s'));

        return 1 === (int) $this->wpdb->update(
            $this->confirmations,
            $data,
            $this->key($record->getShipmentKey()) + [
                'operator_request_id' => $record->getOperatorRequestId(),
                'row_version' => $record->getRowVersion(),
                'state' => $record->getState(),
            ],
            $formats,
            ['%s', '%d', '%d', '%s', '%d', '%s'],
        );
    }

    /**
     * @param array{site_id: string, order_id: int, shipping_item_id: int} $key
     * @param array<string, string|null> $values
     */
    private function updateShipmentState(
        array $key,
        string $from,
        string $to,
        array $values,
        ?string $previousOfferId = null
    ): void {
        $data = [
            'state' => $to,
            'is_terminal' => 'CONFIRMED' === $to || 'MANUAL_ACTION_REQUIRED' === $to ? 1 : 0,
            'updated_at_utc' => gmdate('Y-m-d H:i:s'),
        ];
        $formats = ['%s', '%d', '%s'];
        $allowed = ['request_id', 'tracking_url', 'logistics_status', 'recovery_evidence', 'offer_id'];
        foreach ($values as $column => $value) {
            if (! in_array($column, $allowed, true)) {
                throw new ShipmentConfirmationPersistenceException('Shipment confirmation column is invalid.');
            }
            $data[$column] = '' === $value ? null : $value;
            $formats[] = '%s';
        }
        $where = $key + ['state' => $from];
        $whereFormats = ['%s', '%d', '%d', '%s'];
        if (null !== $previousOfferId) {
            $where['offer_id'] = $previousOfferId;
            $whereFormats[] = '%s';
        }
        if (
            1 !== (int) $this->wpdb->update($this->shipments, $data, $where, $formats, $whereFormats)
        ) {
            throw new ShipmentConfirmationPersistenceException('Shipment aggregate state changed during confirmation.');
        }
        $this->throwOnError('persist shipment confirmation aggregate');
    }

    /** @return array{site_id:string,order_id:int,shipping_item_id:int} */
    private function key(string $serialized): array
    {
        try {
            $key = ShipmentKey::fromKey($serialized);
        } catch (\InvalidArgumentException $exception) {
            throw new ShipmentConfirmationPersistenceException('Shipment confirmation key is invalid.');
        }
        return [
            'site_id'          => $key->getSiteId(),
            'order_id'         => $key->getOrderId(),
            'shipping_item_id' => $key->getShippingItemId(),
        ];
    }

    /** @param array<string,mixed> $row */
    private function hydrate(string $shipmentKey, array $row): ShipmentConfirmationRecord
    {
        foreach ([ 'operator_request_id', 'offer_id', 'state', 'row_version' ] as $column) {
            if (! array_key_exists($column, $row)) {
                throw new ShipmentConfirmationPersistenceException('Confirmation row is incomplete.');
            }
        }
        $offer = null;
        if (isset($row['offer_terms_json'])) {
            $terms = json_decode((string) $row['offer_terms_json'], true, 512, JSON_THROW_ON_ERROR);
            $offer = new Offer(
                (string) $row['offer_id'],
                isset($terms['price']) ? MoneyRUB::fromMinorUnits($terms['price']) : null,
                $terms['expires_at'] ?? null,
                $terms['intervals'] ?? [],
            );
        }
        return new ShipmentConfirmationRecord(
            $shipmentKey,
            (string) $row['operator_request_id'],
            (string) $row['offer_id'],
            (string) $row['state'],
            isset($row['request_id']) && '' !== (string) $row['request_id'] ? (string) $row['request_id'] : null,
            isset($row['evidence_code'])
                && '' !== (string) $row['evidence_code']
                ? (string) $row['evidence_code']
                : null,
            (int) $row['row_version'],
            $row['account_fingerprint'] ?? null,
            $offer,
        );
    }

    private function begin(): void
    {
        if (false === $this->wpdb->query('START TRANSACTION')) {
            throw new ShipmentConfirmationPersistenceException('Start confirmation transaction.');
        }
    }
    private function commit(): void
    {
        if (false === $this->wpdb->query('COMMIT')) {
            throw new ShipmentConfirmationPersistenceException('Commit confirmation transaction.');
        }
    }
    private function rollback(): void
    {
        $this->wpdb->query('ROLLBACK');
    }
    private function throwOnError(string $operation): void
    {
        if ('' !== (string) $this->wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new ShipmentConfirmationPersistenceException($operation . '.');
        }
    }
}
