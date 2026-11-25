<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Checkout;

use DateTimeImmutable;
use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Checkout\Policy\PaymentMethodMapping;
use Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot\ResolvedPackageSnapshotCodec;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Dto\ResolvedPackageSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Dto\SelectionSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;

/** Immutable, canonical evidence for exactly one shipping package. */
final class PreparedEvidence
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
        $this->json   = $json;
        $this->sha256 = hash('sha256', $json);
        $this->payload = $payload;
    }

    public static function fromParts(
        QuoteSnapshot $quote,
        ResolvedPackageSnapshot $resolvedPackage,
        string $source,
        PaymentDecision $paymentDecision,
        string $instanceSettingsRevision,
        PreparedDestination $destination,
        ?ResolvedPackageSnapshotCodec $codec = null,
        ?string $paymentGatewayId = null,
        ?bool $standaloneDropoff = null
    ): self {
        if ('' === trim($source)) {
            throw new InvalidArgumentException('Prepared evidence source is required.');
        }
        if ('' === trim($instanceSettingsRevision)) {
            throw new InvalidArgumentException('Prepared evidence instance settings revision is required.');
        }
        self::assertQuoteAndResolvedPackage($quote, $resolvedPackage);
        self::assertSelectionMatchesQuote($destination->getSelection(), $quote);

        $payload = [
            'schema_version'             => self::SCHEMA_VERSION,
            'quote'                      => $quote->toEvidence(),
            'resolved'                   => ($codec ?? new ResolvedPackageSnapshotCodec())->encode($resolvedPackage),
            'source'                     => $source,
            'instance_settings_revision' => $instanceSettingsRevision,
            'payment_decision'           => $paymentDecision->getValue(),
            'destination'                => $destination->destinationEvidence(),
            'selection'                  => $destination->selectionEvidence(),
        ];

        if (null !== $standaloneDropoff) {
            $payload['standalone_dropoff'] = $standaloneDropoff;
        }
        if (null !== $paymentGatewayId) {
            $payload['payment_gateway_id'] = $paymentGatewayId;
        }

        $json = CanonicalJson::encode($payload);
        $payload = CanonicalJson::decodeObject($json);
        self::assertPayload($payload);

        return new self($json, $payload);
    }

    public static function fromCanonical(string $json, string $sha256): self
    {
        if (
            ! preg_match('/^[a-f0-9]{64}$/', $sha256)
            || ! hash_equals(hash('sha256', $json), $sha256)
        ) {
            throw PreparedEvidenceException::hashInvalid();
        }

        try {
            $payload = CanonicalJson::decodeObject($json);
            self::assertPayload($payload);
        } catch (\Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining is not output.
            throw PreparedEvidenceException::malformed($exception);
        }

        return new self($json, $payload);
    }

    public function json(): string
    {
        return $this->json;
    }

    /** Change only collection instructions; retain the agreed delivery and price. */
    public function withPayment(PaymentDecision $decision, string $gatewayId): self
    {
        $payload = $this->payload;
        $payload['payment_decision'] = $decision->getValue();
        $payload['payment_gateway_id'] = $gatewayId;
        self::assertPayload($payload);

        return new self(CanonicalJson::encode($payload), $payload);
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

    public function packageIdentityKey(): string
    {
        return $this->getQuote()->getPackageIdentity()->toKey();
    }

    public function getQuote(): QuoteSnapshot
    {
        return QuoteSnapshot::fromEvidence($this->payload['quote']);
    }

    public function getDestination(): PreparedDestination
    {
        return PreparedDestination::fromEvidence(
            $this->payload['destination'],
            $this->payload['selection'],
        );
    }

    public function getSource(): string
    {
        return $this->payload['source'];
    }

    /** Older orders only recorded the station ID. */
    public function isStandaloneDropoff(): ?bool
    {
        return $this->payload['standalone_dropoff'] ?? null;
    }

    public function getInstanceSettingsRevision(): string
    {
        return $this->payload['instance_settings_revision'];
    }

    public function getPaymentDecision(): PaymentDecision
    {
        return new PaymentDecision($this->payload['payment_decision']);
    }

    public function getPaymentGatewayId(): ?string
    {
        return $this->payload['payment_gateway_id'] ?? null;
    }

    /** @param array<string, mixed> $payload */
    private static function assertPayload(array $payload): void
    {
        $keys = [
            'schema_version',
            'quote',
            'resolved',
            'source',
            'instance_settings_revision',
            'payment_decision',
            'destination',
            'selection',
        ];
        if (array_key_exists('standalone_dropoff', $payload)) {
            $keys[] = 'standalone_dropoff';
            if (! is_bool($payload['standalone_dropoff'])) {
                throw new InvalidArgumentException('Prepared source type is malformed.');
            }
        }
        // The optional gateway binds new orders to their checkout decision;
        // existing v1 evidence remains readable without rewriting its hash.
        if (array_key_exists('payment_gateway_id', $payload)) {
            $keys[] = 'payment_gateway_id';
            if (
                ! is_string($payload['payment_gateway_id'])
                || ! PaymentMethodMapping::isValidGatewayId($payload['payment_gateway_id'])
            ) {
                throw new InvalidArgumentException('Prepared payment gateway is malformed.');
            }
        }
        if (
            self::SCHEMA_VERSION !== ($payload['schema_version'] ?? null)
            || ! self::hasExactKeys($payload, $keys)
            || ! is_array($payload['quote'])
            || ! is_array($payload['resolved'])
            || ! is_string($payload['source'])
            || '' === trim($payload['source'])
            || ! is_string($payload['instance_settings_revision'])
            || '' === trim($payload['instance_settings_revision'])
            || ! is_string($payload['payment_decision'])
            || ! is_array($payload['destination'])
        ) {
            throw new InvalidArgumentException('Prepared evidence payload is malformed.');
        }

        $quote = QuoteSnapshot::fromEvidence($payload['quote']);
        if (! self::sameEvidence($quote->toEvidence(), $payload['quote'])) {
            throw new InvalidArgumentException('Prepared quote evidence has a noncanonical shape.');
        }

        $codec = new ResolvedPackageSnapshotCodec();
        $resolved = $codec->decode($payload['resolved']);
        if (! self::sameEvidence($codec->encode($resolved), $payload['resolved'])) {
            throw new InvalidArgumentException('Prepared resolved package has a noncanonical shape.');
        }
        self::assertQuoteAndResolvedPackage($quote, $resolved);

        new PaymentDecision($payload['payment_decision']);
        $destination = PreparedDestination::fromEvidence(
            $payload['destination'],
            $payload['selection'],
        );
        self::assertSelectionMatchesQuote($destination->getSelection(), $quote);
    }

    private static function assertQuoteAndResolvedPackage(
        QuoteSnapshot $quote,
        ResolvedPackageSnapshot $resolvedPackage
    ): void {
        $quoteScope = $quote->getPackageIdentity()->getScope();
        $resolvedScope = $resolvedPackage->getScope();
        if (
            ! hash_equals($quote->getFingerprint(), $resolvedPackage->getFingerprint())
            || ! hash_equals($quoteScope->getPackageKey(), $resolvedScope->getPackageKey())
            || ! hash_equals(
                $quoteScope->getShippingMethodInstanceId(),
                $resolvedScope->getShippingMethodInstanceId(),
            )
        ) {
            throw new InvalidArgumentException('Prepared evidence package does not match its quote.');
        }
    }

    private static function assertSelectionMatchesQuote(
        ?SelectionSnapshot $selection,
        QuoteSnapshot $quote
    ): void {
        if (null === $selection) {
            return;
        }

        if (
            ! hash_equals($quote->getPackageIdentity()->toKey(), $selection->getPackageIdentity()->toKey())
            || ! hash_equals($quote->getQuoteId(), $selection->getQuoteId())
            || ! hash_equals($quote->getFingerprint(), $selection->getFingerprint())
            || ! self::sameInstant($quote->getExpiresAt(), $selection->getExpiresAt())
        ) {
            throw new InvalidArgumentException('Pickup selection is not valid for the prepared quote.');
        }
    }

    /**
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    private static function sameEvidence(array $left, array $right): bool
    {
        return hash_equals(CanonicalJson::encode($left), CanonicalJson::encode($right));
    }

    /**
     * @param array<string, mixed> $value
     * @param string[]             $keys
     */
    private static function hasExactKeys(array $value, array $keys): bool
    {
        return count($value) === count($keys) && ! array_diff(array_keys($value), $keys);
    }

    private static function sameInstant(DateTimeImmutable $left, DateTimeImmutable $right): bool
    {
        return hash_equals($left->format('U.u'), $right->format('U.u'));
    }
}
