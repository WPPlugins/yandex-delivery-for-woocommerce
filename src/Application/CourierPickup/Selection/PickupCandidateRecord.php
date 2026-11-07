<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection;

/** Untrusted database projection; the application service validates every field. */
final class PickupCandidateRecord
{
    /** @var array<string,mixed> */
    private $values;

    /** @param array<string,mixed> $values */
    public function __construct(array $values)
    {
        $this->values = $values;
    }

    /** @return mixed */
    public function value(string $name)
    {
        return array_key_exists($name, $this->values) ? $this->values[ $name ] : null;
    }
}
