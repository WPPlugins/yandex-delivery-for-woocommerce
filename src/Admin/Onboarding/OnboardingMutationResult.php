<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Onboarding;

/**
 * Safe public outcome of a wizard mutation.
 */
final class OnboardingMutationResult
{
    /** @var bool */
    private $successful;

    /** @var bool */
    private $changed;

    /** @var string|null */
    private $errorCode;

    /** @var string|null */
    private $errorMessage;

    /** @var array<string, mixed> */
    private $state;

    /**
     * @param array<string, mixed> $state
     */
    private function __construct(
        bool $successful,
        bool $changed,
        ?string $errorCode,
        ?string $errorMessage,
        array $state
    ) {
        $this->successful   = $successful;
        $this->changed      = $changed;
        $this->errorCode    = $errorCode;
        $this->errorMessage = $errorMessage;
        $this->state        = $state;
    }

    /**
     * @param array<string, mixed> $state
     */
    public static function success(bool $changed, array $state): self
    {
        return new self(true, $changed, null, null, $state);
    }

    /**
     * @param array<string, mixed> $state
     */
    public static function denied(string $code, string $message, array $state): self
    {
        return new self(false, false, $code, $message, $state);
    }

    public function isSuccessful(): bool
    {
        return $this->successful;
    }

    public function isDenied(): bool
    {
        return ! $this->successful;
    }

    public function hasChanged(): bool
    {
        return $this->changed;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    /**
     * @return array<string, mixed>
     */
    public function getState(): array
    {
        return $this->state;
    }
}
