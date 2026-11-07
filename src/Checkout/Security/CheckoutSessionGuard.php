<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Security;

use InvalidArgumentException;

/**
 * Produces checkout bindings from WooCommerce-established state only.
 */
final class CheckoutSessionGuard
{
    private const BINDING_HASH_VERSION = 'v1';

    /** @var CheckoutTrustSource */
    private $trustSource;

    /** @var string */
    private $siteSecret;

    public function __construct(CheckoutTrustSource $trustSource, string $siteSecret)
    {
        if ('' === $siteSecret) {
            throw new InvalidArgumentException('A site secret is required to bind checkout state.');
        }

        $this->trustSource = $trustSource;
        $this->siteSecret  = $siteSecret;
    }

    public function guardClassic(): GuardedCheckoutContext
    {
        $state = $this->trustSource->getClassicCheckoutState();
        if (null === $state) {
            throw new CheckoutTrustException('The active checkout session cannot be trusted.');
        }

        return $this->guard($state, 'classic');
    }

    public function guardStoreApi(?string $cartToken, ?string $nonce): GuardedCheckoutContext
    {
        if (null === $nonce || '' === $nonce || ! $this->trustSource->isStoreApiNonceValid($nonce)) {
            throw new CheckoutTrustException('A valid Store API nonce is required.');
        }

        if (null !== $cartToken && '' !== $cartToken) {
            $state = $this->trustSource->resolveStoreApiCartToken($cartToken);
            if (null === $state) {
                throw new CheckoutTrustException('The Store API Cart-Token cannot be trusted.');
            }

            return $this->guard($state, 'store-api');
        }

        $state = $this->trustSource->getStoreApiCookieCheckoutState();
        if (null === $state) {
            throw new CheckoutTrustException('The Store API checkout session cannot be trusted.');
        }

        return $this->guard($state, 'store-api');
    }

    private function guard(TrustedCheckoutState $state, string $channel): GuardedCheckoutContext
    {
        $encoded = json_encode(
            [
                'version' => self::BINDING_HASH_VERSION,
                'channel' => $channel,
                'context' => $state->getBindingParts(),
            ],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        if (! is_string($encoded)) {
            throw new CheckoutTrustException('The trusted checkout state cannot be bound.');
        }

        return new GuardedCheckoutContext(
            self::BINDING_HASH_VERSION . ':' . hash_hmac('sha256', $encoded, $this->siteSecret),
            $channel,
        );
    }
}
