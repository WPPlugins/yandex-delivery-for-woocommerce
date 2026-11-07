<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Document;

use Yandex\Delivery\WooCommerce\Application\Document\DocumentContentGenerator;
use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRequestV1;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\HandoverActRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\LabelDocumentRequest;
use Yandex\Delivery\WooCommerce\Ports\ShipmentDocumentApi;

/** Validates provider output before it can reach durable/private storage. */
final class DocumentContentGeneratorAdapter implements DocumentContentGenerator
{
    /** @var ShipmentDocumentApi */ private $api;
    public function __construct(ShipmentDocumentApi $api)
    {
        $this->api = $api;
    }
    public function generate(DocumentRequestV1 $request): string
    {
        try {
            $domain = $request->domainRequest();
        } catch (\Throwable $e) {
            throw new \RuntimeException('invalid_request');
        }

        if ('labels' === $request->kind()) {
            if (! $domain instanceof LabelDocumentRequest) {
                throw new \RuntimeException('invalid_request');
            }
            try {
                $payload = $this->api->fetchLabels($domain);
            } catch (\Throwable $e) {
                throw new \RuntimeException('provider_failure');
            }
        } elseif ('handover_act' === $request->kind()) {
            if (! $domain instanceof HandoverActRequest) {
                throw new \RuntimeException('invalid_request');
            }
            try {
                $payload = $this->api->fetchHandoverAct($domain);
            } catch (\Throwable $e) {
                throw new \RuntimeException('provider_failure');
            }
        } else {
            throw new \RuntimeException('invalid_request');
        }
        try {
            if ('application/pdf' !== $payload->getMimeType()) {
                throw new \RuntimeException('invalid_pdf');
            }
            $bytes = $payload->getBytes();
        } catch (\Throwable $e) {
            throw new \RuntimeException('invalid_pdf');
        }
        if (strlen($bytes) > DocumentRequestV1::MAX_PDF_BYTES) {
            throw new \RuntimeException('document_too_large');
        }
        if ('' === $bytes || 0 !== strpos($bytes, '%PDF-')) {
            throw new \RuntimeException('invalid_pdf');
        }
        return $bytes;
    }
}
