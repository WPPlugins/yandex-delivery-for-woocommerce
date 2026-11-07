<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Document\Runtime;

use Yandex\Delivery\WooCommerce\Application\Document\DocumentJob;

/** Site-scoped durable document job boundary. */
interface DurableDocumentJobStore
{
    public function get(string $jobId): ?DocumentJob;
    public function save(DocumentJob $job): void;
    public function siteId(): string;
    public function create(DocumentJob $job): bool;
    /** Atomically claims with a store-generated token and increments once. */
    public function claim(string $jobId): ?DocumentJob;
    public function complete(
        DocumentJob $claimed,
        string $content,
        string $sha256,
        int $size,
        \DateTimeImmutable $expiresAt
    ): bool;
    public function fail(DocumentJob $claimed, string $errorCode, bool $retryable): bool;
    /**
     * Releases stale claims and returns a bounded site-scoped set of durable
     * queued/retryable job identities that must have one scheduled action.
     *
     * @return string[]
     */
    public function recoverableJobIds(\DateTimeImmutable $claimedBefore, int $limit): array;
    public function cleanup(\DateTimeImmutable $before): int;
}
