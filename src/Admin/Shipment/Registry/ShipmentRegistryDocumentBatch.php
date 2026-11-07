<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

use Throwable;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminMutationGuard;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRequestV1;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRuntime;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\HandoverActRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\LabelDocumentRequest;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;

/** Creates one atomic durable provider document job for a bounded selection. */
final class ShipmentRegistryDocumentBatch
{
    private const MAX_ROWS = 50;

    /** @var ShipmentRegistryReader */ private $reader;
    /** @var DocumentRuntime */ private $documents;
    /** @var AdminMutationGuard */ private $guard;
    /** @var string */ private $siteId;
    /** @var callable(mixed):bool|null */ private $authorize;

    public function __construct(
        ShipmentRegistryReader $reader,
        DocumentRuntime $documents,
        AdminMutationGuard $guard,
        string $siteId,
        ?callable $authorize = null
    ) {
        $this->reader = $reader;
        $this->documents = $documents;
        $this->guard = $guard;
        $this->siteId = $siteId;
        $this->authorize = $authorize;
    }

    /** @param array<string,mixed> $request */
    public function prepareLabels(array $request): ShipmentRegistryDocumentBatchResult
    {
        return $this->prepare($request, ShipmentRegistryDocumentBatchResult::OPERATION_LABELS);
    }

    /** @param array<string,mixed> $request */
    public function prepareHandoverAct(array $request): ShipmentRegistryDocumentBatchResult
    {
        return $this->prepare($request, ShipmentRegistryDocumentBatchResult::OPERATION_HANDOVER_ACT);
    }

    /** @param array<string,mixed> $request */
    private function prepare(array $request, string $operation): ShipmentRegistryDocumentBatchResult
    {
        $authorized = null !== $this->authorize
            ? (bool) call_user_func($this->authorize, $request['nonce'] ?? null)
            : $this->guard->authorize(
                'manage_woocommerce',
                ShipmentRegistryPageRenderer::DOCUMENT_NONCE_ACTION,
                $request['nonce'] ?? null,
            )->isAuthorized();
        if (! $authorized) {
            return ShipmentRegistryDocumentBatchResult::forbidden($operation);
        }
        $selected = $request['shipment_keys'] ?? null;
        if (! is_array($selected) || [] === $selected || self::MAX_ROWS < count($selected)) {
            return $this->rejected($operation, 'invalid_selection');
        }

        $normalized = [];
        foreach ($selected as $serialized) {
            if (! is_string($serialized) || '' === trim($serialized)) {
                return $this->rejected($operation, 'invalid_selection');
            }
            $normalized[ $serialized ] = $serialized;
        }
        $groupKeys = array_values($normalized);
        sort($groupKeys, SORT_STRING);
        $requestIds = [];
        foreach ($groupKeys as $serialized) {
            try {
                $key = ShipmentKey::fromKey($serialized);
                if (! hash_equals($this->siteId, $key->getSiteId())) {
                    return $this->rejected($operation, 'identity_mismatch');
                }
                $row = $this->reader->find($key->getOrderId(), $key->getShippingItemId());
            } catch (Throwable $exception) {
                return $this->rejected($operation, 'invalid_identity');
            }
            if (null === $row || ! hash_equals($this->siteId, $row->siteId())) {
                return $this->rejected($operation, 'row_missing');
            }
            if (! $row->isDocumentEligible()) {
                return $this->rejected($operation, $row->documentEligibilityReason());
            }
            $requestId = $row->requestId();
            if (null === $requestId) {
                return $this->rejected($operation, 'request_missing');
            }
            $requestIds[ $requestId ] = $requestId;
        }

        $requestIds = array_values($requestIds);
        $fixedOptions = 'labels' === $operation ? 'generate_type=many|label_size_mm=210x297' : 'editable_format=false';
        $identity = hash(
            'sha256',
            $this->siteId . '|' . $operation . '|' . $fixedOptions . '|' . implode("\n", $requestIds),
        );
        $jobId = 'p69-' . ('labels' === $operation ? 'labels' : 'handover') . '-' . substr($identity, 0, 40);
        try {
            $documentRequest = 'labels' === $operation
                ? DocumentRequestV1::labels(
                    $this->siteId,
                    $jobId,
                    new LabelDocumentRequest(
                        $requestIds,
                        LabelDocumentRequest::GENERATE_TYPE_MANY,
                        '210x297',
                    ),
                )
                : DocumentRequestV1::handoverAct(
                    $this->siteId,
                    $jobId,
                    new HandoverActRequest($requestIds),
                );
            $result = $this->documents->request($documentRequest);
        } catch (Throwable $exception) {
            return new ShipmentRegistryDocumentBatchResult(
                true,
                $operation,
                'failed',
                'document_request_failed',
                $jobId,
                count($groupKeys),
            );
        }
        $status = $result->getStatus();
        if ('not_ready' === $status) {
            $status = 'failed';
        }

        return new ShipmentRegistryDocumentBatchResult(
            true,
            $operation,
            $status,
            null !== $result->getErrorCode() ? $result->getErrorCode() : 'document_' . $status,
            $jobId,
            count($groupKeys),
        );
    }

    private function rejected(string $operation, string $reason): ShipmentRegistryDocumentBatchResult
    {
        return new ShipmentRegistryDocumentBatchResult(true, $operation, 'rejected', $reason);
    }
}
