<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Connection;

use LogicException;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;

/** Writes a verified connection into the canonical non-secret option. */
final class WordPressOptionConnectionSettingsStore implements ConnectionSettingsStore
{
    /** @var SettingsSchema */
    private $schema;

    public function __construct(SettingsSchema $schema)
    {
        $this->schema = $schema;
    }

    public function save(ConnectionSettings $settings): void
    {
        $stored = get_option(SettingsSchema::OPTION_NAME, []);
        $stored = is_array($stored) ? $stored : [];
        $updated = $this->schema->withVerifiedConnection(
            $stored,
            $settings->contour()->value(),
            $settings->merchantId(),
        );
        if (null !== $settings->mapsBrowserKey()) {
            $updated = $this->schema->withMapsBrowserKey($updated, $settings->mapsBrowserKey());
        }

        if ($updated !== $stored && ! update_option(SettingsSchema::OPTION_NAME, $updated, false)) {
            throw new LogicException('Canonical connection settings could not be saved.');
        }
    }
}
