<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Document;

use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DurableDocumentJobStore;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRequestV1;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRuntimeResult;

/** Executes a claimed document job. It has no shipment collaborator. */
final class DocumentJobProcessor
{
    /** @var DurableDocumentJobStore */ private $jobs;
    /** @var DocumentContentGenerator */ private $generator;
    /** @var int */ private $retentionDays;

    public function __construct(
        DurableDocumentJobStore $jobs,
        DocumentContentGenerator $generator,
        int $retentionDays = 30
    ) {
        if ($retentionDays < 1 || $retentionDays > 3650) {
            throw new \InvalidArgumentException('Retention must be between 1 and 3650 days.');
        }

        $this->jobs = $jobs;
        $this->generator = $generator;
        $this->retentionDays = $retentionDays;
    }

    public function process(string $siteId, string $jobId): DocumentRuntimeResult
    {
        if ($siteId !== $this->jobs->siteId()) {
            return new DocumentRuntimeResult($jobId, 'not_ready', 'not_found');
        }
        try {
            $job = $this->jobs->claim($jobId);
        } catch (\Throwable $e) {
            return new DocumentRuntimeResult($jobId, 'retryable_failure', 'persistence_failure');
        }
        if (null === $job) {
            return new DocumentRuntimeResult($jobId, 'not_ready', 'claim_conflict');
        }
        try {
            $request = DocumentRequestV1::fromJson($job->requestJson(), $job->requestHash());
        } catch (\Throwable $e) {
            return $this->recordFailure($job, 'invalid_request', false);
        }
        try {
            $content = $this->generator->generate($request);
            if (strlen($content) > DocumentRequestV1::MAX_PDF_BYTES) {
                return $this->recordFailure($job, 'document_too_large', false);
            }
            if (!self::isPdf($content)) {
                return $this->recordFailure($job, 'invalid_pdf', false);
            }
            $expiresAt = (new \DateTimeImmutable(
                'now',
                new \DateTimeZone('UTC'),
            ))->modify('+' . $this->retentionDays . ' days');
            if (!$this->jobs->complete($job, $content, hash('sha256', $content), strlen($content), $expiresAt)) {
                return $this->recordFailure($job, 'persistence_failure', true);
            }
            return new DocumentRuntimeResult($jobId, 'completed');
        } catch (\Throwable $e) {
            $safeCodes = [
                'invalid_request',
                'invalid_pdf',
                'document_too_large',
                'persistence_failure',
            ];
            $code = in_array($e->getMessage(), $safeCodes, true) ? $e->getMessage() : 'provider_failure';
            $retryable = 'provider_failure' === $code && $job->attempt() < $job->maximumAttempts();
            return $this->recordFailure($job, $code, $retryable);
        }
    }
    private function recordFailure(DocumentJob $job, string $code, bool $retryable): DocumentRuntimeResult
    {
        try {
            if (!$this->jobs->fail($job, $code, $retryable)) {
                return new DocumentRuntimeResult($job->id(), 'retryable_failure', 'persistence_failure');
            }
        } catch (\Throwable $e) {
            return new DocumentRuntimeResult($job->id(), 'retryable_failure', 'persistence_failure');
        }
        return new DocumentRuntimeResult($job->id(), $retryable ? 'retryable_failure' : 'failed', $code);
    }
    public static function isPdf(string $content): bool
    {
        return '' !== $content && 0 === strpos($content, '%PDF-');
    }
}
