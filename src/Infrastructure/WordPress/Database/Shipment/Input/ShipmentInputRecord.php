<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Input;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidence;

/** @internal Durable, immutable checkout evidence row. */
final class ShipmentInputRecord
{
    /** @var ShipmentKey */ private $shipmentKey;
    /** @var string */ private $operatorRequestId;
    /** @var int */ private $schemaVersion;
    /** @var PreparedEvidence */ private $evidence;

    public function __construct(
        ShipmentKey $shipmentKey,
        string $operatorRequestId,
        int $schemaVersion,
        PreparedEvidence $evidence
    ) {
        if ('' === trim($operatorRequestId) || 0 >= $schemaVersion) {
            throw new InvalidArgumentException('Shipment input record is invalid.');
        }
        $this->shipmentKey       = $shipmentKey;
        $this->operatorRequestId = $operatorRequestId;
        $this->schemaVersion     = $schemaVersion;
        $this->evidence          = $evidence;
    }

    public function getShipmentKey(): ShipmentKey
    {
        return $this->shipmentKey;
    }
    public function getOperatorRequestId(): string
    {
        return $this->operatorRequestId;
    }
    public function getSchemaVersion(): int
    {
        return $this->schemaVersion;
    }
    public function getPayloadJson(): string
    {
        return $this->evidence->json();
    }
    public function getPayloadSha256(): string
    {
        return $this->evidence->sha256();
    }
    public function getEvidence(): PreparedEvidence
    {
        return $this->evidence;
    }

    public function isSameAs(self $other): bool
    {
        return $this->shipmentKey->toKey() === $other->shipmentKey->toKey()
            && hash_equals($this->operatorRequestId, $other->operatorRequestId)
            && $this->schemaVersion === $other->schemaVersion
            && hash_equals($this->evidence->json(), $other->evidence->json())
            && hash_equals($this->evidence->sha256(), $other->evidence->sha256());
    }
}
