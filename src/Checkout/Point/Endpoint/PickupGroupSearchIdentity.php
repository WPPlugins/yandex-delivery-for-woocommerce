<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Point\Endpoint;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\CustomerDeliveryGroup;

/** Irreversible browser token bound only to the current server-owned group. */
final class PickupGroupSearchIdentity
{
    private const PREFIX  = 'v1:';
    private const PURPOSE = 'yandex-delivery-pickup-group-search';

    /** @var string */
    private $siteSecret;

    public function __construct(string $siteSecret)
    {
        if ('' === $siteSecret) {
            throw new InvalidArgumentException('A site secret is required for pickup group identities.');
        }
        $this->siteSecret = $siteSecret;
    }

    public function issue(CustomerDeliveryGroup $group): string
    {
        return self::PREFIX . hash_hmac(
            'sha256',
            self::PURPOSE . "\0" . $group->getFingerprint(),
            $this->siteSecret,
        );
    }

    public function resolve(string $opaqueIdentity, CustomerDeliveryGroup $currentGroup): CustomerDeliveryGroup
    {
        if (
            1 !== preg_match('/^v1:[a-f0-9]{64}$/', $opaqueIdentity)
            || ! hash_equals($this->issue($currentGroup), $opaqueIdentity)
        ) {
            throw new InvalidArgumentException('Pickup group identity is malformed, stale or unknown.');
        }

        return $currentGroup;
    }
}
