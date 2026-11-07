<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Secrets;

use LogicException;

/**
 * WordPress option adapter for encrypted envelopes only.
 */
final class WordPressOptionSecretStorage implements SecretStorage
{
    /** @var string */
    private $optionName;

    public function __construct(string $optionName = 'yandex_delivery_secrets')
    {
        $this->optionName = $optionName;
    }

    /**
     * @return array<string, string>
     */
    public function read(): array
    {
        $stored = get_option($this->optionName, []);

        if (! is_array($stored)) {
            return [];
        }

        return array_filter($stored, 'is_string');
    }

    /**
     * @param array<string, string> $encryptedSecrets
     */
    public function write(array $encryptedSecrets): void
    {
        if (! update_option($this->optionName, $encryptedSecrets, false)) {
            throw new LogicException('Encrypted secret storage could not be updated.');
        }
    }
}
