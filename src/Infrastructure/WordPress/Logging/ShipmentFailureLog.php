<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging;

use Throwable;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputException;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;

final class ShipmentFailureLog
{
    /** @param array<string,mixed> $context */
    public static function write(
        ?ErrorLogger $logger,
        string $code,
        string $operation,
        Throwable $failure,
        ?ShipmentKey $key = null,
        array $context = []
    ): void {
        if (null === $logger) {
            return;
        }
        try {
            if ($failure instanceof ShipmentInputException) {
                $context['reason_code'] = $failure->logReason();
            }
            if (null !== $key) {
                $context['correlation'] = substr(hash('sha256', $key->toKey()), 0, 32);
            }
            $logger->error($code, [
                'component' => explode('.', $code, 2)[0],
                'operation' => $operation,
                'failure_type' => get_class($failure),
            ] + $context);
        } catch (Throwable $ignored) {
            // Diagnostics must not change the result of a shipment action.
        }
    }
}
