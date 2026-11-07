<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Secrets;

use InvalidArgumentException;

/**
 * Password-field presenter for a credential held by SecretStore.
 *
 * Its rendered HTML intentionally contains only an empty input and a mask. A
 * blank submission means "keep the existing secret"; the mask itself is also
 * ignored so it can never become a stored credential.
 */
final class AdminSecretField
{
    public const MASK = '••••••••';

    /** @var SecretStore */
    private $secrets;

    /** @var string */
    private $name;

    public function __construct(SecretStore $secrets, string $name)
    {
        if (! preg_match('/^[a-z][a-z0-9_.-]*$/', $name)) {
            throw new InvalidArgumentException('Secret field name is invalid.');
        }

        $this->secrets = $secrets;
        $this->name = $name;
    }

    /**
     * Render an input that is safe to include in an admin page or its DOM.
     */
    public function render(): string
    {
        $escapedName = htmlspecialchars($this->name, ENT_QUOTES, 'UTF-8');
        $hint = $this->secrets->has($this->name) ? self::MASK : '';

        return sprintf(
            '<input type="password" name="%s" value="" placeholder="%s" autocomplete="new-password" />',
            $escapedName,
            $hint,
        );
    }

    /**
     * @param mixed $submittedValue
     * @return bool True only when a new secret was persisted.
     */
    public function acceptSubmission($submittedValue): bool
    {
        if (! is_string($submittedValue) || '' === $submittedValue || self::MASK === $submittedValue) {
            return false;
        }

        $this->secrets->replace($this->name, $submittedValue);

        return true;
    }
}
