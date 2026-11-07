<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress;

/**
 * Result of validating the host environment.
 */
final class CompatibilityResult
{
    /**
     * @var string|null
     */
    private $errorCode;

    /**
     * @var string
     */
    private $currentVersion;

    /**
     * @var string
     */
    private $requiredVersion;

    private function __construct(
        ?string $errorCode,
        string $currentVersion = '',
        string $requiredVersion = ''
    ) {
        $this->errorCode       = $errorCode;
        $this->currentVersion  = $currentVersion;
        $this->requiredVersion = $requiredVersion;
    }

    public static function compatible(): self
    {
        return new self(null);
    }

    public static function incompatible(
        string $errorCode,
        string $currentVersion = '',
        string $requiredVersion = ''
    ): self {
        return new self($errorCode, $currentVersion, $requiredVersion);
    }

    public function isCompatible(): bool
    {
        return null === $this->errorCode;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getCurrentVersion(): string
    {
        return $this->currentVersion;
    }

    public function getRequiredVersion(): string
    {
        return $this->requiredVersion;
    }
}
