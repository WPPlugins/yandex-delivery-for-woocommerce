<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Checkout;

use DateTimeImmutable;
use InvalidArgumentException;
use OverflowException;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\AggregateQuote;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\AggregateQuotePolicy;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\CustomerDeliveryGroup;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryMode;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\ExactDeliveryLegOffer;
use Yandex\Delivery\WooCommerce\Domain\Dto\SelectionSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\CanonicalKey;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;

/** One complete mode/point choice and every exact leg evidence. */
final class PreparedGroupSelection
{
    public const SCHEMA_VERSION = 1;

    /** @var string */
    private $groupFingerprint;

    /** @var string */
    private $aggregateFingerprint;

    /** @var string */
    private $mode;

    /** @var string */
    private $paymentContextFingerprint;

    /** @var MoneyRUB */
    private $totalPrice;

    /** @var int|null */
    private $estimatedDeliveryDays;

    /** @var PickupPoint|null */
    private $pickupPoint;

    /** @var array<string, array{evidence: PreparedEvidence, offer_fingerprint: string}> */
    private $records;

    /**
     * @param PreparedEvidence[] $evidences
     */
    public static function fromAggregate(
        AggregateQuote $aggregate,
        ?PickupPoint $pickupPoint,
        array $evidences,
        string $paymentContextFingerprint
    ): self {
        $byIdentity = [];
        foreach ($evidences as $evidence) {
            if (! $evidence instanceof PreparedEvidence) {
                throw new InvalidArgumentException('Group selection accepts prepared evidence only.');
            }
            $identityKey = $evidence->packageIdentityKey();
            if (isset($byIdentity[ $identityKey ])) {
                throw new InvalidArgumentException('Group selection contains duplicate prepared evidence.');
            }
            $byIdentity[ $identityKey ] = $evidence;
        }

        $records = [];
        foreach ($aggregate->getLegOffers() as $offer) {
            $identityKey = $offer->getQuote()->getPackageIdentity()->toKey();
            $evidence    = $byIdentity[ $identityKey ] ?? null;
            if (
                ! $evidence instanceof PreparedEvidence
                || ! self::sameQuote($offer, $evidence)
                || ! hash_equals($offer->getSourceStationId(), $evidence->getSource())
                || ! hash_equals(
                    $offer->getLeg()->getInstanceSettingsRevision(),
                    $evidence->getInstanceSettingsRevision(),
                )
            ) {
                throw new InvalidArgumentException('Group selection evidence does not match its exact offer.');
            }
            $records[] = [
                'evidence'          => $evidence,
                'offer_fingerprint' => $offer->getFingerprint(),
            ];
        }
        if (count($records) !== count($byIdentity)) {
            throw new InvalidArgumentException('Group selection evidence cardinality is invalid.');
        }

        return new self(
            $aggregate->getGroupFingerprint(),
            $aggregate->getFingerprint(),
            $aggregate->getMode(),
            $paymentContextFingerprint,
            $aggregate->getTotalPrice(),
            $aggregate->getEstimatedDeliveryDays(),
            $pickupPoint,
            $records,
        );
    }

    /**
     * Strict restoration boundary used only by the session codec.
     *
     * @param array<int, array{evidence: PreparedEvidence, offer_fingerprint: string}> $records
     */
    public static function restore(
        string $groupFingerprint,
        string $aggregateFingerprint,
        string $mode,
        string $paymentContextFingerprint,
        int $totalPriceMinorUnits,
        ?int $estimatedDeliveryDays,
        ?string $pickupPointId,
        array $records
    ): self {
        $snapshot = new self(
            $groupFingerprint,
            $aggregateFingerprint,
            $mode,
            $paymentContextFingerprint,
            MoneyRUB::fromMinorUnits($totalPriceMinorUnits),
            $estimatedDeliveryDays,
            null,
            $records,
        );
        if (DeliveryMode::PICKUP === $mode) {
            if (
                null === $snapshot->pickupPoint
                || null === $pickupPointId
                || ! hash_equals($snapshot->pickupPoint->getId(), $pickupPointId)
            ) {
                throw new InvalidArgumentException('Group pickup point identity is invalid.');
            }
        } elseif (null !== $pickupPointId) {
            throw new InvalidArgumentException('Courier group selection cannot contain a pickup point.');
        }

        return $snapshot;
    }

    /**
     * @param array<int, array{evidence: PreparedEvidence, offer_fingerprint: string}> $records
     */
    private function __construct(
        string $groupFingerprint,
        string $aggregateFingerprint,
        string $mode,
        string $paymentContextFingerprint,
        MoneyRUB $totalPrice,
        ?int $estimatedDeliveryDays,
        ?PickupPoint $pickupPoint,
        array $records
    ) {
        self::assertFingerprint($groupFingerprint, 'Group fingerprint');
        self::assertFingerprint($aggregateFingerprint, 'Aggregate fingerprint');
        self::assertFingerprint($paymentContextFingerprint, 'Payment context fingerprint');
        DeliveryMode::assertValid($mode);
        if (null !== $estimatedDeliveryDays && 0 > $estimatedDeliveryDays) {
            throw new InvalidArgumentException('Group delivery estimate cannot be negative.');
        }
        if ([] === $records) {
            throw new InvalidArgumentException('Group selection requires prepared evidence for every leg.');
        }

        $ordered        = [];
        $seenScopes     = [];
        $sum            = 0;
        $maximumDays    = 0;
        $hasUnknownDays = false;
        $pointEvidence  = null;
        $commonPoint    = $pickupPoint;
        $commonPayment  = null;
        foreach ($records as $record) {
            $evidence          = $record['evidence'];
            $offerFingerprint = $record['offer_fingerprint'];
            self::assertFingerprint($offerFingerprint, 'Exact offer fingerprint');
            $quote    = $evidence->getQuote();
            $identity = $quote->getPackageIdentity();
            $scopeKey = $identity->getScope()->toKey();
            if (isset($seenScopes[ $scopeKey ])) {
                throw new InvalidArgumentException('Group selection contains a duplicate package scope.');
            }
            self::assertModeIdentity($mode, $identity);
            $payment = $evidence->getPaymentDecision()->getValue();
            if (
                DeliveryMode::PICKUP === $mode
                && null !== $commonPayment
                && ! hash_equals($commonPayment, $payment)
            ) {
                throw new InvalidArgumentException('Group selection requires one common payment decision.');
            }
            $commonPayment = $payment;
            $seenScopes[ $scopeKey ] = true;
            $sum = self::safeAdd($sum, $quote->getAdjustedPrice()->getMinorUnits());
            $days = $quote->getEstimatedDeliveryDays();
            if (null === $days) {
                $hasUnknownDays = true;
            } else {
                $maximumDays = max($maximumDays, $days);
            }

            $selection = $evidence->getDestination()->getSelection();
            if (DeliveryMode::PICKUP === $mode) {
                if (null === $selection) {
                    throw new InvalidArgumentException('Pickup group evidence requires one selection per leg.');
                }
                $candidate = $selection->getPickupPoint();
                $candidateEvidence = self::pickupPointEvidence($evidence);
                if (null === $commonPoint) {
                    $commonPoint   = $candidate;
                    $pointEvidence = $candidateEvidence;
                } elseif (
                    ! hash_equals($commonPoint->getId(), $candidate->getId())
                    || (null !== $pointEvidence && ! hash_equals($pointEvidence, $candidateEvidence))
                ) {
                    throw new InvalidArgumentException('Group selection must use one exact pickup point.');
                } elseif (null === $pointEvidence) {
                    $pointEvidence = $candidateEvidence;
                }
            } elseif (null !== $selection) {
                throw new InvalidArgumentException('Courier group evidence cannot contain pickup selection.');
            }

            $ordered[ $scopeKey ] = [
                'evidence'          => $evidence,
                'offer_fingerprint' => $offerFingerprint,
            ];
        }
        ksort($ordered, SORT_STRING);

        $aggregateDays = $hasUnknownDays ? null : $maximumDays;
        if (
            $sum !== $totalPrice->getMinorUnits()
            || $aggregateDays !== $estimatedDeliveryDays
            || ! hash_equals(
                $aggregateFingerprint,
                self::aggregateFingerprint(
                    $groupFingerprint,
                    $mode,
                    $totalPrice,
                    $estimatedDeliveryDays,
                    $ordered,
                ),
            )
        ) {
            throw new InvalidArgumentException('Group aggregate evidence is inconsistent.');
        }
        if (DeliveryMode::PICKUP === $mode && null === $commonPoint) {
            throw new InvalidArgumentException('Pickup group selection requires one pickup point.');
        }
        if (DeliveryMode::COURIER === $mode && null !== $pickupPoint) {
            throw new InvalidArgumentException('Courier group selection cannot contain a pickup point.');
        }

        $this->groupFingerprint      = $groupFingerprint;
        $this->aggregateFingerprint  = $aggregateFingerprint;
        $this->mode                  = $mode;
        $this->paymentContextFingerprint = $paymentContextFingerprint;
        $this->totalPrice            = $totalPrice;
        $this->estimatedDeliveryDays = $estimatedDeliveryDays;
        $this->pickupPoint            = $commonPoint;
        $this->records                = $ordered;
    }

    public function assertMatchesGroup(CustomerDeliveryGroup $group): void
    {
        if (
            ! hash_equals($this->groupFingerprint, $group->getFingerprint())
            || count($this->records) !== $group->getLegCount()
        ) {
            throw new InvalidArgumentException('Prepared group selection is stale.');
        }

        $offers = [];
        foreach ($group->getLegs() as $leg) {
            $record = $this->records[ $leg->getCanonicalKey() ] ?? null;
            if (null === $record) {
                throw new InvalidArgumentException('Prepared group membership is stale.');
            }
            $offer = new ExactDeliveryLegOffer(
                $leg,
                $this->mode,
                $record['evidence']->getQuote(),
                $record['evidence']->getSource(),
            );
            if (! hash_equals($record['offer_fingerprint'], $offer->getFingerprint())) {
                throw new InvalidArgumentException('Prepared exact offer is stale.');
            }
            $offers[] = $offer;
        }
        $aggregate = (new AggregateQuotePolicy())->aggregate($group, $this->mode, $offers);
        if (! hash_equals($this->aggregateFingerprint, $aggregate->getFingerprint())) {
            throw new InvalidArgumentException('Prepared aggregate quote is stale.');
        }
    }

    public function getGroupFingerprint(): string
    {
        return $this->groupFingerprint;
    }

    public function getAggregateFingerprint(): string
    {
        return $this->aggregateFingerprint;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function assertPaymentContext(string $currentFingerprint): void
    {
        self::assertFingerprint($currentFingerprint, 'Payment context fingerprint');
        if (! hash_equals($this->paymentContextFingerprint, $currentFingerprint)) {
            throw new InvalidArgumentException('Prepared group payment context is stale.');
        }
    }

    public function getPaymentContextFingerprint(): string
    {
        return $this->paymentContextFingerprint;
    }

    public function getTotalPrice(): MoneyRUB
    {
        return $this->totalPrice;
    }

    public function getEstimatedDeliveryDays(): ?int
    {
        return $this->estimatedDeliveryDays;
    }

    public function getPickupPoint(): ?PickupPoint
    {
        return $this->pickupPoint;
    }

    public function getLegCount(): int
    {
        return count($this->records);
    }

    public function getEvidence(PackageIdentity $identity): PreparedEvidence
    {
        $record = $this->records[ $identity->getScope()->toKey() ] ?? null;
        if (
            null === $record
            || ! hash_equals($identity->toKey(), $record['evidence']->packageIdentityKey())
        ) {
            throw new InvalidArgumentException('Package is not part of the prepared group selection.');
        }

        return $record['evidence'];
    }

    public function getSelection(PackageIdentity $identity): ?SelectionSnapshot
    {
        return $this->getEvidence($identity)->getDestination()->getSelection();
    }

    public function isExpiredAt(DateTimeImmutable $now): bool
    {
        foreach ($this->records as $record) {
            if ($record['evidence']->getQuote()->isExpiredAt($now)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, array{evidence: PreparedEvidence, offer_fingerprint: string}> */
    public function getRecords(): array
    {
        return $this->records;
    }

    private static function sameQuote(ExactDeliveryLegOffer $offer, PreparedEvidence $evidence): bool
    {
        return hash_equals(
            CanonicalJson::encode($offer->getQuote()->toEvidence()),
            CanonicalJson::encode($evidence->getQuote()->toEvidence()),
        );
    }

    private static function assertModeIdentity(string $mode, PackageIdentity $identity): void
    {
        $prefix = DeliveryMode::PICKUP === $mode
            ? 'yandex_delivery_pickup:'
            : 'yandex_delivery_courier:';
        $expected = $prefix . $identity->getScope()->getShippingMethodInstanceId();
        if (! hash_equals($expected, $identity->getSelectedRateId())) {
            throw new InvalidArgumentException('Prepared evidence rate does not match the group mode.');
        }
    }

    private static function pickupPointEvidence(PreparedEvidence $evidence): string
    {
        $destination = $evidence->payload()['destination'];
        if (! is_array($destination) || ! is_array($destination['pickup_point'] ?? null)) {
            throw new InvalidArgumentException('Prepared pickup point evidence is malformed.');
        }

        return CanonicalJson::encode($destination['pickup_point']);
    }

    /**
     * @param array<string, array{evidence: PreparedEvidence, offer_fingerprint: string}> $records
     */
    private static function aggregateFingerprint(
        string $groupFingerprint,
        string $mode,
        MoneyRUB $totalPrice,
        ?int $estimatedDeliveryDays,
        array $records
    ): string {
        $segments = [
            'aggregate-quote',
            $groupFingerprint,
            $mode,
            (string) $totalPrice->getMinorUnits(),
            null === $estimatedDeliveryDays ? 'unknown' : (string) $estimatedDeliveryDays,
        ];
        foreach ($records as $record) {
            $segments[] = $record['offer_fingerprint'];
        }

        return hash('sha256', CanonicalKey::encode($segments));
    }

    private static function safeAdd(int $left, int $right): int
    {
        if ($left > PHP_INT_MAX - $right) {
            throw new OverflowException('Group selection integer arithmetic overflow.');
        }

        return $left + $right;
    }

    private static function assertFingerprint(string $value, string $label): void
    {
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exception is never output.
            throw new InvalidArgumentException($label . ' must be canonical SHA-256.');
        }
    }
}
