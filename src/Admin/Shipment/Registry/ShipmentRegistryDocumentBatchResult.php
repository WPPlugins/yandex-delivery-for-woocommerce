<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

use InvalidArgumentException;

/** One safe result for one atomic provider document job. */
final class ShipmentRegistryDocumentBatchResult
{
    public const OPERATION_LABELS       = 'labels';
    public const OPERATION_HANDOVER_ACT = 'handover_act';

    /** @var bool */ private $authorized;
    /** @var string */ private $operation;
    /** @var string */ private $status;
    /** @var string */ private $reason;
    /** @var string|null */ private $jobId;
    /** @var int */ private $selectedCount;

    public function __construct(
        bool $authorized,
        string $operation,
        string $status,
        string $reason,
        ?string $jobId = null,
        int $selectedCount = 0
    ) {
        if (! in_array($operation, [ self::OPERATION_LABELS, self::OPERATION_HANDOVER_ACT ], true)) {
            throw new InvalidArgumentException('Document batch operation is invalid.');
        }
        if (! in_array($status, [ 'rejected', 'queued', 'completed', 'retryable_failure', 'failed' ], true)) {
            throw new InvalidArgumentException('Document batch status is invalid.');
        }
        if (1 !== preg_match('/^[a-z_]{2,64}$/D', $reason)) {
            throw new InvalidArgumentException('Document batch reason is invalid.');
        }
        if (null !== $jobId && 1 !== preg_match('/^p69-(labels|handover)-[a-f0-9]{40}$/D', $jobId)) {
            throw new InvalidArgumentException('Document batch job identity is invalid.');
        }
        if (0 > $selectedCount || 50 < $selectedCount) {
            throw new InvalidArgumentException('Document batch selection count is invalid.');
        }
        $this->authorized = $authorized;
        $this->operation = $operation;
        $this->status = $status;
        $this->reason = $reason;
        $this->jobId = $jobId;
        $this->selectedCount = $selectedCount;
    }

    public static function forbidden(string $operation): self
    {
        return new self(false, $operation, 'rejected', 'forbidden');
    }

    public function isAuthorized(): bool
    {
        return $this->authorized;
    }

    public function wasAccepted(): bool
    {
        return $this->authorized && 'rejected' !== $this->status;
    }

    public function operation(): string
    {
        return $this->operation;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function jobId(): ?string
    {
        return $this->jobId;
    }

    public function selectedCount(): int
    {
        return $this->selectedCount;
    }

    public function noticeCode(): string
    {
        if (! $this->authorized) {
            return 'forbidden';
        }
        if ('rejected' === $this->status) {
            return 'documents_rejected';
        }
        if ('completed' === $this->status) {
            return 'documents_ready';
        }
        if ('failed' === $this->status) {
            return 'documents_failed';
        }

        return 'documents_pending';
    }
}
