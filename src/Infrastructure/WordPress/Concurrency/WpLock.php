<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency;

use RuntimeException;
use Throwable;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Ports\Lock;

/**
 * A site-scoped, cross-worker lease backed by the WordPress options table.
 *
 * add_option() is an atomic insert because option_name is unique.  A lease is
 * released only by a conditional delete of the exact owner record, so an old
 * owner cannot delete a lease that was recovered and acquired by another
 * worker.  If the required WordPress database primitive is unavailable, this
 * adapter fails closed rather than turning locking off.
 */
final class WpLock implements Lock
{
    /** @var int */
    private $siteId;

    /** @var callable */
    private $now;

    /** @var callable */
    private $addOption;

    /** @var callable */
    private $getOption;

    /** @var callable */
    private $deleteCache;

    /** @var array<string, array{option: string, record: string}> */
    private $owned = [];

    /**
     * @param callable|null $now         Unix timestamp provider; primarily useful for deterministic tests.
     * @param callable|null $addOption   Atomic option insertion seam.
     * @param callable|null $getOption   Option read seam.
     * @param callable|null $deleteCache WordPress option-cache invalidation seam.
     */
    public function __construct(
        ?int $siteId = null,
        ?callable $now = null,
        ?callable $addOption = null,
        ?callable $getOption = null,
        ?callable $deleteCache = null
    ) {
        $this->siteId     = $siteId === null ? $this->currentSiteId() : $siteId;
        $this->now        = $now === null ? 'time' : $now;
        $this->addOption  = $addOption === null ? 'add_option' : $addOption;
        $this->getOption  = $getOption === null ? 'get_option' : $getOption;
        $this->deleteCache = $deleteCache === null ? 'wp_cache_delete' : $deleteCache;
    }

    public function acquire(string $key, int $ttlSeconds): bool
    {
        if ($key === '' || $ttlSeconds < 1) {
            throw new RuntimeException('A lock key and a positive lease duration are required.');
        }

        $option = $this->optionName($key);
        $record = $this->leaseRecord($ttlSeconds);

        if ($this->addLeaseOption($option, $record)) {
            $this->owned[ $key ] = [ 'option' => $option, 'record' => $record ];
            return true;
        }

        $existing = call_user_func($this->getOption, $option, null);
        if (! is_string($existing) || ! $this->isExpired($existing)) {
            return false;
        }

        // A stale lease may be recovered only with an owner-value conditional
        // delete. A plain delete_option() would permit an old worker to delete a
        // new owner's lease after a race.
        if (1 !== $this->deleteExactRecord($option, $existing)) {
            return false;
        }

        if (! $this->addLeaseOption($option, $record)) {
            return false;
        }

        $this->owned[ $key ] = [ 'option' => $option, 'record' => $record ];
        return true;
    }

    public function release(string $key): void
    {
        if (! isset($this->owned[ $key ])) {
            return;
        }

        $lease = $this->owned[ $key ];
        unset($this->owned[ $key ]);

        $result = $this->deleteExactRecord($lease['option'], $lease['record']);
        if ($result === null) {
            throw new RuntimeException('Could not safely release the WordPress lock lease.');
        }
    }

    private function currentSiteId(): int
    {
        if (function_exists('get_current_blog_id')) {
            return (int) get_current_blog_id();
        }

        return 1;
    }

    private function optionName(string $key): string
    {
        return 'yandex_delivery_lock_v1_' . $this->siteId . '_' . hash('sha256', $key);
    }

    private function leaseRecord(int $ttlSeconds): string
    {
        $now = $this->timestamp();
        if ($now > PHP_INT_MAX - $ttlSeconds) {
            throw new RuntimeException('The lock lease expiry exceeds the supported timestamp range.');
        }

        try {
            $owner = bin2hex(random_bytes(24));
        } catch (Throwable $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable; this does not render output.
            throw new RuntimeException('Could not generate a safe lock owner token.', 0, $exception);
        }

        $record = json_encode(
            [
                'owner'      => $owner,
                'expires_at' => $now + $ttlSeconds,
            ],
        );

        if (! is_string($record)) {
            throw new RuntimeException('Could not encode the lock lease record.');
        }

        return $record;
    }

    private function isExpired(string $record): bool
    {
        $lease = json_decode($record, true);

        // Malformed records are deliberately treated as live. Recovering them
        // would risk deleting data whose ownership cannot be established.
        if (
            ! is_array($lease)
            || ! isset($lease['owner'], $lease['expires_at'])
            || ! is_string($lease['owner'])
            || ! is_int($lease['expires_at'])
        ) {
            return false;
        }

        return $lease['expires_at'] < $this->timestamp();
    }

    /**
     * @return int|null 1 when deleted, 0 when a different owner has the name,
     *                  null when the conditional operation could not run.
     */
    private function deleteExactRecord(string $option, string $record): ?int
    {
        global $wpdb;

        if (
            ! is_object($wpdb)
            || ! isset($wpdb->options)
            || ! is_string($wpdb->options)
            || ! method_exists($wpdb, 'prepare')
            || ! method_exists($wpdb, 'query')
        ) {
            return null;
        }

        $result = $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE option_name = %s AND option_value = %s",
            TableNames::validatedIdentifier($wpdb->options),
            $option,
            $record,
        ));
        if (1 === (int) $result) {
            // The row was deleted outside delete_option() to retain the ownership
            // predicate, so perform the cache invalidation that delete_option()
            // would otherwise provide. Both keys matter with persistent caches and
            // when an installation changes an option's autoload behavior.
            call_user_func($this->deleteCache, $option, 'options');
            call_user_func($this->deleteCache, 'alloptions', 'options');
        }

        return $result === false ? null : (int) $result;
    }

    private function timestamp(): int
    {
        $timestamp = call_user_func($this->now);
        if (! is_int($timestamp) || $timestamp < 0) {
            throw new RuntimeException('The lock clock returned an invalid timestamp.');
        }

        return $timestamp;
    }

    /** @phpstan-impure */
    private function addLeaseOption(string $option, string $record): bool
    {
        return (bool) call_user_func($this->addOption, $option, $record, '', 'no');
    }
}
