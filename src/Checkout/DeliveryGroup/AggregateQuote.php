<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\CanonicalKey;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

/** Immutable authoritative customer summary backed by every exact leg offer. */
final class AggregateQuote
{
    /** @var string */
    private $groupFingerprint;

    /** @var string */
    private $mode;

    /** @var MoneyRUB */
    private $totalPrice;

    /** @var int|null */
    private $estimatedDeliveryDays;

    /** @var ExactDeliveryLegOffer[] */
    private $legOffers;

    /** @var string */
    private $fingerprint;

    /** @param ExactDeliveryLegOffer[] $legOffers Canonically ordered complete offers. */
    public function __construct(
        string $groupFingerprint,
        string $mode,
        MoneyRUB $totalPrice,
        ?int $estimatedDeliveryDays,
        array $legOffers
    ) {
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $groupFingerprint)) {
            throw new InvalidArgumentException('Aggregate quote group fingerprint must be canonical SHA-256.');
        }
        DeliveryMode::assertValid($mode);
        if (null !== $estimatedDeliveryDays && 0 > $estimatedDeliveryDays) {
            throw new InvalidArgumentException('Aggregate quote delivery estimate cannot be negative.');
        }
        if ([] === $legOffers) {
            throw new InvalidArgumentException('Aggregate quote requires exact leg offers.');
        }

        $segments = [
            'aggregate-quote',
            $groupFingerprint,
            $mode,
            (string) $totalPrice->getMinorUnits(),
            null === $estimatedDeliveryDays ? 'unknown' : (string) $estimatedDeliveryDays,
        ];
        foreach ($legOffers as $offer) {
            if (! $offer instanceof ExactDeliveryLegOffer) {
                throw new InvalidArgumentException('Aggregate quote accepts exact leg offers only.');
            }
            $segments[] = $offer->getFingerprint();
        }

        $this->groupFingerprint      = $groupFingerprint;
        $this->mode                  = $mode;
        $this->totalPrice            = $totalPrice;
        $this->estimatedDeliveryDays = $estimatedDeliveryDays;
        $this->legOffers             = array_values($legOffers);
        $this->fingerprint           = hash('sha256', CanonicalKey::encode($segments));
    }

    public function getGroupFingerprint(): string
    {
        return $this->groupFingerprint;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function getTotalPrice(): MoneyRUB
    {
        return $this->totalPrice;
    }

    public function getEstimatedDeliveryDays(): ?int
    {
        return $this->estimatedDeliveryDays;
    }

    /** @return ExactDeliveryLegOffer[] */
    public function getLegOffers(): array
    {
        return $this->legOffers;
    }

    public function getLegCount(): int
    {
        return count($this->legOffers);
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }
}
