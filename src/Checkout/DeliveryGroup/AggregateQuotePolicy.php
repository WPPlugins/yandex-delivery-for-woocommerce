<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup;

use InvalidArgumentException;
use OverflowException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;

/** Aggregates complete already-priced leg offers without rerunning pricing. */
final class AggregateQuotePolicy
{
    /**
     * @param ExactDeliveryLegOffer[] $offers
     */
    public function aggregate(CustomerDeliveryGroup $group, string $mode, array $offers): AggregateQuote
    {
        DeliveryMode::assertValid($mode);
        if (! $group->getAvailability()->isAvailable($mode)) {
            throw new InvalidArgumentException('The aggregate delivery mode is unavailable for the complete group.');
        }
        if (count($offers) !== $group->getLegCount()) {
            throw new InvalidArgumentException('Aggregate quote requires one exact offer for every delivery leg.');
        }

        $offersByKey = [];
        foreach ($offers as $offer) {
            if (! $offer instanceof ExactDeliveryLegOffer) {
                throw new InvalidArgumentException('Aggregate quote accepts exact leg offers only.');
            }
            $key = $offer->getCanonicalKey();
            if (isset($offersByKey[ $key ])) {
                throw new InvalidArgumentException('Aggregate quote contains a duplicate delivery leg offer.');
            }
            $offersByKey[ $key ] = $offer;
        }

        $total             = 0;
        $maximumDays       = 0;
        $hasUnknownDays    = false;
        $canonicallyOrdered = [];
        foreach ($group->getLegs() as $leg) {
            $key   = $leg->getCanonicalKey();
            $offer = $offersByKey[ $key ] ?? null;
            if (
                ! $offer instanceof ExactDeliveryLegOffer
                || ! hash_equals($leg->getFingerprint(), $offer->getLeg()->getFingerprint())
                || ! hash_equals($mode, $offer->getMode())
            ) {
                throw new InvalidArgumentException('Aggregate quote leg evidence is incomplete or stale.');
            }

            $total = self::safeAdd(
                $total,
                $offer->getQuote()->getAdjustedPrice()->getMinorUnits(),
            );
            $days = $offer->getQuote()->getEstimatedDeliveryDays();
            if (null === $days) {
                $hasUnknownDays = true;
            } else {
                $maximumDays = max($maximumDays, $days);
            }
            $canonicallyOrdered[] = $offer;
        }

        return new AggregateQuote(
            $group->getFingerprint(),
            $mode,
            MoneyRUB::fromMinorUnits($total),
            $hasUnknownDays ? null : $maximumDays,
            $canonicallyOrdered,
        );
    }

    private static function safeAdd(int $left, int $right): int
    {
        if ($left > PHP_INT_MAX - $right) {
            throw new OverflowException('Aggregate quote integer arithmetic overflow.');
        }

        return $left + $right;
    }
}
