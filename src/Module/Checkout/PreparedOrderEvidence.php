<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Checkout;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;

/** Validated checkout persistence input: zero Yandex legs, or one aggregate plus every leg record. */
final class PreparedOrderEvidence
{
    /** @var PreparedAggregateEvidence|null */
    private $aggregate;

    /** @var array<int, array<string, mixed>> */
    private $records;

    /** @param array<int, array<string, mixed>> $records */
    private function __construct(?PreparedAggregateEvidence $aggregate, array $records)
    {
        $this->aggregate = $aggregate;
        $this->records   = $records;
    }

    public static function empty(): self
    {
        return new self(null, []);
    }

    /** @param array<int, array<string, mixed>> $records */
    public static function capture(
        string $groupFingerprint,
        string $aggregateFingerprint,
        string $mode,
        PackageIdentity $canonicalOwner,
        array $records
    ): self {
        $evidences = self::validateRecords($records);
        $aggregate = PreparedAggregateEvidence::capture(
            $groupFingerprint,
            $aggregateFingerprint,
            $mode,
            $canonicalOwner,
            $evidences,
        );

        return new self($aggregate, array_values($records));
    }

    /** @param array<int, array<string, mixed>> $records */
    public static function fromGroup(
        PreparedGroupSelection $group,
        PackageIdentity $canonicalOwner,
        array $records
    ): self {
        $snapshot = self::capture(
            $group->getGroupFingerprint(),
            $group->getAggregateFingerprint(),
            $group->getMode(),
            $canonicalOwner,
            $records,
        );
        $aggregate = $snapshot->getAggregate();
        if (
            null === $aggregate
            || $group->getLegCount() !== $aggregate->getLegCount()
            || $group->getTotalPrice()->getMinorUnits() !== $aggregate->getTotalPriceMinorUnits()
            || $group->getEstimatedDeliveryDays() !== $aggregate->getEstimatedDeliveryDays()
        ) {
            throw new InvalidArgumentException('Prepared order aggregate differs from its group selection.');
        }
        foreach ($records as $record) {
            $identity = $record['identity'];
            if (! hash_equals($group->getEvidence($identity)->json(), $record['evidence']->json())) {
                throw new InvalidArgumentException('Prepared order record differs from its group selection.');
            }
        }
        $groupRecords = $group->getRecords();
        $firstRecord  = reset($groupRecords);
        if (
            ! is_array($firstRecord)
            || ! $firstRecord['evidence'] instanceof PreparedEvidence
            || ! hash_equals(
                $firstRecord['evidence']->getQuote()->getPackageIdentity()->getScope()->toKey(),
                $canonicalOwner->getScope()->toKey(),
            )
        ) {
            throw new InvalidArgumentException('Prepared order aggregate owner is not canonical.');
        }

        return $snapshot;
    }

    /** @return array<int, array<string, mixed>> */
    public function getRecords(): array
    {
        return $this->records;
    }

    public function getAggregate(): ?PreparedAggregateEvidence
    {
        return $this->aggregate;
    }

    /**
     * @param array<int, array<string, mixed>> $records
     * @return PreparedEvidence[]
     */
    private static function validateRecords(array $records): array
    {
        if ([] === $records) {
            throw new InvalidArgumentException('Prepared order aggregate requires exact leg records.');
        }
        $seen      = [];
        $evidences = [];
        foreach ($records as $record) {
            if (
                ! is_array($record)
                || ! ($record['identity'] ?? null) instanceof PackageIdentity
                || ! ($record['evidence'] ?? null) instanceof PreparedEvidence
            ) {
                throw new InvalidArgumentException('Prepared order record is invalid.');
            }
            $identity = $record['identity'];
            $evidence = $record['evidence'];
            $key      = $identity->toKey();
            if (
                isset($seen[ $key ])
                || ! hash_equals($key, $evidence->packageIdentityKey())
            ) {
                throw new InvalidArgumentException('Prepared order record identity is invalid.');
            }
            $seen[ $key ] = true;
            $evidences[]  = $evidence;
        }

        return $evidences;
    }
}
