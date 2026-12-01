<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Shipment\Runtime;

/**
 * Immutable, validated configuration for merchant shipment runtime behaviour.
 */
final class ShipmentRuntimeConfiguration
{
    public const MANUAL_CREATE = 'manual';

    /** @var int */
    private $schemaVersion;

    /** @var string */
    private $createTrigger;

    /** @var int */
    private $regularPollingIntervalSeconds;

    /** @var int */
    private $retryBaseDelaySeconds;

    /** @var int */
    private $maxRetries;

    /** @var string */
    private $deliveredStatus;

    /** @var string */
    private $returnedStatus;

    /** @var string */
    private $cancelledStatus;

    /** @var int */
    private $documentMaxAttempts;

    /** @var int */
    private $documentRetryDelaySeconds;

    /** @var int */
    private $documentRetentionDays;

    /** @var int */
    private $privacyEvidenceRetentionDays;

    /** @var string[] */
    private $paymentGatewaysRequiringPayment;

    /** @var array<string, string|bool> */
    private $productPhysicalFallback;

    /** @var bool */
    private $fittingAllowed;

    /** @var bool */
    private $partialRefusalAllowed;

    /**
     * @param string[]                  $paymentGatewaysRequiringPayment
     * @param array<string,string|bool> $productPhysicalFallback
     */
    public function __construct(
        int $schemaVersion,
        string $createTrigger,
        int $regularPollingIntervalSeconds,
        int $retryBaseDelaySeconds,
        int $maxRetries,
        string $deliveredStatus,
        string $returnedStatus,
        string $cancelledStatus,
        int $documentMaxAttempts,
        int $documentRetryDelaySeconds,
        int $documentRetentionDays,
        int $privacyEvidenceRetentionDays,
        array $paymentGatewaysRequiringPayment = [],
        array $productPhysicalFallback = [],
        bool $fittingAllowed = false,
        bool $partialRefusalAllowed = false
    ) {
        $this->schemaVersion                  = $schemaVersion;
        $this->createTrigger                  = $createTrigger;
        $this->regularPollingIntervalSeconds  = $regularPollingIntervalSeconds;
        $this->retryBaseDelaySeconds          = $retryBaseDelaySeconds;
        $this->maxRetries                     = $maxRetries;
        $this->deliveredStatus                = $deliveredStatus;
        $this->returnedStatus                 = $returnedStatus;
        $this->cancelledStatus                = $cancelledStatus;
        $this->documentMaxAttempts            = $documentMaxAttempts;
        $this->documentRetryDelaySeconds      = $documentRetryDelaySeconds;
        $this->documentRetentionDays          = $documentRetentionDays;
        $this->privacyEvidenceRetentionDays   = $privacyEvidenceRetentionDays;
        $this->paymentGatewaysRequiringPayment = array_values($paymentGatewaysRequiringPayment);
        $this->productPhysicalFallback         = $productPhysicalFallback;
        $this->fittingAllowed                  = $fittingAllowed;
        $this->partialRefusalAllowed           = $partialRefusalAllowed;
    }

    public function schemaVersion(): int
    {
        return $this->schemaVersion;
    }

    public function createTrigger(): string
    {
        return $this->createTrigger;
    }

    public function regularPollingIntervalSeconds(): int
    {
        return $this->regularPollingIntervalSeconds;
    }

    public function retryBaseDelaySeconds(): int
    {
        return $this->retryBaseDelaySeconds;
    }

    public function maxRetries(): int
    {
        return $this->maxRetries;
    }

    public function deliveredStatus(): string
    {
        return $this->deliveredStatus;
    }

    public function returnedStatus(): string
    {
        return $this->returnedStatus;
    }

    public function cancelledStatus(): string
    {
        return $this->cancelledStatus;
    }

    public function documentMaxAttempts(): int
    {
        return $this->documentMaxAttempts;
    }

    public function documentRetryDelaySeconds(): int
    {
        return $this->documentRetryDelaySeconds;
    }

    public function documentRetentionDays(): int
    {
        return $this->documentRetentionDays;
    }

    public function privacyEvidenceRetentionDays(): int
    {
        return $this->privacyEvidenceRetentionDays;
    }

    /** @return string[] */
    public function paymentGatewaysRequiringPayment(): array
    {
        return $this->paymentGatewaysRequiringPayment;
    }

    public function requiresConfirmedPayment(string $gatewayId): bool
    {
        return in_array($gatewayId, $this->paymentGatewaysRequiringPayment, true);
    }

    /** @return array<string, string|bool> */
    public function productPhysicalFallback(): array
    {
        return $this->productPhysicalFallback;
    }

    public function isProductPhysicalFallbackEnabled(): bool
    {
        return true === ($this->productPhysicalFallback['enabled'] ?? false);
    }

    public function isFittingAllowed(): bool
    {
        return $this->fittingAllowed;
    }

    public function isPartialRefusalAllowed(): bool
    {
        return $this->partialRefusalAllowed;
    }

    /** @return array{fitting:bool,particular_items_refuse:bool} */
    public function itemServices(): array
    {
        return [
            'fitting' => $this->fittingAllowed,
            'particular_items_refuse' => $this->partialRefusalAllowed,
        ];
    }
}
