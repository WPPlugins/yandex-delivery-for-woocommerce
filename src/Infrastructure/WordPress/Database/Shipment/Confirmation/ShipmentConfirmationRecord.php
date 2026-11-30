<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Confirmation;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Dto\Offer;

/** Immutable snapshot of the confirmation CAS row. */
final class ShipmentConfirmationRecord
{
    public const READY = 'ready';
    public const REQUEST_SENT = 'request_sent';
    public const CONFIRMED = 'confirmed';
    public const MANUAL_ACTION_REQUIRED = 'manual_action_required';
    public const REJECTED = 'rejected';
    public const REVIEW = 'review';

    private ?string $accountFingerprint;
    private ?Offer $offer;

    /** @var string */
    private $shipmentKey;
    /** @var string */
    private $operatorRequestId;
    /** @var string */
    private $offerId;
    /** @var string */
    private $state;
    /** @var string|null */
    private $requestId;
    /** @var string|null */
    private $evidenceCode;
    /** @var int */
    private $rowVersion;

    public function __construct(
        string $shipmentKey,
        string $operatorRequestId,
        string $offerId,
        string $state,
        ?string $requestId,
        ?string $evidenceCode,
        int $rowVersion,
        ?string $accountFingerprint = null,
        ?Offer $offer = null
    ) {
        if ('' === trim($shipmentKey) || '' === trim($operatorRequestId) || '' === trim($offerId)) {
            throw new InvalidArgumentException('Confirmation identity and persisted offer are required.');
        }
        if (
            ! in_array($state, [
                self::READY,
                self::REQUEST_SENT,
                self::CONFIRMED,
                self::MANUAL_ACTION_REQUIRED,
                self::REJECTED,
                self::REVIEW,
            ], true)
            || $rowVersion < 1
        ) {
            throw new InvalidArgumentException('Confirmation persistence state is invalid.');
        }
        if (self::CONFIRMED === $state && (null === $requestId || '' === trim($requestId))) {
            throw new InvalidArgumentException('A confirmed shipment requires the observed provider request ID.');
        }
        $this->shipmentKey = $shipmentKey;
        $this->operatorRequestId = $operatorRequestId;
        $this->offerId = $offerId;
        $this->state = $state;
        $this->requestId = $requestId;
        $this->evidenceCode = $evidenceCode;
        $this->rowVersion = $rowVersion;
        $this->accountFingerprint = $accountFingerprint;
        $this->offer = $offer;
    }

    public function getShipmentKey(): string
    {
        return $this->shipmentKey;
    }
    public function getOperatorRequestId(): string
    {
        return $this->operatorRequestId;
    }
    public function getOfferId(): string
    {
        return $this->offerId;
    }
    public function getState(): string
    {
        return $this->state;
    }
    public function getRequestId(): ?string
    {
        return $this->requestId;
    }
    public function getEvidenceCode(): ?string
    {
        return $this->evidenceCode;
    }
    public function getAccountFingerprint(): ?string
    {
        return $this->accountFingerprint;
    }

    public function getOffer(): ?Offer
    {
        return $this->offer;
    }

    public function getRowVersion(): int
    {
        return $this->rowVersion;
    }
}
