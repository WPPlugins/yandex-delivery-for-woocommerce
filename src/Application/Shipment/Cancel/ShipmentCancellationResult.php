<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Cancel;

/**
 * The provider may acknowledge the request without confirming its final
 * state. Unknown outcomes are deliberately kept distinct from success.
 */
final class ShipmentCancellationResult
{
    /** @var bool */
    private $accepted;

    private function __construct(bool $accepted)
    {
        $this->accepted = $accepted;
    }

    public static function accepted(): self
    {
        return new self(true);
    }

    public static function unknown(): self
    {
        return new self(false);
    }

    public function isConfirmed(): bool
    {
        return false;
    }

    public function isAccepted(): bool
    {
        return $this->accepted;
    }
}
