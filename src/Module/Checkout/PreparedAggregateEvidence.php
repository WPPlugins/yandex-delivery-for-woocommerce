<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Checkout;

use InvalidArgumentException;
use OverflowException;
use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\DeliveryMode;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;

/** Immutable order-level evidence binding one customer choice to every exact leg. */
final class PreparedAggregateEvidence
{
    public const SCHEMA_VERSION = 1;

    /** @var string */
    private $json;

    /** @var string */
    private $sha256;

    /** @var array<string, mixed> */
    private $payload;

    /** @param array<string, mixed> $payload */
    private function __construct(string $json, array $payload)
    {
        $this->json    = $json;
        $this->sha256  = hash('sha256', $json);
        $this->payload = $payload;
    }

    /** @param PreparedEvidence[] $evidences */
    public static function capture(
        string $groupFingerprint,
        string $aggregateFingerprint,
        string $mode,
        PackageIdentity $canonicalOwner,
        array $evidences
    ): self {
        self::assertFingerprint($groupFingerprint, 'Group fingerprint');
        self::assertFingerprint($aggregateFingerprint, 'Aggregate fingerprint');
        DeliveryMode::assertValid($mode);
        if ([] === $evidences) {
            throw new InvalidArgumentException('Aggregate evidence requires at least one exact leg.');
        }

        $legs           = [];
        $seen           = [];
        $total          = 0;
        $maximumDays    = 0;
        $hasUnknownDays = false;
        foreach ($evidences as $evidence) {
            if (! $evidence instanceof PreparedEvidence) {
                throw new InvalidArgumentException('Aggregate evidence accepts prepared leg evidence only.');
            }
            $quote       = $evidence->getQuote();
            $identity    = $quote->getPackageIdentity();
            $identityKey = $identity->toKey();
            if (isset($seen[ $identityKey ])) {
                throw new InvalidArgumentException('Aggregate evidence contains a duplicate leg identity.');
            }
            self::assertIdentityMode($identity, $mode);
            $seen[ $identityKey ] = true;
            $total = self::safeAdd($total, $quote->getAdjustedPrice()->getMinorUnits());
            $days = $quote->getEstimatedDeliveryDays();
            if (null === $days) {
                $hasUnknownDays = true;
            } else {
                $maximumDays = max($maximumDays, $days);
            }
            $legs[ $identityKey ] = array_merge(
                self::identityEvidence($identity),
                [
                    'source_station_id'       => $evidence->getSource(),
                    'prepared_evidence_sha256' => $evidence->sha256(),
                ],
            );
        }
        ksort($legs, SORT_STRING);

        $ownerKey = $canonicalOwner->toKey();
        self::assertIdentityMode($canonicalOwner, $mode);
        if (! isset($legs[ $ownerKey ])) {
            throw new InvalidArgumentException('Aggregate evidence owner is not one of its exact legs.');
        }

        $payload = [
            'schema_version'                  => self::SCHEMA_VERSION,
            'group_fingerprint'               => $groupFingerprint,
            'aggregate_fingerprint'           => $aggregateFingerprint,
            'mode'                            => $mode,
            'leg_count'                       => count($legs),
            'total_price_minor_units'          => $total,
            'estimated_delivery_days'          => $hasUnknownDays ? null : $maximumDays,
            'canonical_owner'                 => self::identityEvidence($canonicalOwner),
            'legs'                            => array_values($legs),
        ];
        $json    = CanonicalJson::encode($payload);
        $payload = CanonicalJson::decodeObject($json);
        self::assertPayload($payload);

        return new self($json, $payload);
    }

    public static function fromCanonical(string $json, string $sha256): self
    {
        if (
            1 !== preg_match('/^[a-f0-9]{64}$/', $sha256)
            || ! hash_equals(hash('sha256', $json), $sha256)
        ) {
            throw new InvalidArgumentException('Aggregate evidence hash is invalid.');
        }
        $payload = CanonicalJson::decodeObject($json);
        self::assertPayload($payload);
        if (! hash_equals(CanonicalJson::encode($payload), $json)) {
            throw new InvalidArgumentException('Aggregate evidence JSON is not canonical.');
        }

        return new self($json, $payload);
    }

    /** @param PreparedEvidence[] $evidences */
    public function assertMatches(array $evidences): void
    {
        $candidate = self::capture(
            $this->getGroupFingerprint(),
            $this->getAggregateFingerprint(),
            $this->getMode(),
            $this->getCanonicalOwner(),
            $evidences,
        );
        if (! hash_equals($this->json, $candidate->json())) {
            throw new InvalidArgumentException('Aggregate evidence differs from its exact leg evidence.');
        }
    }

    public function json(): string
    {
        return $this->json;
    }

    public function sha256(): string
    {
        return $this->sha256;
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return $this->payload;
    }

    public function getGroupFingerprint(): string
    {
        return $this->payload['group_fingerprint'];
    }

    public function getAggregateFingerprint(): string
    {
        return $this->payload['aggregate_fingerprint'];
    }

    public function getMode(): string
    {
        return $this->payload['mode'];
    }

    public function getLegCount(): int
    {
        return $this->payload['leg_count'];
    }

    public function getTotalPriceMinorUnits(): int
    {
        return $this->payload['total_price_minor_units'];
    }

    public function getEstimatedDeliveryDays(): ?int
    {
        return $this->payload['estimated_delivery_days'];
    }

    public function getCanonicalOwner(): PackageIdentity
    {
        return self::identityFromEvidence($this->payload['canonical_owner']);
    }

    public function isCanonicalOwner(PackageIdentity $identity): bool
    {
        return hash_equals($this->getCanonicalOwner()->toKey(), $identity->toKey());
    }

    /** @param array<string, mixed> $payload */
    private static function assertPayload(array $payload): void
    {
        $keys = [
            'schema_version',
            'group_fingerprint',
            'aggregate_fingerprint',
            'mode',
            'leg_count',
            'total_price_minor_units',
            'estimated_delivery_days',
            'canonical_owner',
            'legs',
        ];
        if (
            ! self::hasExactKeys($payload, $keys)
            || self::SCHEMA_VERSION !== $payload['schema_version']
            || ! is_string($payload['group_fingerprint'])
            || ! is_string($payload['aggregate_fingerprint'])
            || ! is_string($payload['mode'])
            || ! is_int($payload['leg_count'])
            || 1 > $payload['leg_count']
            || ! is_int($payload['total_price_minor_units'])
            || 0 > $payload['total_price_minor_units']
            || (
                null !== $payload['estimated_delivery_days']
                && (! is_int($payload['estimated_delivery_days']) || 0 > $payload['estimated_delivery_days'])
            )
            || ! is_array($payload['canonical_owner'])
            || ! is_array($payload['legs'])
            || $payload['leg_count'] !== count($payload['legs'])
        ) {
            throw new InvalidArgumentException('Aggregate evidence payload is malformed.');
        }
        self::assertFingerprint($payload['group_fingerprint'], 'Group fingerprint');
        self::assertFingerprint($payload['aggregate_fingerprint'], 'Aggregate fingerprint');
        DeliveryMode::assertValid($payload['mode']);
        $owner = self::identityFromEvidence($payload['canonical_owner']);
        self::assertIdentityMode($owner, $payload['mode']);

        $seen     = [];
        $previous = null;
        foreach ($payload['legs'] as $leg) {
            $legKeys = [
                'package_key',
                'shipping_method_instance_id',
                'selected_rate_id',
                'source_station_id',
                'prepared_evidence_sha256',
            ];
            if (! is_array($leg) || ! self::hasExactKeys($leg, $legKeys)) {
                throw new InvalidArgumentException('Aggregate leg evidence is malformed.');
            }
            $identity = self::identityFromEvidence($leg);
            self::assertIdentityMode($identity, $payload['mode']);
            $key = $identity->toKey();
            if (
                isset($seen[ $key ])
                || (null !== $previous && 0 <= strcmp($previous, $key))
                || ! is_string($leg['source_station_id'])
                || '' === trim($leg['source_station_id'])
                || trim($leg['source_station_id']) !== $leg['source_station_id']
                || 1 !== preg_match('//u', $leg['source_station_id'])
                || ! is_string($leg['prepared_evidence_sha256'])
                || 1 !== preg_match('/^[a-f0-9]{64}$/', $leg['prepared_evidence_sha256'])
            ) {
                throw new InvalidArgumentException('Aggregate leg evidence is invalid.');
            }
            $seen[ $key ] = true;
            $previous     = $key;
        }
        if (! isset($seen[ $owner->toKey() ])) {
            throw new InvalidArgumentException('Aggregate evidence owner is not one of its exact legs.');
        }
    }

    /** @return array<string, string> */
    private static function identityEvidence(PackageIdentity $identity): array
    {
        return [
            'package_key'                 => $identity->getScope()->getPackageKey(),
            'shipping_method_instance_id' => $identity->getScope()->getShippingMethodInstanceId(),
            'selected_rate_id'            => $identity->getSelectedRateId(),
        ];
    }

    /** @param array<string, mixed> $evidence */
    private static function identityFromEvidence(array $evidence): PackageIdentity
    {
        if (
            ! is_string($evidence['package_key'] ?? null)
            || ! is_string($evidence['shipping_method_instance_id'] ?? null)
            || ! is_string($evidence['selected_rate_id'] ?? null)
        ) {
            throw new InvalidArgumentException('Aggregate package identity is malformed.');
        }

        return new PackageIdentity(
            new PackageScope($evidence['package_key'], $evidence['shipping_method_instance_id']),
            $evidence['selected_rate_id'],
        );
    }

    private static function assertIdentityMode(PackageIdentity $identity, string $mode): void
    {
        $prefix = DeliveryMode::PICKUP === $mode
            ? 'yandex_delivery_pickup:'
            : 'yandex_delivery_courier:';
        if (
            ! hash_equals(
                $prefix . $identity->getScope()->getShippingMethodInstanceId(),
                $identity->getSelectedRateId(),
            )
        ) {
            throw new InvalidArgumentException('Aggregate leg identity differs from its delivery mode.');
        }
    }

    private static function assertFingerprint(string $fingerprint, string $label): void
    {
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $fingerprint)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation message.
            throw new InvalidArgumentException($label . ' must be canonical SHA-256.');
        }
    }

    /**
     * @param array<string, mixed> $value
     * @param string[]             $keys
     */
    private static function hasExactKeys(array $value, array $keys): bool
    {
        return count($value) === count($keys) && ! array_diff(array_keys($value), $keys);
    }

    private static function safeAdd(int $left, int $right): int
    {
        if (0 > $left || 0 > $right || PHP_INT_MAX - $left < $right) {
            throw new OverflowException('Aggregate delivery price exceeds the supported range.');
        }

        return $left + $right;
    }
}
