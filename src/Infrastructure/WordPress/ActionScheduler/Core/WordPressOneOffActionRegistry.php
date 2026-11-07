<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\ActionScheduler\Core;

use RuntimeException;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;

/**
 * The identity row is immutable-addressed and every transition matches the
 * complete previous value. The site gate is a distinct per-site fencing row.
 */
final class WordPressOneOffActionRegistry implements OneOffActionRegistry
{
    public const OPTION_PREFIX = 'ydwc_as_owned_v2_';
    private const GATE_PREFIX = 'ydwc_as_lifecycle_v2_';
    private const VERSION = 2;
    /** @var \wpdb */ private $wpdb;
    /** @var int */ private $siteId;

    public function __construct(\wpdb $wpdb, ?int $siteId = null)
    {
        $this->wpdb = $wpdb;
        $this->siteId = null === $siteId ? (int) get_current_blog_id() : $siteId;
    }

    public function activate(): int
    {
        $gate = $this->readGate();
        if (null === $gate) {
            $this->insertGate(1, true);
            return 1;
        }
        if ($gate['active']) {
            return $gate['generation'];
        }
        $next = [ 'generation' => $gate['generation'] + 1, 'active' => true ];
        if (! $this->cas($this->gateName(), $gate['raw'], serialize($next))) {
            return $this->activate();
        }
        return $next['generation'];
    }

    public function getActiveGeneration(): ?int
    {
        $gate = $this->readGate();
        return null !== $gate && $gate['active'] ? $gate['generation'] : null;
    }

    public function isActiveGeneration(int $generation): bool
    {
        $gate = $this->readGate();
        return null !== $gate && $gate['active'] && $generation === $gate['generation'];
    }

    public function deactivate(): int
    {
        $gate = $this->readGate();
        if (null === $gate) {
            $this->insertGate(1, false);
            return 1;
        }
        if (! $gate['active']) {
            return $gate['generation'];
        }
        $next = [ 'generation' => $gate['generation'] + 1, 'active' => false ];
        if (! $this->cas($this->gateName(), $gate['raw'], serialize($next))) {
            return $this->deactivate();
        }
        return $next['generation'];
    }

    public function claim(
        string $hook,
        array $arguments,
        string $group,
        int $generation,
        int $leaseUntil
    ): OneOffActionRecord {
        $key = $this->identityName($hook, $arguments, $group);
        $owner = bin2hex(random_bytes(16));
        $raw = $this->encode(
            $hook,
            $arguments,
            $group,
            OneOffActionRecord::STATE_PENDING,
            $owner,
            $generation,
            $leaseUntil,
            0,
        );
        $inserted = $this->insert($key, $raw);
        if (1 === $inserted) {
            return new OneOffActionRecord(
                $key,
                $raw,
                $hook,
                $arguments,
                $group,
                OneOffActionRecord::STATE_PENDING,
                $owner,
                $generation,
                $leaseUntil,
                0,
                true,
            );
        }
        if (0 !== $inserted) {
            throw new RuntimeException('Unable to atomically claim the Action Scheduler identity.');
        }
        $existing = $this->read($key);
        if (
            null === $existing
            || $existing->getHook() !== $hook
            || $existing->getGroup() !== $group
            || $existing->getArguments() !== $arguments
        ) {
            throw new RuntimeException('Action Scheduler ownership collision or malformed record.');
        }
        return $existing;
    }

    public function find(string $hook, array $arguments, string $group): ?OneOffActionRecord
    {
        return $this->read($this->identityName($hook, $arguments, $group));
    }

    public function markScheduled(OneOffActionRecord $record, int $actionId): bool
    {
        if (! $record->isClaimed() || OneOffActionRecord::STATE_PENDING !== $record->getState()) {
            return false;
        }
        $next = $this->encode(
            $record->getHook(),
            $record->getArguments(),
            $record->getGroup(),
            OneOffActionRecord::STATE_SCHEDULED,
            $record->getOwner(),
            $record->getGeneration(),
            0,
            $actionId,
        );
        return $this->cas($record->getKey(), $record->getRawValue(), $next);
    }

    public function recordCancellationAction(OneOffActionRecord $record, int $actionId): ?OneOffActionRecord
    {
        $current = $this->read($record->getKey());
        if (
            null === $current
            || OneOffActionRecord::STATE_CANCEL_REQUESTED !== $current->getState()
            || $current->getOwner() !== $record->getOwner()
            || $current->getGeneration() !== $record->getGeneration()
            || $current->getActionId() > 0
        ) {
            return null;
        }
        $next = $this->encode(
            $current->getHook(),
            $current->getArguments(),
            $current->getGroup(),
            OneOffActionRecord::STATE_CANCEL_REQUESTED,
            $current->getOwner(),
            $current->getGeneration(),
            0,
            $actionId,
        );
        if (! $this->cas($current->getKey(), $current->getRawValue(), $next)) {
            return null;
        }
        return new OneOffActionRecord(
            $current->getKey(),
            $next,
            $current->getHook(),
            $current->getArguments(),
            $current->getGroup(),
            OneOffActionRecord::STATE_CANCEL_REQUESTED,
            $current->getOwner(),
            $current->getGeneration(),
            0,
            $actionId,
            false,
        );
    }

    public function requestCancellation(OneOffActionRecord $record): ?OneOffActionRecord
    {
        if (OneOffActionRecord::STATE_CANCEL_REQUESTED === $record->getState()) {
            return $record;
        }
        $next = $this->encode(
            $record->getHook(),
            $record->getArguments(),
            $record->getGroup(),
            OneOffActionRecord::STATE_CANCEL_REQUESTED,
            $record->getOwner(),
            $record->getGeneration(),
            0,
            $record->getActionId(),
        );
        if (! $this->cas($record->getKey(), $record->getRawValue(), $next)) {
            return null;
        }
        return new OneOffActionRecord(
            $record->getKey(),
            $next,
            $record->getHook(),
            $record->getArguments(),
            $record->getGroup(),
            OneOffActionRecord::STATE_CANCEL_REQUESTED,
            $record->getOwner(),
            $record->getGeneration(),
            0,
            $record->getActionId(),
            false,
        );
    }

    public function delete(OneOffActionRecord $record): bool
    {
        return $this->deleteCas($record->getKey(), $record->getRawValue());
    }
    public function all(): array
    {
        $wpdb = $this->wpdb;
        $like = str_replace([ '\\', '%', '_' ], [ '\\\\', '\\%', '\\_' ], self::OPTION_PREFIX) . '%';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM %i WHERE option_name LIKE %s",
            TableNames::validatedIdentifier($wpdb->options),
            $like,
        ), ARRAY_A);
        $records = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $r = $this->decode((string) $row['option_name'], (string) $row['option_value']);
            if (null === $r) {
                throw new RuntimeException('Malformed Action Scheduler ownership record.');
            } $records[] = $r;
        } return $records;
    }

    /** @param array<int|string, mixed> $arguments */
    private function identityName(string $hook, array $arguments, string $group): string
    {
        return self::OPTION_PREFIX . hash(
            'sha256',
            serialize([ 'site' => $this->siteId, 'group' => $group, 'hook' => $hook, 'arguments' => $arguments ]),
        );
    }
    private function gateName(): string
    {
        return self::GATE_PREFIX . $this->siteId;
    }
    /** @param array<int|string, mixed> $arguments */
    private function encode(
        string $hook,
        array $arguments,
        string $group,
        string $state,
        string $owner,
        int $generation,
        int $leaseUntil,
        int $actionId
    ): string {
        return serialize(
            [
                'version' => self::VERSION,
                'hook' => $hook,
                'arguments' => $arguments,
                'group' => $group,
                'state' => $state,
                'owner' => $owner,
                'generation' => $generation,
                'lease_until' => $leaseUntil,
                'action_id' => $actionId,
            ],
        );
    }
    private function decode(string $key, string $raw): ?OneOffActionRecord
    {
        $d = @unserialize($raw, [ 'allowed_classes' => false ]);
        if (
            ! is_array($d)
            || self::VERSION !== ($d['version'] ?? null)
            || ! is_string($d['hook'] ?? null)
            || ! is_array($d['arguments'] ?? null)
            || ! is_string($d['group'] ?? null)
            || ! in_array(
                $d['state'] ?? null,
                [
                    OneOffActionRecord::STATE_PENDING,
                    OneOffActionRecord::STATE_SCHEDULED,
                    OneOffActionRecord::STATE_CANCEL_REQUESTED,
                ],
                true,
            )
            || ! is_string($d['owner'] ?? null)
            || ! is_int($d['generation'] ?? null)
            || ! is_int($d['lease_until'] ?? null)
            || ! is_int($d['action_id'] ?? null)
            || $key !== $this->identityName($d['hook'], $d['arguments'], $d['group'])
        ) {
            return null;
        } return new OneOffActionRecord(
            $key,
            $raw,
            $d['hook'],
            $d['arguments'],
            $d['group'],
            $d['state'],
            $d['owner'],
            $d['generation'],
            $d['lease_until'],
            $d['action_id'],
            false,
        );
    }
    private function read(string $key): ?OneOffActionRecord
    {
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT option_name, option_value FROM %i WHERE option_name = %s",
            TableNames::validatedIdentifier($wpdb->options),
            $key,
        ), ARRAY_A);
        return is_array($row) ? $this->decode((string) $row['option_name'], (string) $row['option_value']) : null;
    }
    /** @return array{generation:int,active:bool,raw:string}|null */ private function readGate(): ?array
    {
        $wpdb = $this->wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT option_value FROM %i WHERE option_name = %s",
            TableNames::validatedIdentifier($wpdb->options),
            $this->gateName(),
        ), ARRAY_A);
        if (! is_array($row)) {
            return null;
        } $raw = (string) $row['option_value'];
        $v = @unserialize($raw, [ 'allowed_classes' => false ]);
        return is_array($v) && is_int($v['generation'] ?? null) && is_bool($v['active'] ?? null) ? [
            'generation' => $v['generation'],
            'active' => $v['active'],
            'raw' => $raw,
        ] : null;
    }
    private function insertGate(int $generation, bool $active): void
    {
        if (1 !== $this->insert($this->gateName(), serialize([ 'generation' => $generation, 'active' => $active ]))) {
            $this->readGate();
        }
    }
    private function insert(string $key, string $raw): int
    {
        $wpdb = $this->wpdb;
        $r = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            TableNames::validatedIdentifier($wpdb->options),
            $key,
            $raw,
        ));
        $this->invalidate($key);
        return (int) $r;
    }
    private function cas(string $key, string $previous, string $next): bool
    {
        $wpdb = $this->wpdb;
        $r = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s",
            TableNames::validatedIdentifier($wpdb->options),
            $next,
            $key,
            $previous,
        ));
        $this->invalidate($key);
        return 1 === $r;
    }
    private function deleteCas(string $key, string $raw): bool
    {
        $wpdb = $this->wpdb;
        $r = $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE option_name = %s AND option_value = %s",
            TableNames::validatedIdentifier($wpdb->options),
            $key,
            $raw,
        ));
        $this->invalidate($key);
        return 1 === $r;
    }
    private function invalidate(string $key): void
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($key, 'options');
        }
    }
}
