<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Policy;

use InvalidArgumentException;

/**
 * Payment handling requested for a shipment.
 */
final class PaymentDecision
{
    public const PREPAID         = 'PREPAID';
    public const CARD_ON_RECEIPT = 'CARD_ON_RECEIPT';

    /** @var string */
    private $value;

    public function __construct(string $value)
    {
        if (self::PREPAID !== $value && self::CARD_ON_RECEIPT !== $value) {
            throw new InvalidArgumentException('Unknown shipment payment decision.');
        }

        $this->value = $value;
    }

    public function getValue(): string
    {
        return $this->value;
    }
}
