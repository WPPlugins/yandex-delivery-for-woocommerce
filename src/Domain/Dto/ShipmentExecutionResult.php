<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;

/**
 * Literal evidence produced by one shipment API interaction.
 *
 * This value deliberately distinguishes a proven response from an unknown
 * outcome (for example, a process death after a request was sent). Consumers
 * must not manufacture a successful result from the latter.
 */
final class ShipmentExecutionResult
{
    public const OUTCOME_PROVEN  = 'PROVEN';
    public const OUTCOME_UNKNOWN = 'UNKNOWN';

    /** @var string */
    private $eventType;
    /** @var string */
    private $outcome;
    /** @var string */
    private $evidence;
    /** @var string|null */
    private $offerId;
    /** @var string|null */
    private $requestId;
    /** @var string|null */
    private $trackingUrl;
    /** @var string|null */
    private $logisticsStatus;

    private ?Offer $offer;

    public function __construct(
        string $eventType,
        string $outcome,
        string $evidence,
        ?string $offerId = null,
        ?string $requestId = null,
        ?string $trackingUrl = null,
        ?string $logisticsStatus = null,
        ?Offer $offer = null
    ) {
        if ('' === trim($eventType)) {
            throw new InvalidArgumentException('Shipment execution event type is required.');
        }
        if (! in_array($outcome, [ self::OUTCOME_PROVEN, self::OUTCOME_UNKNOWN ], true)) {
            throw new InvalidArgumentException('Shipment execution outcome is invalid.');
        }
        if ('' === trim($evidence)) {
            throw new InvalidArgumentException('Shipment execution evidence is required.');
        }

        $this->offer = $offer;
        $this->eventType       = $eventType;
        $this->outcome         = $outcome;
        $this->evidence        = $evidence;
        $this->offerId         = self::nullableNonBlank($offerId, 'Offer ID');
        $this->requestId       = self::nullableNonBlank($requestId, 'Request ID');
        $this->trackingUrl     = self::nullableNonBlank($trackingUrl, 'Tracking URL');
        $this->logisticsStatus = self::nullableNonBlank($logisticsStatus, 'Logistics status');
    }

    public static function proven(
        string $eventType,
        string $evidence,
        ?string $offerId = null,
        ?string $requestId = null,
        ?string $trackingUrl = null,
        ?string $logisticsStatus = null,
        ?Offer $offer = null
    ): self {
        return new self(
            $eventType,
            self::OUTCOME_PROVEN,
            $evidence,
            $offerId,
            $requestId,
            $trackingUrl,
            $logisticsStatus,
            $offer,
        );
    }

    public static function unknown(string $eventType, string $evidence): self
    {
        return new self($eventType, self::OUTCOME_UNKNOWN, $evidence);
    }

    public function getEventType(): string
    {
        return $this->eventType;
    }

    public function getOutcome(): string
    {
        return $this->outcome;
    }

    public function getEvidence(): string
    {
        return $this->evidence;
    }

    public function isUnknownOutcome(): bool
    {
        return self::OUTCOME_UNKNOWN === $this->outcome;
    }

    public function getOffer(): ?Offer
    {
        return $this->offer;
    }

    public function getOfferId(): ?string
    {
        return $this->offerId;
    }

    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    public function getTrackingUrl(): ?string
    {
        return $this->trackingUrl;
    }

    public function getLogisticsStatus(): ?string
    {
        return $this->logisticsStatus;
    }

    private static function nullableNonBlank(?string $value, string $label): ?string
    {
        if (null !== $value && '' === trim($value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException(sprintf('%s cannot be blank when provided.', $label));
        }

        return $value;
    }
}
