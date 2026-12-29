<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging;

use Throwable;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputRuntime;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;

/**
 * Writes technical error codes to WooCommerce without accepting raw payloads,
 * exception messages, credentials, customer fields, or other free-form data.
 */
final class WooCommerceErrorLogger implements ErrorLogger
{
    public const SOURCE = 'yandex-delivery';

    private const FILE_LOG_OPERATIONS = [
        'create_handoff', 'automatic_create', 'place_plan', 'create', 'refresh_offer', 'order_pickup',
        'order_pickup_search', 'order_pickup_preview', 'order_pickup_recalculate', 'order_pickup_confirm',
    ];

    private const SAFE_REASON_CODES = [
        'input_rejected', 'invalid_request', 'provider_rejected', 'provider_unavailable',
        'pickup_selection_failed', 'unexpected_failure',
    ];

    /** @var callable|null */
    private $loggerProvider;

    /** @param callable|null $loggerProvider Test seam returning the Woo logger. */
    public function __construct(?callable $loggerProvider = null)
    {
        $this->loggerProvider = $loggerProvider;
    }

    /** @param array<string, mixed> $context */
    public function error(string $code, array $context = []): void
    {
        try {
            $logger = $this->logger();
            if (! is_object($logger) || ! is_callable([ $logger, 'error' ])) {
                return;
            }

            $code = $this->code($code);
            $safe = $this->safeContext($context);
            $message = 'Yandex Delivery technical error: ' . $code;
            // Older WooCommerce file handlers omit the structured context entirely.
            if (
                isset($safe['reason_code'])
                && in_array($safe['operation'] ?? null, self::FILE_LOG_OPERATIONS, true)
            ) {
                $message .= ' operation=' . $safe['operation'] . ' reason_code=' . $safe['reason_code'];
            }
            if (isset($safe['correlation'])) {
                $message .= ' correlation=' . $safe['correlation'];
            }
            call_user_func(
                [ $logger, 'error' ],
                $message,
                array_merge(
                    [
                        'source'     => self::SOURCE,
                        'error_code' => $code,
                    ],
                    $safe,
                ),
            );
        } catch (Throwable $failure) {
            // Logging must never alter checkout, provider, or background behavior.
        }
    }

    /** @return mixed */
    private function logger()
    {
        if (null !== $this->loggerProvider) {
            return call_user_func($this->loggerProvider);
        }
        if (! function_exists('wc_get_logger')) {
            return null;
        }

        return \wc_get_logger();
    }

    private function code(string $code): string
    {
        $code = strtolower(trim($code));

        return 1 === preg_match('/^[a-z0-9][a-z0-9._-]{0,95}$/D', $code) ? $code : 'unknown_error';
    }

    /**
     * The allowlist deliberately excludes request/response bodies and all
     * customer, address, contact, authentication, token, secret, and key data.
     *
     * @param array<string, mixed> $context
     * @return array<string, bool|int|string>
     */
    private function safeContext(array $context): array
    {
        $safe = [];
        foreach ([ 'component', 'operation' ] as $key) {
            $value = $context[ $key ] ?? null;
            if (is_string($value) && 1 === preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $value)) {
                $safe[ $key ] = $value;
            }
        }

        $reason = $context['reason_code'] ?? null;
        if (
            in_array($reason, self::SAFE_REASON_CODES, true)
            || in_array($reason, ShipmentInputRuntime::SAFE_ERROR_CODES, true)
        ) {
            $safe['reason_code'] = $reason;
        }

        $failureType = $context['failure_type'] ?? null;
        if (is_string($failureType) && 1 === preg_match('/^[A-Za-z_\\\\][A-Za-z0-9_\\\\]{0,190}$/D', $failureType)) {
            $safe['failure_type'] = $failureType;
        }
        $failureFile = $context['failure_file'] ?? null;
        if (is_string($failureFile) && 1 === preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,95}\.php$/D', $failureFile)) {
            $safe['failure_file'] = $failureFile;
        }
        foreach ([ 'http_status', 'attempt', 'failure_line' ] as $key) {
            if (isset($context[ $key ]) && is_int($context[ $key ]) && 0 <= $context[ $key ]) {
                $safe[ $key ] = $context[ $key ];
            }
        }
        if (isset($context['retriable']) && is_bool($context['retriable'])) {
            $safe['retriable'] = $context['retriable'];
        }
        if (
            isset($context['leg_count'])
            && is_int($context['leg_count'])
            && 1 <= $context['leg_count']
            && 100 >= $context['leg_count']
        ) {
            $safe['leg_count'] = $context['leg_count'];
        }
        $correlation = $context['correlation'] ?? null;
        if (is_string($correlation) && 1 === preg_match('/^[a-f0-9]{16,64}$/D', $correlation)) {
            $safe['correlation'] = $correlation;
        }

        return $safe;
    }
}
