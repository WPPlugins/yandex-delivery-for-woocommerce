<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Document;

/** A document-only durable job record. */
final class DocumentJob
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_CLAIMED = 'claimed';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_RETRYABLE_FAILURE = 'retryable_failure';
    public const STATUS_FAILED = 'failed';

    /** @var string */ private $siteId;
    /** @var string */ private $id;
    /** @var string */ private $requestJson;
    /** @var string */ private $requestHash;
    /** @var int */ private $attempt;
    /** @var int */ private $maximumAttempts;
    /** @var string */ private $status;
    /** @var string|null */ private $claimToken;
    /** @var string|null */ private $errorCode;
    /** @var string|null */ private $content;
    /** @var string|null */ private $contentHash;
    /** @var int|null */ private $contentSize;
    /** @var \DateTimeImmutable|null */ private $expiresAt;
    public function __construct(
        string $siteId,
        string $id,
        string $requestJson,
        string $requestHash,
        int $maximumAttempts = 3,
        int $attempt = 0,
        string $status = self::STATUS_QUEUED,
        ?string $claimToken = null,
        ?string $errorCode = null,
        ?string $content = null,
        ?string $contentHash = null,
        ?int $contentSize = null,
        ?\DateTimeImmutable $expiresAt = null
    ) {
        if ('' === $siteId || '' === $id || $maximumAttempts < 1 || $attempt < 0) {
            throw new \InvalidArgumentException('Invalid document job.');
        }
        if ((null === $content) !== (null === $contentHash) || (null === $content) !== (null === $contentSize)) {
            throw new \InvalidArgumentException('Document content fields must be all-null or all-present.');
        }
        if (
            null !== $content
            && (
                '' === $content
                || 0 !== strpos($content, '%PDF-')
                || strlen($content) > 10485760
                || $contentSize !== strlen($content)
                || !hash_equals((string) $contentHash, hash('sha256', $content))
                || null === $expiresAt
            )
        ) {
            throw new \InvalidArgumentException('Invalid persisted PDF content.');
        }
        $this->siteId = $siteId;
        $this->id = $id;
        $this->requestJson = $requestJson;
        $this->requestHash = $requestHash;
        $this->maximumAttempts = $maximumAttempts;
        $this->attempt = $attempt;
        $this->status = $status;
        $this->claimToken = $claimToken;
        $this->errorCode = $errorCode;
        $this->content = $content;
        $this->contentHash = $contentHash;
        $this->contentSize = $contentSize;
        $this->expiresAt = $expiresAt;
    }
    public function siteId(): string
    {
        return $this->siteId;
    }
    public function id(): string
    {
        return $this->id;
    }
    public function requestJson(): string
    {
        return $this->requestJson;
    }
    public function requestHash(): string
    {
        return $this->requestHash;
    }
    public function attempt(): int
    {
        return $this->attempt;
    }
    public function maximumAttempts(): int
    {
        return $this->maximumAttempts;
    }
    public function status(): string
    {
        return $this->status;
    }
    public function claimToken(): ?string
    {
        return $this->claimToken;
    }
    public function errorCode(): ?string
    {
        return $this->errorCode;
    }
    public function content(): ?string
    {
        return $this->content;
    }
    public function contentHash(): ?string
    {
        return $this->contentHash;
    }
    public function contentSize(): ?int
    {
        return $this->contentSize;
    }
    public function expiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }
    public function retryable(): bool
    {
        return self::STATUS_RETRYABLE_FAILURE === $this->status && $this->attempt < $this->maximumAttempts;
    }
}
