<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency;

use RuntimeException;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Ports\RequestCounter;

/** WooCommerce's scheduled cleanup also expires these site-local counter rows. */
final class WooCommerceRequestCounter implements RequestCounter
{
    public function consume(string $key, int $limit, int $expiresAt): bool
    {
        global $wpdb;

        $table = TableNames::validatedIdentifier($wpdb->prefix . 'wc_rate_limits');
        // An older request must never reset a newer window's budget.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Window initialization must be atomic across workers.
        $ready = $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (rate_limit_key, rate_limit_expiry, rate_limit_remaining)
             VALUES (%s, %d, %d)
             ON DUPLICATE KEY UPDATE
                rate_limit_remaining = IF(rate_limit_expiry < %d, %d, rate_limit_remaining),
                rate_limit_expiry = GREATEST(rate_limit_expiry, %d)',
            $table,
            $key,
            $expiresAt,
            $limit,
            $expiresAt,
            $limit,
            $expiresAt,
        ));
        if (false === $ready) {
            throw new RuntimeException('Could not initialize the request counter.');
        }

        // The conditional decrement is the admission decision, including under concurrent requests.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admission depends on the affected row count.
        $consumed = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET rate_limit_remaining = rate_limit_remaining - 1
             WHERE rate_limit_key = %s AND rate_limit_expiry = %d AND rate_limit_remaining > 0',
            $table,
            $key,
            $expiresAt,
        ));
        if (false === $consumed) {
            throw new RuntimeException('Could not update the request counter.');
        }

        return 1 === $consumed;
    }
}
