<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security\RateLimit;

/** Server-derived identity for public endpoints. */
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

    /** @return array<string, string> One pickup quota per account, guest session or fallback IP, in that order. */
    public function pickupCustomer(): array
    {
        foreach ($this->dimensions() as $dimension => $value) {
            if ('unknown' !== $value) {
                return [ $dimension => $value ];
            }
        }

        throw new RateLimitUnavailable('Pickup search has no customer identity.');
    }

    private function valueOrUnknown(?string $value): string
    {
        $value = trim((string) $value);

        return $value === '' ? 'unknown' : $value;
    }
}
