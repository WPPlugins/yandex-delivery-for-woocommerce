<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Model;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint\PickupPointDayOff;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint\PickupPointSchedule;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint\PickupPointServices;

/** A normalized pickup-point record safe for checkout and merchant workflows. */
final class PickupPoint
{
    public const TYPE_PICKUP_POINT = 'pickup_point';
    public const TYPE_TERMINAL     = 'terminal';
    public const TYPE_WAREHOUSE    = 'warehouse';

    /** @var string */
    private $id;
    /** @var string */
    private $name;
    /** @var string */
    private $fullAddress;
    /** @var float */
    private $lat;
    /** @var float */
    private $long;
    /** @var string */
    private $type;
    /** @var string[] */
    private $paymentMethods;
    /** @var bool */
    private $availableForDropoff;
    /** @var string|null */
    private $operatorId;
    /** @var PickupPointSchedule|null */
    private $schedule;
    /** @var PickupPointDayOff[] */
    private $dayOffs;
    /** @var PickupPointServices|null */
    private $services;
    /** @var bool */
    private $marketPartner = false;

    /**
     * @param string[] $paymentMethods
     * @param PickupPointDayOff[] $dayOffs
     * @param string|bool $fullAddress
     * @param float|int|bool $lat
     */
    public function __construct(
        string $id,
        string $name,
        $fullAddress,
        $lat = 0.0,
        float $long = 0.0,
        string $type = self::TYPE_PICKUP_POINT,
        array $paymentMethods = [],
        bool $availableForDropoff = false,
        ?string $operatorId = null,
        ?PickupPointSchedule $schedule = null,
        array $dayOffs = [],
        ?PickupPointServices $services = null,
        bool $marketPartner = false
    ) {
        /*
         * Existing selection snapshots contain the former four-field point
         * representation. Keep those decodable without treating this reduced
         * local shape as provider wire data.
         */
        if (4 === func_num_args() && is_bool($fullAddress) && is_bool($lat)) {
            $availableForDropoff = $fullAddress;
            $type = $lat ? self::TYPE_TERMINAL : self::TYPE_PICKUP_POINT;
            $fullAddress = $name;
            $lat = 0.0;
            $long = 0.0;
            $paymentMethods = [];
        }

        if (! is_string($fullAddress) || ! is_float($lat) && ! is_int($lat)) {
            throw new InvalidArgumentException('Pickup point address and coordinates are invalid.');
        }
        $lat = (float) $lat;
        if ('' === trim($id) || '' === trim($name) || '' === trim($fullAddress)) {
            throw new InvalidArgumentException('Pickup point ID, name, and full address are required.');
        }
        if (! self::isValidLatitude($lat) || ! self::isValidLongitude($long)) {
            throw new InvalidArgumentException('Pickup point coordinates are invalid.');
        }
        if (! in_array($type, [ self::TYPE_PICKUP_POINT, self::TYPE_TERMINAL, self::TYPE_WAREHOUSE ], true)) {
            throw new InvalidArgumentException('Pickup point type is invalid.');
        }
        foreach ($paymentMethods as $paymentMethod) {
            if (! is_string($paymentMethod) || '' === trim($paymentMethod)) {
                throw new InvalidArgumentException('Pickup point payment methods must be non-empty strings.');
            }
        }
        if (null !== $operatorId && '' === trim($operatorId)) {
            throw new InvalidArgumentException('Pickup point operator ID must be null or a non-empty string.');
        }
        foreach ($dayOffs as $dayOff) {
            if (! $dayOff instanceof PickupPointDayOff) {
                throw new InvalidArgumentException('Pickup point day offs must be typed values.');
            }
        }

        $this->id                  = $id;
        $this->name                = $name;
        $this->fullAddress         = $fullAddress;
        $this->lat                 = $lat;
        $this->long                = $long;
        $this->type                = $type;
        $this->paymentMethods      = array_values($paymentMethods);
        $this->availableForDropoff = $availableForDropoff;
        $this->operatorId          = null === $operatorId ? null : trim($operatorId);
        $this->schedule            = $schedule;
        $this->dayOffs             = array_values($dayOffs);
        $this->services            = $services;
        $this->marketPartner       = $marketPartner;
    }

    public function getId(): string
    {
        return $this->id;
    }
    public function getName(): string
    {
        return $this->name;
    }
    public function getFullAddress(): string
    {
        return $this->fullAddress;
    }
    public function getLat(): float
    {
        return $this->lat;
    }
    public function getLong(): float
    {
        return $this->long;
    }
    public function getType(): string
    {
        return $this->type;
    }
    /** @return string[] */
    public function getPaymentMethods(): array
    {
        return $this->paymentMethods;
    }
    public function isAvailableForDropoff(): bool
    {
        return $this->availableForDropoff;
    }

    public function getOperatorId(): ?string
    {
        return $this->operatorId;
    }

    public function isMarketPartner(): bool
    {
        return $this->marketPartner;
    }

    public function getSchedule(): ?PickupPointSchedule
    {
        return $this->schedule;
    }

    /** @return PickupPointDayOff[] */
    public function getDayOffs(): array
    {
        return $this->dayOffs;
    }

    public function getServices(): ?PickupPointServices
    {
        return $this->services;
    }

    /** Provider terminology: a terminal is a postamat. */
    public function isPostamat(): bool
    {
        return self::TYPE_TERMINAL === $this->type;
    }

    /** Warehouses are operational locations and cannot be selected by a customer. */
    public function isCustomerSelectable(): bool
    {
        return self::TYPE_WAREHOUSE !== $this->type;
    }

    /** Missing provider capabilities fail closed only for enabled merchant services. */
    public function supportsItemServices(bool $fittingRequired, bool $partialRefusalRequired): bool
    {
        if (! $fittingRequired && ! $partialRefusalRequired) {
            return true;
        }

        return null !== $this->services
            && (! $fittingRequired || true === $this->services->isFittingAllowed())
            && (! $partialRefusalRequired || true === $this->services->isPartialRefuseAllowed());
    }

    /** Merchant dropoff is deliberately stricter than customer pickup selection. */
    public function isMerchantDropoffEligible(): bool
    {
        return $this->availableForDropoff && self::TYPE_TERMINAL !== $this->type;
    }

    private static function isValidLatitude(float $latitude): bool
    {
        return ! is_infinite($latitude) && ! is_nan($latitude) && -90 <= $latitude && 90 >= $latitude;
    }

    private static function isValidLongitude(float $longitude): bool
    {
        return ! is_infinite($longitude) && ! is_nan($longitude) && -180 <= $longitude && 180 >= $longitude;
    }
}
