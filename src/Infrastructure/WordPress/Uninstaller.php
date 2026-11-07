<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress;

use RuntimeException;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package\InternalShippingItemMeta;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\SchemaVersion;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Privacy\PrivacyRegistrar;

/**
 * Cancels plugin schedules and removes only plugin-owned storage after opt-in.
 */
final class Uninstaller
{
    public const DELETE_DATA_OPTION = UninstallOwnedData::DELETE_DATA_OPTION;
    public const DELETE_DATA_VALUE  = 'yes';

    /** @var \wpdb */
    private $wpdb;

    /** @var TableNames */
    private $tableNames;

    /** @var callable(string):mixed */
    private $clearScheduledHook;

    /** @var callable(string, array<mixed>, string):void */
    private $cancelActionSchedulerGroup;

    /** @var callable(string|int, string):mixed */
    private $deleteCache;

    /** @var callable(string):bool */
    private $deleteOption;

    /**
     * Optional callables are narrow test seams. Production construction uses
     * the native WordPress and WooCommerce functions below.
     *
     * @param callable(string):mixed|null                       $clearScheduledHook
     * @param callable(string, array<mixed>, string):void|null $cancelActionSchedulerGroup
     * @param callable(string|int, string):mixed|null           $deleteCache
     * @param callable(string):bool|null                        $deleteOption
     */
    public function __construct(
        \wpdb $wpdb,
        TableNames $tableNames,
        ?callable $clearScheduledHook = null,
        ?callable $cancelActionSchedulerGroup = null,
        ?callable $deleteCache = null,
        ?callable $deleteOption = null
    ) {
        $this->wpdb                       = $wpdb;
        $this->tableNames                 = $tableNames;
        $this->clearScheduledHook         = $clearScheduledHook ?? static function (string $hook) {
            if (! function_exists('wp_clear_scheduled_hook')) {
                throw new RuntimeException('WordPress cron cancellation is unavailable.');
            }

            return wp_clear_scheduled_hook($hook);
        };
        $this->cancelActionSchedulerGroup = $cancelActionSchedulerGroup ?? static function (
            string $hook,
            array $arguments,
            string $group
        ) use ($wpdb): void {
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions($hook, $arguments, $group);

                return;
            }

            self::cancelActionSchedulerGroupInDatabase($wpdb, $group);
        };
        $this->deleteCache = $deleteCache ?? static function ($key, string $group) {
            if (! function_exists('wp_cache_delete')) {
                throw new RuntimeException('WordPress cache invalidation is unavailable.');
            }

            return wp_cache_delete($key, $group);
        };
        $this->deleteOption = $deleteOption ?? static function (string $optionName): bool {
            return delete_option($optionName);
        };
    }

    public static function forWordPress(\wpdb $wpdb): self
    {
        return new self($wpdb, new TableNames($wpdb->prefix));
    }

    public function run(): void
    {
        $this->cancelSchedules();

        if (self::DELETE_DATA_VALUE !== get_option(self::DELETE_DATA_OPTION, '')) {
            return;
        }

        $this->dropTables();
        $this->deleteOptionsMatching(
            array_merge(
                UninstallOwnedData::dynamicOptionPatterns(),
                UninstallOwnedData::transientOptionPatterns(),
            ),
        );
        $this->deleteShippingItemMeta();

        foreach (UninstallOwnedData::staticOptionNames() as $optionName) {
            $this->deleteOwnedOption($optionName);
        }
    }

    private function cancelSchedules(): void
    {
        $result = call_user_func($this->clearScheduledHook, PrivacyRegistrar::CRON_HOOK);
        if (false === $result || (function_exists('is_wp_error') && is_wp_error($result))) {
            throw new RuntimeException('Unable to cancel the Yandex Delivery privacy schedule.');
        }

        call_user_func(
            $this->cancelActionSchedulerGroup,
            '',
            [],
            UninstallOwnedData::ACTION_SCHEDULER_GROUP,
        );
    }

    private function dropTables(): void
    {
        $wpdb = $this->wpdb;
        foreach (array_reverse($this->tableNames->all()) as $tableName) {
            $result = $wpdb->query($wpdb->prepare(
                'DROP TABLE IF EXISTS %i',
                TableNames::validatedIdentifier($tableName),
            ));
            if (false === $result || '' !== (string) $wpdb->last_error) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error is surfaced to the uninstall runner, not rendered.
                throw new RuntimeException(sprintf('Unable to remove plugin table: %1$s', $this->lastDatabaseError()));
            }
        }
    }

    /** @param string[] $patterns */
    private function deleteOptionsMatching(array $patterns): void
    {
        $wpdb = $this->wpdb;
        $optionsTable = $wpdb->prefix . 'options';

        foreach ($patterns as $pattern) {
            $like = $this->sqlLikePattern($pattern);
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT option_name FROM %i WHERE option_name LIKE %s",
                TableNames::validatedIdentifier($optionsTable),
                $like,
            ), ARRAY_A);
            if (null === $rows || '' !== (string) $wpdb->last_error) {
                $error = $this->lastDatabaseError();
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error is surfaced to the uninstall runner, not rendered.
                throw new RuntimeException(sprintf('Unable to enumerate plugin options: %1$s', $error));
            }

            foreach ($rows as $row) {
                $optionName = isset($row['option_name']) ? (string) $row['option_name'] : '';
                if ('' !== $optionName && $this->matchesOwnedPattern($optionName, $pattern)) {
                    $this->deleteOwnedOption($optionName);
                }
            }
        }
    }

    private function deleteShippingItemMeta(): void
    {
        $wpdb = $this->wpdb;
        $itemMetaTable = $wpdb->prefix . 'woocommerce_order_itemmeta';
        $itemsTable    = $wpdb->prefix . 'woocommerce_order_items';
        $keys          = InternalShippingItemMeta::keys();
        $arguments     = array_merge([ 'shipping' ], $keys);

        $affectedItems = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT meta.order_item_id, items.order_id FROM %i meta "
                . "INNER JOIN %i items ON items.order_item_id = meta.order_item_id "
                . "WHERE items.order_item_type = %s AND meta.meta_key IN ("
                . implode(', ', array_fill(0, count($keys), '%s')) . ")",
            array_merge([
                TableNames::validatedIdentifier($itemMetaTable),
                TableNames::validatedIdentifier($itemsTable),
            ], $arguments),
        ), ARRAY_A);
        if (null === $affectedItems || '' !== (string) $wpdb->last_error) {
            $error = $this->lastDatabaseError();
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error is surfaced to the uninstall runner, not rendered.
            throw new RuntimeException(sprintf('Unable to enumerate plugin shipping metadata: %1$s', $error));
        }
        if ([] === $affectedItems) {
            return;
        }

        $affectedRows = $wpdb->query($wpdb->prepare(
            "DELETE meta FROM %i meta "
                . "INNER JOIN %i items ON items.order_item_id = meta.order_item_id "
                . "WHERE items.order_item_type = %s AND meta.meta_key IN ("
                . implode(', ', array_fill(0, count($keys), '%s')) . ")",
            array_merge([
                TableNames::validatedIdentifier($itemMetaTable),
                TableNames::validatedIdentifier($itemsTable),
            ], $arguments),
        ));
        if (false === $affectedRows) {
            $error = $this->lastDatabaseError();
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error is surfaced to the uninstall runner, not rendered.
            throw new RuntimeException(sprintf('Unable to remove plugin shipping metadata: %1$s', $error));
        }

        foreach ($affectedItems as $item) {
            $itemId  = isset($item['order_item_id']) ? (int) $item['order_item_id'] : 0;
            $orderId = isset($item['order_id']) ? (int) $item['order_id'] : 0;
            if (0 < $itemId) {
                call_user_func($this->deleteCache, 'item-' . $itemId, 'order-items');
                call_user_func($this->deleteCache, $itemId, 'order_item_meta');
            }
            if (0 < $orderId) {
                call_user_func($this->deleteCache, 'order-items-' . $orderId, 'orders');
            }
        }
    }

    private function deleteOwnedOption(string $optionName): void
    {
        $absent = new \stdClass();
        if ($absent === get_option($optionName, $absent)) {
            return;
        }

        $deleted = call_user_func($this->deleteOption, $optionName);
        if (false === $deleted && $absent !== get_option($optionName, $absent)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exact owned option name is surfaced to the uninstall runner, not rendered.
            throw new RuntimeException(sprintf('Unable to remove plugin option: %1$s', $optionName));
        }
    }

    private function sqlLikePattern(string $pattern): string
    {
        $parts = explode('%', $pattern);
        if (2 !== count($parts)) {
            throw new RuntimeException('Owned option patterns must contain one wildcard.');
        }

        return $this->escapeLike($parts[0]) . '%' . $this->escapeLike($parts[1]);
    }

    private function matchesOwnedPattern(string $optionName, string $pattern): bool
    {
        $parts = explode('%', $pattern);
        if (2 !== count($parts)) {
            return false;
        }

        return 1 === preg_match(
            '/^' . preg_quote($parts[0], '/') . '.+' . preg_quote($parts[1], '/') . '$/D',
            $optionName,
        );
    }

    private function escapeLike(string $literal): string
    {
        if (method_exists($this->wpdb, 'esc_like')) {
            return $this->wpdb->esc_like($literal);
        }

        return addcslashes($literal, '_%\\');
    }

    private function lastDatabaseError(): string
    {
        $error = (string) $this->wpdb->last_error;

        return '' !== $error ? $error : 'unknown database error';
    }

    private static function cancelActionSchedulerGroupInDatabase(\wpdb $wpdb, string $group): void
    {
        $actionsTable = $wpdb->prefix . 'actionscheduler_actions';
        $groupsTable  = $wpdb->prefix . 'actionscheduler_groups';
        // This mirrors the pending-to-canceled transition in the WooCommerce 7.3
        // DBStore when its public API is unavailable because WooCommerce is inactive.
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE %i actions INNER JOIN %i action_groups "
                . 'ON action_groups.group_id = actions.group_id SET actions.status = %s '
                . 'WHERE action_groups.slug = %s AND actions.status = %s',
            TableNames::validatedIdentifier($actionsTable),
            TableNames::validatedIdentifier($groupsTable),
            'canceled',
            $group,
            'pending',
        ));
        if (false === $result || '' !== (string) $wpdb->last_error) {
            $error = '' !== (string) $wpdb->last_error ? (string) $wpdb->last_error : 'unknown database error';

            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error is surfaced to the uninstall runner, not rendered.
            throw new RuntimeException(sprintf('Unable to cancel plugin Action Scheduler actions: %1$s', $error));
        }
    }
}
