<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\CanonicalKey;

/** One mode-agnostic customer choice spanning one or more physical legs. */
final class CustomerDeliveryGroup
{
    private const FINGERPRINT_VERSION = 'customer-delivery-group-v1';

    /** @var DeliveryLeg[] */
    private $legs;

    /** @var string */
    private $destinationFingerprint;

    /** @var DeliveryGroupAvailability */
    private $availability;

    /** @var string */
    private $fingerprint;

    /** @param DeliveryLeg[] $legs */
    public function __construct(array $legs, string $destinationFingerprint)
    {
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $destinationFingerprint)) {
            throw new InvalidArgumentException('Delivery group destination fingerprint must be canonical SHA-256.');
        }
        if ([] === $legs) {
            throw new InvalidArgumentException('Customer delivery group requires at least one leg.');
        }

        $ordered = array_values($legs);
        foreach ($ordered as $leg) {
            if (! $leg instanceof DeliveryLeg) {
                throw new InvalidArgumentException('Customer delivery group accepts delivery legs only.');
            }
        }
        usort(
            $ordered,
            static function (DeliveryLeg $left, DeliveryLeg $right): int {
                return strcmp($left->getCanonicalKey(), $right->getCanonicalKey());
            },
        );

        $seen        = [];
        $fingerprint = [ self::FINGERPRINT_VERSION, $destinationFingerprint ];
        foreach ($ordered as $leg) {
            $key = $leg->getCanonicalKey();
            if (isset($seen[ $key ])) {
                throw new InvalidArgumentException('Customer delivery group contains a duplicate package scope.');
            }
            $seen[ $key ]  = true;
            $fingerprint[] = $leg->getFingerprint();
        }

        $this->legs                   = $ordered;
        $this->destinationFingerprint = $destinationFingerprint;
        $this->availability           = DeliveryGroupAvailability::fromLegs($ordered);
        $this->fingerprint            = hash('sha256', CanonicalKey::encode($fingerprint));
    }

    /** @return DeliveryLeg[] */
    public function getLegs(): array
    {
        return $this->legs;
    }

    public function getLegCount(): int
    {
        return count($this->legs);
    }

    public function getCanonicalOwner(): DeliveryLeg
    {
        return $this->legs[0];
    }

    public function getDestinationFingerprint(): string
    {
        return $this->destinationFingerprint;
    }

    public function getAvailability(): DeliveryGroupAvailability
    {
        return $this->availability;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }
}
