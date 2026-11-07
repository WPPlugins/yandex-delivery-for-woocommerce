<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Document\Runtime;

final class DocumentRuntimeResult
{
    /** @var string */ private $jobId;
    /** @var string */ private $status;
    /** @var string|null */ private $errorCode;
    public function __construct(string $jobId, string $status, ?string $errorCode = null)
    {
        if (!in_array($status, ['queued','completed','retryable_failure','failed','not_ready'], true)) {
            throw new \InvalidArgumentException('Invalid result status.');
        }
        $this->jobId = $jobId;
        $this->status = $status;
        $this->errorCode = $errorCode;
    }
    public function getJobId(): string
    {
        return $this->jobId;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
}
