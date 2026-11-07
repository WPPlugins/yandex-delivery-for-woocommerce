<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Document\Runtime;

use DateTimeImmutable;
use Yandex\Delivery\WooCommerce\Application\Document\DocumentJob;
use Yandex\Delivery\WooCommerce\Application\Document\DocumentJobProcessor;
use Yandex\Delivery\WooCommerce\Application\Document\DocumentDownloadResponse;

final class DocumentRuntime
{
    private const CLAIM_TIMEOUT_SECONDS = 900;
    private const RECOVERY_BATCH_SIZE = 100;

    /** @var DurableDocumentJobStore */ private $jobs;
    /** @var DocumentJobProcessor */ private $processor;
    /** @var DocumentRuntimeQueue|null */ private $queue;
    /** @var int */ private $maxAttempts;
    /** @var int */ private $retryDelaySeconds;
    /** @var callable():DateTimeImmutable */ private $now;
    public function __construct(
        DurableDocumentJobStore $jobs,
        DocumentJobProcessor $processor,
        ?DocumentRuntimeQueue $queue = null,
        int $maxAttempts = 3,
        int $retryDelaySeconds = 60,
        ?callable $now = null
    ) {
        $this->jobs = $jobs;
        $this->processor = $processor;
        $this->queue = $queue;
        $this->maxAttempts = max(1, $maxAttempts);
        $this->retryDelaySeconds = max(0, $retryDelaySeconds);
        $this->now = $now ?? static function (): DateTimeImmutable {
            return new DateTimeImmutable('now', new \DateTimeZone('UTC'));
        };
    }
    public function request(DocumentRequestV1 $request): DocumentRuntimeResult
    {
        if ($request->siteId() !== $this->jobs->siteId()) {
            return new DocumentRuntimeResult($request->jobId(), 'not_ready', 'invalid_request');
        }
        try {
            $job = new DocumentJob(
                $request->siteId(),
                $request->jobId(),
                $request->json(),
                $request->hash(),
                $this->maxAttempts,
            );
            if (!$this->jobs->create($job)) {
                $existing = $this->jobs->get($request->jobId());
                if (
                    null === $existing
                    || ! hash_equals($existing->requestHash(), $request->hash())
                    || $existing->requestJson() !== $request->json()
                ) {
                    return new DocumentRuntimeResult($request->jobId(), 'not_ready', 'invalid_request');
                }
                if (DocumentJob::STATUS_COMPLETED === $existing->status()) {
                    return new DocumentRuntimeResult($request->jobId(), 'completed');
                }
                if (DocumentJob::STATUS_CLAIMED === $existing->status()) {
                    return new DocumentRuntimeResult($request->jobId(), 'queued');
                }
                if (DocumentJob::STATUS_FAILED === $existing->status()) {
                    return new DocumentRuntimeResult($request->jobId(), 'failed', $existing->errorCode());
                }
            }
        } catch (\Throwable $e) {
            return new DocumentRuntimeResult($request->jobId(), 'retryable_failure', 'persistence_failure');
        }
        try {
            if (null !== $this->queue) {
                $this->queue->enqueue($request->siteId(), $request->jobId(), 0);
            }
        } catch (\Throwable $e) {
            return new DocumentRuntimeResult($request->jobId(), 'retryable_failure', 'persistence_failure');
        }
        return new DocumentRuntimeResult($request->jobId(), 'queued');
    }
    public function run(string $siteId, string $jobId): DocumentRuntimeResult
    {
        if ($siteId !== $this->jobs->siteId()) {
            return new DocumentRuntimeResult($jobId, 'not_ready', 'not_found');
        }
        try {
            if (null === $this->jobs->get($jobId)) {
                return new DocumentRuntimeResult($jobId, 'not_ready', 'not_found');
            }
        } catch (\Throwable $e) {
            return new DocumentRuntimeResult($jobId, 'retryable_failure', 'persistence_failure');
        }
        $result = $this->processor->process($siteId, $jobId);
        if ('retryable_failure' === $result->getStatus() && null !== $this->queue) {
            // Let the current Action Scheduler delivery fail if its durable
            // successor cannot be enqueued. Redelivery will re-enter through
            // the same exact identity and the recurring recovery sweep is the
            // restart fallback.
            $this->queue->enqueue($siteId, $jobId, $this->retryDelaySeconds);
        }
        return $result;
    }
    public function recover(DateTimeImmutable $now): int
    {
        if (null === $this->queue) {
            return 0;
        }
        $claimedBefore = $now->modify('-' . self::CLAIM_TIMEOUT_SECONDS . ' seconds');
        $jobIds = $this->jobs->recoverableJobIds($claimedBefore, self::RECOVERY_BATCH_SIZE);
        foreach ($jobIds as $jobId) {
            $this->queue->enqueue($this->jobs->siteId(), $jobId, 0);
        }

        return count($jobIds);
    }
    public function download(string $jobId, string $filename = 'document.pdf'): DocumentDownloadResponse
    {
        return $this->response($jobId, $filename, 'attachment');
    }
    public function print(string $jobId, string $filename = 'document.pdf'): DocumentDownloadResponse
    {
        return $this->response($jobId, $filename, 'inline');
    }
    public function cleanup(\DateTimeImmutable $before): int
    {
        return $this->jobs->cleanup($before);
    }
    public function status(string $jobId): DocumentRuntimeResult
    {
        try {
            $job = $this->jobs->get($jobId);
        } catch (\Throwable $e) {
            return new DocumentRuntimeResult($jobId, 'retryable_failure', 'persistence_failure');
        }
        if (null === $job) {
            return new DocumentRuntimeResult($jobId, 'not_ready', 'not_found');
        }
        if (DocumentJob::STATUS_COMPLETED === $job->status()) {
            return $this->isExpired($job)
                ? new DocumentRuntimeResult($jobId, 'not_ready', 'not_found')
                : new DocumentRuntimeResult($jobId, 'completed');
        }
        if (DocumentJob::STATUS_FAILED === $job->status()) {
            return new DocumentRuntimeResult($jobId, 'failed', $job->errorCode());
        }
        if (DocumentJob::STATUS_RETRYABLE_FAILURE === $job->status()) {
            return new DocumentRuntimeResult($jobId, 'retryable_failure', $job->errorCode());
        }

        return new DocumentRuntimeResult($jobId, 'queued');
    }
    private function response(string $jobId, string $filename, string $disposition): DocumentDownloadResponse
    {
        try {
            $job = $this->jobs->get($jobId);
        } catch (\Throwable $e) {
            $job = null;
        }
        if (
            null === $job
            || DocumentJob::STATUS_COMPLETED !== $job->status()
            || null === $job->content()
            || $this->isExpired($job)
        ) {
            return new DocumentDownloadResponse(404);
        }
        $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
        $headers = [
            'Content-Type'           => 'application/pdf',
            'Content-Disposition'    => $disposition . '; filename="' . $safeFilename . '"',
            'Content-Length'         => (string) $job->contentSize(),
            'Cache-Control'          => 'private, no-store, max-age=0',
            'Pragma'                 => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ];

        return new DocumentDownloadResponse(200, $headers, $job->content());
    }

    private function isExpired(DocumentJob $job): bool
    {
        $expiresAt = $job->expiresAt();
        $now = call_user_func($this->now);

        return null === $expiresAt || ! $now instanceof DateTimeImmutable || $expiresAt <= $now;
    }
}
