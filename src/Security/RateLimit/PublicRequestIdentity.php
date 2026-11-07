<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security\RateLimit;

/**
 * Stable caller dimensions for public endpoints. Missing values deliberately
 * collapse to shared buckets instead of omitting a limiter dimension.
 */
final class PublicRequestIdentity
{
    /** @var string */
    private $accountId;

    /** @var string */
    private $sessionId;

    /** @var string */
    private $ipAddress;

    public function __construct(?string $accountId, ?string $sessionId, ?string $ipAddress)
    {
        $this->accountId = $this->valueOrUnknown($accountId);
        $this->sessionId = $this->valueOrUnknown($sessionId);
        $this->ipAddress = $this->valueOrUnknown($ipAddress);
    }

    /** @return array<string, string> */
    public function dimensions(): array
    {
        return [
            'account' => $this->accountId,
            'session' => $this->sessionId,
            'ip'      => $this->ipAddress,
        ];
    }

    private function valueOrUnknown(?string $value): string
    {
        $value = trim((string) $value);

        return $value === '' ? 'unknown' : $value;
    }
}
