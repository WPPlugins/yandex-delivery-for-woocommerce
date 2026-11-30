<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database;

use RuntimeException;

/** Installs storage and applies supported additive schema updates. */
final class InitialSchemaInstaller
{
    /** @var InitialSchema */
    private $initialSchema;

    public function __construct(InitialSchema $initialSchema)
    {
        $this->initialSchema = $initialSchema;
    }

    public static function forWordPress(\wpdb $wpdb): self
    {
        if (! function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        return new self(
            new InitialSchema($wpdb, new TableNames($wpdb->prefix)),
        );
    }

    public function install(): void
    {
        $storedVersion = get_option(SchemaVersion::OPTION_NAME, false);
        if (false === $storedVersion) {
            $this->initialSchema->install();
            $this->storeVersion(SchemaVersion::CURRENT);
            return;
        }

        if (
            ! is_int($storedVersion)
            && (! is_string($storedVersion) || 1 !== preg_match('/^[1-9][0-9]*$/D', $storedVersion))
        ) {
            throw new RuntimeException('The Yandex Delivery schema version marker is invalid.');
        }
        $version = (int) $storedVersion;
        if (SchemaVersion::CURRENT === $version) {
            return;
        }
        if (in_array($version, [1, 2], true)) {
            // dbDelta adds columns in place and preserves existing shipment evidence.
            $this->initialSchema->install();
            $this->storeVersion(SchemaVersion::CURRENT);
            return;
        }
        throw new RuntimeException('The installed Yandex Delivery schema version is unsupported.');
    }

    private function storeVersion(int $version): void
    {
        $updated = update_option(SchemaVersion::OPTION_NAME, $version, false);
        if (false === $updated && (int) get_option(SchemaVersion::OPTION_NAME, 0) !== $version) {
            throw new RuntimeException('Unable to persist the Yandex Delivery database schema version.');
        }
    }
}
