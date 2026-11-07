<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

use DateTimeImmutable;
use RuntimeException;
use Throwable;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Actions\ShipmentActionResult;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;

/** Read-only page plus one-row action boundary; transport remains in composition. */
final class ShipmentRegistryScreen
{
    /** @var ShipmentRegistryReader */ private $reader;
    /** @var ShipmentRegistryActionGateway */ private $actions;
    /** @var ShipmentRegistryPageRenderer */ private $renderer;
    /** @var ShipmentRegistryQueryParser */ private $queryParser;
    /** @var string */ private $siteId;
    /** @var callable():DateTimeImmutable */ private $now;
    /** @var ShipmentRegistryDocumentBatch|null */ private $documentBatch;
    /** @var ShipmentRegistryBatchFeedbackStore|null */ private $feedback;
    /** @var ErrorLogger|null */ private $logger;

    /** @param callable():DateTimeImmutable|null $now */
    public function __construct(
        ShipmentRegistryReader $reader,
        ShipmentRegistryActionGateway $actions,
        ShipmentRegistryPageRenderer $renderer,
        string $siteId,
        ?ShipmentRegistryQueryParser $queryParser = null,
        ?callable $now = null,
        ?ShipmentRegistryDocumentBatch $documentBatch = null,
        ?ShipmentRegistryBatchFeedbackStore $feedback = null,
        ?ErrorLogger $logger = null
    ) {
        if ('' === trim($siteId) || 191 < strlen($siteId)) {
            throw new RuntimeException('Shipment registry screen site identity is invalid.');
        }
        $this->reader = $reader;
        $this->actions = $actions;
        $this->renderer = $renderer;
        $this->queryParser = $queryParser ?? new ShipmentRegistryQueryParser();
        $this->siteId = $siteId;
        $this->now = $now ?? static function (): DateTimeImmutable {
            return new DateTimeImmutable('now');
        };
        $this->documentBatch = $documentBatch;
        $this->feedback = $feedback;
        $this->logger = $logger;
    }

    /** @param array<string,mixed> $query */
    public function render(array $query): void
    {
        $error = null;
        try {
            $filters = $this->queryParser->parse($query);
        } catch (Throwable $exception) {
            $filters = new ShipmentRegistryFilters();
            $error = 'invalid_filters';
        }
        try {
            $page = $this->reader->read($filters);
        } catch (Throwable $exception) {
            $this->report('admin.shipment_registry_load_failed', 'shipment_registry_load', $exception);
            $page = new ShipmentRegistryPage([], $filters->page(), $filters->pageSize(), 0);
            $error = 'load_failed';
        }
        $notice = isset($query['ydwc_result']) && is_string($query['ydwc_result'])
            ? $query['ydwc_result']
            : $error;
        $batch = null;
        if (
            isset($query['ydwc_feedback'])
            && is_string($query['ydwc_feedback'])
            && null !== $this->feedback
        ) {
            $batch = $this->feedback->take($query['ydwc_feedback']);
        }
        $this->renderer->render($page, $filters, $notice, $batch);
    }

    /** @param array<string,mixed> $request */
    public function mutate(array $request): ShipmentRegistryMutationResult
    {
        $operation = $request['operation'] ?? null;
        if (
            in_array($operation, [ 'prepare_labels', 'prepare_handover_act' ], true)
            && null !== $this->documentBatch
        ) {
            $batch = 'prepare_labels' === $operation
                ? $this->documentBatch->prepareLabels($request)
                : $this->documentBatch->prepareHandoverAct($request);
            $token = null !== $this->feedback ? $this->feedback->put($batch) : null;

            return new ShipmentRegistryMutationResult(
                $batch->isAuthorized(),
                $batch->wasAccepted(),
                $batch->isAuthorized() ? null : 'forbidden',
                null,
                $batch,
                $token,
            );
        }
        $serializedKey = $request['shipment_key'] ?? null;
        if (! is_string($operation) || ! is_string($serializedKey)) {
            return new ShipmentRegistryMutationResult(false, false, 'invalid_request', null);
        }
        try {
            $key = ShipmentKey::fromKey($serializedKey);
        } catch (Throwable $exception) {
            return new ShipmentRegistryMutationResult(false, false, 'invalid_request', null);
        }
        if (! hash_equals($this->siteId, $key->getSiteId())) {
            return new ShipmentRegistryMutationResult(false, false, 'invalid_request', null);
        }
        $now = call_user_func($this->now);
        if (! $now instanceof DateTimeImmutable) {
            return new ShipmentRegistryMutationResult(false, false, 'provider_failure', null);
        }

        $nonce = $request['nonce'] ?? null;
        if ('retry' === $operation) {
            $result = $this->actions->retry($key, $nonce, $now);
        } elseif ('cancel' === $operation) {
            $result = $this->actions->cancel($key, $nonce, $now);
        } elseif ('refresh' === $operation) {
            $result = $this->actions->refresh($key, $nonce, $now);
        } else {
            return new ShipmentRegistryMutationResult(false, false, 'invalid_request', null);
        }

        return $this->withReadBack($result, $key);
    }

    private function withReadBack(
        ShipmentActionResult $result,
        ShipmentKey $key
    ): ShipmentRegistryMutationResult {
        if (! $result->isAuthorized()) {
            return new ShipmentRegistryMutationResult(false, false, 'forbidden', null);
        }
        try {
            $row = $this->reader->find($key->getOrderId(), $key->getShippingItemId());
        } catch (Throwable $exception) {
            $this->report('admin.shipment_registry_reload_failed', 'shipment_registry_reload', $exception);
            $row = null;
        }
        if (null === $row) {
            return new ShipmentRegistryMutationResult(
                true,
                $result->wasPerformed(),
                'readback_failed',
                null,
            );
        }

        return new ShipmentRegistryMutationResult(
            true,
            $result->wasPerformed(),
            $result->getErrorCode(),
            $row,
        );
    }

    private function report(string $code, string $operation, Throwable $failure): void
    {
        if (null === $this->logger) {
            return;
        }
        try {
            $this->logger->error($code, [
                'component'    => 'admin',
                'operation'    => $operation,
                'failure_type' => get_class($failure),
            ]);
        } catch (Throwable $loggingFailure) {
        }
    }
}
