<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

use InvalidArgumentException;

/** Safe outcome of one delegated registry action and its mandatory read-back. */
final class ShipmentRegistryMutationResult
{
    /** @var bool */ private $authorized;
    /** @var bool */ private $performed;
    /** @var string|null */ private $errorCode;
    /** @var ShipmentRegistryRow|null */ private $row;
    /** @var ShipmentRegistryDocumentBatchResult|null */ private $documentBatch;
    /** @var string|null */ private $feedbackToken;

    public function __construct(
        bool $authorized,
        bool $performed,
        ?string $errorCode,
        ?ShipmentRegistryRow $row,
        ?ShipmentRegistryDocumentBatchResult $documentBatch = null,
        ?string $feedbackToken = null
    ) {
        $safe = [
            'forbidden',
            'invalid_request',
            'action_unavailable',
            'handoff_rejected',
            'claim_conflict',
            'cancellation_rejected',
            'manual_action_required',
            'provider_failure',
            'readback_failed',
        ];
        if (null !== $errorCode && ! in_array($errorCode, $safe, true)) {
            throw new InvalidArgumentException('Shipment registry mutation error is invalid.');
        }
        $this->authorized = $authorized;
        $this->performed = $performed;
        $this->errorCode = $errorCode;
        $this->row = $row;
        $this->documentBatch = $documentBatch;
        $this->feedbackToken = $feedbackToken;
    }

    public function isAuthorized(): bool
    {
        return $this->authorized;
    }

    public function wasPerformed(): bool
    {
        return $this->performed;
    }

    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    public function row(): ?ShipmentRegistryRow
    {
        return $this->row;
    }

    public function documentBatch(): ?ShipmentRegistryDocumentBatchResult
    {
        return $this->documentBatch;
    }

    public function feedbackToken(): ?string
    {
        return $this->feedbackToken;
    }

    public function noticeCode(): string
    {
        if (null !== $this->documentBatch) {
            return $this->documentBatch->noticeCode();
        }
        if ($this->performed && null === $this->errorCode) {
            return 'updated';
        }

        return $this->errorCode ?? 'not_changed';
    }
}
