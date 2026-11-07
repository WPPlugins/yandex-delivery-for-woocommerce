<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\Document;

use InvalidArgumentException;

/** Immutable, in-memory document returned by the Delivery API. */
final class DocumentPayload
{
    /** @var string */
    private $bytes;

    /** @var string */
    private $mimeType;

    /** @var string */
    private $filename;

    /** @var int|null */
    private $declaredSize;

    /** @var int */
    private $actualSize;

    public function __construct(string $bytes, string $mimeType, string $filename, ?int $declaredSize = null)
    {
        if (
            '' === $bytes
            || 'application/pdf' !== strtolower(trim($mimeType))
            || ! in_array($filename, [ 'yandex-labels.pdf', 'yandex-handover-act.pdf' ], true)
            || (null !== $declaredSize && 0 > $declaredSize)
        ) {
            throw new InvalidArgumentException('Document payload is invalid.');
        }

        $this->bytes        = $bytes;
        $this->mimeType     = 'application/pdf';
        $this->filename     = $filename;
        $this->declaredSize = $declaredSize;
        $this->actualSize   = strlen($bytes);
    }

    public function getBytes(): string
    {
        return $this->bytes;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    public function getDeclaredSize(): ?int
    {
        return $this->declaredSize;
    }

    public function getActualSize(): int
    {
        return $this->actualSize;
    }
}
