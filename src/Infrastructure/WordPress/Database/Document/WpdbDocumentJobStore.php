<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Document;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Yandex\Delivery\WooCommerce\Application\Document\DocumentJob;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRequestV1;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DurableDocumentJobStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;

/** WordPress persistence with conditional ownership updates and private PDF blobs. */
final class WpdbDocumentJobStore implements DurableDocumentJobStore
{
    /** @var \wpdb */ private $wpdb;
    /** @var string */ private $table;
    /** @var callable */ private $currentSiteId;

    /** @param \wpdb $wpdb */
    public function __construct($wpdb, ?string $table = null, ?callable $currentSiteId = null)
    {
        if (! is_object($wpdb)) {
            throw new InvalidArgumentException('wpdb is required.');
        }
        $this->wpdb          = $wpdb;
        $this->table         = TableNames::validatedIdentifier(
            null !== $table ? $table : $wpdb->prefix . 'ydwc_document_jobs',
        );
        $this->currentSiteId = null !== $currentSiteId ? $currentSiteId : static function () use ($wpdb): string {
            if (function_exists('get_current_blog_id')) {
                return (string) get_current_blog_id();
            }

            return isset($wpdb->blogid) ? (string) $wpdb->blogid : '1';
        };
    }

    public function siteId(): string
    {
        $siteId = (string) call_user_func($this->currentSiteId);
        if ('' === $siteId) {
            throw new RuntimeException('Current site is unavailable.');
        }

        return $siteId;
    }

    public function create(DocumentJob $job): bool
    {
        if ($job->siteId() !== $this->siteId()) {
            return false;
        }

        $request = DocumentRequestV1::fromJson($job->requestJson(), $job->requestHash());
        $now     = gmdate('Y-m-d H:i:s');
        return false !== $this->wpdb->insert(
            $this->table,
            [
                'site_id'        => $job->siteId(),
                'job_id'         => $job->id(),
                'request_type'   => $request->kind(),
                'request_json'   => $job->requestJson(),
                'request_sha256' => $job->requestHash(),
                'attempt'        => $job->attempt(),
                'max_attempts'   => $job->maximumAttempts(),
                'status'         => $job->status(),
                'claim_token'    => null,
                'claimed_at_utc' => null,
                'error_code'     => null,
                'content'        => null,
                'content_sha256' => null,
                'content_size'   => null,
                'created_at_utc' => $now,
                'updated_at_utc' => $now,
                'expires_at_utc' => $now,
            ],
        );
    }

    public function save(DocumentJob $job): void
    {
        if (! $this->create($job)) {
            throw new RuntimeException('persistence_failure');
        }
    }

    public function get(string $jobId): ?DocumentJob
    {
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE site_id=%s AND job_id=%s LIMIT 1",
            TableNames::validatedIdentifier($this->table),
            $this->siteId(),
            $jobId,
        ), 'ARRAY_A');

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function claim(string $jobId): ?DocumentJob
    {
        $wpdb = $this->wpdb;
        $siteId     = $this->siteId();
        $claimToken = bin2hex(random_bytes(32));
        $now        = gmdate('Y-m-d H:i:s');
        $affectedRows = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET claim_token=%s, claimed_at_utc=%s, updated_at_utc=%s, status='claimed',"
                . " attempt=attempt+1, error_code=NULL WHERE site_id=%s AND job_id=%s AND claim_token IS NULL AND"
                . " attempt < max_attempts AND status IN ('queued','retryable_failure')",
            TableNames::validatedIdentifier($this->table),
            $claimToken,
            $now,
            $now,
            $siteId,
            $jobId,
        ));
        if (1 !== $affectedRows) {
            return null;
        }

        return $this->get($jobId);
    }

    public function complete(
        DocumentJob $claimed,
        string $content,
        string $sha256,
        int $size,
        DateTimeImmutable $expiresAt
    ): bool {
        $wpdb = $this->wpdb;
        $siteId     = $this->siteId();
        $jobId      = $claimed->id();
        $claimToken = $claimed->claimToken();
        if ($claimed->siteId() !== $siteId || null === $claimToken || ! preg_match('/^[a-f0-9]{64}$/', $claimToken)) {
            return false;
        }
        if (
            ! self::validPdf($content) || strlen($content) !== $size || ! hash_equals($sha256, hash('sha256', $content))
        ) {
            return false;
        }
        $expires = $expiresAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        return 1 === $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status='completed', claim_token=NULL, claimed_at_utc=NULL, error_code=NULL,"
                . " content=%s, content_sha256=%s, content_size=%d, expires_at_utc=%s, updated_at_utc=%s WHERE"
                . " site_id=%s AND job_id=%s AND status='claimed' AND claim_token=%s",
            TableNames::validatedIdentifier($this->table),
            $content,
            $sha256,
            $size,
            $expires,
            gmdate('Y-m-d H:i:s'),
            $siteId,
            $jobId,
            $claimToken,
        ));
    }

    public function fail(DocumentJob $claimed, string $errorCode, bool $retryable): bool
    {
        $wpdb = $this->wpdb;
        $siteId     = $this->siteId();
        $jobId      = $claimed->id();
        $claimToken = $claimed->claimToken();
        if ($claimed->siteId() !== $siteId || null === $claimToken) {
            return false;
        }
        $state = $retryable ? 'retryable_failure' : 'failed';

        return 1 === $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status=%s, claim_token=NULL, claimed_at_utc=NULL, error_code=%s, updated_at_utc=%s"
                . " WHERE site_id=%s AND job_id=%s AND status='claimed' AND claim_token=%s",
            TableNames::validatedIdentifier($this->table),
            $state,
            self::safeCode($errorCode),
            gmdate('Y-m-d H:i:s'),
            $siteId,
            $jobId,
            $claimToken,
        ));
    }

    /** @return string[] */
    public function recoverableJobIds(DateTimeImmutable $claimedBefore, int $limit): array
    {
        $wpdb = $this->wpdb;
        if (1 > $limit || 500 < $limit) {
            throw new InvalidArgumentException('Document recovery batch size is invalid.');
        }
        $siteId = $this->siteId();
        $cutoff = $claimedBefore->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $now    = gmdate('Y-m-d H:i:s');
        $affectedRows = $wpdb->query($wpdb->prepare(
            "UPDATE %i
            SET status = CASE WHEN attempt < max_attempts THEN 'retryable_failure' ELSE 'failed' END,
                claim_token = NULL,
                claimed_at_utc = NULL,
                error_code = 'persistence_failure',
                updated_at_utc = %s
            WHERE site_id = %s
                AND status = 'claimed'
                AND claim_token IS NOT NULL
                AND claimed_at_utc < %s
            ORDER BY id ASC
            LIMIT %d",
            TableNames::validatedIdentifier($this->table),
            $now,
            $siteId,
            $cutoff,
            $limit,
        ));
        if (false === $affectedRows) {
            throw new RuntimeException('Unable to release stale document claims.');
        }
        // @phpstan-ignore-next-line -- Core wpdb method is absent from the stub.
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT job_id FROM %i
            WHERE site_id = %s
                AND status IN ('queued','retryable_failure')
                AND claim_token IS NULL
                AND attempt < max_attempts
            ORDER BY id ASC
            LIMIT %d",
            TableNames::validatedIdentifier($this->table),
            $siteId,
            $limit,
        ));
        if (! is_array($ids)) {
            throw new RuntimeException('Unable to load recoverable document jobs.');
        }

        return array_values(array_filter(array_map('strval', $ids), static function (string $jobId): bool {
            return '' !== trim($jobId);
        }));
    }

    public function cleanup(DateTimeImmutable $before): int
    {
        $wpdb = $this->wpdb;
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET content=NULL, content_sha256=NULL, content_size=NULL, updated_at_utc=%s WHERE"
                . " site_id=%s AND content IS NOT NULL AND expires_at_utc < %s",
            TableNames::validatedIdentifier($this->table),
            gmdate('Y-m-d H:i:s'),
            $this->siteId(),
            $before->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ));

        return is_int($result) && 0 < $result ? $result : 0;
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): DocumentJob
    {
        return new DocumentJob(
            (string) $row['site_id'],
            (string) $row['job_id'],
            (string) $row['request_json'],
            (string) $row['request_sha256'],
            (int) $row['max_attempts'],
            (int) $row['attempt'],
            (string) $row['status'],
            isset($row['claim_token']) && '' !== $row['claim_token'] ? (string) $row['claim_token'] : null,
            isset($row['error_code']) && '' !== $row['error_code'] ? (string) $row['error_code'] : null,
            isset($row['content']) && '' !== $row['content'] ? (string) $row['content'] : null,
            isset($row['content_sha256']) && '' !== $row['content_sha256'] ? (string) $row['content_sha256'] : null,
            isset($row['content_size']) && null !== $row['content_size'] ? (int) $row['content_size'] : null,
            isset($row['expires_at_utc']) && '' !== $row['expires_at_utc'] ? new DateTimeImmutable(
                (string) $row['expires_at_utc'],
                new DateTimeZone('UTC'),
            ) : null,
        );
    }

    private static function validPdf(string $content): bool
    {
        return '' !== $content
            && 0 === strpos($content, '%PDF-')
            && strlen($content) <= DocumentRequestV1::MAX_PDF_BYTES;
    }

    private static function safeCode(string $code): string
    {
        $safeCodes = [
            'invalid_request',
            'claim_conflict',
            'not_found',
            'not_ready',
            'provider_failure',
            'invalid_pdf',
            'document_too_large',
            'persistence_failure',
        ];

        return in_array($code, $safeCodes, true) ? $code : 'persistence_failure';
    }
}
