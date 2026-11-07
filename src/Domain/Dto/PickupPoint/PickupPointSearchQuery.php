<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint;

use InvalidArgumentException;

/** Provider list filters. Public checkout searches still require explicit bounds. */
final class PickupPointSearchQuery
{
    public const PAYMENT_ALREADY_PAID = 'already_paid';
    public const PAYMENT_CARD_ON_RECEIPT = 'card_on_receipt';

    /** @var float|null */ private $latitudeFrom;
    /** @var float|null */ private $longitudeFrom;
    /** @var float|null */ private $latitudeTo;
    /** @var float|null */ private $longitudeTo;
    /** @var string|null */ private $paymentMethod;
    /** @var bool|null */ private $availableForDropoff;

    public function __construct(
        ?float $latitudeFrom,
        ?float $longitudeFrom,
        ?float $latitudeTo,
        ?float $longitudeTo,
        ?string $paymentMethod = null,
        ?bool $availableForDropoff = null
    ) {
        $unbounded = null === $latitudeFrom && null === $longitudeFrom
            && null === $latitudeTo && null === $longitudeTo;
        if ($unbounded && true !== $availableForDropoff) {
            throw new InvalidArgumentException('Unbounded pickup point search is only allowed for merchant dropoff.');
        }
        if (
            ! $unbounded
            && (null === $latitudeFrom || null === $longitudeFrom
                || null === $latitudeTo || null === $longitudeTo
                || ! self::latitude($latitudeFrom) || ! self::longitude($longitudeFrom)
                || ! self::latitude($latitudeTo) || ! self::longitude($longitudeTo)
                || $latitudeFrom > $latitudeTo || $longitudeFrom > $longitudeTo)
        ) {
            throw new InvalidArgumentException('Pickup point search bbox is invalid.');
        }
        if (null !== $paymentMethod && '' === trim($paymentMethod)) {
            throw new InvalidArgumentException('Pickup point payment method cannot be empty.');
        }

        $this->latitudeFrom        = $latitudeFrom;
        $this->longitudeFrom       = $longitudeFrom;
        $this->latitudeTo          = $latitudeTo;
        $this->longitudeTo         = $longitudeTo;
        $this->paymentMethod       = $paymentMethod;
        $this->availableForDropoff = $availableForDropoff;
    }

    public static function allForDropoff(): self
    {
        return new self(null, null, null, null, null, true);
    }

    public function withPaymentMethod(string $paymentMethod): self
    {
        return new self(
            $this->latitudeFrom,
            $this->longitudeFrom,
            $this->latitudeTo,
            $this->longitudeTo,
            $paymentMethod,
            $this->availableForDropoff,
        );
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        $payload = null === $this->latitudeFrom ? [] : [
            'latitude' => [
                'from' => $this->latitudeFrom,
                'to' => $this->latitudeTo,
            ],
            'longitude' => [
                'from' => $this->longitudeFrom,
                'to' => $this->longitudeTo,
            ],
        ];
        if (null !== $this->paymentMethod) {
            $payload['payment_method'] = $this->paymentMethod;
        }
        if (null !== $this->availableForDropoff) {
            $payload['available_for_dropoff'] = $this->availableForDropoff;
        }

        return $payload;
    }

    private static function latitude(float $value): bool
    {
        return ! is_infinite($value) && ! is_nan($value) && -90 <= $value && 90 >= $value;
    }

    private static function longitude(float $value): bool
    {
        return ! is_infinite($value) && ! is_nan($value) && -180 <= $value && 180 >= $value;
    }
}
