<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Confirm;

use RuntimeException;

/** A provider response proving that confirmation did not create a shipment. */
final class ConfirmationRejected extends RuntimeException
{
    public const BALANCE = 'insufficient_balance';
    public const CONTRACT = 'contract_not_accepted';
    public const PAYMENT = 'invalid_payment_method';
    public const EXPIRED = 'offer_was_not_found';

    /** @return string[] */
    public static function reasons(): array
    {
        return [self::BALANCE, self::CONTRACT, self::PAYMENT, self::EXPIRED];
    }
}
