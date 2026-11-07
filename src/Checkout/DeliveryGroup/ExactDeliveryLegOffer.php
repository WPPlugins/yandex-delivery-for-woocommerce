<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteSnapshot;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\CanonicalKey;

/** One server-verified, already-priced exact offer for one delivery leg. */
final class ExactDeliveryLegOffer
{
    private const COURIER_RATE_PREFIX = 'yandex_delivery_courier:';
    private const PICKUP_RATE_PREFIX  = 'yandex_delivery_pickup:';

    /** @var DeliveryLeg */
    private $leg;

    /** @var string */
    private $mode;

    /** @var QuoteSnapshot */
    private $quote;

    /** @var string */
    private $sourceStationId;

    /** @var string */
    private $fingerprint;

    public function __construct(
        DeliveryLeg $leg,
        string $mode,
        QuoteSnapshot $quote,
        string $sourceStationId
    ) {
        DeliveryMode::assertValid($mode);
        if (! $leg->getAvailability()->isAvailable($mode)) {
            throw new InvalidArgumentException('The exact offer mode is unavailable for its delivery leg.');
        }
        if (! hash_equals($leg->getSourceStationId(), $sourceStationId)) {
            throw new InvalidArgumentException('The exact offer source does not match its delivery leg.');
        }

        $quoteIdentity = $quote->getPackageIdentity();
        if (! hash_equals($leg->getScope()->toKey(), $quoteIdentity->getScope()->toKey())) {
            throw new InvalidArgumentException('The exact offer package scope does not match its delivery leg.');
        }
        if (! hash_equals($leg->getPackage()->getFingerprint(), $quote->getFingerprint())) {
            throw new InvalidArgumentException('The exact offer package fingerprint does not match its delivery leg.');
        }
        if (! hash_equals(self::rateId($leg, $mode), $quoteIdentity->getSelectedRateId())) {
            throw new InvalidArgumentException('The exact offer rate does not match its delivery mode.');
        }
        if (
            0 !== strpos(
                $quote->getPricingPolicyRevision(),
                $leg->getInstanceSettingsRevision() . ':',
            )
            || null === $quote->getPricingEvidence()
        ) {
            throw new InvalidArgumentException('The exact offer lacks current per-instance pricing evidence.');
        }

        $this->leg             = $leg;
        $this->mode            = $mode;
        $this->quote           = $quote;
        $this->sourceStationId = $sourceStationId;
        $this->fingerprint     = hash(
            'sha256',
            CanonicalKey::encode(
                [
                    'exact-delivery-leg-offer',
                    $leg->getFingerprint(),
                    $mode,
                    $sourceStationId,
                    $quote->getQuoteId(),
                    $quoteIdentity->toKey(),
                    (string) $quote->getRawPrice()->getMinorUnits(),
                    (string) $quote->getAdjustedPrice()->getMinorUnits(),
                    $quote->getPricingPolicyRevision(),
                    $quote->getExpiresAt()->format('U.u'),
                    null === $quote->getEstimatedDeliveryDays()
                        ? 'unknown'
                        : (string) $quote->getEstimatedDeliveryDays(),
                ],
            ),
        );
    }

    public function getLeg(): DeliveryLeg
    {
        return $this->leg;
    }

    public function getCanonicalKey(): string
    {
        return $this->leg->getCanonicalKey();
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function getQuote(): QuoteSnapshot
    {
        return $this->quote;
    }

    public function getSourceStationId(): string
    {
        return $this->sourceStationId;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    private static function rateId(DeliveryLeg $leg, string $mode): string
    {
        $prefix = DeliveryMode::COURIER === $mode
            ? self::COURIER_RATE_PREFIX
            : self::PICKUP_RATE_PREFIX;

        return $prefix . $leg->getScope()->getShippingMethodInstanceId();
    }
}
