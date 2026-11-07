<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency;

use RuntimeException;

/**
 * Generic site-scoped lock backed by MySQL connection-owned advisory locks.
 *
 * GET_LOCK ownership persists for the callback regardless of its duration and
 * MySQL releases it automatically when the owning database connection dies.
 * A process-local registry supplements (but does not replace) the shared DB
 * primitive to reject MySQL's same-session reentrant acquisition behavior.
 * MySQL's CONNECTION_ID(), returned by the same statement as each lock
 * operation, is the sole session identity; wpdb and dbh object identities are
 * deliberately never used because wpdb may reconnect transparently.
 */
final class WpAdvisoryLock implements SharedCallbackLock
{
    /** @var \wpdb */
    private $database;

    /** @var int */
    private $siteId;

    /** @var int */
    private $waitSeconds;

    /** @var array<string, array{connection_id: string, owner: string}> */
    private $owned = [];

    /** @var array<string, array<string, string>> connection => lock name => owner token */
    private static $heldByConnection = [];

    /**
     * @param object|null $database A wpdb-compatible connection.
     */
    public function __construct($database = null, ?int $siteId = null, int $waitSeconds = 0)
    {
        if ($database === null) {
            global $wpdb;
            $database = $wpdb;
        }

        if (! is_object($database) || ! method_exists($database, 'prepare') || ! method_exists($database, 'get_row')) {
            throw new RuntimeException('WordPress database advisory-lock support is unavailable.');
        }
        /** @var \wpdb $database */
        if (0 > $waitSeconds || 30 < $waitSeconds) {
            throw new RuntimeException('Advisory lock wait must be between zero and 30 seconds.');
        }

        $this->database    = $database;
        $this->siteId      = $siteId === null ? $this->currentSiteId() : $siteId;
        $this->waitSeconds = $waitSeconds;
    }

    public function acquire(string $key): bool
    {
        if ($key === '') {
            throw new RuntimeException('An advisory lock key is required.');
        }

        $name  = $this->lockName($key);
        $owner = bin2hex(random_bytes(24));
        $row   = $this->acquireRow($name);
        if ($row['lock_result'] === '0') {
            return false;
        }

        if ($row['lock_result'] !== '1') {
            throw new RuntimeException(
                'MySQL advisory-lock acquisition failed; refusing to bypass concurrency limiting.',
            );
        }

        $connectionId = $row['connection_id'];
        if (isset(self::$heldByConnection[ $connectionId ][ $name ])) {
            // GET_LOCK is recursive within one MySQL session. Balance exactly the
            // acquisition just made, retain the original owner, and deny the caller.
            $this->releaseRow($name, $connectionId);
            return false;
        }

        // Successful acquisition proves no other live session owns this name.
        // Entries for another connection are therefore reconnect/crash residue
        // and can be replaced only now, after the compound DB result proved it.
        $this->removeStaleRegistryOwners($name);

        $this->owned[ $name ] = [ 'connection_id' => $connectionId, 'owner' => $owner ];
        self::$heldByConnection[ $connectionId ][ $name ] = $owner;

        return true;
    }

    public function release(string $key): void
    {
        $name = $this->lockName($key);
        if (! isset($this->owned[ $name ])) {
            return;
        }

        $ownership   = $this->owned[ $name ];
        $connectionId = $ownership['connection_id'];
        $this->releaseRow($name, $connectionId);
        $this->forgetOwnership($name, $connectionId);
    }

    private function currentSiteId(): int
    {
        if (function_exists('get_current_blog_id')) {
            return (int) get_current_blog_id();
        }

        return 1;
    }

    private function lockName(string $key): string
    {
        // MySQL lock names are limited to 64 characters. Site identity is part of
        // the digest, keeping arbitrary business keys bounded and site-scoped.
        return 'ydwc:' . substr(hash('sha256', $this->siteId . "\0" . $key), 0, 59);
    }

    /** @return array{connection_id: string, lock_result: string} */
    private function acquireRow(string $name): array
    {
        $wpdb = $this->database;
        return $this->validatedRow($wpdb->get_row($wpdb->prepare(
            'SELECT GET_LOCK(%s, %d) AS lock_result, CONNECTION_ID() AS connection_id',
            $name,
            $this->waitSeconds,
        ), 'ARRAY_A'));
    }

    private function releaseRow(string $name, string $ownerConnectionId): void
    {
        // The IF prevents RELEASE_LOCK from touching a lock owned on a new
        // session if wpdb reconnected between acquire and release.
        $wpdb = $this->database;
        $row = $this->validatedRow($wpdb->get_row($wpdb->prepare(
            "SELECT CONNECTION_ID() AS connection_id, IF(CONNECTION_ID() = %s, RELEASE_LOCK(%s), '-1') AS lock_result",
            $ownerConnectionId,
            $name,
        ), 'ARRAY_A'), true);

        if ($row['connection_id'] !== $ownerConnectionId) {
            if ($row['lock_result'] !== '-1') {
                throw new RuntimeException('MySQL advisory-lock release returned an invalid reconnect result.');
            }

            // The old session is gone; MySQL released its locks on disconnect. The
            // conditional query deliberately did not release anything on the new one.
            $this->forgetOwnership($name, $ownerConnectionId);
            return;
        }

        if ($row['lock_result'] !== '1') {
            throw new RuntimeException('MySQL advisory-lock release failed.');
        }
    }

    /**
     * @param mixed $row
     * @return array{connection_id: string, lock_result: string}
     */
    private function validatedRow($row, bool $allowReconnectSentinel = false): array
    {
        if (! is_array($row) || ! isset($row['connection_id'], $row['lock_result'])) {
            throw new RuntimeException('MySQL advisory-lock query returned a malformed result.');
        }

        $connectionId = (string) $row['connection_id'];
        $lockResult   = (string) $row['lock_result'];
        $validResults = $allowReconnectSentinel ? [ '0', '1', '-1' ] : [ '0', '1' ];
        if (! preg_match('/^[1-9][0-9]*$/', $connectionId) || ! in_array($lockResult, $validResults, true)) {
            throw new RuntimeException('MySQL advisory-lock query returned a malformed result.');
        }

        return [ 'connection_id' => $connectionId, 'lock_result' => $lockResult ];
    }

    private function removeStaleRegistryOwners(string $name): void
    {
        foreach (self::$heldByConnection as $connectionId => $locks) {
            if (isset($locks[ $name ])) {
                unset(self::$heldByConnection[ $connectionId ][ $name ]);
                if (self::$heldByConnection[ $connectionId ] === []) {
                    unset(self::$heldByConnection[ $connectionId ]);
                }
            }
        }
    }

    private function forgetOwnership(string $name, string $connectionId): void
    {
        unset($this->owned[ $name ], self::$heldByConnection[ $connectionId ][ $name ]);
        if (isset(self::$heldByConnection[ $connectionId ]) && self::$heldByConnection[ $connectionId ] === []) {
            unset(self::$heldByConnection[ $connectionId ]);
        }
    }
}
