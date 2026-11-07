<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Cancel;

use InvalidArgumentException;

/**
 * Durable cancellation boundary.  ACCEPTED deliberately means only that the
 * provider saw the request; a status poll is the sole source of CONFIRMED.
 */
final class ShipmentCancellationRecord
{
    public const CLAIMED = 'claimed';
    public const ACCEPTED = 'accepted';
    public const CONFIRMED = 'confirmed';
    public const REJECTED = 'rejected';
    public const UNKNOWN = 'unknown';

    /** @var string */ private $shipmentKey;
    /** @var string */ private $state;
    /** @var string|null */ private $providerRequestId;
    /** @var string|null */ private $attemptId;
    /** @var string|null */ private $evidenceCode;
    /** @var int */ private $rowVersion;

    public function __construct(
        string $shipmentKey,
        string $state,
        ?string $providerRequestId = null,
        ?string $attemptId = null,
        ?string $evidenceCode = null,
        int $rowVersion = 1
    ) {
        $states = [ self::CLAIMED, self::ACCEPTED, self::CONFIRMED, self::REJECTED, self::UNKNOWN ];
        if ('' === trim($shipmentKey) || ! in_array($state, $states, true) || $rowVersion < 1) {
            throw new InvalidArgumentException('Cancellation record is invalid.');
        }
        if (
            self::CLAIMED === $state
            && ('' === trim((string) $providerRequestId) || '' === trim((string) $attemptId))
        ) {
            throw new InvalidArgumentException('A cancellation claim requires durable identity.');
        }
        $this->shipmentKey = $shipmentKey;
        $this->state = $state;
        $this->providerRequestId = self::blankToNull($providerRequestId);
        $this->attemptId = self::blankToNull($attemptId);
        $this->evidenceCode = self::blankToNull($evidenceCode);
        $this->rowVersion = $rowVersion;
    }

    public function getShipmentKey(): string
    {
        return $this->shipmentKey;
    }
    public function getState(): string
    {
        return $this->state;
    }
    public function getProviderRequestId(): ?string
    {
        return $this->providerRequestId;
    }
    public function getAttemptId(): ?string
    {
        return $this->attemptId;
    }
    public function getEvidenceCode(): ?string
    {
        return $this->evidenceCode;
    }
    public function getRowVersion(): int
    {
        return $this->rowVersion;
    }
    public function isClaimed(): bool
    {
        return self::CLAIMED === $this->state;
    }
    public function isAccepted(): bool
    {
        return self::ACCEPTED === $this->state;
    }
    public function isConfirmed(): bool
    {
        return self::CONFIRMED === $this->state;
    }
    public function isRejected(): bool
    {
        return self::REJECTED === $this->state;
    }
    /** A durable claim from another process is never replayed and needs review. */
    public function requiresManualAction(): bool
    {
        return self::UNKNOWN === $this->state || self::CLAIMED === $this->state;
    }

    private static function blankToNull(?string $value): ?string
    {
        return null === $value || '' === trim($value) ? null : $value;
    }
}
