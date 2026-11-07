<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\Parcel;

final class ShipmentPlace
{
    /** @var string */
    private $barcode;

    /** @var Parcel */
    private $parcel;

    public function __construct(string $barcode, Parcel $parcel)
    {
        if ('' === trim($barcode)) {
            throw new InvalidArgumentException('Shipment place barcode is required.');
        }

        $this->barcode = $barcode;
        $this->parcel  = $parcel;
    }

    public function getBarcode(): string
    {
        return $this->barcode;
    }

    public function getParcel(): Parcel
    {
        return $this->parcel;
    }
}
