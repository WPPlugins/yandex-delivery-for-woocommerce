<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\ShipmentState;

/** Immutable, bounded query contract for the shipment registry. */
final class ShipmentRegistryFilters
{
    public const MATCH_EXACT = 'exact';
    public const MATCH_PREFIX = 'prefix';
    public const ERROR_ANY = 'any';
    public const ERROR_PRESENT = 'present';
    public const ERROR_ABSENT = 'absent';
    public const DEFAULT_PAGE_SIZE = 50;
    public const MAX_PAGE_SIZE = 50;

    /** @var int */ private $page;
    /** @var int */ private $pageSize;
    /** @var int|null */ private $orderId;
    /** @var string|null */ private $requestId;
    /** @var string */ private $requestIdMatch;
    /** @var string|null */ private $shipmentState;
    /** @var string|null */ private $logisticsStatus;
    /** @var string */ private $logisticsStatusMatch;
    /** @var string */ private $errorPresence;
    /** @var DateTimeImmutable|null */ private $updatedFrom;
    /** @var DateTimeImmutable|null */ private $updatedTo;
    /** @var int|null */ private $shippingItemId;
    /** @var string|null */ private $category;

    public function __construct(
        int $page = 1,
        int $pageSize = self::DEFAULT_PAGE_SIZE,
        ?int $orderId = null,
        ?string $requestId = null,
        string $requestIdMatch = self::MATCH_EXACT,
        ?string $shipmentState = null,
        ?string $logisticsStatus = null,
        string $logisticsStatusMatch = self::MATCH_EXACT,
        string $errorPresence = self::ERROR_ANY,
        ?DateTimeImmutable $updatedFrom = null,
        ?DateTimeImmutable $updatedTo = null,
        ?int $shippingItemId = null,
        ?string $category = null
    ) {
        if (
            1 > $page
            || 1 > $pageSize
            || self::MAX_PAGE_SIZE < $pageSize
            || $page > intdiv(PHP_INT_MAX, $pageSize)
        ) {
            throw new InvalidArgumentException('Shipment registry pagination is invalid.');
        }
        if (null !== $orderId && 1 > $orderId) {
            throw new InvalidArgumentException('Shipment registry order ID is invalid.');
        }
        if (null !== $shippingItemId && 1 > $shippingItemId) {
            throw new InvalidArgumentException('Shipment registry shipping item ID is invalid.');
        }
        $requestId = self::searchTerm($requestId, 'request ID');
        $logisticsStatus = self::searchTerm($logisticsStatus, 'logistics status');
        self::assertMatch($requestIdMatch);
        self::assertMatch($logisticsStatusMatch);
        if (null !== $shipmentState && ! in_array($shipmentState, self::states(), true)) {
            throw new InvalidArgumentException('Shipment registry state is invalid.');
        }
        if (! in_array($errorPresence, [ self::ERROR_ANY, self::ERROR_PRESENT, self::ERROR_ABSENT ], true)) {
            throw new InvalidArgumentException('Shipment registry error filter is invalid.');
        }
        if (null !== $updatedFrom && null !== $updatedTo && $updatedFrom > $updatedTo) {
            throw new InvalidArgumentException('Shipment registry updated range is invalid.');
        }
        if (null !== $category && ! in_array($category, self::categories(), true)) {
            throw new InvalidArgumentException('Shipment registry category is invalid.');
        }

        $this->page = $page;
        $this->pageSize = $pageSize;
        $this->orderId = $orderId;
        $this->requestId = $requestId;
        $this->requestIdMatch = $requestIdMatch;
        $this->shipmentState = $shipmentState;
        $this->logisticsStatus = $logisticsStatus;
        $this->logisticsStatusMatch = $logisticsStatusMatch;
        $this->errorPresence = $errorPresence;
        $this->updatedFrom = self::utc($updatedFrom);
        $this->updatedTo = self::utc($updatedTo);
        $this->shippingItemId = $shippingItemId;
        $this->category = $category;
    }

    public function page(): int
    {
        return $this->page;
    }
    public function pageSize(): int
    {
        return $this->pageSize;
    }
    public function orderId(): ?int
    {
        return $this->orderId;
    }
    public function requestId(): ?string
    {
        return $this->requestId;
    }
    public function requestIdMatch(): string
    {
        return $this->requestIdMatch;
    }
    public function shipmentState(): ?string
    {
        return $this->shipmentState;
    }
    public function logisticsStatus(): ?string
    {
        return $this->logisticsStatus;
    }
    public function logisticsStatusMatch(): string
    {
        return $this->logisticsStatusMatch;
    }
    public function errorPresence(): string
    {
        return $this->errorPresence;
    }
    public function updatedFrom(): ?DateTimeImmutable
    {
        return $this->updatedFrom;
    }
    public function updatedTo(): ?DateTimeImmutable
    {
        return $this->updatedTo;
    }
    public function shippingItemId(): ?int
    {
        return $this->shippingItemId;
    }
    public function category(): ?string
    {
        return $this->category;
    }

    public function withCategory(?string $category): self
    {
        return new self(
            1,
            $this->pageSize,
            $this->orderId,
            $this->requestId,
            $this->requestIdMatch,
            $this->shipmentState,
            $this->logisticsStatus,
            $this->logisticsStatusMatch,
            $this->errorPresence,
            $this->updatedFrom,
            $this->updatedTo,
            $this->shippingItemId,
            $category,
        );
    }

    private static function searchTerm(?string $value, string $label): ?string
    {
        if (null === $value) {
            return null;
        }
        if ($value !== trim($value) || 1 !== preg_match('/^[A-Za-z0-9_.:-]{1,191}$/D', $value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal fixed-label validation; never rendered.
            throw new InvalidArgumentException('Shipment registry ' . $label . ' is invalid.');
        }

        return $value;
    }

    private static function assertMatch(string $match): void
    {
        if (! in_array($match, [ self::MATCH_EXACT, self::MATCH_PREFIX ], true)) {
            throw new InvalidArgumentException('Shipment registry search mode is invalid.');
        }
    }

    private static function utc(?DateTimeImmutable $value): ?DateTimeImmutable
    {
        return null === $value ? null : $value->setTimezone(new DateTimeZone('UTC'));
    }

    /** @return string[] */
    private static function states(): array
    {
        return [
            ShipmentState::NEW,
            ShipmentState::CREATE_SENT,
            ShipmentState::OFFER_RECEIVED,
            ShipmentState::CONFIRM_SENT,
            ShipmentState::CONFIRMED,
            ShipmentState::MANUAL_ACTION_REQUIRED,
        ];
    }

    /** @return string[] */
    private static function categories(): array
    {
        return [
            ShipmentRegistryRow::CATEGORY_ATTENTION,
            ShipmentRegistryRow::CATEGORY_READY,
            ShipmentRegistryRow::CATEGORY_IN_TRANSIT,
            ShipmentRegistryRow::CATEGORY_DELIVERED,
            ShipmentRegistryRow::CATEGORY_CANCELLED,
        ];
    }
}
