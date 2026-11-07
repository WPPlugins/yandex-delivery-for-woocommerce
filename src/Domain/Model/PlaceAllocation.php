<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Model;

use InvalidArgumentException;

/**
 * The quantity from one normalized package line assigned to a shipment place.
 *
 * Line indexes deliberately identify allocations rather than SKU: several
 * cart lines may have the same SKU but still need independent allocation.
 */
final class PlaceAllocation
{
    /** @var int */
    private $itemIndex;

    /** @var int */
    private $quantity;

    public function __construct(int $itemIndex, int $quantity)
    {
        if (0 > $itemIndex || 0 >= $quantity) {
            throw new InvalidArgumentException('Place allocation item index and quantity must be valid.');
        }

        $this->itemIndex = $itemIndex;
        $this->quantity  = $quantity;
    }

    public function getItemIndex(): int
    {
        return $this->itemIndex;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }
}
