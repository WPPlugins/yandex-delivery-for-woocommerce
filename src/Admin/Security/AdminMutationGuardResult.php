<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Security;

/**
 * Safe outcome of an admin mutation authorization check.
 *
 * The error code and message are deliberately selected from a small, public
 * set. They must be safe to return from an admin endpoint unchanged.
 */
final class AdminMutationGuardResult
{
    /** @var bool */
    private $authorized;

    /** @var string|null */
    private $errorCode;

    /** @var string|null */
    private $errorMessage;

    private function __construct(bool $authorized, ?string $errorCode, ?string $errorMessage)
    {
        $this->authorized    = $authorized;
        $this->errorCode     = $errorCode;
        $this->errorMessage  = $errorMessage;
    }

    public static function allowed(): self
    {
        return new self(true, null, null);
    }

    public static function denied(string $errorCode, string $errorMessage): self
    {
        return new self(false, $errorCode, $errorMessage);
    }

    public function isAuthorized(): bool
    {
        return $this->authorized;
    }

    public function isDenied(): bool
    {
        return ! $this->authorized;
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
     * @return array{code: string, message: string}|null
     */
    public function getError(): ?array
    {
        if ($this->authorized) {
            return null;
        }

        if (null === $this->errorCode || null === $this->errorMessage) {
            return null;
        }

        return [
            'code'    => $this->errorCode,
            'message' => $this->errorMessage,
        ];
    }
}
