<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Policy;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;

/** Site-wide mapping from WooCommerce gateways to recipient payment collection. */
final class PaymentMethodMapping
{
    /** @var array<string,string> */
    private $methods;

    /** @param array<string,string> $methods */
    public function __construct(array $methods = [])
    {
        foreach ($methods as $gateway => $decision) {
            if (! is_string($gateway) || ! self::isValidGatewayId($gateway) || ! is_string($decision)) {
                throw new InvalidArgumentException('Payment method mapping is malformed.');
            }
            new PaymentDecision($decision);
        }
        $this->methods = $methods + self::defaults();
        ksort($this->methods, SORT_STRING);
    }

    /** @return array<string,string> */
    public static function defaults(): array
    {
        return [
            'bacs' => PaymentDecision::PREPAID,
            'cheque' => PaymentDecision::PREPAID,
            'cod' => PaymentDecision::CARD_ON_RECEIPT,
        ];
    }

    public static function isValidGatewayId(string $id): bool
    {
        return 1 === preg_match('/^[a-zA-Z0-9_-]{1,191}$/D', $id);
    }

    /** @return array<string,string> */
    public function toArray(): array
    {
        return $this->methods;
    }

    public function decide(?string $gateway, CheckoutInstanceSettings $settings): PaymentDecision
    {
        if (! $settings->isPostpayEnabled()) {
            return new PaymentDecision(PaymentDecision::PREPAID);
        }
        if (null === $gateway || '' === trim($gateway)) {
            return $settings->getDefaultPaymentDecision();
        }

        return new PaymentDecision($this->methods[ trim($gateway) ] ?? PaymentDecision::PREPAID);
    }
}
