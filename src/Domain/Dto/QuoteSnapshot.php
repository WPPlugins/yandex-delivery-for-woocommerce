<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use DateTimeImmutable;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\MoneyRUB;
use Yandex\Delivery\WooCommerce\Domain\Policy\PricingDecision;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;

/**
 * Package-scoped raw and adjusted price evidence.
 */
final class QuoteSnapshot
{
    private const EVIDENCE_DATE_FORMAT = 'Y-m-d\\TH:i:s.uP';

    /** @var string */
    private $quoteId;

    /** @var PackageIdentity */
    private $packageIdentity;

    /** @var MoneyRUB */
    private $rawPrice;

    /** @var MoneyRUB */
    private $adjustedPrice;

    /** @var string */
    private $fingerprint;

    /** @var string */
    private $pricingPolicyRevision;

    /** @var DateTimeImmutable */
    private $expiresAt;

    /** @var int|null */
    private $estimatedDeliveryDays;

    /** @var array<string, bool|int|string>|null */
    private $pricingEvidence;

    /** @param array<string, bool|int|string>|null $pricingEvidence */
    public function __construct(
        string $quoteId,
        PackageIdentity $packageIdentity,
        MoneyRUB $rawPrice,
        MoneyRUB $adjustedPrice,
        string $fingerprint,
        string $pricingPolicyRevision,
        DateTimeImmutable $expiresAt,
        ?int $estimatedDeliveryDays = null,
        ?array $pricingEvidence = null
    ) {
        if ('' === trim($quoteId) || '' === trim($fingerprint) || '' === trim($pricingPolicyRevision)) {
            throw new InvalidArgumentException('Quote identity, fingerprint and policy revision are required.');
        }
        if (null !== $estimatedDeliveryDays && 0 > $estimatedDeliveryDays) {
            throw new InvalidArgumentException('Delivery estimate cannot be negative.');
        }

        $this->quoteId               = $quoteId;
        $this->packageIdentity       = $packageIdentity;
        $this->rawPrice              = $rawPrice;
        $this->adjustedPrice         = $adjustedPrice;
        $this->fingerprint           = $fingerprint;
        $this->pricingPolicyRevision = $pricingPolicyRevision;
        $this->expiresAt             = $expiresAt;
        $this->estimatedDeliveryDays = $estimatedDeliveryDays;
        $this->pricingEvidence = null === $pricingEvidence
            ? null
            : PricingDecision::fromEvidence($adjustedPrice, $pricingEvidence)->toEvidence();
    }

    public function getQuoteId(): string
    {
        return $this->quoteId;
    }

    public function getPackageIdentity(): PackageIdentity
    {
        return $this->packageIdentity;
    }

    public function getRawPrice(): MoneyRUB
    {
        return $this->rawPrice;
    }

    public function getAdjustedPrice(): MoneyRUB
    {
        return $this->adjustedPrice;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function getPricingPolicyRevision(): string
    {
        return $this->pricingPolicyRevision;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getEstimatedDeliveryDays(): ?int
    {
        return $this->estimatedDeliveryDays;
    }

    /** @return array<string, bool|int|string>|null */
    public function getPricingEvidence(): ?array
    {
        return $this->pricingEvidence;
    }

    public function isExpiredAt(DateTimeImmutable $now): bool
    {
        return $now >= $this->expiresAt;
    }

    /**
     * Returns the complete price evidence required to restore this quote without
     * rerunning a pricing policy.
     *
     * @return array<string, mixed>
     */
    public function toEvidence(): array
    {
        $identity = $this->packageIdentity;
        $scope    = $identity->getScope();

        $evidence = [
            'quote_id'                    => $this->quoteId,
            'package_key'                 => $scope->getPackageKey(),
            'shipping_method_instance_id' => $scope->getShippingMethodInstanceId(),
            'selected_rate_id'            => $identity->getSelectedRateId(),
            'raw_price_minor_units'       => $this->rawPrice->getMinorUnits(),
            'adjusted_price_minor_units'  => $this->adjustedPrice->getMinorUnits(),
            'package_fingerprint'         => $this->fingerprint,
            'pricing_revision'            => $this->pricingPolicyRevision,
            'expires_at'                  => $this->expiresAt->format(self::EVIDENCE_DATE_FORMAT),
            'estimated_delivery_days'     => $this->estimatedDeliveryDays,
        ];
        if (null !== $this->pricingEvidence) {
            $evidence['pricing_evidence'] = $this->pricingEvidence;
        }

        return $evidence;
    }

    /**
     * Restores evidence persisted by toEvidence(). Both money amounts are read
     * directly; a current pricing policy is intentionally not consulted.
     *
     * @param array<string, mixed> $evidence
     */
    public static function fromEvidence(array $evidence): self
    {
        $estimate = self::value($evidence, 'estimated_delivery_days');
        if (null !== $estimate && (! is_int($estimate) || 0 > $estimate)) {
            throw new InvalidArgumentException(
                'Quote evidence delivery estimate must be a non-negative integer or null.',
            );
        }

        $expiresAt = self::date(self::string($evidence, 'expires_at'));

        return new self(
            self::string($evidence, 'quote_id'),
            new PackageIdentity(
                new PackageScope(
                    self::string($evidence, 'package_key'),
                    self::string($evidence, 'shipping_method_instance_id'),
                ),
                self::string($evidence, 'selected_rate_id'),
            ),
            MoneyRUB::fromMinorUnits(self::nonNegativeInt($evidence, 'raw_price_minor_units')),
            MoneyRUB::fromMinorUnits(self::nonNegativeInt($evidence, 'adjusted_price_minor_units')),
            self::string($evidence, 'package_fingerprint'),
            self::string($evidence, 'pricing_revision'),
            $expiresAt,
            $estimate,
            self::pricingEvidence($evidence),
        );
    }

    /**
     * @param array<string, mixed> $evidence
     * @return mixed
     */
    private static function value(array $evidence, string $key)
    {
        if (! array_key_exists($key, $evidence)) {
            throw new InvalidArgumentException('Quote evidence field is required.');
        }

        return $evidence[ $key ];
    }

    /** @param array<string, mixed> $evidence */
    private static function string(array $evidence, string $key): string
    {
        $value = self::value($evidence, $key);
        if (! is_string($value) || '' === trim($value)) {
            throw new InvalidArgumentException('Quote evidence string field is required.');
        }

        return $value;
    }

    /** @param array<string, mixed> $evidence */
    private static function nonNegativeInt(array $evidence, string $key): int
    {
        $value = self::value($evidence, $key);
        if (! is_int($value) || 0 > $value) {
            throw new InvalidArgumentException('Quote evidence price must be a non-negative integer.');
        }

        return $value;
    }

    private static function date(string $value): DateTimeImmutable
    {
        try {
            $date = new DateTimeImmutable($value);
        } catch (\Exception $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new InvalidArgumentException('Quote evidence expiry must be an ISO-8601 date.', 0, $exception);
        }

        if ($date->format(self::EVIDENCE_DATE_FORMAT) !== $value) {
            throw new InvalidArgumentException('Quote evidence expiry must be a canonical ISO-8601 date.');
        }

        return $date;
    }

    /**
     * @param array<string, mixed> $evidence
     * @return array<string, mixed>|null
     */
    private static function pricingEvidence(array $evidence): ?array
    {
        if (! array_key_exists('pricing_evidence', $evidence)) {
            return null;
        }
        if (! is_array($evidence['pricing_evidence'])) {
            throw new InvalidArgumentException('Quote pricing evidence must be a canonical map.');
        }

        return $evidence['pricing_evidence'];
    }
}
