<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Connection;

use InvalidArgumentException;

/**
 * A deliberately closed set of operator-selectable environments.
 *
 * Connection code receives a contour identifier, never a caller-supplied URL.
 * The concrete Warehouse API implementation owns the wire endpoint for each
 * supported contour.
 */
final class Contour
{
    public const TEST = 'test';

    public const PRODUCTION = 'production';

    /** @var string */
    private $value;

    private function __construct(string $value)
    {
        $this->value = $value;
    }

    public static function from(string $value): self
    {
        if (! in_array($value, [ self::TEST, self::PRODUCTION ], true)) {
            throw new InvalidArgumentException('The selected contour is not supported.');
        }

        return new self($value);
    }

    public function value(): string
    {
        return $this->value;
    }
}
