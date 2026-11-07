<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

use DateTimeImmutable;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Actions\ShipmentActionAvailability;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel\PickupMembership;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

/** Safe, presentation-ready row; no provider payload or personal evidence is exposed. */
final class ShipmentRegistryRow
{
    public const CATEGORY_ATTENTION = 'attention';
    public const CATEGORY_READY = 'ready';
    public const CATEGORY_IN_TRANSIT = 'in_transit';
    public const CATEGORY_DELIVERED = 'delivered';
    public const CATEGORY_CANCELLED = 'cancelled';

    /** @var string */ private $siteId;
    /** @var int */ private $shipmentId;
    /** @var int */ private $shippingItemId;
    /** @var ShipmentRegistryOrderSummary */ private $order;
    /** @var string|null */ private $requestId;
    /** @var string */ private $shipmentState;
    /** @var string|null */ private $logisticsStatus;
    /** @var string|null */ private $terminalOutcome;
    /** @var string|null */ private $cancellationState;
    /** @var string|null */ private $lastErrorCode;
    /** @var string|null */ private $trackingNumber;
    /** @var string|null */ private $trackingUrl;
    /** @var DateTimeImmutable */ private $updatedAt;
    /** @var ShipmentActionAvailability */ private $actions;
    /** @var PickupMembership|null */ private $pickupMembership;
    /** @var string|null */ private $deliveryMethod;
    /** @var string|null */ private $warehouse;
    /** @var DateTimeImmutable|null */ private $deadline;

    public function __construct(
        string $siteId,
        int $shipmentId,
        int $shippingItemId,
        ShipmentRegistryOrderSummary $order,
        ?string $requestId,
        string $shipmentState,
        ?string $logisticsStatus,
        ?string $terminalOutcome,
        ?string $cancellationState,
        ?string $lastErrorCode,
        ?string $trackingNumber,
        ?string $trackingUrl,
        DateTimeImmutable $updatedAt,
        ShipmentActionAvailability $actions,
        ?PickupMembership $pickupMembership = null,
        ?string $deliveryMethod = null,
        ?string $warehouse = null,
        ?DateTimeImmutable $deadline = null
    ) {
        if ('' === trim($siteId) || 191 < strlen($siteId) || 1 > $shipmentId || 1 > $shippingItemId) {
            throw new InvalidArgumentException('Shipment registry row identity is invalid.');
        }
        if (null !== $trackingUrl && ! SafeWebUrl::isSafe($trackingUrl)) {
            throw new InvalidArgumentException('Shipment registry tracking URL is invalid.');
        }
        $this->siteId = $siteId;
        $this->shipmentId = $shipmentId;
        $this->shippingItemId = $shippingItemId;
        $this->order = $order;
        $this->requestId = self::safeCode($requestId, 191);
        $this->shipmentState = self::requiredCode($shipmentState, 32);
        $this->logisticsStatus = self::safeCode($logisticsStatus, 191);
        $this->terminalOutcome = self::safeCode($terminalOutcome, 32);
        $this->cancellationState = self::safeCode($cancellationState, 32);
        $this->lastErrorCode = self::safeCode($lastErrorCode, 64);
        $this->trackingNumber = self::safeCode($trackingNumber, 191);
        $this->trackingUrl = $trackingUrl;
        $this->updatedAt = $updatedAt;
        $this->actions = $actions;
        $this->pickupMembership = $pickupMembership;
        $this->deliveryMethod = self::safeText($deliveryMethod, 100);
        $this->warehouse = self::safeText($warehouse, 191);
        $this->deadline = $deadline;
    }

    public function siteId(): string
    {
        return $this->siteId;
    }
    public function shipmentId(): int
    {
        return $this->shipmentId;
    }
    public function shippingItemId(): int
    {
        return $this->shippingItemId;
    }
    public function order(): ShipmentRegistryOrderSummary
    {
        return $this->order;
    }
    public function requestId(): ?string
    {
        return $this->requestId;
    }
    public function shipmentState(): string
    {
        return $this->shipmentState;
    }
    public function logisticsStatus(): ?string
    {
        return $this->logisticsStatus;
    }
    public function terminalOutcome(): ?string
    {
        return $this->terminalOutcome;
    }
    public function cancellationState(): ?string
    {
        return $this->cancellationState;
    }
    public function lastErrorCode(): ?string
    {
        return $this->lastErrorCode;
    }
    public function trackingNumber(): ?string
    {
        return $this->trackingNumber;
    }
    public function trackingUrl(): ?string
    {
        return $this->trackingUrl;
    }
    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
    public function actions(): ShipmentActionAvailability
    {
        return $this->actions;
    }
    public function pickupMembership(): ?PickupMembership
    {
        return $this->pickupMembership;
    }

    public function deliveryMethod(): ?string
    {
        return $this->deliveryMethod;
    }

    public function warehouse(): ?string
    {
        return $this->warehouse;
    }

    public function deadline(): ?DateTimeImmutable
    {
        return $this->deadline;
    }

    /** Mutually-exclusive operator category. Error states always win. */
    public function category(): string
    {
        if (null !== $this->lastErrorCode || 'MANUAL_ACTION_REQUIRED' === $this->shipmentState) {
            return self::CATEGORY_ATTENTION;
        }
        if ('DELIVERED' === $this->terminalOutcome) {
            return self::CATEGORY_DELIVERED;
        }
        if (
            in_array($this->terminalOutcome, [ 'CANCELLED', 'RETURNED' ], true)
            || 'confirmed' === $this->cancellationState
        ) {
            return self::CATEGORY_CANCELLED;
        }
        if (in_array($this->shipmentState, [ 'NEW', 'OFFER_RECEIVED' ], true)) {
            return self::CATEGORY_READY;
        }

        return self::CATEGORY_IN_TRANSIT;
    }

    /** Local, fail-closed eligibility for the confirmed single-label contract. */
    public function isDocumentEligible(): bool
    {
        return 'CONFIRMED' === $this->shipmentState
            && null !== $this->requestId
            && ! in_array($this->cancellationState, [ 'claimed', 'unknown', 'confirmed' ], true)
            && ! in_array($this->terminalOutcome, [ 'CANCELLED', 'RETURNED' ], true);
    }

    public function documentEligibilityReason(): string
    {
        if ($this->isDocumentEligible()) {
            return 'eligible';
        }
        if ('CONFIRMED' !== $this->shipmentState) {
            return 'not_confirmed';
        }
        if (null === $this->requestId) {
            return 'request_missing';
        }
        if (in_array($this->cancellationState, [ 'claimed', 'unknown' ], true)) {
            return 'cancellation_ambiguous';
        }

        return 'cancelled';
    }

    public function nextStep(): string
    {
        $steps = [
            self::CATEGORY_ATTENTION => 'review_problem',
            self::CATEGORY_READY => 'create_shipment',
            self::CATEGORY_IN_TRANSIT => $this->isDocumentEligible() ? 'prepare_documents' : 'track_shipment',
            self::CATEGORY_DELIVERED => 'no_action',
            self::CATEGORY_CANCELLED => 'no_action',
        ];

        return $steps[ $this->category() ];
    }

    private static function requiredCode(string $value, int $maximum): string
    {
        $safe = self::safeCode($value, $maximum);
        if (null === $safe) {
            throw new InvalidArgumentException('Shipment registry required code is invalid.');
        }

        return $safe;
    }

    private static function safeCode(?string $value, int $maximum): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if ($value !== trim($value) || strlen($value) > $maximum || preg_match('/[\x00-\x20\x7F]/', $value)) {
            throw new InvalidArgumentException('Shipment registry code is invalid.');
        }

        return $value;
    }

    private static function safeText(?string $value, int $maximum): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (
            $value !== trim($value)
            || strlen($value) > $maximum
            || preg_match('/[\x00-\x1F\x7F]/', $value)
        ) {
            throw new InvalidArgumentException('Shipment registry text is invalid.');
        }

        return $value;
    }
}
