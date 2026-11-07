<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Model;

use InvalidArgumentException;

/**
 * A locally managed warehouse, whether imported from the API or created manually.
 */
final class Warehouse
{
    public const PROVENANCE_API    = 'api';
    public const PROVENANCE_MANUAL = 'manual';

    /** @var string */
    private $platformStationId;
    /** @var string|null */
    private $clientWarehouseId;
    /** @var string|null */
    private $merchantId;
    /** @var string|null */
    private $name;
    /** @var array<string, mixed>|null */
    private $address;
    /** @var array{latitude: float, longitude: float}|null */
    private $geo;
    /** @var array<string, string>|null */
    private $contact;
    /** @var bool */
    private $active;
    /** @var bool */
    private $isDefault;
    /** @var int */
    private $sort;
    /** @var string|null */
    private $dropoffPointId;
    /** @var string */
    private $provenance;

    /**
     * @param array<string, mixed>|null $address
     * @param array{latitude: float, longitude: float}|null $geo
     * @param array<string, string>|null $contact
     */
    private function __construct(
        string $platformStationId,
        ?string $clientWarehouseId,
        ?string $merchantId,
        ?string $name,
        ?array $address,
        ?array $geo,
        ?array $contact,
        bool $active,
        bool $isDefault,
        int $sort,
        ?string $dropoffPointId,
        string $provenance
    ) {
        if (1 !== preg_match('/^[A-Za-z0-9._-]{1,191}$/D', $platformStationId)) {
            throw new InvalidArgumentException('Platform station ID is invalid.');
        }
        if (! in_array($provenance, [ self::PROVENANCE_API, self::PROVENANCE_MANUAL ], true)) {
            throw new InvalidArgumentException('Warehouse provenance is invalid.');
        }

        $this->platformStationId = $platformStationId;
        $this->clientWarehouseId = $clientWarehouseId;
        $this->merchantId        = $merchantId;
        $this->name              = $name;
        $this->address           = $address;
        $this->geo               = $geo;
        $this->contact           = $contact;
        $this->active            = $active;
        $this->isDefault         = $isDefault;
        $this->sort              = $sort;
        $this->dropoffPointId    = $dropoffPointId;
        $this->provenance        = $provenance;
    }

    /**
     * @param array<string, mixed>|null $address
     * @param array{latitude: float, longitude: float}|null $geo
     * @param array<string, string>|null $contact
     */
    public static function imported(
        string $platformStationId,
        ?string $clientWarehouseId,
        ?string $merchantId,
        string $name,
        ?array $address,
        ?array $geo,
        ?array $contact
    ): self {
        if ('' === $name) {
            throw new InvalidArgumentException('Imported warehouse name is required.');
        }

        return new self(
            $platformStationId,
            $clientWarehouseId,
            $merchantId,
            $name,
            $address,
            $geo,
            $contact,
            true,
            false,
            0,
            null,
            self::PROVENANCE_API,
        );
    }

    /** Creates a local record without claiming fields received from the API. */
    public static function manual(
        string $platformStationId,
        string $name,
        bool $active = true,
        bool $isDefault = false,
        int $sort = 0,
        ?string $dropoffPointId = null
    ): self {
        if ('' === $name) {
            throw new InvalidArgumentException('Manual warehouse name is required.');
        }

        return new self(
            $platformStationId,
            null,
            null,
            $name,
            null,
            null,
            null,
            $active,
            $isDefault,
            $sort,
            $dropoffPointId,
            self::PROVENANCE_MANUAL,
        );
    }

    /**
     * Returns an immutable copy with locally managed fields replaced.
     *
     * @param array<string, mixed>|null $address
     * @param array{latitude: float, longitude: float}|null $geo
     * @param array<string, string>|null $contact
     */
    public function withLocalConfiguration(
        bool $active,
        bool $isDefault,
        int $sort,
        ?string $dropoffPointId,
        ?string $name = null,
        ?array $address = null,
        ?array $geo = null,
        ?array $contact = null
    ): self {
        return new self(
            $this->platformStationId,
            $this->clientWarehouseId,
            $this->merchantId,
            $name ?? $this->name,
            $address ?? $this->address,
            $geo ?? $this->geo,
            $contact ?? $this->contact,
            $active,
            $isDefault,
            $sort,
            $dropoffPointId,
            $this->provenance,
        );
    }

    public function getPlatformStationId(): string
    {
        return $this->platformStationId;
    }
    public function getClientWarehouseId(): ?string
    {
        return $this->clientWarehouseId;
    }
    public function getMerchantId(): ?string
    {
        return $this->merchantId;
    }
    public function getName(): ?string
    {
        return $this->name;
    }
    /** @return array<string, mixed>|null */
    public function getAddress(): ?array
    {
        return $this->address;
    }
    /** @return array{latitude: float, longitude: float}|null */
    public function getGeo(): ?array
    {
        return $this->geo;
    }
    /** @return array<string, string>|null */
    public function getContact(): ?array
    {
        return $this->contact;
    }
    public function isActive(): bool
    {
        return $this->active;
    }
    public function isDefault(): bool
    {
        return $this->isDefault;
    }
    public function getSort(): int
    {
        return $this->sort;
    }
    public function getDropoffPointId(): ?string
    {
        return $this->dropoffPointId;
    }
    public function getProvenance(): string
    {
        return $this->provenance;
    }
}
