<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\ShipmentRuntime;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Application\Shipment\Runtime\ShipmentRuntimeConfiguration;

/**
 * One versioned codec for persisted runtime settings and its admin forms.
 */
final class ShipmentRuntimeSettingsCodec
{
    public const SCHEMA_VERSION = 1;
    public const SECTION_AUTOMATION = 'automation';
    public const SECTION_TECHNICAL = 'technical';
    public const SECTION_RETENTION = 'retention';

    private const CREATE_TRIGGERS = [ 'processing', 'completed', 'pending', 'on-hold' ];
    private const ORDER_STATUSES = [
        'pending',
        'processing',
        'on-hold',
        'completed',
        'cancelled',
        'refunded',
        'failed',
    ];

    /** @return string[] */
    public static function createTriggers(): array
    {
        return self::CREATE_TRIGGERS;
    }

    /** @return string[] */
    public static function terminalStatusChoices(): array
    {
        return array_merge([ 'no_change' ], self::ORDER_STATUSES);
    }

    public function defaults(): ShipmentRuntimeConfiguration
    {
        return new ShipmentRuntimeConfiguration(
            self::SCHEMA_VERSION,
            'processing',
            300,
            60,
            3,
            'completed',
            'no_change',
            'no_change',
            3,
            60,
            30,
            30,
            [],
            self::defaultProductFallback(),
            false,
            false,
        );
    }

    /**
     * @param array<string,mixed> $settings
     */
    public function fromSettings(array $settings): ShipmentRuntimeConfiguration
    {
        if (! array_key_exists('shipment_runtime', $settings)) {
            return $this->defaults();
        }

        return $this->fromRuntime($settings['shipment_runtime']);
    }

    /**
     * @param mixed $runtime
     */
    public function fromRuntime($runtime): ShipmentRuntimeConfiguration
    {
        $runtime = $this->section($runtime, 'shipment_runtime');
        $this->onlyKeys(
            $runtime,
            [
                'schema_version', 'create_trigger', 'payment_gateways_requiring_payment', 'product_physical_fallback',
                'item_services', 'polling', 'status_mapping', 'documents', 'retention',
            ],
            'shipment_runtime',
        );
        if (
            ! array_key_exists('schema_version', $runtime)
            || ! is_int($runtime['schema_version'])
            || self::SCHEMA_VERSION !== $runtime['schema_version']
        ) {
            throw new InvalidArgumentException('shipment_runtime.schema_version must be the integer 1.');
        }

        $createTrigger = $this->stringValue($runtime, 'create_trigger', 'processing', 'shipment_runtime');
        $this->assertCreateTrigger($createTrigger);
        $paymentGateways = $this->gatewayList($runtime['payment_gateways_requiring_payment'] ?? []);
        $productFallback = $this->productFallback($runtime['product_physical_fallback']
            ?? self::defaultProductFallback());
        $itemServices = array_key_exists('item_services', $runtime)
            ? $this->itemServices($runtime['item_services'])
            : [ 'fitting' => false, 'particular_items_refuse' => false ];

        $polling = $this->optionalSection($runtime, 'polling', 'shipment_runtime');
        $this->onlyKeys(
            $polling,
            [ 'regular_interval_seconds', 'retry_base_delay_seconds', 'max_retries' ],
            'shipment_runtime.polling',
        );
        $regularInterval = $this->intValue($polling, 'regular_interval_seconds', 300, 'shipment_runtime.polling');
        $this->inRange($regularInterval, 60, 86400, 'shipment_runtime.polling.regular_interval_seconds');
        $retryBaseDelay = $this->intValue($polling, 'retry_base_delay_seconds', 60, 'shipment_runtime.polling');
        $this->inRange($retryBaseDelay, 30, 3600, 'shipment_runtime.polling.retry_base_delay_seconds');
        $maxRetries = $this->intValue($polling, 'max_retries', 3, 'shipment_runtime.polling');
        $this->inRange($maxRetries, 1, 10, 'shipment_runtime.polling.max_retries');

        $statusMapping = $this->optionalSection($runtime, 'status_mapping', 'shipment_runtime');
        $this->onlyKeys($statusMapping, [ 'delivered', 'returned', 'cancelled' ], 'shipment_runtime.status_mapping');
        $delivered = $this->statusValue($statusMapping, 'delivered', 'completed');
        $returned = $this->statusValue($statusMapping, 'returned', 'no_change');
        $cancelled = $this->statusValue($statusMapping, 'cancelled', 'no_change');
        $this->assertNoCycle($createTrigger, $delivered, $returned, $cancelled);

        $documents = $this->optionalSection($runtime, 'documents', 'shipment_runtime');
        $this->onlyKeys($documents, [ 'max_attempts', 'retry_delay_seconds' ], 'shipment_runtime.documents');
        $documentMaxAttempts = $this->intValue($documents, 'max_attempts', 3, 'shipment_runtime.documents');
        $this->inRange($documentMaxAttempts, 1, 10, 'shipment_runtime.documents.max_attempts');
        $documentRetryDelay = $this->intValue($documents, 'retry_delay_seconds', 60, 'shipment_runtime.documents');
        $this->inRange($documentRetryDelay, 30, 3600, 'shipment_runtime.documents.retry_delay_seconds');

        $retention = $this->optionalSection($runtime, 'retention', 'shipment_runtime');
        $this->onlyKeys($retention, [ 'pdf_days', 'privacy_evidence_days' ], 'shipment_runtime.retention');
        $documentRetentionDays = $this->intValue($retention, 'pdf_days', 30, 'shipment_runtime.retention');
        $this->inRange($documentRetentionDays, 1, 3650, 'shipment_runtime.retention.pdf_days');
        $privacyEvidenceRetentionDays = $this->intValue(
            $retention,
            'privacy_evidence_days',
            30,
            'shipment_runtime.retention',
        );
        $this->inRange(
            $privacyEvidenceRetentionDays,
            1,
            3650,
            'shipment_runtime.retention.privacy_evidence_days',
        );

        return new ShipmentRuntimeConfiguration(
            self::SCHEMA_VERSION,
            $createTrigger,
            $regularInterval,
            $retryBaseDelay,
            $maxRetries,
            $delivered,
            $returned,
            $cancelled,
            $documentMaxAttempts,
            $documentRetryDelay,
            $documentRetentionDays,
            $privacyEvidenceRetentionDays,
            $paymentGateways,
            $productFallback,
            $itemServices['fitting'],
            $itemServices['particular_items_refuse'],
        );
    }

    /**
     * @param array<string,mixed> $form
     */
    public function withSection(
        ShipmentRuntimeConfiguration $current,
        string $section,
        array $form
    ): ShipmentRuntimeConfiguration {
        if (self::SECTION_AUTOMATION === $section) {
            return $this->withAutomation($current, $form);
        }
        if (self::SECTION_TECHNICAL === $section) {
            return $this->withTechnical($current, $form);
        }
        if (self::SECTION_RETENTION === $section) {
            return $this->withRetention($current, $form);
        }

        throw new InvalidArgumentException('Unknown runtime settings section.');
    }

    /** @return array<string,mixed> */
    public function toPersistedArray(ShipmentRuntimeConfiguration $configuration): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'create_trigger' => $configuration->createTrigger(),
            'payment_gateways_requiring_payment' => $configuration->paymentGatewaysRequiringPayment(),
            'product_physical_fallback' => $configuration->productPhysicalFallback(),
            'item_services' => $configuration->itemServices(),
            'polling' => [
                'regular_interval_seconds' => $configuration->regularPollingIntervalSeconds(),
                'retry_base_delay_seconds' => $configuration->retryBaseDelaySeconds(),
                'max_retries' => $configuration->maxRetries(),
            ],
            'status_mapping' => [
                'delivered' => $configuration->deliveredStatus(),
                'returned' => $configuration->returnedStatus(),
                'cancelled' => $configuration->cancelledStatus(),
            ],
            'documents' => [
                'max_attempts' => $configuration->documentMaxAttempts(),
                'retry_delay_seconds' => $configuration->documentRetryDelaySeconds(),
            ],
            'retention' => [
                'pdf_days' => $configuration->documentRetentionDays(),
                'privacy_evidence_days' => $configuration->privacyEvidenceRetentionDays(),
            ],
        ];
    }

    /**
     * @param array<string,mixed> $form
     */
    private function withAutomation(
        ShipmentRuntimeConfiguration $current,
        array $form
    ): ShipmentRuntimeConfiguration {
        $this->exactFormKeys(
            $form,
            [ 'create_trigger', 'payment_gateways', 'delivered_status', 'returned_status', 'cancelled_status' ],
        );
        $createTrigger = $this->requiredFormString($form, 'create_trigger');
        $paymentGateways = $this->gatewayListFromJson($this->requiredFormString($form, 'payment_gateways'));
        $delivered = $this->requiredFormString($form, 'delivered_status');
        $returned = $this->requiredFormString($form, 'returned_status');
        $cancelled = $this->requiredFormString($form, 'cancelled_status');
        $this->assertCreateTrigger($createTrigger);
        foreach ([ $delivered, $returned, $cancelled ] as $status) {
            $this->assertTerminalStatus($status);
        }
        $this->assertNoCycle($createTrigger, $delivered, $returned, $cancelled);

        return new ShipmentRuntimeConfiguration(
            self::SCHEMA_VERSION,
            $createTrigger,
            $current->regularPollingIntervalSeconds(),
            $current->retryBaseDelaySeconds(),
            $current->maxRetries(),
            $delivered,
            $returned,
            $cancelled,
            $current->documentMaxAttempts(),
            $current->documentRetryDelaySeconds(),
            $current->documentRetentionDays(),
            $current->privacyEvidenceRetentionDays(),
            $paymentGateways,
            $current->productPhysicalFallback(),
            $current->isFittingAllowed(),
            $current->isPartialRefusalAllowed(),
        );
    }

    /**
     * @param array<string,mixed> $form
     */
    private function withTechnical(
        ShipmentRuntimeConfiguration $current,
        array $form
    ): ShipmentRuntimeConfiguration {
        $this->exactFormKeys(
            $form,
            [
                'regular_interval_seconds',
                'retry_base_delay_seconds',
                'max_retries',
                'document_max_attempts',
                'document_retry_delay_seconds',
            ],
        );
        $regularInterval = $this->formInteger($form, 'regular_interval_seconds');
        $retryBaseDelay = $this->formInteger($form, 'retry_base_delay_seconds');
        $maxRetries = $this->formInteger($form, 'max_retries');
        $documentMaxAttempts = $this->formInteger($form, 'document_max_attempts');
        $documentRetryDelay = $this->formInteger($form, 'document_retry_delay_seconds');
        $this->inRange($regularInterval, 60, 86400, 'regular_interval_seconds');
        $this->inRange($retryBaseDelay, 30, 3600, 'retry_base_delay_seconds');
        $this->inRange($maxRetries, 1, 10, 'max_retries');
        $this->inRange($documentMaxAttempts, 1, 10, 'document_max_attempts');
        $this->inRange($documentRetryDelay, 30, 3600, 'document_retry_delay_seconds');

        return new ShipmentRuntimeConfiguration(
            self::SCHEMA_VERSION,
            $current->createTrigger(),
            $regularInterval,
            $retryBaseDelay,
            $maxRetries,
            $current->deliveredStatus(),
            $current->returnedStatus(),
            $current->cancelledStatus(),
            $documentMaxAttempts,
            $documentRetryDelay,
            $current->documentRetentionDays(),
            $current->privacyEvidenceRetentionDays(),
            $current->paymentGatewaysRequiringPayment(),
            $current->productPhysicalFallback(),
            $current->isFittingAllowed(),
            $current->isPartialRefusalAllowed(),
        );
    }

    /**
     * @param array<string,mixed> $form
     */
    private function withRetention(
        ShipmentRuntimeConfiguration $current,
        array $form
    ): ShipmentRuntimeConfiguration {
        $this->exactFormKeys($form, [ 'pdf_retention_days', 'privacy_evidence_retention_days' ]);
        $documentRetentionDays = $this->formInteger($form, 'pdf_retention_days');
        $privacyEvidenceRetentionDays = $this->formInteger($form, 'privacy_evidence_retention_days');
        $this->inRange($documentRetentionDays, 1, 3650, 'pdf_retention_days');
        $this->inRange($privacyEvidenceRetentionDays, 1, 3650, 'privacy_evidence_retention_days');

        return new ShipmentRuntimeConfiguration(
            self::SCHEMA_VERSION,
            $current->createTrigger(),
            $current->regularPollingIntervalSeconds(),
            $current->retryBaseDelaySeconds(),
            $current->maxRetries(),
            $current->deliveredStatus(),
            $current->returnedStatus(),
            $current->cancelledStatus(),
            $current->documentMaxAttempts(),
            $current->documentRetryDelaySeconds(),
            $documentRetentionDays,
            $privacyEvidenceRetentionDays,
            $current->paymentGatewaysRequiringPayment(),
            $current->productPhysicalFallback(),
            $current->isFittingAllowed(),
            $current->isPartialRefusalAllowed(),
        );
    }

    /**
     * @param mixed $value
     * @return array{fitting:bool,particular_items_refuse:bool}
     */
    private function itemServices($value): array
    {
        $services = $this->section($value, 'shipment_runtime.item_services');
        $this->onlyKeys(
            $services,
            [ 'fitting', 'particular_items_refuse' ],
            'shipment_runtime.item_services',
        );
        if (! isset($services['fitting']) || ! is_bool($services['fitting'])) {
            throw new InvalidArgumentException('Item-services fitting value is invalid.');
        }
        if (! isset($services['particular_items_refuse']) || ! is_bool($services['particular_items_refuse'])) {
            throw new InvalidArgumentException('Item-services partial-refusal value is invalid.');
        }

        return [
            'fitting' => $services['fitting'],
            'particular_items_refuse' => $services['particular_items_refuse'],
        ];
    }

    /** @return array<string,string|bool> */
    private static function defaultProductFallback(): array
    {
        return [
            'enabled' => false,
            'weight' => '1',
            'length' => '10',
            'width' => '10',
            'height' => '10',
            'weight_unit' => 'kg',
            'dimension_unit' => 'cm',
        ];
    }

    /**
     * @param mixed $value
     * @return string[]
     */
    private function gatewayList($value): array
    {
        if (! is_array($value) || count($value) > 100) {
            throw new InvalidArgumentException('Payment gateway list is invalid.');
        }
        $gateways = [];
        foreach ($value as $gateway) {
            if (! is_string($gateway) || ! preg_match('/^[a-z0-9_-]{1,191}$/D', $gateway)) {
                throw new InvalidArgumentException('Payment gateway ID is invalid.');
            }
            $gateways[ $gateway ] = true;
        }
        $gateways = array_keys($gateways);
        sort($gateways);

        return $gateways;
    }

    /** @return string[] */
    private function gatewayListFromJson(string $value): array
    {
        $decoded = json_decode($value, true);
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Payment gateway selection is invalid.');
        }

        return $this->gatewayList($decoded);
    }

    /**
     * @param mixed $value
     * @return array<string,string|bool>
     */
    private function productFallback($value): array
    {
        $fallback = $this->section($value, 'shipment_runtime.product_physical_fallback');
        $this->onlyKeys(
            $fallback,
            [ 'enabled', 'weight', 'length', 'width', 'height', 'weight_unit', 'dimension_unit' ],
            'shipment_runtime.product_physical_fallback',
        );
        if (! isset($fallback['enabled']) || ! is_bool($fallback['enabled'])) {
            throw new InvalidArgumentException('Product fallback enabled value is invalid.');
        }
        $weightUnit = $this->requiredMapString($fallback, 'weight_unit');
        $dimensionUnit = $this->requiredMapString($fallback, 'dimension_unit');
        $weightFactors = [
            'g' => [ 1, 1 ],
            'kg' => [ 1000, 1 ],
            'lbs' => [ 45359237, 100000 ],
            'oz' => [ 28349523125, 1000000000 ],
        ];
        $dimensionFactors = [
            'mm' => [ 1, 1 ],
            'cm' => [ 10, 1 ],
            'm' => [ 1000, 1 ],
            'in' => [ 127, 5 ],
            'yd' => [ 4572, 5 ],
        ];
        if (! isset($weightFactors[ $weightUnit ]) || ! isset($dimensionFactors[ $dimensionUnit ])) {
            throw new InvalidArgumentException('Product fallback unit is unsupported.');
        }
        $normalized = [ 'enabled' => $fallback['enabled'] ];
        foreach ([ 'weight' ] as $key) {
            $normalized[ $key ] = $this->boundedDecimal(
                $this->requiredMapString($fallback, $key),
                $weightFactors[ $weightUnit ],
                100000000,
            );
        }
        foreach ([ 'length', 'width', 'height' ] as $key) {
            $normalized[ $key ] = $this->boundedDecimal(
                $this->requiredMapString($fallback, $key),
                $dimensionFactors[ $dimensionUnit ],
                10000000,
            );
        }
        $normalized['weight_unit'] = $weightUnit;
        $normalized['dimension_unit'] = $dimensionUnit;

        return $normalized;
    }

    /** @param array<string,mixed> $values */
    private function requiredMapString(array $values, string $key): string
    {
        if (! isset($values[ $key ]) || ! is_string($values[ $key ])) {
            throw new InvalidArgumentException('Product fallback value is invalid.');
        }

        return $values[ $key ];
    }

    /** @param int[] $factor */
    private function boundedDecimal(string $value, array $factor, int $maximumCanonical): string
    {
        if (! preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,6})?$/D', $value)) {
            throw new InvalidArgumentException('Product fallback measurement is invalid.');
        }
        $parts = explode('.', $value, 2);
        $digits = $parts[0] . ($parts[1] ?? '');
        if (strlen($digits) > 15) {
            throw new InvalidArgumentException('Product fallback measurement is outside its permitted range.');
        }
        $integer = (int) $digits;
        if ($integer > intdiv(PHP_INT_MAX, $factor[0])) {
            throw new InvalidArgumentException('Product fallback measurement is outside its permitted range.');
        }
        $denominator = (10 ** strlen($parts[1] ?? '')) * $factor[1];
        $canonical = intdiv($integer * $factor[0], $denominator);
        if ($canonical < 1 || $canonical > $maximumCanonical) {
            throw new InvalidArgumentException('Product fallback measurement is outside its permitted range.');
        }

        return $value;
    }

    /**
     * @param mixed $value
     * @return array<string,mixed>
     */
    private function section($value, string $path): array
    {
        if (! is_array($value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal validation path is never rendered.
            throw new InvalidArgumentException($path . ' must be an array.');
        }

        return $value;
    }

    /**
     * @param array<string,mixed> $parent
     * @return array<string,mixed>
     */
    private function optionalSection(array $parent, string $key, string $path): array
    {
        if (! array_key_exists($key, $parent)) {
            return [];
        }

        return $this->section($parent[ $key ], $path . '.' . $key);
    }

    /**
     * @param array<string,mixed> $values
     * @param string[]            $allowed
     */
    private function onlyKeys(array $values, array $allowed, string $path): void
    {
        foreach ($values as $key => $_value) {
            if (! is_string($key) || ! in_array($key, $allowed, true)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal validation path is never rendered.
                throw new InvalidArgumentException('Unknown key in ' . $path . '.');
            }
        }
    }

    /**
     * @param array<string,mixed> $values
     */
    private function intValue(array $values, string $key, int $default, string $path): int
    {
        if (! array_key_exists($key, $values)) {
            return $default;
        }
        if (! is_int($values[ $key ])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal validation path is never rendered.
            throw new InvalidArgumentException($path . '.' . $key . ' must be an integer.');
        }

        return $values[ $key ];
    }

    /**
     * @param array<string,mixed> $values
     */
    private function stringValue(array $values, string $key, string $default, string $path): string
    {
        if (! array_key_exists($key, $values)) {
            return $default;
        }
        if (! is_string($values[ $key ])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal validation path is never rendered.
            throw new InvalidArgumentException($path . '.' . $key . ' must be a string.');
        }

        return $values[ $key ];
    }

    /**
     * @param array<string,mixed> $values
     */
    private function statusValue(array $values, string $key, string $default): string
    {
        $value = $this->stringValue($values, $key, $default, 'shipment_runtime.status_mapping');
        if ('no_change' === $value) {
            return $value;
        }
        if (0 === strpos($value, 'wc-')) {
            $value = substr($value, 3);
            if ('no_change' === $value) {
                throw new InvalidArgumentException('A shipment terminal status mapping is invalid.');
            }
        }
        $this->assertTerminalStatus($value);

        return $value;
    }

    private function assertCreateTrigger(string $value): void
    {
        if (! in_array($value, self::CREATE_TRIGGERS, true)) {
            throw new InvalidArgumentException('shipment_runtime.create_trigger is invalid.');
        }
    }

    private function assertTerminalStatus(string $value): void
    {
        if ('no_change' !== $value && ! in_array($value, self::ORDER_STATUSES, true)) {
            throw new InvalidArgumentException('A shipment terminal status mapping is invalid.');
        }
    }

    private function assertNoCycle(
        string $createTrigger,
        string $delivered,
        string $returned,
        string $cancelled
    ): void {
        foreach ([ $delivered, $returned, $cancelled ] as $terminalStatus) {
            if ('no_change' !== $terminalStatus && $terminalStatus === $createTrigger) {
                throw new InvalidArgumentException(
                    'A terminal status mapping cannot equal the shipment create trigger.',
                );
            }
        }
    }

    private function inRange(int $value, int $minimum, int $maximum, string $path): void
    {
        if ($value < $minimum || $value > $maximum) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal validation path is never rendered.
            throw new InvalidArgumentException($path . ' is outside its permitted range.');
        }
    }

    /**
     * @param array<string,mixed> $form
     * @param string[]            $expected
     */
    private function exactFormKeys(array $form, array $expected): void
    {
        $actual = array_keys($form);
        foreach ($actual as $key) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Runtime settings form keys must be strings.');
            }
        }
        sort($actual);
        sort($expected);
        if ($actual !== $expected) {
            throw new InvalidArgumentException('Runtime settings form has an invalid shape.');
        }
    }

    /**
     * @param array<string,mixed> $form
     */
    private function requiredFormString(array $form, string $key): string
    {
        if (! isset($form[ $key ]) || ! is_string($form[ $key ]) || '' === $form[ $key ]) {
            throw new InvalidArgumentException('Runtime settings form value is invalid.');
        }

        return $form[ $key ];
    }

    /**
     * @param array<string,mixed> $form
     */
    private function formInteger(array $form, string $key): int
    {
        $value = $this->requiredFormString($form, $key);
        if (! preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) || 10 < strlen($value)) {
            throw new InvalidArgumentException('Runtime settings integer form value is invalid.');
        }
        $integer = (int) $value;
        if ((string) $integer !== $value) {
            throw new InvalidArgumentException('Runtime settings integer form value is invalid.');
        }

        return $integer;
    }
}
